<?php

namespace Tests\Feature\OpenCode;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Models\FactoryRequest;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * The three administrative commands.
 *
 * They are the only way an operator reaches runtime distribution in this
 * milestone, so what is asserted here is as much about what they refuse as
 * about what they report: no URL, no digest, no version and no credential may
 * be supplied through an argument, inspection must change nothing, and a
 * runtime that would not install must leave the Factory Request's lifecycle
 * exactly as it was.
 */
class OpenCodeCommandTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private string $archive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archive = $this->releaseArchive('the-executable');

        $this->approveRelease(['linux-arm64' => $this->archive]);
        $this->fakeDownload($this->archive);
        $this->fakeContainer();
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | factory:opencode:fetch
    |--------------------------------------------------------------------------
    */

    public function test_fetch_obtains_a_named_target_and_reports_both_digests(): void
    {
        $this->artisan('factory:opencode:fetch', ['--target' => ['linux-arm64']])
            ->expectsOutputToContain('Approved OpenCode release: 2.7.0.')
            ->expectsOutputToContain('obtained and verified')
            ->expectsOutputToContain(hash('sha256', $this->archive))
            ->expectsOutputToContain(hash('sha256', 'the-executable'))
            ->assertSuccessful();
    }

    public function test_fetch_without_a_named_target_downloads_nothing(): void
    {
        $this->artisan('factory:opencode:fetch')
            ->expectsOutputToContain('Name at least one distribution target')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_fetch_lists_what_is_approved_and_what_is_cached_without_downloading(): void
    {
        $this->artisan('factory:opencode:fetch', ['--list' => true])
            ->expectsOutputToContain('approved, not cached')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_fetch_reports_a_cached_artifact_as_cached(): void
    {
        $this->artisan('factory:opencode:fetch', ['--target' => ['linux-arm64']])->assertSuccessful();

        $this->artisan('factory:opencode:fetch', ['--target' => ['linux-arm64']])
            ->expectsOutputToContain('already cached and verified')
            ->assertSuccessful();

        Http::assertSentCount(1);
    }

    public function test_fetch_refuses_an_unsupported_target(): void
    {
        $this->artisan('factory:opencode:fetch', ['--target' => ['darwin-arm64']])
            ->expectsOutputToContain('There is no OpenCode distribution target')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_fetch_refuses_a_target_this_release_has_no_approved_artifact_for(): void
    {
        $this->artisan('factory:opencode:fetch', ['--target' => ['linux-x64']])
            ->expectsOutputToContain('[linux-x64]')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_fetch_reports_a_digest_mismatch_and_caches_nothing(): void
    {
        $this->fakeDownload($this->releaseArchive('something-else'));

        $this->artisan('factory:opencode:fetch', ['--target' => ['linux-arm64']])
            ->expectsOutputToContain('digest mismatch is never retried')
            ->assertFailed();
    }

    public function test_fetch_accepts_no_url_digest_version_or_credential(): void
    {
        $definition = $this->app->make(Kernel::class)
            ->all()['factory:opencode:fetch']
            ->getDefinition();

        $this->assertSame(['target', 'list'], array_keys($definition->getOptions()));
        $this->assertSame([], array_keys($definition->getArguments()));
    }

    public function test_fetch_installs_nothing(): void
    {
        $this->artisan('factory:opencode:fetch', ['--target' => ['linux-arm64']])
            ->expectsOutputToContain('no installation happened here')
            ->assertSuccessful();
    }

    /*
    |--------------------------------------------------------------------------
    | factory:opencode:install
    |--------------------------------------------------------------------------
    */

    public function test_install_installs_into_the_requests_own_prepared_environment(): void
    {
        $request = $this->preparedRequest();

        $this->artisan('factory:opencode:install', ['request' => $request->id])
            ->expectsOutputToContain('Installed OpenCode 2.7.0')
            ->expectsOutputToContain($request->workspace_id)
            ->expectsOutputToContain(hash('sha256', 'the-executable'))
            ->expectsOutputToContain('/opt/factory/bin/opencode')
            ->expectsOutputToContain('vscode')
            ->assertSuccessful();
    }

    public function test_install_reports_that_the_repository_was_not_touched(): void
    {
        $request = $this->preparedRequest();

        $this->artisan('factory:opencode:install', ['request' => $request->id])
            ->expectsOutputToContain('Dev Container definition are untouched')
            ->expectsOutputToContain('no model was invoked')
            ->assertSuccessful();
    }

    public function test_install_is_idempotent(): void
    {
        $request = $this->preparedRequest();

        $this->artisan('factory:opencode:install', ['request' => $request->id])->assertSuccessful();

        $this->artisan('factory:opencode:install', ['request' => $request->id])
            ->expectsOutputToContain('already has the approved OpenCode runtime; nothing was installed')
            ->assertSuccessful();
    }

    public function test_install_refuses_a_request_with_no_prepared_environment(): void
    {
        $request = FactoryRequest::factory()->create(['status' => FactoryRequestStatus::Qualified]);

        $this->artisan('factory:opencode:install', ['request' => $request->id])
            ->expectsOutputToContain('has no prepared development environment')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_install_refuses_an_unknown_request(): void
    {
        $this->artisan('factory:opencode:install', ['request' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])
            ->expectsOutputToContain('No Factory Request')
            ->assertFailed();
    }

    public function test_install_never_changes_the_requests_lifecycle_status_when_it_fails(): void
    {
        $request = $this->preparedRequest();
        $this->fakeContainer(['machine' => 's390x']);

        $this->artisan('factory:opencode:install', ['request' => $request->id])
            ->expectsOutputToContain('prepared (unchanged)')
            ->expectsOutputToContain('status, qualification result and preparation record are unchanged')
            ->assertFailed();

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
        $this->assertSame(QualificationStrategy::FixBug->value, $request->strategy);
        $this->assertNull($request->execution_failure);
        $this->assertNotNull($request->workspace_prepared_at);
    }

    public function test_install_never_changes_the_requests_lifecycle_status_when_it_succeeds(): void
    {
        $request = $this->preparedRequest();
        $columns = ['status', 'strategy', 'qualification_result', 'workspace_environment', 'workspace_prepared_at'];
        $before = $request->only($columns);

        $this->artisan('factory:opencode:install', ['request' => $request->id])->assertSuccessful();

        $this->assertEquals($before, $request->refresh()->only($columns));
    }

    public function test_install_accepts_only_a_request_identifier(): void
    {
        $definition = $this->app->make(Kernel::class)
            ->all()['factory:opencode:install']
            ->getDefinition();

        $this->assertSame(['request'], array_keys($definition->getArguments()));
        $this->assertSame([], array_keys($definition->getOptions()));
    }

    /*
    |--------------------------------------------------------------------------
    | factory:opencode:inspect
    |--------------------------------------------------------------------------
    */

    public function test_inspect_reports_an_environment_with_no_runtime_as_a_normal_outcome(): void
    {
        $request = $this->preparedRequest();

        $this->artisan('factory:opencode:inspect', ['request' => $request->id])
            ->expectsOutputToContain('has no OpenCode runtime installed')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_inspect_reports_the_installed_runtime(): void
    {
        $request = $this->preparedRequest();
        $this->artisan('factory:opencode:install', ['request' => $request->id])->assertSuccessful();

        $this->artisan('factory:opencode:inspect', ['request' => $request->id])
            ->expectsOutputToContain('has OpenCode 2.7.0')
            ->expectsOutputToContain('the approved release')
            ->expectsOutputToContain(hash('sha256', 'the-executable'))
            ->expectsOutputToContain('it reports version 2.7.0')
            ->assertSuccessful();
    }

    public function test_inspect_downloads_nothing_and_installs_nothing(): void
    {
        $request = $this->preparedRequest();
        $this->artisan('factory:opencode:install', ['request' => $request->id])->assertSuccessful();

        $this->containerTransfers = [];
        Http::fake(['github.com/*' => fn () => throw new ConnectionException('nothing may be downloaded')]);

        $this->artisan('factory:opencode:inspect', ['request' => $request->id])->assertSuccessful();

        $this->assertSame([], $this->transfers());
    }

    public function test_inspect_reports_a_corrupted_runtime_without_repairing_it(): void
    {
        $request = $this->preparedRequest();
        $this->artisan('factory:opencode:install', ['request' => $request->id])->assertSuccessful();

        $this->containerFile('/opt/factory/bin/opencode', 'tampered');

        $this->artisan('factory:opencode:inspect', ['request' => $request->id])
            ->expectsOutputToContain('has been replaced or modified')
            ->expectsOutputToContain('Nothing was downloaded, installed, replaced or repaired')
            ->assertFailed();

        $this->assertSame(hash('sha256', 'tampered'), $this->containerFileAt('/opt/factory/bin/opencode')['sha256']);
    }

    public function test_inspect_reports_a_workspace_pinned_to_an_older_release(): void
    {
        $request = $this->preparedRequest();
        $this->artisan('factory:opencode:install', ['request' => $request->id])->assertSuccessful();

        $this->approveRelease(['linux-arm64' => $this->releaseArchive('a-newer-executable')], version: '2.8.0');

        $this->artisan('factory:opencode:inspect', ['request' => $request->id])
            ->expectsOutputToContain('pinned; the approved release is now 2.8.0')
            ->expectsOutputToContain('does not upgrade an existing workspace')
            ->assertSuccessful();
    }

    public function test_inspect_accepts_only_a_request_identifier(): void
    {
        $definition = $this->app->make(Kernel::class)
            ->all()['factory:opencode:inspect']
            ->getDefinition();

        $this->assertSame(['request'], array_keys($definition->getArguments()));
        $this->assertSame([], array_keys($definition->getOptions()));
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /**
     * A Factory Request with a real workspace and a prepared environment
     * recorded on it, exactly as the execution pipeline leaves one.
     */
    private function preparedRequest(): FactoryRequest
    {
        $workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($workspace);

        $this->fakeDevContainerTooling($workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $prepared = (new DevContainers)->provision($workspace);

        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => ['accepted' => true, 'strategy' => QualificationStrategy::FixBug->value],
        ]);

        $request->claimForExecution($workspace->id);
        $request->recordWorkspaceLocation($workspace->id, $workspace->path);
        $request->recordAcquiredSource($workspace->id, $workspace->commit);
        $request->recordPreparedWorkspace($workspace->id, FactoryRequest::environmentOf($prepared));

        $this->assertInstanceOf(PreparedWorkspace::class, $request->preparedWorkspace());

        return $request;
    }
}
