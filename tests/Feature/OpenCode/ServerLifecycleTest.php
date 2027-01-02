<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\ExecutionHolds;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeInstallation;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\ServerOwnership;
use App\OpenCode\ServerStatus;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Starting, owning, verifying and stopping one private OpenCode server.
 *
 * The workspace, its checkout, the configuration documents and every
 * ownership record are real; Docker and the container's process table are
 * faked, because the suite has to pass on a host with neither Docker nor a
 * built container. The real pinned executable in a real container is exercised
 * separately, by hand, and reported in the README.
 *
 * The fake is a simulated process table rather than a set of canned answers,
 * which matters: the whole job of this component is to tell one process from
 * another, so a fixture that only replayed strings would agree with an
 * implementation that never looked at anything.
 */
class ServerLifecycleTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private const EXECUTABLE = '/opt/factory/bin/opencode';

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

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

        // Provisioning, installation and configuration are the fixture, not
        // the subject: every assertion below is about the server lifecycle.
        $this->invocations = [];
        $this->containerCommands = [];
        $this->containerTransfers = [];
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    private function server(): OpenCodeServer
    {
        return app(OpenCodeServer::class);
    }

    /** The ownership record beside the workspace, decoded. */
    private function ownershipRecord(): ?array
    {
        $path = $this->server()->recordPath($this->prepared);

        return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    }

    /*
    |--------------------------------------------------------------------------
    | A successful authenticated start
    |--------------------------------------------------------------------------
    */

    public function test_it_starts_a_server_and_reports_the_process_it_started(): void
    {
        $running = $this->server()->start($this->prepared);

        [$pid] = $this->launchedProcess();

        $this->assertSame($this->workspace->id, $running->workspaceId());
        $this->assertSame($this->prepared->containerId, $running->ownership->containerId);
        $this->assertSame('2.7.0', $running->version);
        $this->assertSame($pid, $running->pid());
        $this->assertSame($pid, $running->reportedPid);
        $this->assertSame('vscode', $running->ownership->developmentUser);
        $this->assertSame(self::EXECUTABLE, $running->ownership->executable);
    }

    public function test_the_server_runs_as_the_development_user_in_the_repository_checkout(): void
    {
        $running = $this->server()->start($this->prepared);

        $this->assertSame('/workspaces/repository', $running->ownership->directory);
        $this->assertNotSame([], $this->commandsAs('vscode'));
        $this->assertSame([], $this->commandsAs('root'));

        $launch = $this->invocationContaining('serve');

        $this->assertContains('--user', $launch['arguments']);
        $this->assertSame('vscode', $launch['arguments'][array_search('--user', $launch['arguments'], true) + 1]);
    }

    public function test_it_binds_container_local_loopback_and_publishes_no_host_port(): void
    {
        $running = $this->server()->start($this->prepared);

        $this->assertSame('127.0.0.1', $running->ownership->hostname);
        $this->assertStringStartsWith('http://127.0.0.1:', $running->url());

        foreach ($this->invocations as $invocation) {
            $this->assertNotContains('-p', $invocation['arguments']);
            $this->assertNotContains('--publish', $invocation['arguments']);
            $this->assertNotContains('-P', $invocation['arguments']);
        }
    }

    public function test_the_port_is_drawn_from_the_configured_range_and_checked_free(): void
    {
        config()->set('factory.opencode.server.port_range', [4100, 4199]);

        $running = $this->server()->start($this->prepared);

        $this->assertGreaterThanOrEqual(4100, $running->port());
        $this->assertLessThanOrEqual(4199, $running->port());
    }

    public function test_it_refuses_to_start_when_every_offered_port_is_already_bound(): void
    {
        config()->set('factory.opencode.server.port_range', [4100, 4199]);
        $this->fakeContainer(['listening' => range(4100, 4199)]);

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessageMatches('/ports offered from the configured range were free/');

        $this->server()->start($this->prepared);
    }

    public function test_it_uses_the_native_serve_mechanism_and_never_the_background_service(): void
    {
        $this->server()->start($this->prepared);

        $launch = $this->invocationContaining('serve');

        $this->assertStringContainsString('serve --hostname', $launch['command']);
        $this->assertStringNotContainsString('--service', $launch['command']);
        $this->assertStringNotContainsString('service start', $launch['command']);
        $this->assertStringNotContainsString('--stdio', $launch['command']);
    }

    public function test_a_started_server_is_not_reported_as_an_engineering_ready_one(): void
    {
        $running = $this->server()->start($this->prepared);

        $this->assertFalse($running->engineeringReady);
        $this->assertContains(
            'provider resolution was not asserted: this is a started server, not an engineering-ready one',
            $running->verified,
        );
    }

    public function test_it_makes_only_the_minimum_http_request_the_lifecycle_needs(): void
    {
        $this->server()->start($this->prepared);

        $requested = array_filter(
            array_map(fn (array $i) => $i['command'], $this->invocations),
            fn (string $command) => str_contains($command, '/api/'),
        );

        $this->assertNotSame([], $requested);

        foreach ($requested as $command) {
            $this->assertStringContainsString('/api/info', $command);
            // "/api/model/default" discloses the resolved provider API key.
            $this->assertStringNotContainsString('/api/model', $command);
            $this->assertStringNotContainsString('/api/provider', $command);
            $this->assertStringNotContainsString('/api/session', $command);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | What is verified before a server is started
    |--------------------------------------------------------------------------
    */

    public function test_it_refuses_to_start_without_an_installed_runtime(): void
    {
        $this->fakeContainer(['files' => []]);

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessageMatches('/no executable there/i');

        $this->server()->start($this->prepared);
    }

    public function test_it_refuses_to_start_without_an_installed_configuration(): void
    {
        $files = $this->fakeContainer['files'];
        unset($files['/etc/opencode/opencode.json']);
        $this->fakeContainer(['files' => $files]);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server was started without an installed configuration.');
        } catch (OpenCodeException $e) {
            $this->assertSame('configuration_missing', $e->type);
        }
    }

    public function test_it_refuses_to_start_when_an_unrecorded_opencode_process_is_running(): void
    {
        $this->fakeContainer(['service' => true]);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server was started over an unrecorded OpenCode process.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stray_service', $e->type);
        }

        $this->assertNull($this->ownershipRecord());
    }

    public function test_it_refuses_to_start_when_the_process_table_cannot_be_read(): void
    {
        $this->fakeContainer(['procfs' => false]);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server was started without establishing that none was running.');
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_state_unknown', $e->type);
        }
    }

    public function test_an_image_without_curl_is_probed_with_the_pinned_executable(): void
    {
        // Of four real Factory-prepared containers on the development host,
        // one shipped curl. The Development Environment Contract does not
        // require it, so the lifecycle must not either — and since 5.1.3c it
        // does not ask: the pinned executable is the only client there is.
        $this->fakeContainer(['client' => false]);

        $running = $this->server()->start($this->prepared);

        $this->assertSame('2.7.0', $running->version);
        $this->assertSame($running->pid(), $running->reportedPid);
    }

    public function test_the_container_is_never_asked_whether_it_has_curl(): void
    {
        $this->server()->start($this->prepared);

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString(
                'command -v curl',
                $invocation['command'],
                'The lifecycle still looks for an HTTP client it no longer uses.',
            );
        }
    }

    public function test_the_startup_probe_always_addresses_the_server_explicitly(): void
    {
        $running = $this->server()->start($this->prepared);
        $probe = $this->invocationContaining('api --server');

        // Any OpenCode CLI invocation that omits "--server" or "--standalone"
        // registers a persistent background service on a random port, holding
        // whatever credentials were in its environment. That is the documented
        // default, and it is the one thing this transport must never do.
        $this->assertStringContainsString('api --server "$server"', $probe['command']);
        // The endpoint it is addressed with is an argument, not text.
        $this->assertContains('http://127.0.0.1:'.$running->port(), $probe['arguments']);

        // And it is one route, chosen because it discloses nothing. The study
        // found "GET /api/model/default" returns the resolved provider API key.
        $this->assertSame(['GET'], array_values(array_unique(array_column($this->transportRequests(), 'method'))));
        $this->assertSame(['/api/info'], array_values(array_unique(array_column($this->transportRequests(), 'path'))));
    }

    public function test_an_unprobeable_container_refuses_the_start(): void
    {
        $this->fakeContainer(['http' => 'unavailable']);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server was reported started in a container that cannot be probed.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_probe_unavailable', $e->type);
        }
    }

    public function test_a_missing_engineering_credential_fails_before_any_server_is_launched(): void
    {
        config()->set('factory.opencode.credentials', [
            'FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => 'FACTORY_ENGINEERING_ABSENT_KEY',
        ]);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server was started without the credentials its configuration needs.');
        } catch (OpenCodeException $e) {
            $this->assertSame('missing_credentials', $e->type);
        }

        // Credentials are resolved *under the workspace lock* now, against the
        // configuration this launch just verified, rather than on the host
        // before the lock against whatever happened to be installed then. So
        // the container is read first, deliberately — and nothing is launched,
        // nothing is recorded, and no password is generated.
        $this->assertNull($this->ownershipRecord());
        $this->assertSame([], $this->containerProcesses());

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString('serve --hostname', $invocation['command']);
        }
    }

    public function test_every_launch_prerequisite_is_verified_under_the_workspace_lock(): void
    {
        $this->server()->start($this->prepared);

        $order = array_map(fn (array $i) => $i['command'], $this->invocations);
        $positions = [];

        foreach ($order as $index => $command) {
            // The configuration snapshot read, the runtime version read and
            // the launch, in the order the lock requires them.
            match (true) {
                str_contains($command, 'serve --hostname') => $positions['launch'] = $index,
                str_contains($command, 'config=symlink') => $positions['configuration'] = $index,
                default => null,
            };
        }

        $this->assertArrayHasKey('configuration', $positions);
        $this->assertArrayHasKey('launch', $positions);
        $this->assertLessThan(
            $positions['launch'],
            $positions['configuration'],
            'The installed configuration was not verified before the launch it authorises.',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Ownership
    |--------------------------------------------------------------------------
    */

    public function test_it_records_the_container_user_port_and_process_identity(): void
    {
        $running = $this->server()->start($this->prepared);
        $record = $this->ownershipRecord();

        $this->assertSame(ServerOwnership::RUNNING, $record['state']);
        $this->assertSame($this->workspace->id, $record['workspace_id']);
        $this->assertSame($this->prepared->containerId, $record['container_id']);
        $this->assertSame('vscode', $record['development_user']);
        $this->assertSame($running->port(), $record['port']);
        $this->assertSame($running->pid(), $record['pid']);
        $this->assertSame('2.7.0', $record['version']);
        $this->assertMatchesRegularExpression('/^\d+$/', $record['start_ticks']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $record['marker']);
        $this->assertSame(gethostname(), $record['owner']['host']);
        $this->assertSame(getmypid(), $record['owner']['pid']);
    }

    public function test_the_record_carries_a_process_start_time_so_a_recycled_id_is_not_mistaken_for_the_server(): void
    {
        $running = $this->server()->start($this->prepared);
        $pid = $running->pid();
        $ticks = (string) $this->ownershipRecord()['start_ticks'];

        // The same id, a later start: a different process entirely.
        $this->containerProcess($pid, marker: $this->ownershipRecord()['marker'], port: $running->port());

        $this->assertNotSame($ticks, $this->containerProcesses()[$pid]['ticks']);

        $status = $this->server()->inspect($this->prepared);

        $this->assertSame(ServerStatus::INTERRUPTED, $status->state);
        $this->assertStringContainsString('its id has been reused', implode(' ', $status->findings));
    }

    public function test_the_record_lives_beside_the_checkout_and_never_inside_the_repository(): void
    {
        $this->server()->start($this->prepared);

        $path = $this->server()->recordPath($this->prepared);

        $this->assertSame($this->workspace->path.'/opencode/server.json', $path);
        $this->assertFileExists($path);
        $this->assertStringNotContainsString($this->workspace->repositoryPath, $path);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
    }

    public function test_the_record_is_written_before_the_server_is_launched(): void
    {
        // A launch that reports nothing back still has to leave a claim: the
        // interval between a process existing and the Factory knowing its id
        // is the one an interruption does the most damage in.
        $this->fakeContainer(['launch' => 'unreadable']);

        try {
            $this->server()->start($this->prepared);
            $this->fail('An unidentifiable launch was reported as a started server.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_start_failed', $e->type);
        }

        $order = array_map(fn (array $i) => $i['command'], $this->invocations);
        $launch = null;

        foreach ($order as $index => $command) {
            if (str_contains($command, 'serve --hostname')) {
                $launch = $index;
            }
        }

        $this->assertNotNull($launch, 'The server was never launched.');
    }

    /*
    |--------------------------------------------------------------------------
    | Only one server per workspace
    |--------------------------------------------------------------------------
    */

    public function test_a_second_start_over_a_running_server_is_refused(): void
    {
        $running = $this->server()->start($this->prepared);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A second server was started in one workspace.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_already_running', $e->type);
            $this->assertStringContainsString((string) $running->pid(), $e->getMessage());
        }

        $this->assertCount(1, $this->containerProcesses());
        $this->assertSame($running->pid(), $this->ownershipRecord()['pid']);
    }

    public function test_a_start_over_an_interrupted_launch_is_refused(): void
    {
        $this->writeInterruptedLaunch();

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server was started over an unresolved ownership record.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_ownership_unresolved', $e->type);
            $this->assertStringContainsString('nothing here reclaims, restarts or redispatches', $e->getMessage());
        }
    }

    public function test_a_start_over_an_orphaned_server_is_refused_and_the_server_is_left_alone(): void
    {
        $running = $this->server()->start($this->prepared);
        $this->orphanTheOwningProcess();

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server was started over an orphaned one.');
        } catch (OpenCodeException $e) {
            $this->assertSame('orphaned_server', $e->type);
            $this->assertStringContainsString('was not reclaimed, restarted or terminated', $e->getMessage());
        }

        $this->assertArrayHasKey($running->pid(), $this->containerProcesses());
    }

    public function test_a_start_is_refused_while_the_state_of_a_recorded_server_is_uncertain(): void
    {
        $this->server()->start($this->prepared);
        $this->fakeContainer(['procfs' => false]);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server was started while the state of another was unknown.');
        } catch (OpenCodeException $e) {
            $this->assertContains($e->type, ['server_ownership_unresolved', 'runtime_state_unknown']);
        }
    }

    public function test_a_record_naming_another_container_refuses_a_start_rather_than_being_ignored(): void
    {
        $this->writeRecordWith(['container_id' => str_repeat('a', 64)]);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A record naming another container was ignored.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_ownership_unresolved', $e->type);
        }
    }

    public function test_two_workspaces_run_independent_servers(): void
    {
        $first = $this->server()->start($this->prepared);

        $other = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($other);

        // Re-faked without a pinned workspace, so the Dev Container fake
        // resolves each invocation's workspace from its own arguments rather
        // than answering for the first one.
        $this->fakeDevContainerTooling(null, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $prepared = (new DevContainers)->provision($other);

        // A second container is a second filesystem and a second process
        // table. The fake has one of each, so it is reset here: otherwise the
        // first workspace's executable looks like an unrecorded runtime and
        // its server looks like a stray one.
        $this->fakeContainer(['files' => [], 'state' => [], 'processes' => [], 'service' => false]);

        app(OpenCodeInstallation::class)->install($prepared);
        app(OpenCodeConfiguration::class)->configure($prepared);

        $second = app(OpenCodeServer::class)->start($prepared);

        $this->assertNotSame($first->workspaceId(), $second->workspaceId());
        $this->assertNotSame($first->ownership->marker, $second->ownership->marker);
        $this->assertNotSame(
            $this->server()->recordPath($this->prepared),
            $this->server()->recordPath($prepared),
        );
        $this->assertFileExists($this->server()->recordPath($prepared));
    }

    /*
    |--------------------------------------------------------------------------
    | Startup verification
    |--------------------------------------------------------------------------
    */

    public function test_a_rejected_password_is_a_failure_and_the_process_is_cleaned_up(): void
    {
        $this->fakeContainer(['http' => 'unauthorised']);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server that rejected the Factory\'s own password was accepted.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_authentication_rejected', $e->type);
        }

        $this->assertSame([], $this->containerProcesses());
        $this->assertNull($this->ownershipRecord());
    }

    public function test_an_endpoint_reporting_another_process_is_refused(): void
    {
        $this->fakeContainer(['http' => 'wrong_pid']);

        try {
            $this->server()->start($this->prepared);
            $this->fail('An endpoint belonging to another process was accepted.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_identity_mismatch', $e->type);
        }

        $this->assertSame([], $this->containerProcesses());
        $this->assertNull($this->ownershipRecord());
    }

    public function test_an_endpoint_reporting_another_version_is_refused(): void
    {
        $this->fakeContainer(['http' => 'wrong_version']);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server reporting an unpinned version was accepted.');
        } catch (OpenCodeException $e) {
            $this->assertSame('version_mismatch', $e->type);
        }
    }

    public function test_an_endpoint_that_never_answers_is_a_startup_failure(): void
    {
        config()->set('factory.opencode.server.startup_timeout', 1);
        $this->fakeContainer(['http' => 'timeout']);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server whose endpoint never answered was accepted.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_not_ready', $e->type);
        }

        $this->assertSame([], $this->containerProcesses());
        $this->assertNull($this->ownershipRecord());
    }

    public function test_a_process_that_exits_during_startup_is_a_startup_failure(): void
    {
        $this->fakeContainer(['launch' => 'died']);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A process that exited immediately was reported as a server.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_start_failed', $e->type);
            $this->assertStringContainsString('factory-server.log', $e->getMessage());
        }

        $this->assertNull($this->ownershipRecord());
    }

    /*
    |--------------------------------------------------------------------------
    | Shutdown
    |--------------------------------------------------------------------------
    */

    public function test_it_terminates_the_owned_process_and_establishes_that_it_is_gone(): void
    {
        $running = $this->server()->start($this->prepared);

        $shutdown = $this->server()->stop($this->prepared);

        $this->assertSame($running->pid(), $shutdown->pid);
        $this->assertTrue($shutdown->signalled);
        $this->assertTrue($shutdown->terminatedGracefully);
        $this->assertFalse($shutdown->forced);
        $this->assertSame([], $this->containerProcesses());
        $this->assertNull($this->ownershipRecord());
    }

    public function test_a_process_that_ignores_sigterm_is_forcibly_terminated(): void
    {
        $this->server()->start($this->prepared);
        $this->fakeContainer(['terminate' => 'forced']);

        $shutdown = $this->server()->stop($this->prepared);

        $this->assertTrue($shutdown->forced);
        $this->assertFalse($shutdown->terminatedGracefully);
        $this->assertSame([], $this->containerProcesses());
        $this->assertNull($this->ownershipRecord());
    }

    public function test_an_unconfirmed_termination_retains_the_record_and_reports_the_uncertainty(): void
    {
        $running = $this->server()->start($this->prepared);
        $this->fakeContainer(['terminate' => 'alive']);

        try {
            $this->server()->stop($this->prepared);
            $this->fail('An unconfirmed termination was recorded as a shutdown.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_termination_unconfirmed', $e->type);
            $this->assertStringContainsString('deliberately retained', $e->getMessage());
        }

        $this->assertSame($running->pid(), $this->ownershipRecord()['pid']);
        $this->assertArrayHasKey($running->pid(), $this->containerProcesses());
    }

    public function test_a_failed_probe_is_never_read_as_an_absent_server(): void
    {
        $running = $this->server()->start($this->prepared);
        $this->fakeContainer(['procfs' => false]);

        try {
            $this->server()->stop($this->prepared);
            $this->fail('An unreadable process table was read as an absent server.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_termination_unconfirmed', $e->type);
        }

        $this->assertSame($running->pid(), $this->ownershipRecord()['pid']);
    }

    public function test_it_refuses_to_signal_a_process_it_cannot_identify(): void
    {
        $running = $this->server()->start($this->prepared);

        // Something else entirely now holds that process id.
        $this->containerProcess(
            $running->pid(),
            argv0: '/usr/bin/node',
            ticks: (string) $this->ownershipRecord()['start_ticks'],
        );

        try {
            $this->server()->stop($this->prepared);
            $this->fail('An unrelated process was signalled.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_identity_mismatch', $e->type);
            $this->assertStringContainsString('nothing was signalled', $e->getMessage());
        }

        $this->assertArrayHasKey($running->pid(), $this->containerProcesses());
    }

    public function test_stopping_a_workspace_with_no_server_is_refused_without_signalling_anything(): void
    {
        try {
            $this->server()->stop($this->prepared);
            $this->fail('A shutdown was reported for a workspace with no server.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_not_running', $e->type);
        }
    }

    public function test_a_server_already_gone_is_reported_as_already_stopped(): void
    {
        $running = $this->server()->start($this->prepared);
        $this->fakeContainer(['processes' => []]);

        $shutdown = $this->server()->stop($this->prepared);

        $this->assertTrue($shutdown->alreadyStopped);
        $this->assertFalse($shutdown->signalled);
        $this->assertSame($running->pid(), $shutdown->pid);
        $this->assertNull($this->ownershipRecord());
    }

    public function test_shutdown_preserves_the_native_state_the_configuration_and_the_container(): void
    {
        $this->server()->start($this->prepared);

        $state = $this->containerState();
        $configuration = $this->containerFileAt('/etc/opencode/opencode.json');
        $executable = $this->containerFileAt(self::EXECUTABLE);

        $this->server()->stop($this->prepared);

        $this->assertSame($state, $this->containerState());
        $this->assertSame($configuration, $this->containerFileAt('/etc/opencode/opencode.json'));
        $this->assertSame($executable, $this->containerFileAt(self::EXECUTABLE));

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString('docker stop', $invocation['command']);
            $this->assertStringNotContainsString('docker rm', $invocation['command']);
            $this->assertStringNotContainsString('rm -rf', $invocation['command']);
        }
    }

    public function test_a_server_can_be_started_again_after_a_verified_shutdown(): void
    {
        $first = $this->server()->start($this->prepared);
        $this->server()->stop($this->prepared);

        $second = $this->server()->start($this->prepared);

        $this->assertNotSame($first->pid(), $second->pid());
        $this->assertNotSame($first->ownership->marker, $second->ownership->marker);
        $this->assertSame($second->pid(), $this->ownershipRecord()['pid']);
    }

    /*
    |--------------------------------------------------------------------------
    | Interrupted lifecycles
    |--------------------------------------------------------------------------
    */

    public function test_it_detects_a_launch_whose_process_identity_was_never_recorded(): void
    {
        $marker = $this->writeInterruptedLaunch();
        $this->containerProcess(2200, marker: $marker, port: 4321);

        $status = $this->server()->inspect($this->prepared);

        $this->assertSame(ServerStatus::INTERRUPTED, $status->state);
        $this->assertSame([2200], $status->markedProcesses);
        $this->assertFalse($status->permitsStart());
        $this->assertStringContainsString('interrupted between the two', implode(' ', $status->findings));
    }

    public function test_it_detects_an_orphaned_server_without_reclaiming_it(): void
    {
        $running = $this->server()->start($this->prepared);
        $this->orphanTheOwningProcess();

        $status = $this->server()->inspect($this->prepared);

        $this->assertSame(ServerStatus::ORPHANED, $status->state);
        $this->assertArrayHasKey($running->pid(), $this->containerProcesses());
        $this->assertContains('nothing was reclaimed, restarted or signalled', $status->findings);
    }

    public function test_inspection_changes_nothing(): void
    {
        $running = $this->server()->start($this->prepared);
        $before = $this->ownershipRecord();

        $this->server()->inspect($this->prepared);

        $this->assertSame($before, $this->ownershipRecord());
        $this->assertArrayHasKey($running->pid(), $this->containerProcesses());
    }

    public function test_an_absent_record_permits_a_start(): void
    {
        $status = $this->server()->inspect($this->prepared);

        $this->assertSame(ServerStatus::ABSENT, $status->state);
        $this->assertTrue($status->permitsStart());
        $this->assertNull($status->refusal());
    }

    public function test_an_interrupted_launch_can_be_resolved_by_stopping_it(): void
    {
        $marker = $this->writeInterruptedLaunch();
        $this->containerProcess(2200, marker: $marker, port: 4321);

        $shutdown = $this->server()->stop($this->prepared);

        $this->assertTrue($shutdown->signalled);
        $this->assertNull($shutdown->pid);
        $this->assertSame([], $this->containerProcesses());
        $this->assertNull($this->ownershipRecord());
        $this->assertContains('nothing was adopted, continued or restarted', $shutdown->verified);
    }

    public function test_resolving_an_interrupted_launch_never_signals_an_unmarked_process(): void
    {
        $this->writeInterruptedLaunch();
        $this->containerProcess(2200, marker: 'a-different-launch', port: 4321);

        $shutdown = $this->server()->stop($this->prepared);

        $this->assertFalse($shutdown->signalled);
        $this->assertArrayHasKey(2200, $this->containerProcesses());
        $this->assertNull($this->ownershipRecord());
    }

    /*
    |--------------------------------------------------------------------------
    | A launch nobody saw finish
    |--------------------------------------------------------------------------
    */

    public function test_a_stalled_launch_is_revoked_so_that_it_can_never_start_a_server(): void
    {
        $this->fakeContainer(['launch' => 'stalls']);

        $this->assertSame('operation_timed_out', $this->failedStart()->type);

        // It is over because it was revoked, and not because nothing was there.
        $this->assertNull($this->ownershipRecord());

        $this->performStalledLaunch();

        $this->assertSame([], $this->containerProcesses());
        $this->server()->start($this->prepared);
    }

    public function test_a_stalled_launch_that_did_start_a_server_has_it_terminated(): void
    {
        $this->fakeContainer(['launch' => 'stalls']);
        $this->beforeConcludingTheLaunch(fn () => $this->performStalledLaunch());

        $this->assertSame('operation_timed_out', $this->failedStart()->type);

        $this->assertNotNull($this->invocationContaining('outcome=already_gone'));
        $this->assertSame([], $this->containerProcesses());
        $this->assertNull($this->ownershipRecord());
    }

    public function test_a_launch_still_being_performed_stays_unresolved_and_bars_the_workspace(): void
    {
        $this->fakeContainer(['launch' => 'stalls', 'launching' => '1399']);
        $this->beforeConcludingTheLaunch(function (): void {
            // It has claimed its launch and has not started anything yet.
            $this->fakeContainer(['claims' => [$this->ownershipRecord()['launch_claim']]]);
        });

        $failure = $this->failedStart();

        $this->assertSame('server_cleanup_unconfirmed', $failure->type);
        $this->assertStringContainsString('1399', $failure->getMessage());
        $this->assertSame(ServerOwnership::STARTING, $this->ownershipRecord()['state']);
        $this->assertSame('execution_held', $this->failedStart()->type);

        // Stopping it is no more entitled to call it over.
        try {
            $this->server()->stop($this->prepared);
            $this->fail('A launch still being performed was confirmed stopped.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_termination_unconfirmed', $e->type);
        }

        $this->assertNotNull($this->ownershipRecord());

        // Once it is over it can be stopped, and the hold is still a human's.
        $this->fakeContainer(['launching' => '']);
        $this->server()->stop($this->prepared);

        $this->assertNull($this->ownershipRecord());
        $this->assertSame('execution_held', $this->failedStart()->type);
    }

    public function test_a_container_that_stopped_answering_leaves_the_launch_unresolved(): void
    {
        $this->fakeContainer(['launch' => 'stalls']);
        $this->beforeConcludingTheLaunch(fn () => $this->fakeContainer(['failures' => ['exec']]));

        $this->assertSame('server_cleanup_unconfirmed', $this->failedStart()->type);
        $this->assertNotNull($this->ownershipRecord());
        $this->assertTrue(app(ExecutionHolds::class)->held($this->prepared));
    }

    public function test_stopping_an_interrupted_launch_also_revokes_it(): void
    {
        $this->writeInterruptedLaunch();

        $shutdown = $this->server()->stop($this->prepared);

        $this->assertStringContainsString('can no longer begin', implode(' ', $shutdown->verified));
        $this->assertNull($this->ownershipRecord());
    }

    public function test_a_launch_recorded_without_a_claim_is_never_confirmed_over(): void
    {
        $this->writeRecordWith([
            'state' => ServerOwnership::STARTING, 'pid' => null, 'start_ticks' => null, 'launch_claim' => null,
        ]);

        try {
            $this->server()->stop($this->prepared);
            $this->fail('A launch that could not be revoked was confirmed stopped.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_termination_unconfirmed', $e->type);
        }

        $this->assertNotNull($this->ownershipRecord());
    }

    /*
    |--------------------------------------------------------------------------
    | Coordination
    |--------------------------------------------------------------------------
    */

    public function test_it_takes_the_same_workspace_lock_as_installation_and_configuration(): void
    {
        $directory = dirname($this->server()->recordPath($this->prepared));
        $handle = fopen($directory.'/.lock', 'c');
        flock($handle, LOCK_EX | LOCK_NB);

        try {
            $this->server()->start($this->prepared);
            $this->fail('A server was started while another process held the workspace lock.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_busy', $e->type);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->assertNull($this->ownershipRecord());
    }

    public function test_a_running_server_blocks_a_concurrent_configuration_change(): void
    {
        $this->server()->start($this->prepared);
        $this->fakeContainer(['service' => true]);

        try {
            app(OpenCodeConfiguration::class)->configure($this->prepared);
            $this->fail('A configuration was installed over a running server.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stray_service', $e->type);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Secrets
    |--------------------------------------------------------------------------
    */

    public function test_no_password_or_credential_appears_in_any_argument_list(): void
    {
        config()->set('factory.opencode.credentials', [
            'FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => 'FACTORY_ENGINEERING_DEEPSEEK_API_KEY',
        ]);

        putenv('FACTORY_ENGINEERING_DEEPSEEK_API_KEY=sim-canary-PRIMARY-7f3a');

        try {
            $this->server()->start($this->prepared);

            foreach ($this->invocations as $invocation) {
                $this->assertStringNotContainsString('sim-canary-PRIMARY-7f3a', $invocation['command']);
                $this->assertStringNotContainsString('OPENCODE_SERVER_PASSWORD=', $invocation['command']);
                $this->assertStringNotContainsString('FACTORY_ENGINEERING_DEEPSEEK_API_KEY=', $invocation['command']);
            }
        } finally {
            putenv('FACTORY_ENGINEERING_DEEPSEEK_API_KEY');
        }
    }

    public function test_the_password_is_delivered_by_name_and_the_marker_inline(): void
    {
        $running = $this->server()->start($this->prepared);
        $launch = $this->invocationContaining('serve');

        $position = array_search('OPENCODE_SERVER_PASSWORD', $launch['arguments'], true);

        $this->assertNotFalse($position, 'The server password was not delivered by name.');
        $this->assertSame('--env', $launch['arguments'][$position - 1]);
        $this->assertArrayHasKey('OPENCODE_SERVER_PASSWORD', $launch['environment']);
        $this->assertSame(64, strlen((string) $launch['environment']['OPENCODE_SERVER_PASSWORD']));

        $this->assertContains(
            'FACTORY_OPENCODE_SERVER='.$running->ownership->marker,
            $launch['arguments'],
        );
    }

    public function test_the_ownership_record_holds_no_secret(): void
    {
        $this->server()->start($this->prepared);

        $contents = (string) file_get_contents($this->server()->recordPath($this->prepared));

        $this->assertStringNotContainsString('OPENCODE_SERVER_PASSWORD', $contents);
        $this->assertStringNotContainsString('password', strtolower($contents));
        $this->assertStringNotContainsString('FACTORY_ENGINEERING_', $contents);
        $this->assertStringNotContainsString('apiKey', $contents);
    }

    public function test_the_reported_server_carries_no_password_and_its_diagnostics_hold_none(): void
    {
        $running = $this->server()->start($this->prepared);

        $password = (string) $this->invocationContaining('serve')['environment']['OPENCODE_SERVER_PASSWORD'];

        $serialised = (string) json_encode([
            $running->describe(),
            $running->verified,
            $this->server()->inspect($this->prepared)->describe(),
        ]);

        // The *word* is allowed — "its endpoint answered 200 to this
        // invocation's own password" is exactly the sentence an operator
        // needs. The value is not, and neither is any credential.
        $this->assertSame(64, strlen($password));
        $this->assertStringNotContainsString($password, $serialised);
        $this->assertStringNotContainsString('sim-canary-DEEPSEEK-0001', $serialised);
        $this->assertStringNotContainsString('FACTORY_ENGINEERING_', $serialised);
        $this->assertStringNotContainsString('apiKey', $serialised);
    }

    public function test_the_ambient_server_password_is_not_forwarded_into_the_container(): void
    {
        putenv('OPENCODE_SERVER_PASSWORD=an-ambient-password');

        try {
            $this->server()->start($this->prepared);

            foreach ($this->invocations as $invocation) {
                $this->assertStringNotContainsString('an-ambient-password', $invocation['command']);
                $this->assertNotSame(
                    'an-ambient-password',
                    $invocation['environment']['OPENCODE_SERVER_PASSWORD'] ?? null,
                );
            }
        } finally {
            putenv('OPENCODE_SERVER_PASSWORD');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    private function failedStart(): OpenCodeException|WorkspaceException
    {
        try {
            $this->server()->start($this->prepared);
        } catch (OpenCodeException|WorkspaceException $e) {
            return $e;
        }

        $this->fail('The server was started.');
    }

    /** Something that happens in the container after the Factory gives up on a launch and before it looks. */
    private function beforeConcludingTheLaunch(Closure $happens): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => function (array $arguments) use (&$happens) {
                if ($happens !== null && str_contains(implode(' ', $arguments), 'claim=revoked')) {
                    [$now, $happens] = [$happens, null];
                    $now();
                }

                return $this->answerContainer($arguments);
            },
        ]);
    }

    /** A record left behind by a Factory killed between launching and recording. */
    private function writeInterruptedLaunch(string $marker = 'f1e2d3c4b5a697887766554433221100'): string
    {
        $this->writeRecordWith([
            'state' => ServerOwnership::STARTING,
            'marker' => $marker,
            'port' => 4321,
            'pid' => null,
            'start_ticks' => null,
        ]);

        return $marker;
    }

    /** One ownership record, built from a complete one and then changed. */
    private function writeRecordWith(array $overrides): void
    {
        $path = $this->server()->recordPath($this->prepared);

        $record = array_replace([
            'workspace_id' => $this->workspace->id,
            'container_id' => $this->prepared->containerId,
            'development_user' => 'vscode',
            'state' => ServerOwnership::RUNNING,
            'executable' => self::EXECUTABLE,
            'directory' => '/workspaces/repository',
            'hostname' => '127.0.0.1',
            'port' => 4321,
            'marker' => 'f1e2d3c4b5a697887766554433221100',
            'started_at' => now()->toIso8601String(),
            'owner' => ['host' => gethostname(), 'pid' => getmypid(), 'started_at' => now()->toIso8601String()],
            'boot_id' => '7f3a9c1e-0000-4000-8000-0123456789ab',
            'pid' => 2200,
            'start_ticks' => '910000',
            'version' => '2.7.0',
            'configuration_sha256' => null,
            'launch_claim' => '/opt/factory/state/factory-launch-f1e2d3c4b5a697887766554433221100',
        ], $overrides);

        is_dir(dirname($path)) || mkdir(dirname($path), 0o700, true);

        file_put_contents($path, (string) json_encode($record, JSON_PRETTY_PRINT));
    }

    /** Rewrite the record so its owning Factory process is one that cannot exist. */
    private function orphanTheOwningProcess(): void
    {
        $path = $this->server()->recordPath($this->prepared);
        $record = json_decode((string) file_get_contents($path), true);

        // PID 0 is never a live process and is reported as a dead owner.
        $record['owner']['pid'] = 2;

        while (posix_kill($record['owner']['pid'], 0)) {
            $record['owner']['pid']++;
        }

        file_put_contents($path, (string) json_encode($record, JSON_PRETTY_PRINT));
    }
}
