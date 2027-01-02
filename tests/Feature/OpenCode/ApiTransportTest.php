<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\ContainerProcesses;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeInstallation;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\OpenCodeStream;
use App\OpenCode\OpenCodeTransport;
use App\OpenCode\RunningServer;
use App\OpenCode\ServerConnection;
use App\OpenCode\ServerOwnership;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\Doubles\ScriptedTransportProcess;
use Tests\TestCase;

/**
 * Authenticated communication with one already-running Factory-owned server.
 *
 * The workspace, the ownership record and the connection handles are real;
 * Docker and the container's process table are faked, and the fake answers in
 * the shape the *real* native client was measured answering in — body on
 * standard output, an exact "HTTP <code> <reason>" on standard error for every
 * response outside 2xx, nothing at all for one inside it, and an exit status
 * that only distinguishes those two cases. A fixture that reported a tidy
 * status code for success would agree with an implementation that invented
 * one, which is the single thing these tests exist to prevent.
 *
 * The real pinned executable against real servers in real containers is
 * exercised separately, by hand, and reported in the README.
 */
class ApiTransportTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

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
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    private function transport(): OpenCodeTransport
    {
        return app(OpenCodeTransport::class);
    }

    /** One started server, with the connection its start returned. */
    private function started(): RunningServer
    {
        $running = app(OpenCodeServer::class)->start($this->prepared);

        // The start itself is the fixture here; everything below is about the
        // transport.
        $this->invocations = [];
        $this->containerCommands = [];
        $this->forgetTransportRecords();

        return $running;
    }

    /*
    |--------------------------------------------------------------------------
    | Authenticated requests
    |--------------------------------------------------------------------------
    */

    public function test_it_makes_an_authenticated_request_and_returns_the_body(): void
    {
        $running = $this->started();

        $response = $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');

        $this->assertTrue($response->successful);
        $this->assertSame('GET', $response->method);
        $this->assertSame('/api/info', $response->path);
        $this->assertSame($running->pid(), $response->json()['pid']);
        $this->assertSame('2.7.0', $response->json()['version']);
    }

    public function test_a_successful_response_reports_no_status_rather_than_a_fabricated_one(): void
    {
        $running = $this->started();

        $response = $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');

        // The native client prints no code at all for a 2xx response: 200, 201
        // and 204 are indistinguishable, and "--print-logs --log-level all"
        // prints no code either. Reporting 200 here would be a number that was
        // never on the wire.
        $this->assertTrue($response->successful);
        $this->assertNull($response->status);
        $this->assertNull($response->reason);
        $this->assertStringContainsString('the native client reports no code', $response->statusDescription());
    }

    public function test_it_reports_the_exact_status_of_every_response_outside_the_successful_range(): void
    {
        $running = $this->started();

        foreach ([400 => 'Bad Request', 403 => 'Forbidden', 404 => 'Not Found', 429 => 'Too Many Requests', 500 => 'Internal Server Error'] as $code => $reason) {
            $this->fakeContainer(['responses' => [
                '/api/session/ses_probe' => ['status' => $code, 'body' => '{"_tag":"Error"}'],
            ]]);

            $response = $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/session/ses_probe');

            $this->assertFalse($response->successful, sprintf('A %d was reported as a success.', $code));
            $this->assertSame($code, $response->status);
            $this->assertSame($reason, $response->reason);
            // Trimmed: Laravel's process fake forces exactly one trailing
            // newline onto every scripted buffer, which the real client never
            // emits. Everything else about the shape is literal.
            $this->assertSame('{"_tag":"Error"}', trim($response->body));
        }
    }

    public function test_a_rejected_password_is_reported_as_an_authentication_failure(): void
    {
        $running = $this->started();

        $this->fakeContainer(['http' => 'unauthorised']);

        try {
            $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');
            $this->fail('A request authenticated against a server that refused its password.');
        } catch (OpenCodeException $e) {
            $this->assertSame('transport_authentication_rejected', $e->type);
            // The native client rejects a wrong password during its own
            // version handshake, before the request, so there is no 401 to
            // read — only prose. The transport says what happened without
            // pretending it saw a status.
            $this->assertStringNotContainsString('401', $e->getMessage());
            $this->assertStringContainsString('handshake', $e->getMessage());
        }
    }

    public function test_a_401_from_the_route_itself_is_reported_as_its_status(): void
    {
        $running = $this->started();

        $this->fakeContainer(['responses' => [
            '/api/info' => ['status' => 401, 'body' => '{"message":"Authentication required"}'],
        ]]);

        $response = $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');

        $this->assertFalse($response->successful);
        $this->assertSame(401, $response->status);
        $this->assertTrue($response->unauthorised());
    }

    public function test_methods_query_parameters_and_json_bodies_reach_the_client(): void
    {
        $running = $this->started();

        $this->fakeContainer(['responses' => ['/api/session' => ['status' => 200, 'body' => '{"data":{}}']]]);

        $response = $this->transport()->request(
            $this->prepared,
            $running->connection,
            'POST',
            '/api/session',
            query: ['directory' => '/var/www/html', 'limit' => 2],
            body: ['title' => 'a factory session'],
        );

        $this->assertTrue($response->successful);

        $request = end($this->transportRequests);

        $this->assertSame('POST', $request['method']);
        $this->assertSame('/api/session?directory=%2Fvar%2Fwww%2Fhtml&limit=2', $request['target']);
    }

    public function test_a_request_body_never_appears_in_the_host_process_table(): void
    {
        $running = $this->started();

        $this->fakeContainer(['responses' => ['/api/session' => ['status' => 200, 'body' => '{}']]]);

        $this->transport()->request(
            $this->prepared,
            $running->connection,
            'POST',
            '/api/session',
            body: ['title' => 'a-canary-nobody-may-see-in-ps'],
        );

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString('a-canary-nobody-may-see-in-ps', $invocation['command']);
        }

        // It is delivered on standard input instead, which is what "-i" is for.
        $this->assertStringContainsString('--interactive', $this->invocationContaining('hasbody')['command']);
    }

    public function test_it_refuses_a_path_that_is_not_an_absolute_api_path(): void
    {
        $running = $this->started();

        foreach (['/healthz', 'api/info', 'http://127.0.0.1:4321/api/info', '/api/info?x=1', "/api/info\nGET /api/x"] as $path) {
            try {
                $this->transport()->request($this->prepared, $running->connection, 'GET', $path);
                $this->fail(sprintf('[%s] was accepted as an OpenCode API path.', $path));
            } catch (OpenCodeException $e) {
                $this->assertSame('invalid_transport_request', $e->type);
            }
        }
    }

    public function test_it_refuses_a_method_it_does_not_send(): void
    {
        $running = $this->started();

        try {
            $this->transport()->request($this->prepared, $running->connection, 'TRACE', '/api/info');
            $this->fail('TRACE was accepted as a method.');
        } catch (OpenCodeException $e) {
            $this->assertSame('invalid_transport_request', $e->type);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Credentials
    |--------------------------------------------------------------------------
    */

    public function test_the_password_is_delivered_by_name_and_appears_in_no_argument_list(): void
    {
        $running = $this->started();

        $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');

        $request = $this->invocationContaining('hasbody');

        $this->assertStringContainsString("'--env' 'OPENCODE_SERVER_PASSWORD'", $request['command']);
        $this->assertStringNotContainsString('OPENCODE_SERVER_PASSWORD=', $request['command']);
        $this->assertStringNotContainsString($running->connection->password(), $request['command']);
    }

    public function test_a_request_carries_no_provider_credential_at_all(): void
    {
        $running = $this->started();

        $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');

        $request = $this->invocationContaining('hasbody');

        // The server already holds the keys it needs, in its own process, for
        // as long as it runs. Copying them into every short-lived client
        // beside it widens a credential's exposure for nothing.
        $this->assertStringNotContainsString('FACTORY_ENGINEERING_', $request['command']);
        $this->assertStringNotContainsString('sim-canary-DEEPSEEK-0001', $request['command']);
    }

    public function test_a_request_still_runs_with_the_isolated_native_state_locations(): void
    {
        $running = $this->started();

        $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');

        $request = $this->invocationContaining('hasbody');

        // The native client reads its own HOME and XDG directories. A client
        // started without them would read the development user's real home.
        $this->assertStringContainsString("'HOME=/opt/factory/state/opencode/home'", $request['command']);
        $this->assertStringContainsString("'XDG_CONFIG_HOME=/opt/factory/state/opencode/config'", $request['command']);
        $this->assertStringContainsString("'-u' 'OPENCODE_CONFIG'", $request['command']);
    }

    public function test_a_connection_discloses_nothing_in_any_representation(): void
    {
        $running = $this->started();
        $connection = $running->connection;
        $password = $connection->password();

        $this->assertStringNotContainsString($password, var_export($connection->describe(), true));
        $this->assertStringNotContainsString($password, print_r($connection->__debugInfo(), true));

        ob_start();
        var_dump($connection);
        $dumped = (string) ob_get_clean();

        $this->assertStringNotContainsString($password, $dumped);
        $this->assertStringNotContainsString($password, var_export($running->describe(), true));
    }

    public function test_a_connection_cannot_be_serialised_in_any_form(): void
    {
        $connection = $this->started()->connection;

        foreach ([fn () => serialize($connection), fn () => json_encode($connection)] as $attempt) {
            try {
                $attempt();
                $this->fail('A connection holding the server password was serialised.');
            } catch (OpenCodeException $e) {
                $this->assertSame('connection_not_serialisable', $e->type);
            }
        }
    }

    public function test_a_response_never_shows_its_body_to_an_operator(): void
    {
        $running = $this->started();

        $this->fakeContainer(['responses' => [
            // The study found the native configuration routes resolve the
            // provider API key into their response.
            '/api/config' => ['status' => 200, 'body' => '{"apiKey":"sim-canary-DEEPSEEK-0001"}'],
        ]]);

        $response = $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/config');

        $described = var_export($response->describe(), true);

        $this->assertStringNotContainsString('sim-canary-DEEPSEEK-0001', $described);
        $this->assertStringNotContainsString('apiKey', $described);
        $this->assertSame(strlen($response->body), $response->describe()['body_bytes']);
        $this->assertSame(hash('sha256', $response->body), $response->describe()['body_sha256']);
    }

    /*
    |--------------------------------------------------------------------------
    | Stale connection handles
    |--------------------------------------------------------------------------
    */

    public function test_a_connection_to_a_stopped_server_is_refused(): void
    {
        $running = $this->started();

        app(OpenCodeServer::class)->stop($this->prepared);

        try {
            $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');
            $this->fail('A connection addressed a server that had been stopped.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stale_connection', $e->type);
            $this->assertStringContainsString('no longer records an OpenCode server', $e->getMessage());
        }
    }

    public function test_a_connection_cannot_address_the_server_that_replaced_its_own(): void
    {
        $first = $this->started();

        app(OpenCodeServer::class)->stop($this->prepared);

        $second = app(OpenCodeServer::class)->start($this->prepared);

        $this->assertNotSame($first->pid(), $second->pid());

        try {
            $this->transport()->request($this->prepared, $first->connection, 'GET', '/api/info');
            $this->fail('A stale connection addressed a subsequent server.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stale_connection', $e->type);
            $this->assertStringContainsString((string) $second->pid(), $e->getMessage());
        }
    }

    public function test_a_stale_connection_cannot_stop_a_subsequent_server(): void
    {
        $first = $this->started();

        app(OpenCodeServer::class)->stop($this->prepared);

        $second = app(OpenCodeServer::class)->start($this->prepared);

        try {
            app(OpenCodeServer::class)->stop($this->prepared, $first->connection);
            $this->fail('A stale connection stopped a server it never started.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stale_connection', $e->type);
        }

        // And the server it was pointed at is untouched.
        $this->assertTrue(app(OpenCodeServer::class)->inspect($this->prepared)->isRunning());
        $this->assertArrayHasKey($second->pid(), $this->containerProcesses());
    }

    public function test_a_connection_from_another_workspace_is_refused(): void
    {
        $running = $this->started();

        $elsewhere = ServerConnection::to(
            new ServerOwnership(
                workspaceId: '01MAZPFKT4FEW8ZXVEYGJMPCSD',
                containerId: $this->prepared->containerId,
                developmentUser: 'vscode',
                state: ServerOwnership::RUNNING,
                executable: '/opt/factory/bin/opencode',
                directory: '/var/www/html',
                hostname: '127.0.0.1',
                port: $running->port(),
                marker: str_repeat('a', 32),
                startedAt: now()->toIso8601String(),
                owner: ['host' => 'h', 'pid' => 1, 'started_at' => now()->toIso8601String()],
                bootId: 'boot',
                pid: $running->pid(),
                startTicks: '1',
            ),
            '2.7.0',
            str_repeat('b', 64),
        );

        try {
            $this->transport()->request($this->prepared, $elsewhere, 'GET', '/api/info');
            $this->fail('A connection belonging to another workspace was honoured.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stale_connection', $e->type);
            $this->assertStringContainsString('belongs to workspace', $e->getMessage());
        }
    }

    public function test_a_connection_cannot_be_opened_to_a_launch_without_a_process(): void
    {
        try {
            ServerConnection::to(
                new ServerOwnership(
                    workspaceId: $this->workspace->id,
                    containerId: $this->prepared->containerId,
                    developmentUser: 'vscode',
                    state: ServerOwnership::STARTING,
                    executable: '/opt/factory/bin/opencode',
                    directory: '/var/www/html',
                    hostname: '127.0.0.1',
                    port: 4321,
                    marker: str_repeat('a', 32),
                    startedAt: now()->toIso8601String(),
                    owner: ['host' => 'h', 'pid' => 1, 'started_at' => now()->toIso8601String()],
                ),
                '2.7.0',
                str_repeat('b', 64),
            );
            $this->fail('A connection was opened to a launch with no process identity.');
        } catch (OpenCodeException $e) {
            $this->assertSame('connection_not_established', $e->type);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Streaming
    |--------------------------------------------------------------------------
    */

    public function test_it_consumes_native_sse_frames_as_they_arrive(): void
    {
        $running = $this->started();

        $this->fakeContainer(['streamIterations' => 2, 'streamFrames' => [
            'data: {"id":"evt_1","type":"server.connected"}',
            '',
            ': heartbeat',
            '',
            'data: {"id":"evt_2","type":"session.created"}',
            '',
        ]]);

        $stream = $this->transport()->stream($this->prepared, $running->connection, '/api/event');

        $events = [];

        foreach ($stream->events() as $event) {
            $events[] = $event;
        }

        $this->assertCount(3, $events);
        $this->assertSame('{"id":"evt_1","type":"server.connected"}', $events[0]->data);
        $this->assertTrue($events[1]->isHeartbeat());
        $this->assertSame('heartbeat', $events[1]->comment);
        $this->assertSame('{"id":"evt_2","type":"session.created"}', $events[2]->data);
    }

    public function test_frames_survive_arbitrary_chunk_boundaries(): void
    {
        // Exactly the cases a real socket produces: a field split mid-name, a
        // frame terminator split across two reads, and two frames in one.
        $stream = $this->streamOf([
            'da',
            'ta: {"id":"evt_1","ty',
            'pe":"a"}'."\n",
            "\n".': heart',
            "beat\n\n".'data: {"id":"evt_2"}'."\n\n",
            'event: ping'."\n".'id: 7'."\n".'data: one'."\n".'data: two'."\n\n",
        ]);

        $events = [];

        foreach ($stream->events() as $event) {
            $events[] = $event;
        }

        $this->assertCount(4, $events);
        $this->assertSame('{"id":"evt_1","type":"a"}', $events[0]->data);
        $this->assertTrue($events[1]->isHeartbeat());
        $this->assertSame('{"id":"evt_2"}', $events[2]->data);
        $this->assertSame('ping', $events[3]->type);
        $this->assertSame('7', $events[3]->id);
        $this->assertSame("one\ntwo", $events[3]->data);
    }

    public function test_polling_a_stream_takes_what_has_arrived_and_never_waits(): void
    {
        $stream = $this->streamOf(['data: a'."\n", "\n".'data: b'."\n\n".'data: c'."\n\n", 'data: cut']);

        $this->assertSame([], $stream->poll());
        $this->assertSame(['b', 'c'], array_slice(array_column($stream->poll(), 'data'), 1));
        $this->assertSame([], $stream->poll());
        $this->assertFalse($stream->closed());

        // Nothing more, and the client is gone: ended, with a frame cut off.
        $this->assertSame([], $stream->poll());
        $this->assertTrue($stream->disconnected());
        $this->assertTrue($stream->hasIncompleteFrame());
        $this->assertSame([], $stream->poll());
    }

    public function test_an_incomplete_trailing_frame_is_never_yielded(): void
    {
        $stream = $this->streamOf([
            'data: {"id":"evt_1"}'."\n\n",
            'data: {"id":"evt_2","hal',
        ]);

        $events = iterator_to_array($stream->events());

        $this->assertCount(1, $events);
        $this->assertSame('{"id":"evt_1"}', $events[0]->data);
        $this->assertTrue($stream->disconnected());
    }

    public function test_a_disconnection_ends_the_stream_without_raising(): void
    {
        $stream = $this->streamOf(['data: a'."\n\n"]);

        $this->assertCount(1, iterator_to_array($stream->events()));
        $this->assertTrue($stream->disconnected());
        $this->assertTrue($stream->closed());
    }

    public function test_a_silent_stream_times_out_and_its_client_is_terminated(): void
    {
        $terminated = false;

        $stream = new OpenCodeStream(
            process: new ScriptedTransportProcess([], idlePolls: 1000),
            path: '/api/event',
            marker: str_repeat('c', 32),
            idleTimeout: 1,
            terminator: function () use (&$terminated): array {
                $terminated = true;

                return ['state' => 'terminated', 'because' => 'its transport process was terminated'];
            },
            pollMicroseconds: 1_000,
        );

        try {
            iterator_to_array($stream->events());
            $this->fail('A stream that produced nothing at all was consumed as a healthy one.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stream_timed_out', $e->type);
            $this->assertStringContainsString('heartbeats', $e->getMessage());
            $this->assertStringContainsString('No engineering work was cancelled', $e->getMessage());
        }

        $this->assertTrue($terminated, 'A timed-out stream left its client reading inside the container.');
    }

    public function test_closing_a_stream_terminates_its_transport_process_in_the_container(): void
    {
        $running = $this->started();

        $this->fakeContainer(['streamIterations' => 50, 'streamFrames' => ['data: a', '']]);

        $stream = $this->transport()->stream($this->prepared, $running->connection, '/api/event');

        $opened = end($this->transportStreams);

        // The client is a real process in the simulated table, carrying the
        // transport marker rather than the server's.
        $this->assertArrayHasKey($opened['pid'], $this->containerProcesses());
        $this->assertSame(OpenCodeTransport::MARKER, $this->containerProcesses()[$opened['pid']]['variable']);

        foreach ($stream->events() as $event) {
            break;
        }

        $closure = $stream->close();

        $this->assertTrue($closure->terminated);
        $this->assertStringContainsString((string) $opened['pid'], $closure->because);
        // Killing the host-side "docker exec" does not stop the in-container
        // process. That was measured, so closing has to do it in the container.
        $this->assertArrayNotHasKey($opened['pid'], $this->containerProcesses());
    }

    public function test_closing_a_stream_never_touches_the_server(): void
    {
        $running = $this->started();

        $this->fakeContainer(['streamIterations' => 50, 'streamFrames' => ['data: a', '']]);

        $stream = $this->transport()->stream($this->prepared, $running->connection, '/api/event');

        foreach ($stream->events() as $event) {
            break;
        }

        $stream->close();

        // The server is still there, still identifiable, and still recorded.
        $this->assertArrayHasKey($running->pid(), $this->containerProcesses());
        $this->assertTrue(app(OpenCodeServer::class)->inspect($this->prepared)->isRunning());

        $response = $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');

        $this->assertTrue($response->successful);
    }

    public function test_closing_a_stream_signals_its_host_client_and_is_idempotent(): void
    {
        $client = new ScriptedTransportProcess(['data: a'."\n\n"], idlePolls: 100);
        $closures = 0;

        $stream = new OpenCodeStream(
            process: $client,
            path: '/api/event',
            marker: str_repeat('c', 32),
            idleTimeout: 60,
            terminator: function () use (&$closures): array {
                $closures++;

                return ['state' => 'terminated', 'because' => 'nothing carries this transport\'s marker'];
            },
            pollMicroseconds: 1_000,
        );

        foreach ($stream->events() as $event) {
            break;
        }

        $first = $stream->close();
        $second = $stream->close();

        $this->assertTrue($first->hostClientWasRunning);
        $this->assertFalse($second->hostClientWasRunning);
        $this->assertContains(SIGTERM, $client->signals);
        $this->assertSame(2, $closures);
        $this->assertTrue($second->terminated);
    }

    public function test_a_stream_carries_the_password_by_name_and_no_provider_credential(): void
    {
        $running = $this->started();

        $this->fakeContainer(['streamFrames' => ['data: a', '']]);

        $this->transport()->stream($this->prepared, $running->connection, '/api/event');

        $subscription = $this->invocationContaining('api --server "$server" GET');

        $this->assertStringContainsString("'--env' 'OPENCODE_SERVER_PASSWORD'", $subscription['command']);
        $this->assertStringNotContainsString($running->connection->password(), $subscription['command']);
        $this->assertStringNotContainsString('FACTORY_ENGINEERING_', $subscription['command']);
        $this->assertStringNotContainsString('sim-canary-DEEPSEEK-0001', $subscription['command']);
        // And never without "--server", which is what keeps a CLI invocation
        // from registering the background service that is its documented
        // default.
        $this->assertStringContainsString('api --server "$server" GET "$target"', $subscription['command']);
    }

    public function test_a_stream_is_refused_on_a_stale_connection(): void
    {
        $running = $this->started();

        app(OpenCodeServer::class)->stop($this->prepared);

        try {
            $this->transport()->stream($this->prepared, $running->connection, '/api/event');
            $this->fail('A subscription was opened on a connection to a stopped server.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stale_connection', $e->type);
        }
    }

    public function test_an_event_never_shows_its_data_to_an_operator(): void
    {
        $stream = $this->streamOf(['data: {"content":"a-canary-nobody-may-see-in-a-log"}'."\n\n"]);

        $events = iterator_to_array($stream->events());

        $this->assertStringNotContainsString(
            'a-canary-nobody-may-see-in-a-log',
            var_export($events[0]->describe(), true),
        );
        $this->assertStringNotContainsString(
            'a-canary-nobody-may-see-in-a-log',
            var_export($stream->describe(), true),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Timeouts and unreachable containers
    |--------------------------------------------------------------------------
    */

    public function test_a_container_that_cannot_run_the_command_is_not_a_server_that_stopped(): void
    {
        $running = $this->started();

        $this->fakeContainer(['http' => 'unavailable']);

        try {
            $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');
            $this->fail('An unreachable container was reported as an answered request.');
        } catch (OpenCodeException $e) {
            $this->assertSame('transport_unavailable', $e->type);
            $this->assertStringContainsString('is not a server that has stopped', $e->getMessage());
        }
    }

    public function test_nothing_listening_is_reported_as_unreachable_and_never_retried(): void
    {
        $running = $this->started();

        $this->fakeContainer(['http' => 'timeout']);

        try {
            $this->transport()->request($this->prepared, $running->connection, 'GET', '/api/info');
            $this->fail('A refused connection was reported as an answered request.');
        } catch (OpenCodeException $e) {
            $this->assertSame('transport_unreachable', $e->type);
            $this->assertStringContainsString('no automatic retries', $e->getMessage());
        }

        // Exactly one attempt. A retried request against a session API is a
        // duplicated instruction.
        $this->assertCount(1, $this->transportRequests());
    }

    /*
    |--------------------------------------------------------------------------
    | Two workspaces
    |--------------------------------------------------------------------------
    */

    public function test_the_process_probes_separate_a_server_from_a_transport_client(): void
    {
        // The whole reason the two markers are different variables: a sweep for
        // every transport client must not be able to reach the server those
        // clients were reading from.
        $this->assertNotSame(OpenCodeServer::MARKER, OpenCodeTransport::MARKER);

        $running = $this->started();

        $this->fakeContainer(['streamFrames' => ['data: a', '']]);

        $stream = $this->transport()->stream($this->prepared, $running->connection, '/api/event');
        $opened = end($this->transportStreams);

        $processes = app(ContainerProcesses::class);

        $serverSweep = $processes->sweep($this->prepared, OpenCodeServer::MARKER, $running->ownership->marker, '/opt/factory/bin/opencode');
        $streamSweep = $processes->sweep($this->prepared, OpenCodeTransport::MARKER, $opened['marker'], '/opt/factory/bin/opencode');

        $this->assertSame([$running->pid()], $serverSweep['pids']);
        $this->assertSame([$opened['pid']], $streamSweep['pids']);

        $stream->close();
    }

    /**
     * One stream over a scripted host-side client, with no container at all.
     *
     * @param  array<int, string>  $chunks
     */
    private function streamOf(array $chunks): OpenCodeStream
    {
        return new OpenCodeStream(
            process: new ScriptedTransportProcess($chunks),
            path: '/api/event',
            marker: str_repeat('c', 32),
            idleTimeout: 60,
            terminator: fn (): array => ['state' => 'terminated', 'because' => 'nothing carries this marker'],
            pollMicroseconds: 1_000,
        );
    }
}
