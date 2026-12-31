<?php

namespace Tests\Feature\OpenCode;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Models\FactoryRequest;
use App\OpenCode\ExecutionHold;
use App\OpenCode\ExecutionHolds;
use App\OpenCode\InterruptionOutcome;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * The one way out of an execution hold, and the fact that it is a person.
 *
 * A hold is placed when an interruption could not establish that engineering
 * execution had stopped. It bars the workspace from starting a server or
 * submitting a prompt, it does not expire, nothing retries past it, and
 * nothing about the container is removed — the container, the checkout and the
 * native session state are the evidence of what was running, and a hold that
 * tidied up after itself would destroy the only thing that can answer the
 * question it exists to raise.
 *
 * Releasing one is an administrator asserting that they have looked. This
 * command is where they assert it, and it checks nothing on their behalf.
 */
class ExecutionHoldCommandTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    private FactoryRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);

        $this->fakeContainer();
        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $this->prepared = (new DevContainers)->provision($this->workspace);

        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => ['accepted' => true, 'strategy' => QualificationStrategy::FixBug->value],
        ]);

        $request->claimForExecution($this->workspace->id);
        $request->recordWorkspaceLocation($this->workspace->id, $this->workspace->path);
        $request->recordAcquiredSource($this->workspace->id, $this->workspace->commit);
        $request->recordPreparedWorkspace($this->workspace->id, FactoryRequest::environmentOf($this->prepared));

        $this->request = $request->fresh();
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    public function test_it_reports_a_workspace_that_is_not_held(): void
    {
        $this->artisan('factory:opencode:hold', ['request' => $this->request->id])
            ->expectsOutputToContain('is not held')
            ->assertSuccessful();
    }

    public function test_it_shows_a_hold_and_refuses_to_release_it_without_being_asked(): void
    {
        $this->place();

        $this->artisan('factory:opencode:hold', ['request' => $this->request->id])
            ->expectsOutputToContain('ses_factory0000000000000001')
            ->expectsOutputToContain('2201')
            ->expectsOutputToContain('Nothing has been removed')
            ->assertFailed();

        $this->assertTrue(app(ExecutionHolds::class)->held($this->prepared));
    }

    public function test_an_administrator_releases_it_deliberately(): void
    {
        $this->place();

        $this->artisan('factory:opencode:hold', ['request' => $this->request->id, '--release' => true])
            ->expectsOutputToContain('Released the execution hold')
            ->expectsOutputToContain('was your assertion, not a check')
            ->assertSuccessful();

        $this->assertFalse(app(ExecutionHolds::class)->held($this->prepared));
    }

    public function test_an_unreadable_hold_still_refuses_and_can_still_be_released(): void
    {
        $this->place();

        file_put_contents(app(ExecutionHolds::class)->recordPath($this->prepared), 'not json at all');

        $this->assertTrue(app(ExecutionHolds::class)->held($this->prepared));

        $this->artisan('factory:opencode:hold', ['request' => $this->request->id])
            ->expectsOutputToContain('is not readable as JSON')
            ->assertFailed();

        $this->artisan('factory:opencode:hold', ['request' => $this->request->id, '--release' => true])
            ->expectsOutputToContain('Released the execution hold')
            ->assertSuccessful();

        $this->assertFalse(app(ExecutionHolds::class)->held($this->prepared));
    }

    public function test_the_first_hold_is_never_overwritten_by_a_later_one(): void
    {
        $holds = app(ExecutionHolds::class);

        $first = $this->place();

        $kept = $holds->place($this->prepared, new ExecutionHold(
            workspaceId: $this->prepared->workspaceId(),
            containerId: $this->prepared->containerId,
            reason: 'a second interruption of the same container',
            state: InterruptionOutcome::TERMINATED,
        ));

        // The first record is what the Factory knew when the container's state
        // first became uncertain; by the second, the evidence has moved.
        $this->assertSame($first->reason, $kept->reason);
    }

    public function test_it_accepts_nothing_that_would_let_a_caller_do_anything_else(): void
    {
        $definition = app(Kernel::class)->all()['factory:opencode:hold']->getDefinition();

        $this->assertSame(['request'], array_keys($definition->getArguments()));

        foreach (array_keys($definition->getOptions()) as $option) {
            $this->assertContains($option, [
                'release',
                // Laravel's own global options.
                'help', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction', 'env',
            ], sprintf('The command accepts an unexpected option [%s].', $option));
        }
    }

    /** One hold on this workspace, as an interruption would have left it. */
    private function place(): ExecutionHold
    {
        return app(ExecutionHolds::class)->place($this->prepared, new ExecutionHold(
            workspaceId: $this->prepared->workspaceId(),
            containerId: $this->prepared->containerId,
            reason: 'the server could not be confirmed terminated',
            state: InterruptionOutcome::UNCERTAIN,
            rootSessionId: 'ses_factory0000000000000001',
            sessionIds: ['ses_factory0000000000000001'],
            residualPids: [2201],
            notes: ['the container\'s process table could not be read after terminating the server'],
            placedAt: 1760000000,
        ));
    }
}
