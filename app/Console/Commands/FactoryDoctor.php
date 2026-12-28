<?php

namespace App\Console\Commands;

use App\Queue\InternalQueue;
use App\Queue\UnsupportedInternalQueueException;
use Illuminate\Console\Command;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Host readiness diagnostics for the Factory.
 *
 * The Doctor answers one question: can the operating system identity that runs
 * the Factory workers do the things the Factory will need to do? It inspects
 * and reports. It installs nothing, repairs nothing, provisions nothing and
 * writes nothing — not even the workspace root, which the sysadmin provisions.
 *
 * Two rules shape the implementation:
 *
 * - Every check runs, even after an earlier one fails, so one run produces the
 *   whole picture rather than the first problem.
 * - Raw command output is never printed. Only a version number matched by a
 *   strict pattern, or a GitHub account login, ever reaches the terminal; an
 *   explanation is derived from how a command failed, not from what it said.
 *   `gh auth status` and friends print token hints, and a diagnostic command is
 *   exactly the kind of output an operator pastes into an issue.
 *
 * This is not a diagnostics framework: it is a list of checks and two helpers.
 */
class FactoryDoctor extends Command
{
    protected $signature = 'factory:doctor';

    protected $description = 'Diagnose whether this host can run the Factory';

    /** The command ran and exited successfully. */
    private const OK = 'ok';

    /** The executable is not on the PATH of this process. */
    private const MISSING = 'missing';

    /** The command ran and exited non-zero. */
    private const FAILED = 'failed';

    /** The command did not finish within its bounded timeout. */
    private const TIMEOUT = 'timeout';

    /** Whether any mandatory check has failed. */
    private bool $failed = false;

    public function handle(): int
    {
        $this->newLine();
        $this->components->info(
            'Factory Doctor — diagnostics for the identity that runs the Factory workers.'
        );

        $this->checkHostTools();
        $this->checkOperationalAccess();
        $this->checkWorkspace();
        $this->checkApplicationDependencies();

        $this->newLine();

        if ($this->failed) {
            $this->components->error('Host is not ready. Resolve the failures above and run the Doctor again.');

            return self::FAILURE;
        }

        $this->components->info('Basic host readiness confirmed. Repository compatibility is verified during onboarding.');

        return self::SUCCESS;
    }

    /*
    |--------------------------------------------------------------------------
    | Required host tools
    |--------------------------------------------------------------------------
    */

    private function checkHostTools(): void
    {
        $this->checkVersion('Git', 'git --version', 'Git');
        $this->checkVersion('GitHub CLI', 'gh --version', 'The GitHub CLI (gh)');
        $this->checkVersion('Docker', 'docker --version', 'Docker');
        $this->checkVersion('Docker Compose', 'docker compose version', 'The Docker Compose plugin');
        $this->checkVersion('Dev Container CLI', 'devcontainer --version', 'The Dev Container CLI (devcontainer)');
    }

    /**
     * Run a version command and report the version it printed.
     */
    private function checkVersion(string $label, string $command, string $software): void
    {
        $result = $this->diagnose($command);

        if ($result['outcome'] === self::OK) {
            $this->reportPass($label, $this->version($result['output']));

            return;
        }

        $this->reportFail($label, $this->explain($result, $command, $software.' is not installed, or is not on the PATH of this process.'));
    }

    /*
    |--------------------------------------------------------------------------
    | Operational access
    |--------------------------------------------------------------------------
    |
    | Being installed and being usable are different questions. Each check here
    | is read-only: no branch, commit or repository is touched, and no image is
    | built, pulled or run.
    |
    */

    private function checkOperationalAccess(): void
    {
        $this->checkGitHubAuthentication();
        $this->checkDockerDaemon();
    }

    private function checkGitHubAuthentication(): void
    {
        $result = $this->diagnose('gh auth status');

        if ($result['outcome'] === self::OK) {
            $account = $this->account($result['output']);

            $this->reportPass('GitHub authentication', $account === null ? 'authenticated' : 'authenticated as '.$account);

            return;
        }

        $this->reportFail('GitHub authentication', $this->explain(
            $result,
            'gh auth status',
            'The GitHub CLI is not installed, or is not on the PATH of this process.',
            'The GitHub CLI has no usable authenticated identity, or GitHub could not be reached. '
                ."Run 'gh auth login' as the identity that runs the Factory workers.",
        ));
    }

    private function checkDockerDaemon(): void
    {
        $command = "docker version --format '{{.Server.Version}}'";
        $result = $this->diagnose($command);

        if ($result['outcome'] === self::OK) {
            $this->reportPass('Docker daemon', 'server '.$this->version($result['output']));

            return;
        }

        $denied = $result['outcome'] === self::FAILED
            && preg_match('/permission denied|dial unix.*permitted/i', $result['output']) === 1;

        $this->reportFail('Docker daemon', $this->explain(
            $result,
            $command,
            'Docker is not installed, or is not on the PATH of this process.',
            $denied
                ? 'The Docker socket exists but this identity may not use it. Add it to the "docker" group, or grant it access to the socket, and start a new session.'
                : 'The Docker daemon is not reachable. Start Docker and confirm this identity may use its socket.',
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Workspace configuration
    |--------------------------------------------------------------------------
    |
    | The workspace root is provisioned by the sysadmin. The Doctor reports what
    | it finds; it never creates or repairs the directory, because a path the
    | Factory silently invented is not the path the operator intended.
    |
    */

    private function checkWorkspace(): void
    {
        $root = (string) config('factory.workspace.root');
        $usable = false;

        if (! file_exists($root)) {
            $this->reportFail('Workspace root', sprintf(
                'The configured workspace root [%s] does not exist. Create it as the sysadmin and give it to the Factory identity; the Doctor never creates it.',
                $root,
            ));
        } elseif (! is_dir($root)) {
            $this->reportFail('Workspace root', sprintf('The configured workspace root [%s] is not a directory.', $root));
        } elseif (! is_writable($root)) {
            $this->reportFail('Workspace root', sprintf(
                'The workspace root [%s] is not writable by this identity. Check its owner and mode.',
                $root,
            ));
        } else {
            $usable = true;
            $this->reportPass('Workspace root', $root);
        }

        $this->checkWorkspaceCapacity($root, $usable);
    }

    /**
     * Report free space on the workspace filesystem.
     *
     * Informational: the Factory has no established capacity requirement, so a
     * number here never fails the run. Not being able to determine a number at
     * all is a different matter, and does.
     */
    private function checkWorkspaceCapacity(string $root, bool $usable): void
    {
        if (! $usable) {
            $this->reportNote('Workspace capacity', 'not measured');

            return;
        }

        $free = @disk_free_space($root);

        if ($free === false) {
            $this->reportFail('Workspace capacity', sprintf(
                'Available capacity could not be determined for [%s].',
                $root,
            ));

            return;
        }

        $this->reportNote('Workspace capacity', $this->bytes((float) $free).' available');
    }

    /*
    |--------------------------------------------------------------------------
    | Existing application dependencies
    |--------------------------------------------------------------------------
    |
    | Configuration checks, not service availability: a present API key says
    | nothing about whether the provider will answer, and the Doctor does not
    | call one to find out.
    |
    */

    private function checkApplicationDependencies(): void
    {
        $this->checkDatabase();
        $this->checkQueue();
        $this->checkQualificationTimeouts();
        $this->checkAiProvider();
    }

    private function checkDatabase(): void
    {
        $name = (string) config('database.default');

        try {
            $connection = DB::connection();
            $connection->select('select 1');
        } catch (Throwable $e) {
            $this->reportFail('Database connectivity', sprintf(
                'The [%s] connection could not be used: %s.',
                $name,
                class_basename($e),
            ));

            return;
        }

        $this->reportPass('Database connectivity', sprintf('%s (%s)', $name, $connection->getDriverName()));
    }

    /**
     * The queue must still be able to carry an internal handover.
     *
     * The requirement already lives in App\Queue\InternalQueue, which the
     * pipeline asserts before it writes anything; the Doctor asks it the same
     * question ahead of time rather than restating the rule.
     */
    private function checkQueue(): void
    {
        $name = (string) config('queue.default');

        try {
            $database = InternalQueue::assertTransactional(null);
        } catch (UnsupportedInternalQueueException $e) {
            $this->reportFail('Queue configuration', $e->getMessage());

            return;
        }

        $this->reportPass('Queue configuration', sprintf('%s on database [%s]', $name, $database));
    }

    /**
     * The timeout chain documented in config/factory.php, asserted in order.
     */
    private function checkQualificationTimeouts(): void
    {
        $provider = (int) config('factory.qualification.timeout');
        $job = (int) config('factory.qualification.job_timeout');
        $lease = (int) config('factory.qualification.lease');
        $retryAfter = (int) config('queue.connections.'.config('queue.default').'.retry_after');

        $ordered = $provider < $job && $job < $retryAfter && $retryAfter < $lease;

        if (! $ordered) {
            $this->reportFail('Qualification timeouts', sprintf(
                'The timeout chain is out of order: provider %ds < job %ds < queue retry-after %ds < claim lease %ds is required.',
                $provider,
                $job,
                $retryAfter,
                $lease,
            ));

            return;
        }

        $this->reportPass('Qualification timeouts', sprintf('%d < %d < %d < %d', $provider, $job, $retryAfter, $lease));
    }

    private function checkAiProvider(): void
    {
        $provider = (string) config('factory.qualification.provider');
        $configuration = config('ai.providers.'.$provider);

        if (! is_array($configuration)) {
            $this->reportFail('AI provider configuration', sprintf(
                'Qualification is configured to use AI provider [%s], which is not defined in "ai.providers".',
                $provider,
            ));

            return;
        }

        if (blank($configuration['key'] ?? null)) {
            $this->reportFail('AI provider configuration', sprintf(
                'No API key is configured for AI provider [%s]. Set its key in the environment of the Factory workers.',
                $provider,
            ));

            return;
        }

        $this->reportPass('AI provider configuration', $provider.', key present (not verified against the provider)');
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Run one external command under a bounded timeout.
     *
     * Nothing here throws: a missing executable, a failing command and a
     * command that never returns are all diagnostic outcomes, which is the
     * whole point of the Doctor.
     *
     * @return array{outcome: string, output: string}
     */
    private function diagnose(string $command): array
    {
        try {
            $result = Process::timeout($this->timeout())->run($command);
        } catch (ProcessTimedOutException) {
            return ['outcome' => self::TIMEOUT, 'output' => ''];
        } catch (Throwable) {
            return ['outcome' => self::MISSING, 'output' => ''];
        }

        $output = $result->output().$result->errorOutput();

        if ($result->successful()) {
            return ['outcome' => self::OK, 'output' => $output];
        }

        // A shell reports an unknown command as 127, and says so on stderr.
        $missing = $result->exitCode() === 127
            || preg_match('/(command )?not found|No such file or directory/i', $output) === 1;

        return ['outcome' => $missing ? self::MISSING : self::FAILED, 'output' => $output];
    }

    /**
     * Turn a failed execution into an actionable sentence.
     *
     * @param  array{outcome: string, output: string}  $result
     */
    private function explain(array $result, string $command, string $missing, ?string $failed = null): string
    {
        return match ($result['outcome']) {
            self::MISSING => $missing,
            self::TIMEOUT => sprintf('"%s" did not finish within %d seconds.', $command, $this->timeout()),
            default => $failed ?? sprintf('"%s" failed. Run it as this identity to see why.', $command),
        };
    }

    /** Seconds any single external command may take. */
    private function timeout(): int
    {
        return (int) config('factory.doctor.timeout');
    }

    /**
     * Extract a version number from command output.
     *
     * Only a strict version pattern is ever returned, so no part of a tool's
     * banner — and nothing a tool may print alongside it — can reach the
     * terminal through this path.
     */
    private function version(string $output): string
    {
        return preg_match('/\d+(?:\.\d+)+(?:[-+][0-9A-Za-z.]+)?/', $output, $matches) === 1
            ? $matches[0]
            : 'version unknown';
    }

    /**
     * Extract the GitHub account login from "gh auth status" output.
     *
     * A login is an identity, not a credential. Everything else that command
     * prints — token hints, scopes, protocols — is discarded.
     */
    private function account(string $output): ?string
    {
        return preg_match('/account ([A-Za-z0-9](?:[A-Za-z0-9-]{0,38}))/', $output, $matches) === 1
            ? $matches[1]
            : null;
    }

    /** Render a byte count the way an operator reads one. */
    private function bytes(float $bytes): string
    {
        foreach (['B', 'KiB', 'MiB', 'GiB', 'TiB'] as $unit) {
            if ($bytes < 1024 || $unit === 'TiB') {
                return sprintf($unit === 'B' ? '%.0f %s' : '%.1f %s', $bytes, $unit);
            }

            $bytes /= 1024;
        }

        return sprintf('%.1f TiB', $bytes);
    }

    private function reportPass(string $label, string $detail): void
    {
        $this->components->twoColumnDetail($label, $detail.' <fg=green;options=bold>PASS</>');
    }

    private function reportFail(string $label, string $explanation): void
    {
        $this->failed = true;

        $this->components->twoColumnDetail($label, '<fg=red;options=bold>FAIL</>');
        $this->components->bulletList([$explanation]);
    }

    /** An informational measurement, which never fails the run on its own. */
    private function reportNote(string $label, string $detail): void
    {
        $this->components->twoColumnDetail($label, $detail.' <fg=gray;options=bold>INFO</>');
    }
}
