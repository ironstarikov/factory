<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\RunningServer;
use App\OpenCode\ServerShutdown;
use App\OpenCode\ServerStatus;
use App\Workspaces\WorkspaceException;
use Illuminate\Console\Command;

/**
 * Start, inspect or stop the private OpenCode server of one Factory Request's
 * already configured prepared environment.
 *
 * Administrative and experimental: it exists so that the server lifecycle can
 * be exercised by hand, and it is the minimum needed to do that. The
 * engineering invocation code will call the same service rather than this
 * command, and nothing here is a scheduler, a supervisor or a recovery tool.
 *
 * It takes a Factory Request identifier and one verb. It accepts no port, no
 * password, no container ID, no host path, no provider and no credential:
 * where the server listens, what it authenticates with and which
 * configuration it runs under are the Factory's own, and a request, a
 * repository and a command argument have no say in any of them.
 *
 * Reporting defaults to reporting. Without a verb it inspects and changes
 * nothing, because the common reason to run this is to find out what a
 * workspace's lifecycle currently is — including whether a previous one was
 * interrupted — and discovering that should never start anything.
 *
 * It never changes the request's lifecycle status. A server that will not
 * start says nothing about whether the Factory accepted the work.
 */
class ManageOpenCodeServer extends Command
{
    protected $signature = 'factory:opencode:server
        {request : The Factory Request identifier}
        {--start : Start a private OpenCode server in the prepared environment}
        {--stop : Terminate the Factory-owned server this workspace recorded}';

    protected $description = 'Start, inspect or stop the private OpenCode server of a prepared Factory Request workspace';

    public function handle(OpenCodeServer $server): int
    {
        if ($this->option('start') && $this->option('stop')) {
            $this->components->error('Choose one of --start and --stop. Nothing was started or stopped.');

            return self::FAILURE;
        }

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

        try {
            return match (true) {
                (bool) $this->option('start') => $this->reportStart($server->start($prepared)),
                (bool) $this->option('stop') => $this->reportShutdown($server->stop($prepared)),
                default => $this->reportStatus($server->inspect($prepared)),
            };
        } catch (OpenCodeException|WorkspaceException $e) {
            return $this->reportFailure($request, $e);
        }
    }

    private function reportStart(RunningServer $running): int
    {
        $this->components->info(sprintf(
            'Started a private OpenCode server for workspace [%s].',
            $running->workspaceId(),
        ));

        $this->components->twoColumnDetail('Workspace', $running->workspaceId());
        $this->components->twoColumnDetail('Container', $running->ownership->shortContainerId());
        $this->components->twoColumnDetail('Development user', $running->ownership->developmentUser);
        $this->components->twoColumnDetail('Endpoint', $running->url().' (container-local)');
        $this->components->twoColumnDetail('Process', (string) $running->pid());
        $this->components->twoColumnDetail('OpenCode version', $running->version);
        $this->components->twoColumnDetail('Working directory', $running->ownership->directory);
        $this->components->twoColumnDetail('Server log', $running->logPath);
        $this->components->twoColumnDetail('Answered in', $running->readyMs.' ms');
        $this->components->twoColumnDetail('Engineering ready', $running->engineeringReady ? 'yes' : 'no');

        $this->newLine();

        foreach ($running->verified as $check) {
            $this->line('  <fg=green>✓</> '.$check);
        }

        $this->newLine();

        $this->components->warn(
            'This is a started server, not an engineering-ready one. Nothing here establishes that the configuration '
                .'resolved, that any provider resolved or that any model can be reached; the feasibility study '
                .'measured the Factory\'s own provider appearing between 1.4 s and 8.2 s after the endpoint first '
                .'answered. No session was created and no prompt was submitted.'
        );

        $this->components->warn(
            'The server\'s password was generated for this invocation and deliberately not retained anywhere, so it '
                .'cannot be re-probed over HTTP from outside. Every process in that container running as the '
                .'development user can read the server\'s environment, which includes the engineering provider keys; '
                .'the container is the containment boundary. Stop it with --stop, or release the environment, which '
                .'is the only guaranteed boundary.'
        );

        return self::SUCCESS;
    }

    private function reportShutdown(ServerShutdown $shutdown): int
    {
        $this->components->info(sprintf(
            'The OpenCode server for workspace [%s] is confirmed stopped.',
            $shutdown->workspaceId,
        ));

        $this->components->twoColumnDetail('Workspace', $shutdown->workspaceId);
        $this->components->twoColumnDetail('Container', substr($shutdown->containerId, 0, 12));
        $this->components->twoColumnDetail('Process', $shutdown->pid === null ? 'none recorded' : (string) $shutdown->pid);
        $this->components->twoColumnDetail('Signalled', $shutdown->signalled ? 'yes' : 'no (it was already gone)');
        $this->components->twoColumnDetail('Termination', match (true) {
            $shutdown->forced => 'forced, after SIGTERM did not finish it',
            $shutdown->signalled => 'graceful, on SIGTERM',
            default => 'none needed',
        });
        $this->components->twoColumnDetail('Took', $shutdown->elapsedMs === null ? 'n/a' : $shutdown->elapsedMs.' ms');

        $this->newLine();

        foreach ($shutdown->verified as $check) {
            $this->line('  <fg=green>✓</> '.$check);
        }

        $this->newLine();

        $this->components->info(
            'Native session state, the data directory, the installed configuration, the executable and the container '
                .'are untouched. A later server in this workspace continues the sessions this one leaves behind.'
        );

        return self::SUCCESS;
    }

    private function reportStatus(ServerStatus $status): int
    {
        $this->components->info(sprintf(
            'Workspace [%s]: OpenCode server lifecycle is "%s".',
            $status->workspaceId,
            $status->state,
        ));

        if ($status->ownership !== null) {
            $ownership = $status->ownership;

            $this->components->twoColumnDetail('Container', $ownership->shortContainerId());
            $this->components->twoColumnDetail('Development user', $ownership->developmentUser);
            $this->components->twoColumnDetail('Recorded endpoint', sprintf('http://%s:%d', $ownership->hostname, $ownership->port));
            $this->components->twoColumnDetail('Recorded process', $ownership->pid === null ? 'none — the launch was interrupted' : (string) $ownership->pid);
            $this->components->twoColumnDetail('Launched at', $ownership->startedAt);
            $this->components->twoColumnDetail('Owning Factory process', sprintf('%d on %s', $ownership->owner['pid'], $ownership->owner['host']));
            $this->components->twoColumnDetail('OpenCode version', (string) $ownership->version);
        }

        if ($status->markedProcesses !== []) {
            $this->components->twoColumnDetail('Processes carrying its marker', implode(', ', $status->markedProcesses));
        }

        $this->newLine();

        foreach ($status->findings as $finding) {
            $this->line('  <fg=green>✓</> '.$finding);
        }

        $this->newLine();

        if ($status->permitsStart()) {
            $this->components->info('A server may be started in this workspace.');

            return self::SUCCESS;
        }

        $this->components->warn(sprintf(
            'A new server will be refused in this workspace: %s. Nothing was reclaimed, restarted or signalled — '
                .'there is no automatic recovery here by design. Resolve it with --stop, which terminates only a '
                .'process it can positively identify, or release the environment.',
            (string) $status->refusal(),
        ));

        return self::SUCCESS;
    }

    private function reportFailure(FactoryRequest $request, OpenCodeException|WorkspaceException $e): int
    {
        $this->components->error(sprintf(
            'Could not manage the OpenCode server for [%s]. %s',
            $request->getKey(),
            $e->getMessage(),
        ));

        if ($e->containerId !== null) {
            $this->components->twoColumnDetail('Container', substr($e->containerId, 0, 12));
        }

        $this->components->twoColumnDetail('Request status', $request->status->value.' (unchanged)');

        $this->newLine();
        $this->components->warn(
            'Nothing was retried, reclaimed or repaired. The prepared workspace, its installed runtime, its installed '
                .'configuration and any existing native session data are preserved exactly as they are, and this '
                .'request\'s status, qualification result and preparation record are unchanged.'
        );

        return self::FAILURE;
    }
}
