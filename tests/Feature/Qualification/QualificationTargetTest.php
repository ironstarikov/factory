<?php

namespace Tests\Feature\Qualification;

use App\Enums\FactoryRequestStatus;
use App\Jobs\ExecuteFactoryRequest;
use App\Jobs\QualifyFactoryRequest;
use App\Models\FactoryRequest;
use App\Models\Repository;
use App\Qualification\RequestQualificationAgent;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The qualification boundary around repository targeting.
 *
 * Qualification selects a strategy. It never selects, changes or questions the
 * target — and before it spends anything on a provider call, it rechecks that
 * the request still has one the Factory may work on.
 */
class QualificationTargetTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_qualifies_a_request_whose_repository_is_still_available(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $request = FactoryRequest::factory()->create();

        $this->runJob(new QualifyFactoryRequest($request->id));

        $this->assertSame(FactoryRequestStatus::Qualified, $request->refresh()->status);
        RequestQualificationAgent::assertPromptedTimes(1);
    }

    #[DataProvider('unavailableTargets')]
    public function test_it_refuses_to_qualify_a_request_whose_target_is_unavailable(string $state): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $request = $this->requestWith($state);

        $this->runFailingJob(new QualifyFactoryRequest($request->id));

        $request->refresh();

        // No AI call, no decision, no execution handover.
        RequestQualificationAgent::assertNeverPrompted();
        $this->assertSame(FactoryRequestStatus::Failed, $request->status);
        $this->assertNull($request->strategy);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /**
     * An administrative failure is an operational failure, not a denial: the
     * Factory has said nothing about whether the request is supported.
     */
    #[DataProvider('unavailableTargets')]
    public function test_the_failure_is_operational_and_not_a_semantic_denial(string $state): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $request = $this->requestWith($state);

        $this->runFailingJob(new QualifyFactoryRequest($request->id));

        $result = $request->refresh()->qualification_result;

        $this->assertNotSame(FactoryRequestStatus::Denied, $request->status);
        $this->assertNull($result['accepted']);
        $this->assertSame('UnavailableTargetException', $result['failure']['type']);
        $this->assertArrayNotHasKey('reason', $result);
    }

    public static function unavailableTargets(): array
    {
        return [
            'disabled repository' => ['disabled'],
            'unverified repository' => ['unverified'],
            'repository without credentials' => ['uncredentialled'],
            'historical untargeted request' => ['untargeted'],
            'no effective reference' => ['reference-less'],
        ];
    }

    /**
     * The recorded message has to be useful to an operator — which of the two
     * administrative failures happened — while quoting nothing sensitive.
     */
    public function test_the_recorded_failure_is_useful_and_sanitised(): void
    {
        $repository = Repository::factory()->verified()->create([
            'access_token' => 'github_pat_supersecretcredential',
        ]);

        $request = FactoryRequest::factory()->create(['repository_id' => $repository->id]);

        $this->runFailingJob(new QualifyFactoryRequest($request->id));

        $message = $request->refresh()->qualification_result['failure']['message'];

        $this->assertStringContainsString('no longer available', $message);
        $this->assertStringContainsString($repository->id, $message);
        $this->assertStringNotContainsString('github_pat_supersecretcredential', $message);
        $this->assertStringNotContainsString($repository->clone_url, $message);
        $this->assertStringNotContainsString($repository->name, $message);
    }

    public function test_a_historical_untargeted_request_is_told_why_it_cannot_be_qualified(): void
    {
        $request = FactoryRequest::factory()->untargeted()->create();

        $this->runFailingJob(new QualifyFactoryRequest($request->id));

        $this->assertStringContainsString(
            'carries no repository target',
            $request->refresh()->qualification_result['failure']['message'],
        );
    }

    /**
     * Permanent, and said so by the job itself: it fails rather than throwing,
     * so the queue does not retry it. A sysadmin re-enables the repository, and
     * the documented manual reset is what resumes the request.
     */
    public function test_an_administrative_failure_is_not_retried(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $request = $this->requestWith('disabled');

        $job = new QualifyFactoryRequest($request->id);

        $queueJob = \Mockery::mock(Job::class);
        $queueJob->shouldReceive('fail')->once()->andReturnUsing(
            fn (\Throwable $exception) => $job->failed($exception),
        );
        $queueJob->shouldReceive('hasFailed')->andReturn(false);
        $queueJob->shouldReceive('uuid')->andReturn('test-uuid');
        $queueJob->shouldReceive('attempts')->andReturn(1);

        $job->setJob($queueJob);

        // Fails itself rather than throwing; the queue is never asked to retry.
        app()->call([$job, 'handle']);

        $this->assertSame(FactoryRequestStatus::Failed, $request->refresh()->status);
        $this->assertSame(1, $request->qualification_result['failure']['attempts']);
    }

    /** Disabling a repository does not touch requests already in flight. */
    public function test_disabling_a_repository_does_not_mutate_or_redispatch_existing_requests(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create();

        $request = FactoryRequest::factory()->create([
            'repository_id' => $repository->id,
            'target_ref' => 'main',
        ]);

        $before = $request->fresh()->getAttributes();

        $repository->applyAdministrativeChange(['enabled' => false]);

        $this->assertSame($before, $request->fresh()->getAttributes());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /** The claim guard still governs: an unclaimable request is left alone. */
    public function test_a_request_held_by_another_attempt_is_not_failed_for_its_target(): void
    {
        $request = $this->requestWith('disabled');
        $request->claimForQualification('concurrent-claim', 900);

        $this->runJob(new QualifyFactoryRequest($request->id));

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Qualifying, $request->status);
        $this->assertSame('concurrent-claim', $request->qualification_claim_id);
        $this->assertNull($request->qualification_result);
    }

    /** A decided request is not revisited, whatever its repository now says. */
    public function test_a_terminal_request_is_not_failed_for_its_target(): void
    {
        $repository = Repository::factory()->verified()->create();

        $request = FactoryRequest::factory()->create([
            'repository_id' => $repository->id,
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => 'FixBug',
            'qualification_result' => ['accepted' => true, 'strategy' => 'FixBug', 'reason' => 'Fine.'],
        ]);

        $this->runJob(new QualifyFactoryRequest($request->id));

        $this->assertSame(FactoryRequestStatus::Qualified, $request->refresh()->status);
    }

    /** The recheck is a database read. It talks to nothing. */
    public function test_the_recheck_runs_no_subprocess(): void
    {
        Process::preventStrayProcesses();
        Process::fake();

        RequestQualificationAgent::fake([$this->acceptance()]);

        $this->runJob(new QualifyFactoryRequest(FactoryRequest::factory()->create()->id));
        $this->runFailingJob(new QualifyFactoryRequest($this->requestWith('disabled')->id));

        Process::assertNothingRan();
    }

    /*
    |--------------------------------------------------------------------------
    | The prompt
    |--------------------------------------------------------------------------
    */

    public function test_the_prompt_states_the_target_as_authoritative(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create(['name' => 'acme/application']);

        $request = FactoryRequest::factory()->create([
            'repository_id' => $repository->id,
            'target_ref' => 'release/2.1',
        ]);

        $prompt = RequestQualificationAgent::promptFor($request);

        $this->assertStringContainsString('acme/application', $prompt);
        $this->assertStringContainsString('release/2.1', $prompt);
        $this->assertStringContainsString('not yours to select, change or question', $prompt);
    }

    public function test_the_prompt_carries_no_repository_credentials_or_configuration(): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

        $repository = Repository::factory()->enabled()->verified()->create([
            'access_token' => 'github_pat_supersecretcredential',
        ]);

        $request = FactoryRequest::factory()->create(['repository_id' => $repository->id]);

        $prompt = RequestQualificationAgent::promptFor($request);

        $this->assertStringNotContainsString('github_pat_supersecretcredential', $prompt);
        $this->assertStringNotContainsString($repository->clone_url, $prompt);
        $this->assertStringNotContainsString((string) config('app.key'), $prompt);
        $this->assertStringNotContainsString((string) $repository->verified_commit, $prompt);
    }

    public function test_the_prompt_says_so_when_a_request_has_no_target(): void
    {
        $prompt = RequestQualificationAgent::promptFor(
            FactoryRequest::factory()->untargeted()->create(),
        );

        $this->assertStringContainsString('no repository target', $prompt);
    }

    /**
     * Qualification writes a decision, and nothing else: the association and
     * the effective reference it was handed come back unchanged.
     */
    public function test_qualification_never_changes_the_target(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $request = FactoryRequest::factory()->create(['target_ref' => 'release/2.1']);

        $repositoryId = $request->repository_id;
        $payload = $request->payload;

        $this->runJob(new QualifyFactoryRequest($request->id));

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Qualified, $request->status);
        $this->assertSame($repositoryId, $request->repository_id);
        $this->assertSame('release/2.1', $request->target_ref);
        $this->assertSame($payload, $request->payload);
    }

    /** The execution handover carries an ID, as it always did. */
    public function test_the_execution_handover_carries_no_repository_detail(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $repository = Repository::factory()->enabled()->verified()->create([
            'access_token' => 'github_pat_supersecretcredential',
        ]);

        $request = FactoryRequest::factory()->create(['repository_id' => $repository->id]);

        $this->runJob(new QualifyFactoryRequest($request->id));

        $queued = (string) DB::table('jobs')
            ->where('payload', 'like', '%'.str_replace('\\', '\\\\', ExecuteFactoryRequest::class).'%')
            ->value('payload');

        $this->assertNotSame('', $queued);
        $this->assertStringNotContainsString('github_pat_supersecretcredential', $queued);
        $this->assertStringNotContainsString($repository->clone_url, $queued);
    }

    private function requestWith(string $state): FactoryRequest
    {
        if ($state === 'untargeted') {
            return FactoryRequest::factory()->untargeted()->create();
        }

        if ($state === 'reference-less') {
            return FactoryRequest::factory()->create(['target_ref' => null]);
        }

        $repository = match ($state) {
            'disabled' => Repository::factory()->verified()->create(),
            'unverified' => Repository::factory()->enabled()->create(),
            'uncredentialled' => Repository::factory()->enabled()->verified()->withoutCredentials()->create(),
        };

        return FactoryRequest::factory()->create(['repository_id' => $repository->id]);
    }

    /** @return array<string, mixed> */
    private function acceptance(): array
    {
        return [
            'accepted' => true,
            'strategy' => 'FixBug',
            'reason' => 'The request falls within exactly one supported strategy.',
        ];
    }

    private function runJob(QualifyFactoryRequest $job): void
    {
        app()->call([$job, 'handle']);
    }

    private function runFailingJob(QualifyFactoryRequest $job): void
    {
        $queueJob = \Mockery::mock(Job::class);
        $queueJob->shouldReceive('fail')->once()->andReturnUsing(
            fn (\Throwable $exception) => $job->failed($exception),
        );
        $queueJob->shouldReceive('hasFailed')->andReturn(false);
        $queueJob->shouldReceive('uuid')->andReturn('test-uuid');
        $queueJob->shouldReceive('attempts')->andReturn(1);

        $job->setJob($queueJob);

        app()->call([$job, 'handle']);
    }
}
