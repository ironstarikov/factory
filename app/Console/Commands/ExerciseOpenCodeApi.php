<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeResponse;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\OpenCodeTransport;
use App\OpenCode\RunningServer;
use App\Workspaces\WorkspaceException;
use Illuminate\Console\Command;
use Throwable;

/**
 * Make one authenticated API request, or consume one event stream, against a
 * private OpenCode server this command starts and stops itself.
 *
 * Administrative and experimental: it exists so the transport can be exercised
 * by hand against a real container, and it is the minimum needed to do that.
 * The engineering invocation code will call OpenCodeTransport directly.
 *
 * **It owns a whole invocation, and that is the point.** The server password
 * is generated when the server starts, lives in memory inside the connection
 * handle, and is gone when this process exits — so there is no "connect to the
 * server I started earlier" verb here, and there could not be one. A command
 * that addresses a server therefore also starts it and stops it, which is
 * exactly the lifetime model the rest of the Factory uses.
 *
 * It accepts a method and a path and nothing else of consequence: no port, no
 * password, no container ID, no host path, no provider, no credential and no
 * request header. Request bodies are read from a file the operator names,
 * because a prompt on a command line is a prompt in the host process table.
 *
 * It never changes the request's lifecycle status, and it submits no
 * engineering work: a path is an API route, and nothing here creates a
 * session, sends a prompt or invokes a model.
 */
class ExerciseOpenCodeApi extends Command
{
    protected $signature = 'factory:opencode:api
        {request : The Factory Request identifier}
        {path=/api/info : The absolute OpenCode API path to address}
        {--method=GET : The HTTP method to send}
        {--body= : A file containing the JSON request body}
        {--stream : Consume the path as a native event stream instead}
        {--frames=5 : How many stream frames to consume before closing}
        {--keep : Leave the server running instead of stopping it}';

    protected $description = 'Make one authenticated OpenCode API request, or consume one event stream, in a prepared workspace';

    public function handle(OpenCodeServer $server, OpenCodeTransport $transport): int
    {
        $id = (string) $this->argument('request');

        $request = FactoryRequest::query()->whereKey($id)->first();

        if ($request === null) {
            $this->components->error(sprintf('No Factory Request [%s] exists.', $id));

            return self::FAILURE;
        }

        $prepared = $request->preparedWorkspace();

        if ($prepared === null) {
            $this->components->error(OpenCodeException::noPreparedEnvironment($id)->getMessage());

            return self::FAILURE;
        }

        $body = null;

        if ((string) $this->option('body') !== '') {
            $file = (string) $this->option('body');

            if (! is_file($file)) {
                $this->components->error(sprintf('No request body file at [%s].', $file));

                return self::FAILURE;
            }

            $decoded = json_decode((string) file_get_contents($file), true);

            if (! is_array($decoded)) {
                $this->components->error(sprintf('[%s] does not contain a JSON object.', $file));

                return self::FAILURE;
            }

            $body = $decoded;
        }

        $running = null;

        try {
            $running = $server->start($prepared);

            $this->components->info(sprintf(
                'Started a private OpenCode server for workspace [%s] at %s (container-local).',
                $running->workspaceId(),
                $running->url(),
            ));

            return (bool) $this->option('stream')
                ? $this->consume($transport, $prepared, $running)
                : $this->send($transport, $prepared, $running, $body);
        } catch (OpenCodeException|WorkspaceException $e) {
            $this->components->error(sprintf('Could not address the OpenCode server for [%s]. %s', $id, $e->getMessage()));

            return self::FAILURE;
        } finally {
            if ($running !== null && ! $this->option('keep')) {
                $this->shutDown($server, $prepared, $running);
            }
        }
    }

    /** @param  array<mixed>|null  $body */
    private function send(
        OpenCodeTransport $transport,
        mixed $prepared,
        RunningServer $running,
        ?array $body,
    ): int {
        $response = $transport->request(
            $prepared,
            $running->connection,
            strtoupper((string) $this->option('method')),
            (string) $this->argument('path'),
            body: $body,
        );

        $this->report($response);

        return $response->successful ? self::SUCCESS : self::FAILURE;
    }

    private function report(OpenCodeResponse $response): int
    {
        $this->components->twoColumnDetail('Request', $response->method.' '.$response->path);
        $this->components->twoColumnDetail('Successful', $response->successful ? 'yes' : 'no');
        $this->components->twoColumnDetail('Status', $response->statusDescription());
        $this->components->twoColumnDetail('Body', $response->describe()['body_bytes'].' bytes');
        $this->components->twoColumnDetail('Body SHA-256', (string) $response->describe()['body_sha256']);
        $this->components->twoColumnDetail('Took', $response->elapsedMs.' ms');

        $this->newLine();

        $this->components->warn(
            'The response body is deliberately not printed. OpenCode\'s own configuration routes resolve the '
                .'engineering provider API keys into their responses, and a transport that printed bodies would put '
                .'one in a terminal scrollback, a CI log or a screenshot the first time anybody read the effective '
                .'configuration. Its length and digest are above.'
        );

        return self::SUCCESS;
    }

    private function consume(OpenCodeTransport $transport, mixed $prepared, RunningServer $running): int
    {
        $wanted = max(1, (int) $this->option('frames'));
        $stream = $transport->stream($prepared, $running->connection, (string) $this->argument('path'));

        $this->components->info(sprintf('Subscribed to %s. Reading %d frame(s).', (string) $this->argument('path'), $wanted));

        $seen = 0;

        try {
            foreach ($stream->events() as $event) {
                $seen++;

                $this->line(sprintf(
                    '  <fg=green>→</> %s%s (%d bytes of data)',
                    $event->isHeartbeat() ? 'heartbeat' : 'event',
                    $event->type === null ? '' : ' '.$event->type,
                    strlen($event->data),
                ));

                if ($seen >= $wanted) {
                    break;
                }
            }
        } finally {
            $closure = $stream->close();

            $this->newLine();
            $this->components->twoColumnDetail('Frames consumed', (string) $closure->frames);
            $this->components->twoColumnDetail('Bytes received', (string) $closure->bytes);
            $this->components->twoColumnDetail('Ended by', $closure->disconnected ? 'the server or the connection' : 'this consumer');
            $this->components->twoColumnDetail('Transport client', $closure->terminated ? 'terminated, confirmed' : 'NOT confirmed terminated');

            $this->newLine();
            $this->line('  <fg=green>✓</> '.$closure->because);

            $this->components->info(
                'Closing a subscription terminates its own transport process in the container and nothing else. The '
                    .'server was not signalled, no session was interrupted and no engineering work was cancelled — '
                    .'and no event was interpreted or persisted, which is a later milestone\'s subject.'
            );
        }

        return $seen > 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Stop the server this command started.
     *
     * Handed the connection, so that a handle belonging to any other server is
     * refused rather than honoured. A failure here is reported and never
     * allowed to replace the outcome of the request itself.
     */
    private function shutDown(OpenCodeServer $server, mixed $prepared, RunningServer $running): void
    {
        try {
            $shutdown = $server->stop($prepared, $running->connection);

            $this->newLine();
            $this->components->info(sprintf(
                'The server (process %s) is confirmed stopped. Native session state, the data directory, the '
                    .'configuration and the container are untouched.',
                $shutdown->pid === null ? 'none recorded' : (string) $shutdown->pid,
            ));
        } catch (Throwable $e) {
            $this->newLine();
            $this->components->error(sprintf(
                'The server could not be confirmed stopped: %s Its ownership record was deliberately retained, which '
                    .'refuses the next start until an operator resolves it with "factory:opencode:server '
                    .'<request> --stop".',
                $e->getMessage(),
            ));
        }
    }
}
