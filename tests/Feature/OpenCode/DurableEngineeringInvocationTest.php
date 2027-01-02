<?php

namespace Tests\Feature\OpenCode;

use App\Enums\EngineeringInvocationState;
use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Enums\StrategyOutcome;
use App\Execution\MonotonicClock;
use App\Execution\StrategyExecution;
use App\Execution\StrategyExecutor;
use App\Execution\StrategyResolver;
use App\Execution\StrategyResult;
use App\Models\EngineeringInvocation;
use App\Models\FactoryRequest;
use App\Models\Repository;
use App\OpenCode\CollectionOutcome;
use App\OpenCode\EngineeringOperation;
use App\OpenCode\EventJournal;
use App\OpenCode\EvidenceRecord;
use App\OpenCode\ExecutionHold;
use App\OpenCode\ExecutionHolds;
use App\OpenCode\ExecutionOutcome;
use App\OpenCode\InterruptionOutcome;
use App\OpenCode\InvocationConclusion;
use App\OpenCode\InvocationOutcome;
use App\OpenCode\NativeSessions;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeInstallation;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\OpenCodeTransport;
use App\OpenCode\PromptSubmission;
use App\OpenCode\ReconciliationOutcome;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InspectsCandidates;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\Doubles\ScriptedEventFeed;
use Tests\Doubles\ScriptedEventTransport;
use Tests\Doubles\ScriptedStrategy;
use Tests\Doubles\SteppedClock;
use Tests\TestCase;

/**
 * One Factory-managed engineering invocation, durably recorded.
 *
 * Everything this suite defends is about the *record* rather than about the
 * runtime, because the runtime's own behaviour is established by the suites
 * for installation, configuration, the server lifecycle, readiness,
 * submission, completion, deadlines and interruption. What is new is that an
 * invocation now has an identity before it has any effect, and an account of
 * itself afterwards.
 *
 * Four properties are load-bearing and each has tests of its own:
 *
 * **Identity before effect.** The record, the native message identifier and
 * the submission intent are all written before the prompt is sent. A Factory
 * killed at any point leaves behind a row that names what it was about to do.
 *
 * **Outcomes stay independent.** Submission, execution, interruption and
 * shutdown are four columns and four reported outcomes. An execution success
 * is never allowed to conceal an unsuccessful cleanup.
 *
 * **One invocation per workspace, and no recovery.** An unresolved invocation
 * refuses the next one, a held workspace refuses everything, and the only way
 * out of an invocation whose Factory process never returned is a human saying
 * so.
 *
 * **Nothing is attributed on a guess.** The anchor is this invocation's own
 * message or there is no anchor, and a descendant is this invocation's only if
 * it appeared after it.
 */
class DurableEngineeringInvocationTest extends TestCase
{
    use InspectsCandidates, PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    private FactoryRequest $request;

    /** Something that happens while the Factory is making a request. */
    private ?Closure $duringRequests = null;

    private const SESSION = 'ses_factory0000000000000001';

    private const ALPHA = 'ses_factoryalpha000000000001';

    private const HISTORICAL = 'ses_factoryhistoric000000001';

    private const PROMPTED_AT = 1760000002;

    private const PROMPT = 'Add the missing guard clause and run the tests.';

    protected function setUp(): void
    {
        parent::setUp();

        $archive = $this->releaseArchive('the-executable');

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->approveConfiguration();
        config()->set('factory.opencode.invocation.authorised_providers', ['deepseek']);
        $this->provideEngineeringCredentials();
        $this->fakeDownload($archive);
        $this->fakeContainer();

        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $this->prepared = (new DevContainers)->provision($this->workspace);

        // The operation installs and configures for itself, idempotently.
        // Doing it here as well is what a second invocation in the same
        // workspace meets, and is the cheaper fixture.
        app(OpenCodeInstallation::class)->install($this->prepared);
        app(OpenCodeConfiguration::class)->configure($this->prepared);

        $this->request = $this->preparedRequest();

        config()->set('factory.opencode.readiness.timeout', 3);
        config()->set('factory.opencode.completion.settling', 50);
        config()->set('factory.opencode.completion.poll_interval', 10);
        config()->set('factory.opencode.completion.timeout', 30);
        config()->set('factory.opencode.execution.deadline', 30);
        config()->set('factory.opencode.execution.interruption.settling', 50);
        config()->set('factory.opencode.execution.interruption.poll_interval', 10);
        config()->set('factory.opencode.execution.interruption.deadline', 5);
        config()->set('factory.opencode.execution.interruption.rounds', 3);
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | A whole invocation
    |--------------------------------------------------------------------------
    */

    public function test_a_complete_invocation_is_recorded_from_identity_to_shutdown(): void
    {
        $outcome = $this->invoke();

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertSame(PromptSubmission::ACCEPTED, $outcome->submission?->outcome);
        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->supervised?->execution->state);
        $this->assertNull($outcome->supervised?->interruption);
        $this->assertTrue($outcome->cleanlyStopped());
        $this->assertTrue($outcome->recorded);

        $record = $this->recorded($outcome);

        $this->assertSame(EngineeringInvocationState::Resolved, $record->state);
        $this->assertSame($this->request->getKey(), $record->factory_request_id);
        $this->assertSame($this->prepared->workspaceId(), $record->workspace_id);
        $this->assertSame($this->prepared->containerId, $record->container_id);
        $this->assertSame('factory-primary', $record->agent);
        $this->assertSame('deepseek', $record->provider);
        $this->assertSame(self::PROMPT, $record->prompt);
        $this->assertSame(hash('sha256', self::PROMPT), $record->prompt_sha256);
        $this->assertSame(self::SESSION, $record->native_session_id);
        $this->assertSame(PromptSubmission::ACCEPTED, $record->submission_outcome);
        $this->assertSame(ExecutionOutcome::COMPLETED, $record->execution_state);
        $this->assertNull($record->interruption_state);
        $this->assertTrue($record->shutdown_confirmed);
        $this->assertFalse($record->held);
        $this->assertNull($record->failure);
        $this->assertNotNull($record->resolved_at);

        // Resolved means the workspace is free again, which is the whole
        // point of releasing it rather than leaving the row holding it.
        $this->assertNull($record->active_workspace_id);
        $this->assertNull(EngineeringInvocation::activeIn($this->prepared->workspaceId()));
    }

    public function test_the_runtime_identity_and_a_credential_free_configuration_snapshot_are_recorded(): void
    {
        $record = $this->recorded($this->invoke());

        $this->assertSame('2.7.0', $record->opencode_version);
        $this->assertSame(64, strlen((string) $record->executable_sha256));
        $this->assertSame(64, strlen((string) $record->configuration_digest));
        $this->assertSame(64, strlen((string) $record->configuration_fingerprint));

        $snapshot = $record->configuration_snapshot;

        $this->assertSame('2.7.0', $snapshot['version']);
        $this->assertSame('factory-primary', $snapshot['selection']['agent']);
        $this->assertSame('deepseek', $snapshot['selection']['provider']);
        $this->assertContains('deepseek', $snapshot['providers']);
        $this->assertSame('primary', $snapshot['agents']['factory-primary']);

        // The prices the administrator declared at the time, carried for a
        // later milestone to reconcile against — and nothing calculated.
        $this->assertIsArray($snapshot['model']['cost']);
        // And every declared model's, for work the invocation is not itself asked to do.
        $this->assertSame(
            ['input' => 0.3, 'output' => 1.2, 'cache' => ['read' => 0.006, 'write' => 0.3]],
            $snapshot['pricing']['models']['deepseek']['deepseek-flash']['cost'][0],
        );
        $this->assertArrayNotHasKey('tokens', $snapshot);
        $this->assertArrayNotHasKey('total_cost', $snapshot);
    }

    public function test_no_credential_value_or_name_reaches_the_durable_record(): void
    {
        $record = $this->recorded($this->invoke());

        $row = (string) json_encode($record->getAttributes());

        $this->assertStringNotContainsString(self::RESOLVED_KEY, $row);
        $this->assertStringNotContainsString('FACTORY_ENGINEERING_', $row);
        $this->assertStringNotContainsString('apiKey', $row);
        $this->assertStringNotContainsString('{env:', $row);
    }

    /*
    |--------------------------------------------------------------------------
    | Identity before effect
    |--------------------------------------------------------------------------
    */

    public function test_the_prompt_is_submitted_under_the_identifier_the_record_was_created_with(): void
    {
        $outcome = $this->invoke();
        $record = $this->recorded($outcome);

        $submitted = json_decode((string) $this->promptRequest()['body'], true);

        $this->assertSame($record->native_message_id, $submitted['id']);
        $this->assertSame($record->native_message_id, $outcome->messageId);
        $this->assertSame($record->native_message_id, $record->native_message_recorded);
        $this->assertSame($record->native_message_id, $outcome->submission?->requestedMessageId);
        $this->assertMatchesRegularExpression('/^msg_[a-z0-9]{26}$/', (string) $record->native_message_id);
    }

    public function test_the_submission_intent_is_persisted_before_the_prompt_is_sent(): void
    {
        $record = $this->recorded($this->invoke());

        $this->assertNotNull($record->submission_intended_at);
        $this->assertNotNull($record->submitted_at);
        $this->assertTrue($record->submission_intended_at->lessThanOrEqualTo($record->submitted_at));

        // And in the order the invocation actually crosses them.
        $this->assertTrue($record->created_at->lessThanOrEqualTo($record->prepared_at));
        $this->assertTrue($record->prepared_at->lessThanOrEqualTo($record->server_started_at));
        $this->assertTrue($record->server_started_at->lessThanOrEqualTo($record->ready_at));
        $this->assertTrue($record->ready_at->lessThanOrEqualTo($record->submission_intended_at));
    }

    public function test_a_record_exists_before_the_runtime_is_touched(): void
    {
        // The container refuses every API call, so the invocation cannot get
        // past starting a server. The record still has to be there, and still
        // has to name the instruction it was going to submit.
        $this->fakeContainer(['responses' => $this->runtime(), 'launch' => 'fails']);

        $outcome = app(EngineeringOperation::class)->invoke(
            $this->request, 'factory-primary', self::PROMPT,
        );

        $record = $this->recorded($outcome);

        $this->assertNull($outcome->submission);
        $this->assertFalse($outcome->successful());
        $this->assertSame(EngineeringInvocationState::Failed, $record->state);
        $this->assertNotNull($record->failure);
        $this->assertSame(self::PROMPT, $record->prompt);
        $this->assertMatchesRegularExpression('/^msg_[a-z0-9]{26}$/', (string) $record->native_message_id);
        $this->assertNull($record->submission_intended_at);

        // A failure that never reached a submission still releases the
        // workspace: nothing is running on this invocation's behalf.
        $this->assertNull($record->active_workspace_id);

        // And it is not reported as an invocation whose cleanup failed. No
        // server was ever started, so there is nothing of this invocation's
        // in that container and no shutdown outcome to record about it.
        $this->assertFalse($outcome->serverStarted);
        $this->assertTrue($outcome->cleanlyStopped());
        $this->assertFalse($outcome->mayStillBeRunning());
        $this->assertNull($record->shutdown_confirmed);
        $this->assertNull($record->shutdown_at);
    }

    public function test_a_launch_that_was_never_resolved_is_not_reported_as_a_stopped_server(): void
    {
        $this->fakeContainer([
            'responses' => $this->runtime(), 'launch' => 'stalls', 'launching' => '1399',
        ]);
        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => function (array $arguments) {
                if (str_contains(implode(' ', $arguments), 'claim=revoked')) {
                    // It had begun by the time the Factory asked.
                    $this->fakeContainer(['claims' => [$arguments[array_key_last($arguments) - 2]]]);
                }

                return $this->answerContainer($arguments);
            },
        ]);

        $outcome = app(EngineeringOperation::class)->invoke($this->request, 'factory-primary', self::PROMPT);
        $record = $this->recorded($outcome);

        $this->assertSame('server_cleanup_unconfirmed', $outcome->failure);
        $this->assertFalse($outcome->cleanlyStopped());
        $this->assertTrue($outcome->mayStillBeRunning());
        $this->assertFalse($record->shutdown_confirmed);
        $this->assertTrue($record->held);

        // And the next one does not get as far as having a record.
        try {
            app(EngineeringOperation::class)->invoke($this->request, 'factory-primary', self::PROMPT);
            $this->fail('Engineering work was begun over an unresolved launch.');
        } catch (OpenCodeException $e) {
            $this->assertSame('execution_held', $e->type);
        }

        $this->assertCount(1, $this->request->engineeringInvocations()->get());
    }

    /*
    |--------------------------------------------------------------------------
    | Several invocations, one request
    |--------------------------------------------------------------------------
    */

    public function test_one_factory_request_may_have_several_invocations(): void
    {
        $first = $this->invoke();
        $second = $this->invoke();

        $this->assertNotSame($first->invocationId, $second->invocationId);
        $this->assertCount(2, $this->request->engineeringInvocations()->get());
        $this->assertSame(
            [$second->invocationId, $first->invocationId],
            $this->request->engineeringInvocations()->pluck('id')->all(),
        );
    }

    public function test_a_continued_session_carries_two_invocations_with_distinct_identities(): void
    {
        $first = $this->invoke();
        $second = $this->invoke(sessionId: self::SESSION);

        $this->assertSame(self::SESSION, $first->submission?->sessionId);
        $this->assertSame(self::SESSION, $second->submission?->sessionId);

        $one = $this->recorded($first);
        $two = $this->recorded($second);

        $this->assertFalse($one->continued_session);
        $this->assertTrue($two->continued_session);

        // One conversation, two invocations, two identities. This is the
        // reason an invocation needs a record of its own at all.
        $this->assertNotSame($one->native_message_id, $two->native_message_id);
        $this->assertSame($one->native_session_id, $two->native_session_id);
    }

    /*
    |--------------------------------------------------------------------------
    | Attribution
    |--------------------------------------------------------------------------
    */

    public function test_descendants_discovered_after_the_prompt_are_attributed_to_the_invocation(): void
    {
        $record = $this->recorded($this->invoke([
            '/api/session' => $this->answer([
                $this->sessionObject(),
                $this->descendant(self::ALPHA),
            ]),
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
        ]));

        $this->assertSame([self::ALPHA], $record->descendant_session_ids);
        $this->assertSame(self::PROMPTED_AT, $record->session_anchor);
    }

    public function test_a_continued_sessions_historical_descendants_are_not_this_invocations(): void
    {
        $record = $this->recorded($this->invoke(
            [
                '/api/session' => $this->answer([
                    $this->sessionObject(),
                    // Created long before this prompt arrived and not running:
                    // it belongs to whatever ran in this session last time.
                    $this->descendant(self::HISTORICAL, overrides: [
                        'time' => ['created' => self::PROMPTED_AT - 500, 'updated' => self::PROMPTED_AT - 400],
                    ]),
                    $this->descendant(self::ALPHA),
                ]),
                '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
                '/api/session/'.self::HISTORICAL.'/form' => $this->answer([]),
            ],
            sessionId: self::SESSION,
        ));

        $this->assertSame([self::ALPHA], $record->descendant_session_ids);
        $this->assertNotContains(self::HISTORICAL, (array) $record->descendant_session_ids);
    }

    public function test_an_unresolvable_submission_boundary_stays_uncertain_rather_than_anchoring_on_anything_newer(): void
    {
        // The session's newest user message is a *different* prompt from the
        // one this invocation submitted. The previous behaviour anchored on
        // it; anchoring on it attributes a previous prompt's work to this one.
        $record = $this->recorded($this->invoke([
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                [
                    'id' => 'msg_somebodyelses000000000001',
                    'type' => 'user',
                    'text' => 'an earlier instruction entirely',
                    'time' => ['created' => self::PROMPTED_AT + 99],
                ],
            ]),
        ]));

        $this->assertSame(PromptSubmission::ACCEPTED, $record->submission_outcome);
        $this->assertSame(ExecutionOutcome::UNCERTAIN, $record->execution_state);
        $this->assertNull($record->session_anchor);
        $this->assertSame('prompt_not_in_session', $record->execution['failure']);
    }

    /*
    |--------------------------------------------------------------------------
    | Submissions that did not succeed
    |--------------------------------------------------------------------------
    */

    public function test_a_refused_prompt_is_recorded_as_a_rejection_and_nothing_is_observed(): void
    {
        $outcome = $this->invoke([
            'POST /api/session/'.self::SESSION.'/prompt' => ['status' => 422, 'body' => ''],
        ]);

        $record = $this->recorded($outcome);

        $this->assertSame(PromptSubmission::REJECTED, $record->submission_outcome);
        $this->assertSame('prompt_refused', $record->submission['failure']);
        $this->assertNull($record->execution_state);
        $this->assertNull($outcome->supervised);
        $this->assertFalse($outcome->successful());

        // It still resolved, and it still stopped its server.
        $this->assertSame(EngineeringInvocationState::Resolved, $record->state);
        $this->assertTrue($record->shutdown_confirmed);
    }

    public function test_an_uncertain_submission_is_resolved_by_the_identifier_it_named_before_sending(): void
    {
        $outcome = $this->invoke([
            'POST /api/session/'.self::SESSION.'/prompt' => ['refused' => true],
        ]);

        $record = $this->recorded($outcome);

        // The transport died without an answer, and the session afterwards
        // held the message this invocation named. That is the runtime saying
        // it has the prompt, established without resubmitting anything.
        $this->assertSame(PromptSubmission::ACCEPTED, $record->submission_outcome);
        $this->assertSame($record->native_message_id, $record->native_message_recorded);
        $this->assertStringContainsString('Nothing was resubmitted', (string) $outcome->submission?->reason);
        $this->assertSame(1, $this->promptRequestCount());
    }

    public function test_an_uncertain_submission_whose_message_is_nowhere_stays_uncertain(): void
    {
        $outcome = $this->invoke([
            'POST /api/session/'.self::SESSION.'/prompt' => ['refused' => true],
            '/api/session/'.self::SESSION.'/message' => $this->answer([]),
        ]);

        $record = $this->recorded($outcome);

        $this->assertSame(PromptSubmission::UNCERTAIN, $record->submission_outcome);
        $this->assertNull($record->execution_state);
        $this->assertFalse($outcome->successful());
        $this->assertStringContainsString('remains unresolved', (string) $outcome->submission?->reason);
        $this->assertSame(1, $this->promptRequestCount());
    }

    /*
    |--------------------------------------------------------------------------
    | Deadlines, interruption and cleanup
    |--------------------------------------------------------------------------
    */

    public function test_an_execution_that_reaches_its_deadline_is_interrupted_and_both_outcomes_are_recorded(): void
    {
        $outcome = $this->invoke(
            // A sequence: empty for the refusal check submission makes before
            // it sends anything, then a session the runtime reports running
            // for every observation afterwards.
            ['/api/session/active' => [$this->answer([]), $this->answer([self::SESSION])]],
            deadlineMs: 1,
        );

        $record = $this->recorded($outcome);

        $this->assertSame(ExecutionOutcome::TIMEOUT, $record->execution_state);
        $this->assertNotNull($record->interruption_state);
        $this->assertNotNull($record->interrupted_at);
        $this->assertFalse($outcome->successful());
        $this->assertSame(EngineeringInvocationState::Resolved, $record->state);

        // Neither outcome overwrites the other: the execution says what the
        // runtime did and the interruption says what the Factory did to it.
        $this->assertSame(ExecutionOutcome::TIMEOUT, $record->execution['state']);
        $this->assertNotSame($record->execution['state'], $record->interruption['state']);
    }

    public function test_an_execution_success_does_not_conceal_a_shutdown_that_was_not_confirmed(): void
    {
        $outcome = $this->invoke(terminate: 'alive');

        $record = $this->recorded($outcome);

        // The engineering half went perfectly.
        $this->assertSame(ExecutionOutcome::COMPLETED, $record->execution_state);
        $this->assertTrue($outcome->supervised?->successful());

        // And the invocation is still not a clean one.
        $this->assertFalse($outcome->cleanlyStopped());
        $this->assertFalse($outcome->successful());
        $this->assertTrue($outcome->mayStillBeRunning());
        $this->assertFalse((bool) $record->shutdown_confirmed);
        $this->assertNotEmpty($record->notes);
        $this->assertStringContainsString('NOT confirmed stopped', implode(' ', (array) $record->notes));
    }

    /*
    |--------------------------------------------------------------------------
    | Ownership, holds and interrupted Factory processes
    |--------------------------------------------------------------------------
    */

    public function test_a_held_workspace_refuses_an_invocation_before_anything_is_recorded(): void
    {
        app(ExecutionHolds::class)->place($this->prepared, $this->hold());

        $this->fakeContainer(['responses' => $this->runtime()]);

        try {
            app(EngineeringOperation::class)->invoke($this->request, 'factory-primary', self::PROMPT);
            $this->fail('A held workspace must refuse an engineering invocation.');
        } catch (OpenCodeException $e) {
            $this->assertSame('execution_held', $e->type);
        }

        $this->assertSame(0, EngineeringInvocation::query()->count());
    }

    public function test_an_unresolved_invocation_refuses_the_next_one_in_the_same_workspace(): void
    {
        $stranded = $this->stranded();

        $this->fakeContainer(['responses' => $this->runtime()]);

        try {
            app(EngineeringOperation::class)->invoke($this->request, 'factory-primary', self::PROMPT);
            $this->fail('An unresolved invocation must refuse the next one.');
        } catch (OpenCodeException $e) {
            $this->assertSame('invocation_unresolved', $e->type);
            $this->assertStringContainsString((string) $stranded->getKey(), $e->getMessage());
        }

        // Nothing new was recorded, and nothing was resumed or retried.
        $this->assertSame(1, EngineeringInvocation::query()->count());
        $this->assertSame(
            EngineeringInvocationState::Submitting,
            $stranded->refresh()->state,
        );
    }

    public function test_an_interrupted_factory_process_is_detected_and_reported_as_one(): void
    {
        $stranded = $this->stranded();

        $this->assertFalse($stranded->ownerAlive());
        $this->assertFalse($stranded->isResolved());
        $this->assertStringContainsString('is gone', $stranded->refusal());
        $this->assertStringContainsString('may still be running', $stranded->refusal());
    }

    public function test_a_live_factory_process_is_told_apart_from_an_interrupted_one(): void
    {
        $live = $this->stranded(pid: (int) getmypid());

        $this->assertTrue($live->ownerAlive());
        $this->assertStringContainsString('live Factory process', $live->refusal());
    }

    public function test_abandoning_an_interrupted_invocation_releases_the_workspace_and_recovers_nothing(): void
    {
        $stranded = $this->stranded();

        $this->assertTrue($stranded->abandon('an operator looked at the container'));

        $this->assertSame(EngineeringInvocationState::Abandoned, $stranded->state);
        $this->assertNull($stranded->active_workspace_id);
        $this->assertNull(EngineeringInvocation::activeIn($this->prepared->workspaceId()));

        // Nothing was resumed, retried or invented: every outcome column is
        // exactly as the interrupted process left it.
        $this->assertNull($stranded->submission_outcome);
        $this->assertNull($stranded->execution_state);
        $this->assertNull($stranded->shutdown_confirmed);

        // And the workspace takes a new invocation afterwards.
        $outcome = $this->invoke();

        $this->assertTrue($outcome->successful(), $outcome->summary());
    }

    public function test_a_resolved_invocation_can_no_longer_be_written_to(): void
    {
        $stranded = $this->stranded();

        $this->assertTrue($stranded->abandon('dealt with'));
        $this->assertFalse($stranded->note('an afterthought from the process that lost it'));
        $this->assertFalse($stranded->resolve());
        $this->assertSame(EngineeringInvocationState::Abandoned, $stranded->refresh()->state);
    }

    /*
    |--------------------------------------------------------------------------
    | Native event evidence
    |--------------------------------------------------------------------------
    */

    public function test_the_subscription_is_confirmed_before_the_session_is_created_or_the_prompt_is_sent(): void
    {
        $confirmed = [];

        $transport = $this->collecting(function (string $method, string $path) use (&$confirmed): void {
            if ($method === 'POST' && ($path === '/api/session' || str_ends_with($path, '/prompt'))) {
                $record = EngineeringInvocation::query()->firstOrFail();
                $confirmed[$path] = in_array('subscribed', $this->journalled((string) $record->getKey()), true);
                $this->assertSame(CollectionOutcome::COLLECTING, $record->collection_state);
            }
        });

        $outcome = $this->invoke();

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertSame([true, true], array_values($confirmed));
        $this->assertCount(1, $transport->opened);
        $this->assertSame(1, $transport->terminated);
    }

    public function test_events_are_collected_while_execution_is_supervised_and_until_the_server_is_stopped(): void
    {
        $sequence = 0;
        $midway = 0;

        $this->collecting(function (string $method, string $path, ScriptedEventFeed $feed) use (&$sequence, &$midway): void {
            if ($path === '/api/experimental/job') {
                // Every observation finds that the last one's events are
                // already on disk, and the root "succeeds" more than once.
                $record = EngineeringInvocation::query()->firstOrFail();
                $midway = max($midway, count(array_keys($this->journalled((string) $record->getKey()), 'event', true)));
                $feed->durable('session.execution.succeeded', self::SESSION, $sequence++);
            }
        });

        $outcome = $this->invoke();
        $record = $this->recorded($outcome);

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertGreaterThan(1, $midway);
        $this->assertSame($sequence, $outcome->collection?->counts['recorded']);
        $this->assertSame(CollectionOutcome::COMPLETE, $record->collection_state);
        $this->assertSame([], $record->collection['reasons']);
        $this->assertStringContainsString('complete', $record->eventCollection());
    }

    public function test_a_failed_subscription_is_recorded_and_the_execution_is_exactly_what_it_would_have_been(): void
    {
        $transport = $this->collecting();
        $transport->feeds = fn () => throw OpenCodeException::eventJournalUnusable('anything at all');

        $outcome = $this->invoke();
        $record = $this->recorded($outcome);

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertSame(ExecutionOutcome::COMPLETED, $record->execution_state);
        $this->assertNull($record->failure);
        $this->assertSame(CollectionOutcome::UNAVAILABLE, $record->collection_state);
        $this->assertContains('not_subscribed_before_submission', $record->collection['reasons']);
    }

    public function test_a_lost_subscription_leaves_a_successful_execution_with_incomplete_evidence(): void
    {
        $this->collecting(function (string $method, string $path, ScriptedEventFeed $feed): void {
            if (str_ends_with($path, '/prompt')) {
                $feed->end();
            }
        });

        $outcome = $this->invoke();

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertSame(CollectionOutcome::INCOMPLETE, $this->recorded($outcome)->collection_state);
        $this->assertContains('disconnected', $outcome->collection?->reasons);
    }

    public function test_complete_evidence_does_not_improve_an_execution_that_had_to_be_interrupted(): void
    {
        $this->collecting(function (string $method, string $path, ScriptedEventFeed $feed): void {
            if (str_ends_with($path, '/interrupt')) {
                $feed->durable('session.execution.interrupted', self::SESSION, 0, ['reason' => 'user']);
            }
        });

        $outcome = $this->invoke(
            ['/api/session/active' => [$this->answer([]), $this->answer([self::SESSION])]],
            deadlineMs: 1,
        );

        $this->assertFalse($outcome->successful());
        $this->assertSame(ExecutionOutcome::TIMEOUT, $this->recorded($outcome)->execution_state);

        // What the runtime said about being interrupted is part of it.
        $this->assertSame(CollectionOutcome::COMPLETE, $outcome->collection?->state);
        $this->assertSame(1, $outcome->collection->counts['recorded']);
    }

    public function test_an_interrupted_factory_process_is_answered_for_by_its_journal(): void
    {
        $stranded = $this->stranded();
        $stranded->beginCollection();
        $journal = EventJournal::create((string) $stranded->getKey());
        $journal->append('subscribed', ['segment' => 1]);
        $journal->append('event', ['type' => 'session.created']);

        $this->assertSame('incomplete — 1 event(s) recorded (never_closed)', $stranded->eventCollection());

        // Abandoning it changes the lock and not the evidence.
        $stranded->abandon('looked at');
        $this->assertSame('incomplete — 1 event(s) recorded (never_closed)', $stranded->refresh()->eventCollection());
    }

    public function test_neither_the_prompt_nor_a_credential_reaches_the_journal(): void
    {
        $this->collecting(function (string $method, string $path, ScriptedEventFeed $feed): void {
            if (str_ends_with($path, '/prompt')) {
                $feed->durable('session.inbox.enqueued', self::SESSION, 0, [
                    'inboxID' => 'msg_1', 'item' => ['type' => 'user', 'payload' => ['text' => self::PROMPT]],
                ])->durable('session.tool.input.started', self::SESSION, 1, [
                    'id' => 'call_1', 'name' => 'sim-canary-DEEPSEEK-0001',
                ]);
            }
        });

        $outcome = $this->invoke();
        $journal = (string) file_get_contents((string) $outcome->collection?->journal);

        $this->assertSame(2, $outcome->collection?->counts['recorded']);
        $this->assertStringNotContainsString(self::PROMPT, $journal);
        $this->assertStringNotContainsString('sim-canary-DEEPSEEK-0001', $journal);
        $this->assertStringContainsString('"withheld":["tool"]', $journal);
    }

    /*
    |--------------------------------------------------------------------------
    | Evidence reconciliation
    |--------------------------------------------------------------------------
    */

    public function test_persisted_state_is_reconciled_after_execution_and_before_the_server_is_stopped(): void
    {
        $serving = [];

        $this->collecting(function (string $method, string $path) use (&$serving): void {
            $record = EngineeringInvocation::query()->firstOrFail();

            if ($record->reconciliation_state === ReconciliationOutcome::RECONCILING) {
                $serving[] = $method.' '.$path;
                $this->assertNotNull($this->launchedProcess());
                $this->assertSame(ExecutionOutcome::COMPLETED, $record->execution_state);
            }
        });

        $outcome = $this->invoke();
        $record = $this->recorded($outcome);
        $evidence = EvidenceRecord::read((string) $record->getKey());

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertContains('GET /api/session/'.self::SESSION.'/message', $serving);
        $this->assertSame([], array_filter($serving, fn (string $request) => ! str_starts_with($request, 'GET ')));

        // The fixture's one step reports no usage, and that is said.
        $this->assertSame(['usage_not_reported'], $record->reconciliation['reasons']);
        $this->assertSame(['msg_0002'], array_column($evidence['steps'], 'id'));
        $this->assertSame($record->native_message_id, $evidence['submission']['message']);
        $this->assertSame(
            hash_file('sha256', EvidenceRecord::pathFor((string) $record->getKey())),
            $record->reconciliation['sha256'],
        );
        $this->assertStringContainsString('1 of them recovered', $record->evidenceReconciliation());
    }

    public function test_a_reconciliation_that_fails_changes_neither_the_execution_nor_the_cleanup(): void
    {
        $this->collecting(function (string $method, string $path): void {
            if (EngineeringInvocation::query()->firstOrFail()->reconciliation_state !== null) {
                $this->fakeContainer['responses']['/api/session/'.self::SESSION] = ['status' => 500, 'body' => '{}'];
            }
        });

        $outcome = $this->invoke();
        $record = $this->recorded($outcome);

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertTrue($outcome->cleanlyStopped());
        $this->assertNull($record->failure);
        $this->assertNotSame(ReconciliationOutcome::RECONCILED, $record->reconciliation_state);
        $this->assertContains('native_history_unreadable', $record->reconciliation['reasons']);
        $this->assertNotNull(EvidenceRecord::read((string) $record->getKey()));
    }

    public function test_an_interrupted_execution_is_reconciled_and_stays_an_interrupted_execution(): void
    {
        $outcome = $this->invoke(
            ['/api/session/active' => [$this->answer([]), $this->answer([self::SESSION])]],
            deadlineMs: 1,
        );

        $record = $this->recorded($outcome);

        $this->assertFalse($outcome->successful());
        $this->assertSame(ExecutionOutcome::TIMEOUT, $record->execution_state);
        $this->assertSame(['recovered' => 1], $record->reconciliation['counts']['steps']);
    }

    public function test_a_refused_prompt_leaves_nothing_to_reconcile(): void
    {
        $outcome = $this->invoke([
            'POST /api/session/'.self::SESSION.'/prompt' => ['status' => 400, 'body' => '{"_tag":"InvalidRequestError"}'],
        ]);

        $this->assertNull($outcome->reconciliation);
        $this->assertSame('none', $this->recorded($outcome)->evidenceReconciliation());
    }

    public function test_a_reconciliation_its_factory_process_never_finished_is_reported_as_that(): void
    {
        $live = $this->stranded(getmypid() ?: null);
        $live->beginReconciliation();
        $this->assertSame(ReconciliationOutcome::RECONCILING, $live->refresh()->evidenceReconciliation());

        $live->forceFill(['owner' => ['pid' => 2147483646] + (array) $live->owner])->save();
        $this->assertSame('never finished', $live->refresh()->evidenceReconciliation());
    }

    public function test_neither_the_prompt_nor_a_credential_nor_an_answer_reaches_the_evidence_record(): void
    {
        $outcome = $this->invoke();
        $contents = (string) file_get_contents(EvidenceRecord::pathFor($outcome->invocationId));

        foreach ([self::PROMPT, 'Done.', 'sim-canary', 'Factory invocation', '/workspaces/repository'] as $private) {
            $this->assertStringNotContainsString($private, $contents);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Instrumentation
    |--------------------------------------------------------------------------
    */

    public function test_every_step_is_timed_and_its_native_requests_are_counted(): void
    {
        $this->collecting();
        $record = $this->recorded($this->invoke());
        $phases = $record->measurements['phases'];

        $this->assertSame([
            'runtime_preparation', 'server_startup', 'runtime_readiness', 'event_subscription', 'prompt_submission',
            'supervision', 'evidence_recovery', 'server_shutdown', 'evidence_merge',
        ], array_keys($phases));
        $this->assertSame([true], array_values(array_unique(array_column($phases, 'finished'))));
        $this->assertSame($record->reconciliation['requests'], $phases['evidence_recovery']['requests']);
        $this->assertGreaterThan(0, $phases['server_startup']['requests']);
        $this->assertSame(0, $phases['server_shutdown']['requests']);
        $this->assertGreaterThanOrEqual(array_sum(array_column($phases, 'ms')) - count($phases), $record->measurements['total_ms']);
    }

    public function test_a_step_that_failed_is_timed_and_the_invocation_is_still_released(): void
    {
        $this->fakeContainer(['responses' => $this->runtime(), 'launch' => 'fails']);

        $record = $this->recorded(app(EngineeringOperation::class)->invoke($this->request, 'factory-primary', self::PROMPT));

        $this->assertFalse($record->measurements['phases']['server_startup']['finished']);
        $this->assertArrayNotHasKey('runtime_readiness', $record->measurements['phases']);
        $this->assertNull($record->active_workspace_id);
    }

    public function test_measurements_that_cannot_be_recorded_change_nothing_else(): void
    {
        Schema::table('engineering_invocations', fn (Blueprint $table) => $table->dropColumn('measurements'));

        $outcome = $this->invoke();

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertTrue($outcome->recorded);
        $this->assertNull($this->recorded($outcome)->active_workspace_id);
    }

    /*
    |--------------------------------------------------------------------------
    | On behalf of a strategy
    |--------------------------------------------------------------------------
    */

    public function test_a_strategy_invokes_work_as_itself_and_owns_the_workspace_when_nothing_is_running(): void
    {
        $outcome = null;
        $between = [];

        $result = $this->executeStrategy(function (FactoryRequest $request, PreparedWorkspace $workspace, StrategyExecution $execution) use (&$outcome, &$between) {
            $outcome = $execution->invoke('factory-primary', self::PROMPT);

            // Nothing is running now, and it is still nobody else's workspace.
            foreach ([
                'invoke' => fn () => app(EngineeringOperation::class)->invoke($request, 'factory-primary', self::PROMPT),
                'install' => fn () => app(OpenCodeInstallation::class)->install($workspace),
                'configure' => fn () => app(OpenCodeConfiguration::class)->configure($workspace),
                'start' => fn () => app(OpenCodeServer::class)->start($workspace),
                'stop' => fn () => app(OpenCodeServer::class)->stop($workspace),
                'release' => fn () => app(WorkspaceManager::class)->release($workspace),
            ] as $operation => $perform) {
                try {
                    $perform();
                    $between[$operation] = 'performed';
                } catch (OpenCodeException|WorkspaceException $e) {
                    $between[$operation] = $e->type;
                }
            }

            return $this->concluded();
        });

        $record = $this->recorded($outcome);
        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertSame($this->request->refresh()->strategy_execution_id, $record->strategy_execution_id);
        $this->assertSame([
            'invoke' => 'workspace_owned_by_strategy', 'install' => 'workspace_owned_by_strategy',
            'configure' => 'workspace_owned_by_strategy', 'start' => 'workspace_owned_by_strategy',
            'stop' => 'workspace_owned_by_strategy', 'release' => 'owned_by_strategy',
        ], $between);
        $this->assertSame(1, EngineeringInvocation::query()->count());
        $this->assertSame(StrategyOutcome::Completed, $result->outcome);
        $this->assertSame([$record->getKey()], $result->engineeringInvocationIds);

        // Once it has ended, an administrator's work is as it always was.
        $this->assertNull($this->recorded($this->invoke())->strategy_execution_id);
        app(WorkspaceManager::class)->release($this->prepared);
    }

    public function test_time_that_preparation_used_up_is_not_spent_on_a_prompt(): void
    {
        $clock = $this->steppedClock();
        $outcome = null;
        // The runtime is asked about itself while it is being prepared.
        $this->duringRequests = function () use ($clock): void {
            $clock->advance(14_400_000);
            $this->duringRequests = null;
        };

        $result = $this->executeStrategy(function ($request, $workspace, StrategyExecution $execution) use (&$outcome) {
            $outcome = $execution->invoke('factory-primary', self::PROMPT);
            $execution->invoke('factory-primary', self::PROMPT);
        });

        $record = $this->recorded($outcome);
        $this->assertSame(0, $this->promptRequestCount());
        $this->assertSame('execution_allowance_exhausted', $record->failure);
        $this->assertNull($record->submission_intended_at);
        $this->assertTrue($record->shutdown_confirmed);
        $this->assertTrue($outcome->cleanlyStopped());

        // It was admitted, so it counts, and there is no time for another.
        $this->assertSame([$record->getKey()], $result->engineeringInvocationIds);
        $this->assertSame(
            [StrategyOutcome::Unsuccessful, 'execution_allowance_exhausted'], [$result->outcome, $result->terminationReason],
        );
    }

    public function test_an_invocation_that_outlasts_what_is_left_is_interrupted_and_stopped_properly(): void
    {
        $clock = $this->steppedClock();
        $outcome = null;
        $this->duringRequests = function (string $method, string $path) use ($clock): void {
            if (str_ends_with($path, '/prompt')) {
                $clock->advance(14_400_000);
            }
        };

        $result = $this->executeStrategy(
            function ($request, $workspace, StrategyExecution $execution) use (&$outcome) {
                // It asked for far longer than it has.
                $outcome = $execution->invoke('factory-primary', self::PROMPT, deadlineMs: 3_600_000);
                $execution->invoke('factory-primary', self::PROMPT);
            },
            ['/api/session/active' => [$this->answer([]), $this->answer([self::SESSION])]],
        );

        $record = $this->recorded($outcome);
        $this->assertSame(ExecutionOutcome::TIMEOUT, $record->execution_state);
        $this->assertFalse($record->interruption['may_still_be_running']);
        $this->assertTrue($record->shutdown_confirmed);
        // An interrupted invocation that was seen to stop leaves nothing uncertain.
        $this->assertSame(StrategyOutcome::Unsuccessful, $result->outcome);
        $this->assertSame('execution_allowance_exhausted', $result->terminationReason);
    }

    public function test_a_strategy_cannot_complete_over_a_server_that_was_not_confirmed_stopped(): void
    {
        $result = $this->executeStrategy(function ($request, $workspace, StrategyExecution $execution) {
            $execution->invoke('factory-primary', self::PROMPT);

            return $this->concluded();
        }, terminate: 'alive');

        $this->assertSame(StrategyOutcome::Interrupted, $result->outcome);
        $this->assertSame('engineering_unresolved', $result->terminationReason);
        $this->assertContains('shutdown_not_confirmed', $this->request->refresh()->strategy_resources['unresolved']);

        // The strategy has ended, and what it left still bars further work.
        $next = $this->invoke();
        $this->assertNotNull($next->failure);
        $this->assertNull($next->submission);
    }

    public function test_neither_a_strategy_nor_a_direct_caller_reaches_an_unauthorised_provider(): void
    {
        config()->set('factory.opencode.invocation.authorised_providers', []);

        $refusals = [];
        $this->executeStrategy(function ($request, $workspace, StrategyExecution $execution) use (&$refusals) {
            try {
                $execution->invoke('factory-primary', self::PROMPT);
            } catch (OpenCodeException $exception) {
                $refusals[] = $exception->type;
            }

            return $this->concluded();
        });

        try {
            $this->invoke();
        } catch (OpenCodeException $exception) {
            $refusals[] = $exception->type;
        }

        $this->assertSame(array_fill(0, 2, 'engineering_provider_not_authorised'), $refusals);
        $this->assertSame(0, EngineeringInvocation::count());
        $this->assertSame([], $this->containerProcesses());
        $this->assertSame([], $this->transportRequests());
    }

    public function test_an_authorisation_withdrawn_while_the_server_started_prevents_the_submission(): void
    {
        $this->duringRequests = fn () => config()->set('factory.opencode.invocation.authorised_providers', []);

        $outcome = $this->invoke();

        $this->assertSame('engineering_provider_not_authorised', $outcome->failure);
        $this->assertNull($outcome->submission);
        $invocation = EngineeringInvocation::findOrFail($outcome->invocationId);
        $this->assertTrue($invocation->shutdown_confirmed);
        $this->assertNull($invocation->submission_intended_at);
    }

    public function test_an_invocation_whose_cost_is_not_established_is_the_last_one(): void
    {
        $result = $this->executeStrategy(function ($request, $workspace, StrategyExecution $execution) {
            // The fixture's runtime reports no usage.
            $execution->invoke('factory-primary', self::PROMPT);
            $execution->invoke('factory-primary', self::PROMPT);
        });

        $this->assertSame('expenditure_not_established', $result->terminationReason);
        $this->assertSame(1, $this->promptRequestCount());
        $this->assertSame(1, $this->request->engineeringInvocations()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Conclusions
    |--------------------------------------------------------------------------
    */

    public function test_a_conclusion_is_read_from_the_final_message_before_the_server_is_stopped(): void
    {
        $outcome = $this->concludedWith([$this->finalMessage(['summary' => 'canary-summary'])]);

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertSame(['summary' => 'canary-summary'], $outcome->conclusion?->content);
        $this->assertSame(1, $outcome->conclusion->commandsSucceeded);

        // It is the caller's, and neither the record nor the evidence has it.
        $record = $this->recorded($outcome);
        $this->assertStringNotContainsString('canary-summary', (string) json_encode($record->getAttributes()));
        $this->assertStringNotContainsString('canary-summary', (string) file_get_contents(EvidenceRecord::pathFor((string) $record->getKey())));
        $this->assertTrue($record->measurements['phases']['conclusion_retrieval']['finished']);
    }

    /** @param  Closure(self): array<int, array<string, mixed>>  $messages */
    #[DataProvider('messagesThatConcludeNothing')]
    public function test_a_report_that_is_not_this_invocations_final_word_is_not_its_conclusion(Closure $messages): void
    {
        $outcome = $this->concludedWith($messages($this));

        $this->assertTrue($outcome->successful(), $outcome->summary());
        $this->assertNull($outcome->conclusion?->content);
        $this->assertSame(InvocationConclusion::NOT_ATTRIBUTABLE, $outcome->conclusion->unavailable);
    }

    public static function messagesThatConcludeNothing(): array
    {
        return [
            'a step that went on' => [fn (self $test) => [$test->finalMessage(['a' => 1], ['finish' => 'tool-calls'])]],
            'a step that was cut off' => [fn (self $test) => [$test->finalMessage(['a' => 1], ['finish' => 'length'])]],
            'another agent' => [fn (self $test) => [$test->finalMessage(['a' => 1], ['agent' => 'factory-explorer'])]],
            'a session somebody else submitted to' => [fn (self $test) => [
                $test->finalMessage(['a' => 1]),
                ['id' => 'msg_somebodyelse', 'type' => 'user', 'text' => 'And this.', 'time' => ['created' => self::PROMPTED_AT + 5]],
            ]],
        ];
    }

    public function test_a_conclusion_nobody_asked_for_is_not_looked_for(): void
    {
        $outcome = $this->invoke(['/api/session/'.self::SESSION.'/message' => $this->conversation([$this->finalMessage(['a' => 1])])]);

        $this->assertNull($outcome->conclusion);
        $this->assertArrayNotHasKey('conclusion_retrieval', $this->recorded($outcome)->measurements['phases']);
    }

    /**
     * Everything between the strategy and the container is real here, and so is
     * everything between it and the GitHub CLI.
     */
    public function test_a_feature_is_implemented_reviewed_and_published_through_the_runtime_in_three_sessions(): void
    {
        $review = 'ses_factoryreview00000000001';
        $delivery = 'ses_factorydelivery000000001';
        $token = 'github_pat_SYNTHETICcanary0123456789abcdef';
        $published = null;
        $checkout = $this->workspace->repositoryPath;
        $this->request->update(['strategy' => QualificationStrategy::ImplementFeature->value]);
        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => fn (array $arguments) => $this->inspectOnHost($arguments, $checkout) ?? $this->answerContainer($arguments),
        ]);
        config()->set('factory.strategy.implement_feature.mode', 'pull_request');
        $repository = Repository::factory()->enabled()->verified()->create([
            'id' => $this->workspace->repositoryId, 'access_token' => $token,
        ]);
        DB::table('factory_requests')->where('id', $this->request->id)->update(['repository_id' => $repository->id]);
        Process::fake(["'gh' *" => function ($process) use ($repository, &$published) {
            $path = (string) last($this->record($process));

            return Process::result((string) json_encode(match (true) {
                str_contains($path, '/pulls?') => $published === null ? [] : [[
                    'number' => 7, 'state' => 'open', 'merged_at' => null, 'base' => ['ref' => 'main'],
                    'head' => ['ref' => $this->workspace->branch, 'sha' => $published, 'repo' => ['full_name' => $repository->name]],
                ]],
                str_contains($path, '/matching-refs/') => $published === null ? [] : [
                    ['ref' => 'refs/heads/'.$this->workspace->branch, 'object' => ['sha' => $published]],
                ],
                default => [
                    'id' => (int) $repository->github_id, 'full_name' => $repository->name,
                    'clone_url' => $repository->clone_url, 'default_branch' => 'main',
                ],
            }));
        }]);

        $holding = fn (): int => count(array_filter($this->invocations, fn (array $process): bool => $process['arguments'][0] === 'docker'
            && str_contains(implode("\n", array_map(strval(...), (array) $process['environment'])).$process['input'], $token)));
        $heldBefore = [];
        $prompts = [];
        $this->collecting();
        $drain = $this->duringRequests;
        $this->duringRequests = function (string $method, string $path) use ($drain, $checkout, $holding, &$heldBefore, &$published, &$prompts): void {
            $drain($method, $path);

            if ($method !== 'POST' || ! str_ends_with($path, '/prompt')) {
                return;
            }

            $prompts[] = $path;
            $heldBefore[] = $holding();

            if (count($prompts) === 3) {
                $published = $this->inGit($checkout, 'rev-parse', 'HEAD');
                $this->fakeContainer['responses'][substr($path, 0, -strlen('/prompt')).'/message'] = $this->conversation([
                    $this->finalMessage([], ['id' => 'msg_final3']),
                ]);

                return;
            }

            $commit = count($prompts) === 1 ? $this->commitChange($checkout) : $this->inGit($checkout, 'rev-parse', 'HEAD');
            $checks = [['check' => 'The tests', 'outcome' => 'passed', 'detail' => 'They pass.']];
            $this->fakeContainer['responses'][substr($path, 0, -strlen('/prompt')).'/message'] = $this->conversation([
                $this->finalMessage(count($prompts) === 1
                    ? ['objective' => 'achieved', 'summary' => 'Done.', 'verification' => $checks, 'limitations' => []]
                    : [
                        'verdict' => 'accepted', 'candidate_commit' => $commit, 'summary' => 'Right.', 'evidence' => ['The diff.'],
                        'verification' => $checks, 'findings' => [], 'unresolved_requirements' => [],
                    ], ['id' => 'msg_final'.count($prompts)]),
            ]);
        };

        $used = ['cost' => 0.01, 'tokens' => self::USED];
        $this->serve([
            'POST /api/session' => [$this->answer($this->sessionObject($used)), $this->answer($this->sessionObject(['id' => $review] + $used)), $this->answer($this->sessionObject(['id' => $delivery] + $used))],
            '/api/session' => $this->answer([$this->sessionObject($used)]),
            '/api/session/'.self::SESSION => $this->answer($this->sessionObject($used)),
            '/api/session/'.$review => $this->answer($this->sessionObject(['id' => $review] + $used)),
            'POST /api/session/'.$review.'/prompt' => $this->answer(['id' => 'msg_x', 'type' => 'user', 'time' => ['created' => self::PROMPTED_AT]]),
            'POST /api/session/'.$review.'/agent' => ['status' => 204, 'body' => ''],
            'POST /api/session/'.$review.'/model' => ['status' => 204, 'body' => ''],
            '/api/session/'.$review.'/form' => $this->answer([]),
            '/api/session/'.$delivery => $this->answer($this->sessionObject(['id' => $delivery] + $used)),
            'POST /api/session/'.$delivery.'/prompt' => $this->answer(['id' => 'msg_y', 'type' => 'user', 'time' => ['created' => self::PROMPTED_AT]]),
            'POST /api/session/'.$delivery.'/agent' => ['status' => 204, 'body' => ''],
            'POST /api/session/'.$delivery.'/model' => ['status' => 204, 'body' => ''],
            '/api/session/'.$delivery.'/form' => $this->answer([]),
        ], 'graceful');

        $result = app(StrategyExecutor::class)->execute($this->request);

        $this->assertSame('candidate_delivered', $result->terminationReason, $result->toJson());
        $this->assertSame(StrategyOutcome::Completed, $result->outcome);
        $this->assertSame([
            '/api/session/'.self::SESSION.'/prompt', '/api/session/'.$review.'/prompt', '/api/session/'.$delivery.'/prompt',
        ], $prompts);
        $this->assertSame([false, false, true], $this->request->engineeringInvocations()->reorder('id')->pluck('publishing')->all());
        $this->assertCount(3, $result->engineeringInvocationIds);
        $this->assertSame('https://github.com/'.$repository->name.'/pull/7', $result->deliverables[1]['url']);

        // No container is given the credential until the change has been accepted.
        $this->assertSame([0, 0, 1], $heldBefore);
        $this->assertStringNotContainsString($token, $result->toJson());
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private const USED = ['input' => 1000, 'output' => 100, 'reasoning' => 0, 'cache' => ['read' => 0, 'write' => 0]];

    /** @param  array<int, array<string, mixed>>  $messages */
    private function concludedWith(array $messages): InvocationOutcome
    {
        $outcome = null;
        $this->executeStrategy(function ($request, $workspace, StrategyExecution $execution) use (&$outcome) {
            $outcome = $execution->invoke('factory-primary', self::PROMPT, conclude: true);

            return $this->concluded();
        }, ['/api/session/'.self::SESSION.'/message' => $this->conversation($messages)]);

        return $outcome;
    }

    /**
     * This invocation's own prompt and what followed it.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<string, mixed>
     */
    private function conversation(array $messages): array
    {
        return $this->answer([
            ['id' => self::SUBMITTED_MESSAGE, 'type' => 'user', 'text' => self::PROMPT, 'time' => ['created' => self::PROMPTED_AT]],
            ...$messages,
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function finalMessage(array $report, array $overrides = []): array
    {
        return array_replace([
            'id' => 'msg_final',
            'type' => 'assistant',
            'agent' => 'factory-primary',
            'model' => ['providerID' => 'deepseek', 'id' => 'deepseek-flash'],
            'finish' => 'stop',
            'cost' => 0.01,
            'tokens' => self::USED,
            'content' => [
                ['type' => 'tool', 'id' => 'call_1', 'name' => 'shell', 'state' => ['status' => 'completed', 'metadata' => ['exit' => 0]]],
                ['type' => 'text', 'text' => 'Done. <factory-conclusion>'.json_encode($report).'</factory-conclusion>'],
            ],
            'time' => ['created' => self::PROMPTED_AT + 1, 'completed' => self::PROMPTED_AT + 2],
        ], $overrides);
    }

    /** @param  array<string, mixed>  $observation */
    private function executeStrategy(Closure $script, array $observation = [], string $terminate = 'graceful'): StrategyResult
    {
        $this->serve($observation, $terminate);
        $this->app->instance(ScriptedStrategy::class, new ScriptedStrategy($script));
        $this->app->bind(StrategyResolver::class, fn ($app) => new StrategyResolver($app, [
            QualificationStrategy::FixBug->value => ScriptedStrategy::class,
        ]));

        return app(StrategyExecutor::class)->execute($this->request);
    }

    private function concluded(): StrategyResult
    {
        return new StrategyResult(StrategyOutcome::Completed, 'Done.', 'objective_satisfied', ['The tests pass.']);
    }

    private function steppedClock(): SteppedClock
    {
        $this->app->instance(MonotonicClock::class, $clock = new SteppedClock);

        return $clock;
    }

    /**
     * Give the next invocation a live event stream, which ends when its
     * server does.
     *
     * @param  (callable(string, string, ScriptedEventFeed): void)|null  $during  Called for every request the Factory makes.
     */
    private function collecting(?callable $during = null): ScriptedEventTransport
    {
        $this->app->singleton(OpenCodeTransport::class, ScriptedEventTransport::class);

        /** @var ScriptedEventTransport $transport */
        $transport = $this->app->make(OpenCodeTransport::class);
        $transport->feeds = fn (): ScriptedEventFeed => (new ScriptedEventFeed(
            fn (): bool => $this->launchedProcess() !== null,
        ))->connected();

        $this->duringRequests = function (string $method, string $path) use ($during, $transport): void {
            if ($during !== null && $transport->opened !== []) {
                $during($method, $path, end($transport->opened));
            }
        };

        return $transport;
    }

    /** @return array<int, string> */
    private function journalled(string $invocationId): array
    {
        return array_column(iterator_to_array(EventJournal::read(EventJournal::pathFor($invocationId)), false), 'record');
    }

    /**
     * Perform one invocation against the faked runtime.
     *
     * @param  array<string, mixed>  $observation  Routes answered differently from the baseline.
     */
    private function invoke(
        array $observation = [],
        ?string $sessionId = null,
        ?int $deadlineMs = null,
        string $terminate = 'graceful',
    ): InvocationOutcome {
        $this->serve($observation, $terminate);

        return app(EngineeringOperation::class)->invoke(
            $this->request,
            'factory-primary',
            self::PROMPT,
            sessionId: $sessionId,
            deadlineMs: $deadlineMs,
        );
    }

    /** @param  array<string, mixed>  $observation */
    private function serve(array $observation, string $terminate): void
    {
        $this->fakeContainer([
            'responses' => $this->runtime($observation),
            'terminate' => $terminate,
            // An interrupted session stops executing, which is what the study
            // measured: the fixture reproduces that rather than scripting a
            // fixed number of "still running" answers.
            'onRequest' => function (string $method, string $path): void {
                if (str_ends_with($path, '/interrupt')) {
                    $this->fakeContainer['responses']['/api/session/active'] = $this->answer([]);
                }

                if ($this->duringRequests !== null) {
                    ($this->duringRequests)($method, $path);
                }
            },
        ]);
    }

    /** The durable record one outcome refers to. */
    private function recorded(InvocationOutcome $outcome): EngineeringInvocation
    {
        $record = EngineeringInvocation::query()->whereKey($outcome->invocationId)->first();

        $this->assertNotNull($record, 'The invocation was not durably recorded at all.');

        return $record;
    }

    /**
     * An invocation whose Factory process never came back.
     *
     * Written the way one is actually left behind: the submission intent is
     * persisted, the prompt may or may not have reached the runtime, and the
     * owning host process is gone.
     */
    private function stranded(?int $pid = null): EngineeringInvocation
    {
        $invocation = EngineeringInvocation::open(
            $this->request,
            $this->prepared,
            app(\App\OpenCode\EngineeringInvocation::class)->authorise('factory-primary'),
            self::PROMPT,
            'msg_strandedinvocation0001',
        );

        $invocation->intendSubmission(self::SESSION);

        $invocation->forceFill(['owner' => [
            'host' => (string) gethostname(),
            // A process id that cannot be alive, unless the caller names one.
            'pid' => $pid ?? 2147483646,
            'started_at' => now()->toIso8601String(),
        ]])->save();

        return $invocation->refresh();
    }

    /** The hold a failed interruption leaves behind. */
    private function hold(): ExecutionHold
    {
        return new ExecutionHold(
            workspaceId: $this->prepared->workspaceId(),
            containerId: $this->prepared->containerId,
            reason: 'an interruption could not establish that execution had stopped',
            state: InterruptionOutcome::UNCERTAIN,
            rootSessionId: self::SESSION,
            placedAt: time(),
        );
    }

    /** A Factory Request whose prepared workspace is the fixture's. */
    private function preparedRequest(): FactoryRequest
    {
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => ['accepted' => true, 'strategy' => QualificationStrategy::FixBug->value],
        ]);

        // Through preparation's own guarded writes rather than around them, so
        // the row is one preparation would actually have produced.
        $request->claimForExecution($this->workspace->id);
        $request->recordWorkspaceLocation($this->workspace->id, $this->workspace->path);
        $request->recordAcquiredSource($this->workspace->id, $this->workspace->commit);
        $request->recordPreparedWorkspace($this->workspace->id, FactoryRequest::environmentOf($this->prepared));

        return $request->refresh();
    }

    /** Every prompt request this run put on the wire. */
    private function promptRequest(): array
    {
        $prompts = array_values(array_filter(
            $this->transportRequests(),
            fn (array $r) => $r['method'] === 'POST' && str_ends_with($r['path'], '/prompt'),
        ));

        $this->assertNotEmpty($prompts, 'No prompt was submitted.');

        return $prompts[0];
    }

    private function promptRequestCount(): int
    {
        return count(array_filter(
            $this->transportRequests(),
            fn (array $r) => $r['method'] === 'POST' && str_ends_with($r['path'], '/prompt'),
        ));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function runtime(array $overrides = []): array
    {
        return $this->resolvedRuntime(overrides: array_replace([
            '/api/session/active' => $this->answer([]),
            'POST /api/session' => $this->answer($this->sessionObject()),
            '/api/session/'.self::SESSION => $this->answer($this->sessionObject()),
            'POST /api/session/'.self::SESSION.'/prompt' => $this->answer([
                'id' => 'msg_themintedoneisechoedback01',
                'sessionID' => self::SESSION,
                'type' => 'user',
                'time' => ['created' => self::PROMPTED_AT],
                'payload' => ['text' => 'the prompt, echoed back as the user message'],
            ]),
            'POST /api/session/'.self::SESSION.'/agent' => ['status' => 204, 'body' => ''],
            'POST /api/session/'.self::SESSION.'/model' => ['status' => 204, 'body' => ''],
            'POST /api/session/'.self::SESSION.'/interrupt' => $this->answer(['interrupted' => true]),
            'POST /api/session/'.self::ALPHA.'/interrupt' => $this->answer(['interrupted' => true]),
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                [
                    'id' => self::SUBMITTED_MESSAGE,
                    'type' => 'user',
                    'text' => self::PROMPT,
                    'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
                    'time' => ['created' => self::PROMPTED_AT],
                ],
                [
                    'id' => 'msg_0002',
                    'type' => 'assistant',
                    'agent' => 'factory-primary',
                    'model' => ['providerID' => 'sim', 'id' => 'primary'],
                    'content' => [['type' => 'text', 'text' => 'Done.']],
                    'time' => ['created' => self::PROMPTED_AT + 1],
                ],
            ]),
            '/api/session' => $this->answer([$this->sessionObject()]),
            '/api/experimental/job' => $this->answer([]),
            '/api/permission/request' => $this->answer([]),
            '/api/session/'.self::SESSION.'/form' => $this->answer([]),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sessionObject(array $overrides = []): array
    {
        return array_replace([
            'id' => self::SESSION,
            'parentID' => null,
            'location' => ['directory' => '/workspaces/repository'],
            'agent' => 'factory-primary',
            'model' => ['providerID' => 'sim', 'id' => 'primary'],
            'title' => 'Factory invocation',
            'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
            'time' => ['created' => 1760000000, 'updated' => 1760000001],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function descendant(string $id, ?string $parent = null, array $overrides = []): array
    {
        return array_replace([
            'id' => $id,
            'parentID' => $parent ?? self::SESSION,
            'location' => ['directory' => '/workspaces/repository'],
            'agent' => 'factory-explorer',
            'model' => ['providerID' => 'sim', 'id' => 'primary'],
            'title' => 'delegated half',
            'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
            'time' => ['created' => self::PROMPTED_AT + 3, 'updated' => self::PROMPTED_AT + 4],
        ], $overrides);
    }
}
