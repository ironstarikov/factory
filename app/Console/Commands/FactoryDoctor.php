<?php

namespace App\Console\Commands;

use App\Enums\FeatureDelivery;
use App\Enums\QualificationStrategy;
use App\Execution\ExecutionTimeouts;
use App\Execution\ImplementFeaturePolicy;
use App\Execution\StrategyConstraints;
use App\Execution\StrategyExecutionRefused;
use App\OpenCode\DistributionTarget;
use App\OpenCode\EngineeringInvocation;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeRelease;
use App\OpenCode\ProviderAuthorisation;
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
 *   strict pattern ever reaches the terminal; an explanation is derived from
 *   how a command failed, not from what it said. Tools print token hints when
 *   they fail, and a diagnostic command is exactly the kind of output an
 *   operator pastes into an issue.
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
        $this->checkEngineeringRuntime();
        $this->checkApplicationDependencies();

        $this->newLine();

        if ($this->failed) {
            $this->components->error('Host is not ready. Resolve the failures above and run the Doctor again.');

            return self::FAILURE;
        }

        $this->components->info(
            'Basic host readiness confirmed. Repository access is a per-repository credential '
                .'("php artisan factory:repository:list"), and repository compatibility is verified during onboarding.'
        );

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
    | GitHub authentication is deliberately absent. The Factory authenticates
    | per repository, with the credential registered for that repository and
    | supplied to each subprocess through its own environment, so a globally
    | authenticated GitHub CLI identity is neither required nor used. Asking
    | the registry about its repositories is not the Doctor's business either:
    | this command diagnoses a host, makes no network call on a repository's
    | behalf, and never touches a stored credential.
    |
    */

    private function checkOperationalAccess(): void
    {
        $this->checkDockerDaemon();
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
    | The engineering runtime
    |--------------------------------------------------------------------------
    |
    | Configuration only, and read-only like everything else here. The Doctor
    | establishes that the approved OpenCode release is configured coherently
    | and that the Factory could write its artifact cache; it does **not**
    | download a 268 MB executable, install one into a container, or ask
    | whether any particular workspace has one. An engineering runtime that is
    | not installed anywhere is a normal state of a host that has not needed one
    | yet, and it never stops administrative workspace management from working.
    |
    */

    private function checkEngineeringRuntime(): void
    {
        try {
            $release = OpenCodeRelease::approved();
        } catch (OpenCodeException $e) {
            $this->reportFail('OpenCode release', $e->getMessage());
            $this->reportNote('OpenCode artifact cache', 'not checked');

            return;
        }

        $targets = $release->targets();

        foreach ($targets as $name) {
            try {
                // Reading each approved artifact is what validates its asset
                // name, its digest and its distribution source. Nothing is
                // requested over the network.
                $release->artifactFor(DistributionTarget::parse($name));
            } catch (OpenCodeException $e) {
                $this->reportFail('OpenCode release', $e->getMessage());
                $this->reportNote('OpenCode artifact cache', 'not checked');

                return;
            }
        }

        $this->reportPass('OpenCode release', sprintf(
            'v%s, %d approved %s (%s)',
            $release->version,
            count($targets),
            count($targets) === 1 ? 'artifact' : 'artifacts',
            implode(', ', $targets),
        ));

        $this->checkOpenCodeCache();
        $this->checkOpenCodeConfiguration();
    }

    /**
     * Whether the Factory could hold a verified artifact on this host.
     *
     * The cache is the Factory's own directory under its storage path, and it
     * is created by the first fetch rather than here: the Doctor writes
     * nothing. So a cache that does not exist yet is reported through whether
     * its parent could be written to, which is the question an operator can
     * act on before anything has ever been downloaded.
     */
    private function checkOpenCodeCache(): void
    {
        $cache = rtrim((string) config('factory.opencode.cache'), DIRECTORY_SEPARATOR);

        if (! str_starts_with($cache, DIRECTORY_SEPARATOR)) {
            $this->reportFail('OpenCode artifact cache', sprintf(
                'The configured artifact cache [%s] is not an absolute path. Set FACTORY_OPENCODE_CACHE to one.',
                $cache,
            ));

            return;
        }

        // The cache is created with its intermediate directories, so what
        // decides whether it can be is the nearest ancestor that exists.
        $ancestor = $cache;

        while (! file_exists($ancestor) && dirname($ancestor) !== $ancestor) {
            $ancestor = dirname($ancestor);
        }

        if (! is_dir($cache) && ! is_writable($ancestor)) {
            $this->reportFail('OpenCode artifact cache', sprintf(
                'The artifact cache [%s] does not exist and [%s] is not writable by this identity, so the Factory '
                    .'cannot create it.',
                $cache,
                $ancestor,
            ));

            return;
        }

        if (is_dir($cache) && ! is_writable($cache)) {
            $this->reportFail('OpenCode artifact cache', sprintf(
                'The artifact cache [%s] is not writable by this identity. Check its owner and mode.',
                $cache,
            ));

            return;
        }

        $this->reportPass('OpenCode artifact cache', $cache);

        // One OpenCode executable is about 268 MB, and the cache holds one per
        // approved release and distribution target. Informational: a number
        // here never fails the run.
        $free = @disk_free_space(is_dir($cache) ? $cache : $ancestor);

        $this->reportNote('OpenCode cache capacity', $free === false
            ? 'not measured'
            : $this->bytes((float) $free).' available (about 270 MiB per artifact)');
    }

    /**
     * Whether the administrator-owned native configuration is there and says
     * what the Factory requires it to say.
     *
     * Mechanical only, and labelled as such: the document is read, validated
     * against the Factory's mandatory policies, provider and model references
     * and credential rules, and fingerprinted. Nothing is installed into any
     * container, no OpenCode is started and no provider is contacted — so this
     * never establishes that OpenCode *resolves* that configuration the way
     * the document reads.
     *
     * Credentials are reported by presence and never by value, and a missing
     * optional provider key is informational: a provider nobody has selected
     * needs no credential, and ordinary workspace administration does not
     * depend on any of them.
     */
    private function checkOpenCodeConfiguration(): void
    {
        $service = app(OpenCodeConfiguration::class);

        foreach (['system_path' => $service->systemPath(), 'state_path' => $service->statePath()] as $setting => $path) {
            if (! str_starts_with($path, '/') || str_contains($path, '..')) {
                $this->reportFail('OpenCode configuration', sprintf(
                    'The configured "factory.opencode.configuration.%s" [%s] is not an absolute container path.',
                    $setting,
                    $path,
                ));

                return;
            }
        }

        try {
            $configuration = $service->approved();
            $credentials = $service->credentialsFor(configuration: $configuration);
        } catch (OpenCodeException $e) {
            $this->reportFail('OpenCode configuration', $e->getMessage());
            $this->reportNote('OpenCode engineering credentials', 'not checked');

            return;
        }

        $this->reportPass('OpenCode configuration', sprintf(
            '%s, %d provider%s, %d agents, %d policies',
            $service->configurationPath(),
            count($configuration->providerIds()),
            count($configuration->providerIds()) === 1 ? '' : 's',
            count($configuration->agentIds()),
            $configuration->policies()->count(),
        ));

        $this->reportNote('OpenCode configuration fingerprint', $service->fingerprintOf($configuration));

        $this->reportNote('OpenCode system configuration', sprintf(
            '%s, installed per workspace (not checked here)',
            $service->systemPath(),
        ));

        // Names and presence. Never a value, never a fragment of one, and an
        // absent key is never a failed check.
        $described = $credentials->describe();

        $this->reportNote('OpenCode engineering credentials', $described === []
            ? 'none required by this configuration'
            : implode(', ', array_map(
                fn (string $name, string $presence) => $name.' '.$presence,
                array_keys($described),
                array_values($described),
            )));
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
        $this->checkExecutionTimeouts();
        $this->checkStrategyConstraints();
        $this->checkFeatureDelivery();
        $this->reportProviderAuthorisation();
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

    /**
     * The execution job's own place in that chain.
     *
     * The job contains workspace preparation and then the strategy, so its
     * timeout has to cover both, and the queue has to wait longer than that. A
     * job killed partway leaves containers and engineering work behind; one
     * redelivered while it is running is work nobody can account for.
     *
     * The figures are {@see ExecutionTimeouts}'s, which is also what refuses to
     * execute a strategy they do not fit. Here they are those of whichever
     * strategy may take the longest, implemented or not. Nothing is provisioned
     * and no queue job is consumed to find out.
     */
    private function checkExecutionTimeouts(): void
    {
        try {
            $timeouts = ExecutionTimeouts::longest();
        } catch (StrategyExecutionRefused) {
            $this->reportNote('Execution timeouts', 'not checked, because the strategy constraints are not usable');

            return;
        }

        $problem = $timeouts->problem();

        if ($problem !== null) {
            $this->reportFail('Execution timeouts', $problem.'.');

            return;
        }

        $this->reportPass('Execution timeouts', sprintf(
            'preparation %d + strategy %d + overrun %d + margin %d = %d <= job %d < retry-after %d',
            $timeouts->preparation, $timeouts->strategy, $timeouts->overrun, $timeouts->margin, $timeouts->required(),
            $timeouts->job, $timeouts->retryAfter,
        ));
    }

    /**
     * That every strategy has limits it could be executed under.
     *
     * An execution refuses an unusable one before it begins. This is where an
     * administrator who mistyped it finds out first.
     */
    private function checkStrategyConstraints(): void
    {
        $tooShort = [];

        try {
            foreach (QualificationStrategy::cases() as $strategy) {
                $allowance = StrategyConstraints::for($strategy->value)->maximumDuration;

                if ($allowance * 1000 < ExecutionTimeouts::invocationMs(publish: false)) {
                    $tooShort[] = $strategy->value;
                }
            }
        } catch (StrategyExecutionRefused $refusal) {
            $this->reportFail('Strategy constraints', $refusal->getMessage());

            return;
        }

        $this->reportPass('Strategy constraints', sprintf('usable for all %d strategies', count(QualificationStrategy::cases())));

        // Legitimate for a strategy that involves no agent, so not a failure.
        if ($tooShort !== []) {
            $this->reportNote('Strategies with too little time for any engineering invocation', implode(', ', $tooShort));
        }
    }

    /**
     * That what the administrator asks of ImplementFeature can be done.
     *
     * Switched off is the ordinary state of a host and not a problem.
     */
    private function checkFeatureDelivery(): void
    {
        try {
            $policy = ImplementFeaturePolicy::configured();
            $invocations = StrategyConstraints::for(QualificationStrategy::ImplementFeature->value)->maximumInvocations;
        } catch (StrategyExecutionRefused $refusal) {
            $this->reportFail('ImplementFeature', $refusal->getMessage());

            return;
        }

        if ($policy->delivery === FeatureDelivery::Disabled) {
            $this->reportNote('ImplementFeature', 'disabled, so its requests stop at "prepared"');

            return;
        }

        if ($invocations < $policy->ordinaryInvocations()) {
            $this->reportFail('ImplementFeature', sprintf(
                'The [%s] mode takes at least %d invocations, and an execution may make %d.',
                $policy->delivery->value, $policy->ordinaryInvocations(), $invocations,
            ));

            return;
        }

        $this->reportPass('ImplementFeature', sprintf(
            '%s, with at most %d corrections', $policy->delivery->value, $policy->maximumCorrections,
        ));
    }

    /**
     * Which agents could be invoked, by what the administrator lets be paid.
     *
     * Informational: a host that authorises no real provider is an ordinary one.
     */
    private function reportProviderAuthorisation(): void
    {
        try {
            $agents = app(OpenCodeConfiguration::class)->approved()->agentIdsInMode('primary');
        } catch (OpenCodeException) {
            // Already a failed check of its own.
            return;
        }

        foreach ($agents as $agent) {
            try {
                $real = app(ProviderAuthorisation::class)->require(app(EngineeringInvocation::class)->authorise($agent));
                $standing = $real === [] ? 'simulated providers only' : 'may spend with '.implode(', ', $real);
            } catch (OpenCodeException $e) {
                $standing = 'refused ('.$e->type.')';
            }

            $this->reportNote(sprintf('Engineering agent [%s]', $agent), $standing);
        }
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
                'No API key is configured for AI provider [%s]. Set FACTORY_QUALIFICATION_API_KEY in the environment of the '
                    .'Factory workers.',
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
