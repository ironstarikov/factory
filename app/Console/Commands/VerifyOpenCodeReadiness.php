<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\RunningServer;
use App\OpenCode\RuntimeReadiness;
use App\OpenCode\ServerReadiness;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Illuminate\Console\Command;
use Throwable;

/**
 * Start a private OpenCode server in one prepared environment, establish
 * whether it is ready to be given engineering work, and stop it.
 *
 * Administrative and experimental: it exists so readiness verification can be
 * exercised by hand against a real container, and it is the minimum needed to
 * do that. The engineering invocation code will call RuntimeReadiness
 * directly.
 *
 * **It owns a whole invocation, and it has to.** The server password is
 * generated when the server starts, lives in memory inside the connection
 * handle, and is gone when this process exits — so there is no "check the
 * server I started earlier" verb here and there could not be one.
 *
 * It accepts a Factory Request identifier and, optionally, which configured
 * primary agent the readiness question is being asked about, because that
 * determines which providers have to have resolved. It accepts no port,
 * password, container ID, host path, provider, credential, endpoint or
 * timeout: what counts as ready is the Factory's own, and a request, a
 * repository and a command argument have no say in it.
 *
 * It submits no engineering work and makes no model call, so running it costs
 * nothing beyond the container time. It never changes the request's lifecycle
 * status: a runtime that is not ready says nothing about whether the Factory
 * accepted the work.
 *
 * Nothing is restarted. A server that failed readiness is stopped through the
 * ordinary lifecycle and reported; deciding what to do about it is an
 * operator's.
 */
class VerifyOpenCodeReadiness extends Command
{
    protected $signature = 'factory:opencode:ready
        {request : The Factory Request identifier}
        {--agent= : The configured primary agent readiness is being established for}
        {--keep : Leave the server running instead of stopping it}';

    protected $description = 'Establish whether a prepared workspace\'s OpenCode runtime is ready for engineering work';

    public function handle(OpenCodeServer $server, RuntimeReadiness $readiness): int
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

        $agent = ((string) $this->option('agent')) === '' ? null : (string) $this->option('agent');
        $running = null;

        try {
            $running = $server->start($prepared, $agent);

            $this->components->info(sprintf(
                'Started a private OpenCode server for workspace [%s] at %s (container-local). Establishing '
                    .'engineering readiness.',
                $running->workspaceId(),
                $running->url(),
            ));

            return $this->report($readiness->verify($prepared, $running, $agent));
        } catch (OpenCodeException|WorkspaceException $e) {
            $this->components->error(sprintf(
                'Could not establish readiness for [%s]. %s',
                $id,
                $e->getMessage(),
            ));

            $this->components->twoColumnDetail('Request status', $request->status->value.' (unchanged)');

            return self::FAILURE;
        } finally {
            if ($running !== null && ! $this->option('keep')) {
                $this->shutDown($server, $prepared, $running);
            }
        }
    }

    private function report(ServerReadiness $readiness): int
    {
        $this->components->twoColumnDetail('Workspace', $readiness->workspaceId);
        $this->components->twoColumnDetail('Readiness', $readiness->state);
        $this->components->twoColumnDetail('Engineering ready', $readiness->engineeringReady() ? 'yes' : 'no');
        $this->components->twoColumnDetail('Asked', $readiness->attempts.' time(s)');
        $this->components->twoColumnDetail('Took', $readiness->elapsedMs.' ms');

        $effective = $readiness->effective;

        foreach ($effective->providers as $id => $provider) {
            $this->components->twoColumnDetail(
                sprintf('Provider %s', $id),
                sprintf(
                    '%s (%s), models: %s',
                    $provider['endpoint'] ?? 'no endpoint reported',
                    $provider['enabled'] ? 'enabled' : 'not enabled',
                    implode(', ', array_keys($provider['models'])) ?: 'none resolved',
                ),
            );
        }

        foreach ($effective->agents as $id => $agent) {
            $this->components->twoColumnDetail(
                sprintf('Agent %s', $id),
                sprintf('%s on %s', $agent['mode'] ?? 'no mode reported', $agent['model'] ?? 'the default model'),
            );
        }

        $this->components->twoColumnDetail('Default model', $effective->defaultModel ?? 'not resolved');
        $this->components->twoColumnDetail('Configuration sources', implode(', ', array_filter(
            array_map(fn (array $source) => $source['path'], $effective->sources),
        )) ?: 'none reported');
        $this->components->twoColumnDetail('MCP servers', implode(', ', $effective->mcpServers) ?: 'none');
        $this->components->twoColumnDetail('Connected integrations', implode(', ', $effective->integrations) ?: 'none');
        $this->components->twoColumnDetail('Skills loaded', implode(', ', $effective->skills) ?: 'none');
        $this->components->twoColumnDetail('Commands loaded', implode(', ', $effective->commands) ?: 'none');

        $this->newLine();

        foreach ($readiness->checks as $check) {
            $this->line('  <fg=green>✓</> '.$check);
        }

        foreach ($readiness->findings as $finding) {
            $this->line('  <fg=red>✗</> '.$finding);
        }

        $this->newLine();

        if (! $readiness->engineeringReady()) {
            $this->components->error(sprintf(
                'This runtime is NOT ready for engineering work: %s.',
                (string) $readiness->refusal(),
            ));

            $this->components->warn(match ($readiness->state) {
                ServerReadiness::MISMATCH => 'This is a permanent, configuration-shaped failure: the runtime finished '
                    .'resolving and resolved something other than what the Factory installed. Waiting longer will not '
                    .'change it and neither would restarting. Nothing was restarted, reconfigured or repaired.',
                ServerReadiness::TIMEOUT => 'The runtime never finished initialising within the readiness deadline. '
                    .'Nothing was restarted; raise "factory.opencode.readiness.timeout" deliberately if this '
                    .'environment is genuinely slower than the 8.2 s the study measured, and otherwise read the '
                    .'server\'s own log inside the container.',
                default => 'The runtime or the transport failed while readiness was being established. The server was '
                    .'not restarted and no engineering work was submitted.',
            });

            return self::FAILURE;
        }

        $this->components->info('This runtime is ready for engineering work.');

        $this->components->warn(
            'Readiness is resolution, not authentication. Every provider resolving at its configured endpoint says '
                .'nothing about whether the credential behind it is accepted, whether that endpoint is reachable from '
                .'the container, or whether the model will execute a request: no model was called, nothing was spent, '
                .'and the first real invocation is still where live provider authentication is established.'
        );

        return self::SUCCESS;
    }

    /**
     * Stop the server this command started.
     *
     * Handed the connection, so a handle belonging to any other server is
     * refused rather than honoured. A failure here is reported and never
     * allowed to replace the readiness outcome itself.
     */
    private function shutDown(OpenCodeServer $server, PreparedWorkspace $prepared, RunningServer $running): void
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
