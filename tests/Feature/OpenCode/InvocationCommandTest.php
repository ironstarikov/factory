<?php

namespace Tests\Feature\OpenCode;

use App\Enums\EngineeringInvocationState;
use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Models\EngineeringInvocation;
use App\Models\FactoryRequest;
use App\OpenCode\NativeSessions;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeInstallation;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * The two administrative commands of durable engineering invocation.
 *
 * `factory:opencode:invoke` performs one whole invocation and records it;
 * `factory:opencode:invocations` shows what was recorded and is the only way
 * out of an invocation whose Factory process never came back.
 *
 * What these tests defend is the same thing the commands exist to make
 * visible: that an invocation is accounted for, that an unsuccessful cleanup
 * is reported however well the engineering half went, and that abandoning one
 * is a human decision which recovers nothing.
 */
class InvocationCommandTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private const SESSION = 'ses_factory0000000000000001';

    private const PROMPTED_AT = 1760000002;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    private FactoryRequest $request;

    /** Instruction files this test wrote, removed again in tearDown. @var array<int, string> */
    private array $promptFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $archive = $this->releaseArchive('the-executable');

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->approveConfiguration();
        $this->provideEngineeringCredentials();
        $this->fakeDownload($archive);
        $this->fakeContainer();

        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $this->prepared = (new DevContainers)->provision($this->workspace);

        app(OpenCodeInstallation::class)->install($this->prepared);
        app(OpenCodeConfiguration::class)->configure($this->prepared);

        $this->request = $this->preparedRequest();

        config()->set('factory.opencode.readiness.timeout', 3);
        config()->set('factory.opencode.completion.settling', 50);
        config()->set('factory.opencode.completion.poll_interval', 10);
        config()->set('factory.opencode.completion.timeout', 30);
    }

    protected function tearDown(): void
    {
        foreach ($this->promptFiles as $file) {
            @unlink($file);
        }

        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Invoking
    |--------------------------------------------------------------------------
    */

    public function test_it_refuses_a_real_provider_the_administrator_has_not_authorised(): void
    {
        // Another provider's authorisation is not this one's, and neither is a
        // key for it being there.
        config()->set('factory.opencode.invocation.authorised_providers', ['anthropic']);
        config()->set('factory.opencode.invocation.simulated_providers', ['sim']);
        $this->provideEngineeringCredentials();

        $this->fakeContainer(['responses' => $this->runtime()]);
        $this->forgetTransportRecords();

        $this->artisan('factory:opencode:invoke', [
            'request' => $this->request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write EXPERIMENT.txt.'),
        ])
            ->expectsOutputToContain('is not authorised for real engineering work')
            ->assertFailed();

        // Nothing was recorded, because nothing was begun.
        $this->assertSame(0, EngineeringInvocation::query()->count());
        $this->assertSame([], $this->transportRequests());
    }

    public function test_an_authorised_provider_still_reaches_only_the_approved_models(): void
    {
        $this->authoriseTheConfiguredProvider();

        $this->artisan('factory:opencode:invoke', [
            'request' => $this->request->id,
            '--agent' => 'factory-primary',
            '--model' => 'deepseek/deepseek-v4-pro',
            '--file' => $this->promptFile('Write EXPERIMENT.txt.'),
        ])
            ->expectsOutputToContain('is not one this Factory authorises')
            ->assertFailed();

        $this->assertSame(0, EngineeringInvocation::query()->count());
    }

    public function test_a_real_provider_is_announced_as_one(): void
    {
        $this->authoriseTheConfiguredProvider();
        $this->fakeContainer(['responses' => $this->runtime()]);

        $this->artisan('factory:opencode:invoke', [
            'request' => $this->request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write EXPERIMENT.txt.'),
        ])->expectsOutputToContain('real and authorised by the administrator');
    }

    public function test_a_simulated_provider_needs_no_authorisation_and_is_not_called_real(): void
    {
        config()->set('factory.opencode.invocation.authorised_providers', []);
        config()->set('factory.opencode.invocation.simulated_providers', ['deepseek']);
        $this->fakeContainer(['responses' => $this->runtime()]);

        $this->artisan('factory:opencode:invoke', [
            'request' => $this->request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write EXPERIMENT.txt.'),
        ])->doesntExpectOutputToContain('authorised by the administrator');

        $this->assertSame(1, EngineeringInvocation::query()->count());
    }

    public function test_it_refuses_an_invocation_with_no_instruction_file(): void
    {
        $this->artisan('factory:opencode:invoke', [
            'request' => $this->request->id,
            '--agent' => 'factory-primary',
        ])
            ->expectsOutputToContain('No readable instruction file')
            ->assertFailed();

        $this->assertSame(0, EngineeringInvocation::query()->count());
    }

    public function test_it_performs_and_records_one_whole_invocation(): void
    {
        $this->authoriseTheConfiguredProvider();
        $this->fakeContainer(['responses' => $this->runtime()]);

        $this->artisan('factory:opencode:invoke', [
            'request' => $this->request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Add the missing guard clause.'),
        ])
            ->expectsOutputToContain('A durable record is created before anything is installed')
            ->expectsOutputToContain('Invoked:')
            ->expectsOutputToContain('Execution completion is not achievement')
            ->assertSuccessful();

        $invocation = EngineeringInvocation::query()->sole();

        $this->assertSame(EngineeringInvocationState::Resolved, $invocation->state);
        $this->assertSame('completed', $invocation->execution_state);
        $this->assertTrue($invocation->shutdown_confirmed);

        // The Factory Request's own lifecycle is untouched by all of it.
        $this->assertSame(FactoryRequestStatus::Prepared, $this->request->refresh()->status);
    }

    public function test_it_reports_an_unconfirmed_shutdown_even_when_the_engineering_half_succeeded(): void
    {
        $this->authoriseTheConfiguredProvider();
        $this->fakeContainer(['responses' => $this->runtime(), 'terminate' => 'alive']);

        $this->artisan('factory:opencode:invoke', [
            'request' => $this->request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Add the missing guard clause.'),
        ])
            ->expectsOutputToContain('Not a clean invocation')
            ->expectsOutputToContain('NOT confirmed stopped')
            ->assertFailed();

        $invocation = EngineeringInvocation::query()->sole();

        $this->assertSame('completed', $invocation->execution_state);
        $this->assertFalse((bool) $invocation->shutdown_confirmed);
    }

    /*
    |--------------------------------------------------------------------------
    | Showing and abandoning
    |--------------------------------------------------------------------------
    */

    public function test_it_lists_the_invocations_of_one_request(): void
    {
        $this->authoriseTheConfiguredProvider();
        $this->fakeContainer(['responses' => $this->runtime()]);

        $this->artisan('factory:opencode:invoke', [
            'request' => $this->request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Add the missing guard clause.'),
        ])->assertSuccessful();

        $invocation = EngineeringInvocation::query()->sole();

        $this->artisan('factory:opencode:invocations', ['request' => $this->request->id])
            ->expectsOutputToContain((string) $invocation->getKey())
            ->expectsOutputToContain('has 1 engineering invocation')
            ->expectsOutputToContain('says nothing about whether the engineering objective was achieved')
            ->assertSuccessful();
    }

    public function test_it_says_when_a_request_has_no_invocations(): void
    {
        $this->artisan('factory:opencode:invocations', ['request' => $this->request->id])
            ->expectsOutputToContain('has no engineering invocations')
            ->assertSuccessful();
    }

    public function test_it_reports_an_unresolved_invocation_as_barring_the_workspace(): void
    {
        $stranded = $this->stranded();

        $this->artisan('factory:opencode:invocations', ['request' => $this->request->id])
            ->expectsOutputToContain('is UNRESOLVED and holds workspace')
            ->expectsOutputToContain('No further engineering invocation is permitted')
            ->assertSuccessful();

        $this->assertFalse($stranded->refresh()->isResolved());
    }

    public function test_abandoning_an_interrupted_invocation_releases_the_workspace(): void
    {
        $stranded = $this->stranded();

        $this->artisan('factory:opencode:invocations', [
            'request' => $this->request->id,
            '--abandon' => $stranded->getKey(),
            '--because' => 'the container was inspected and stopped by hand',
        ])
            ->expectsOutputToContain('is abandoned and workspace')
            ->expectsOutputToContain('nothing it may have started was stopped by this')
            ->assertSuccessful();

        $stranded->refresh();

        $this->assertSame(EngineeringInvocationState::Abandoned, $stranded->state);
        $this->assertNull($stranded->active_workspace_id);
        $this->assertStringContainsString('inspected and stopped by hand', implode(' ', (array) $stranded->notes));
    }

    public function test_it_refuses_to_abandon_an_invocation_a_live_factory_process_is_performing(): void
    {
        $live = $this->stranded(pid: (int) getmypid());

        $this->artisan('factory:opencode:invocations', [
            'request' => $this->request->id,
            '--abandon' => $live->getKey(),
        ])
            ->expectsOutputToContain('being performed by a live Factory process')
            ->assertFailed();

        $this->assertFalse($live->refresh()->isResolved());
    }

    public function test_it_refuses_to_abandon_an_invocation_of_another_request(): void
    {
        $stranded = $this->stranded();

        $this->artisan('factory:opencode:invocations', [
            'request' => $this->request->id,
            '--abandon' => '01zzzzzzzzzzzzzzzzzzzzzzzz',
        ])
            ->expectsOutputToContain('has no engineering invocation')
            ->assertFailed();

        $this->assertFalse($stranded->refresh()->isResolved());
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function authoriseTheConfiguredProvider(): void
    {
        config()->set('factory.opencode.invocation.authorised_providers', ['deepseek']);
    }

    /** One instruction, in a file, because a prompt on a command line is a prompt in the process table. */
    private function promptFile(string $text): string
    {
        $path = sys_get_temp_dir().'/factory-instruction-'.bin2hex(random_bytes(6)).'.txt';

        file_put_contents($path, $text);

        $this->promptFiles[] = $path;

        return $path;
    }

    /** An invocation whose Factory process never came back. */
    private function stranded(?int $pid = null): EngineeringInvocation
    {
        $invocation = EngineeringInvocation::open(
            $this->request,
            $this->prepared,
            app(\App\OpenCode\EngineeringInvocation::class)->authorise('factory-primary'),
            'Add the missing guard clause.',
            'msg_strandedinvocation0001',
        );

        $invocation->intendSubmission(self::SESSION);

        $invocation->forceFill(['owner' => [
            'host' => (string) gethostname(),
            'pid' => $pid ?? 2147483646,
            'started_at' => now()->toIso8601String(),
        ]])->save();

        return $invocation->refresh();
    }

    /** A Factory Request whose prepared workspace is the fixture's. */
    private function preparedRequest(): FactoryRequest
    {
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => ['accepted' => true, 'strategy' => QualificationStrategy::FixBug->value],
        ]);

        $request->claimForExecution($this->workspace->id);
        $request->recordWorkspaceLocation($this->workspace->id, $this->workspace->path);
        $request->recordAcquiredSource($this->workspace->id, $this->workspace->commit);
        $request->recordPreparedWorkspace($this->workspace->id, FactoryRequest::environmentOf($this->prepared));

        return $request->refresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function runtime(array $overrides = []): array
    {
        $session = [
            'id' => self::SESSION,
            'parentID' => null,
            'location' => ['directory' => '/workspaces/repository'],
            'agent' => 'factory-primary',
            'model' => ['providerID' => 'deepseek', 'id' => 'deepseek-flash'],
            'title' => 'Factory invocation',
            'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
            'time' => ['created' => 1760000000, 'updated' => 1760000001],
        ];

        return $this->resolvedRuntime(overrides: array_replace([
            '/api/session/active' => $this->answer([]),
            'POST /api/session' => $this->answer($session),
            '/api/session/'.self::SESSION => $this->answer($session),
            'POST /api/session/'.self::SESSION.'/prompt' => $this->answer([
                'id' => 'msg_themintedoneisechoedback01',
                'sessionID' => self::SESSION,
                'type' => 'user',
                'time' => ['created' => self::PROMPTED_AT],
                'payload' => ['text' => 'the user message, echoed back'],
            ]),
            'POST /api/session/'.self::SESSION.'/agent' => ['status' => 204, 'body' => ''],
            'POST /api/session/'.self::SESSION.'/model' => ['status' => 204, 'body' => ''],
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                [
                    'id' => self::SUBMITTED_MESSAGE,
                    'type' => 'user',
                    'text' => 'Add the missing guard clause.',
                    'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
                    'time' => ['created' => self::PROMPTED_AT],
                ],
                [
                    'id' => 'msg_0002',
                    'type' => 'assistant',
                    'agent' => 'factory-primary',
                    'model' => ['providerID' => 'deepseek', 'id' => 'deepseek-flash'],
                    'content' => [['type' => 'text', 'text' => 'Done.']],
                    'time' => ['created' => self::PROMPTED_AT + 1],
                ],
            ]),
            '/api/session' => $this->answer([$session]),
            '/api/experimental/job' => $this->answer([]),
            '/api/permission/request' => $this->answer([]),
            '/api/session/'.self::SESSION.'/form' => $this->answer([]),
        ], $overrides));
    }

    public function test_it_authorises_publishing_only_when_told_to_and_reports_a_refusal(): void
    {
        $this->authoriseTheConfiguredProvider();
        $this->fakeContainer(['responses' => $this->runtime()]);

        // The request's repository is not the one this workspace came from, so
        // an authorisation that was asked for is one that is refused.
        $this->artisan('factory:opencode:invoke', [
            'request' => $this->request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Add the missing guard clause.'),
            '--publish' => true,
        ])
            ->expectsOutputToContain('This invocation is authorised to publish')
            ->expectsOutputToContain('was not authorised to publish')
            ->assertFailed();

        $this->assertDatabaseCount('engineering_invocations', 0);
    }
}
