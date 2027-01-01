<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\EngineeringInvocation;
use App\OpenCode\EngineeringOperation;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\InvocationOutcome;
use App\OpenCode\OpenCodeException;
use App\Workspaces\WorkspaceException;
use Illuminate\Console\Command;

/**
 * Perform one whole Factory-managed engineering invocation, durably recorded.
 *
 * The difference between this and `factory:opencode:prompt` is the record.
 * That command exists so the native boundary can be exercised by hand and
 * holds nothing; this one creates a durable invocation before anything
 * external happens, drives installation, configuration, the server, readiness,
 * the session, the prompt, supervision, interruption and verified shutdown in
 * that order, and records every outcome independently. An invocation performed
 * here can be accounted for afterwards; one performed there cannot.
 *
 * **It spends money only where an administrator said it may.** A simulated
 * provider is accepted as it is. A real one has to be named in
 * "factory.opencode.invocation.authorised_providers", and is refused otherwise
 * before anything is installed or started. Being authorised sets no limit: what
 * a run cost is estimated afterwards, and nothing stops it while it runs.
 *
 * The prompt is read from a file the operator names, because a prompt on a
 * command line is a prompt in the host process table. The agent, model and
 * variant are named explicitly and authorised against the administrator's own
 * document; no port, password, container ID, host path, provider, credential,
 * endpoint or timeout is accepted.
 *
 * It publishes nothing unless "--publish" says this one invocation may. That is
 * an operator's decision, and the instruction file has no part in it.
 *
 * It never changes the Factory Request's lifecycle status. It reports four
 * outcomes and folds none of them together: **an execution success does not
 * conceal an unsuccessful cleanup**, and the exit status says so.
 */
class RunEngineeringInvocation extends Command
{
    protected $signature = 'factory:opencode:invoke
        {request : The Factory Request identifier}
        {--agent= : The configured primary agent to invoke}
        {--model= : An authorised model, as "provider/model" or "provider/model#variant"}
        {--variant= : An authorised model variant, when it is not written into the model reference}
        {--session= : An existing native session to continue; one is created when omitted}
        {--file= : A file containing the engineering instruction}
        {--deadline= : The execution deadline in seconds, in place of the configured one}
        {--publish : Authorise this one invocation to push its workspace\'s branch and open a pull request}';

    protected $description = 'Perform and durably record one complete engineering invocation in a prepared workspace';

    public function handle(EngineeringOperation $operation, EngineeringInvocation $invocation): int
    {
        $id = (string) $this->argument('request');

        $request = FactoryRequest::query()->whereKey($id)->first();

        if ($request === null) {
            $this->components->error(sprintf('No Factory Request [%s] exists.', $id));

            return self::FAILURE;
        }

        $file = (string) $this->option('file');

        if ($file === '' || ! is_file($file) || ! is_readable($file)) {
            $this->components->error(sprintf(
                'No readable instruction file at [%s]. An engineering invocation submits an instruction, and it is '
                    .'read from a file because a prompt on a command line is a prompt in the host process table.',
                $file === '' ? 'none given' : $file,
            ));

            return self::FAILURE;
        }

        $prompt = (string) file_get_contents($file);

        try {
            $this->requireAuthorisedProvider($invocation->authorise(
                (string) $this->option('agent'),
                $this->optional('model'),
                $this->optional('variant'),
            ));
        } catch (OpenCodeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $deadline = $this->deadlineOption();

        $this->components->info(sprintf(
            'Performing one engineering invocation for request [%s]. A durable record is created before anything is '
                .'installed, started or submitted, and the execution deadline is %d s.',
            $id,
            $deadline ?? (int) config('factory.opencode.execution.deadline'),
        ));

        if ($this->option('publish')) {
            $this->components->warn(
                'This invocation is authorised to publish. The repository\'s own credential will be readable by every '
                    .'process the development user runs in that container, repository code included, until the server '
                    .'stops. OpenCode\'s policies do not change that: what the credential may do is decided by GitHub.'
            );
        }

        try {
            $outcome = $operation->invoke(
                $request,
                (string) $this->option('agent'),
                $prompt,
                $this->optional('model'),
                $this->optional('variant'),
                $this->optional('session'),
                $deadline === null ? null : $deadline * 1000,
                (bool) $this->option('publish'),
            );
        } catch (OpenCodeException|WorkspaceException $e) {
            $this->components->error(sprintf('No engineering invocation was begun for [%s]. %s', $id, $e->getMessage()));
            $this->components->twoColumnDetail('Request status', $request->status->value.' (unchanged)');

            return self::FAILURE;
        }

        return $this->report($outcome);
    }

    /**
     * Refuse a provider that is neither simulated nor authorised for real work.
     *
     * @throws OpenCodeException
     */
    private function requireAuthorisedProvider(EngineeringSelection $selection): void
    {
        /** @var array<int, string> $authorised */
        $authorised = (array) config('factory.opencode.invocation.authorised_providers');
        /** @var array<int, string> $simulated */
        $simulated = (array) config('factory.opencode.invocation.simulated_providers');

        if ($selection->authorisedForRealWork($authorised)) {
            $this->components->warn(sprintf(
                'The provider [%s] is a real one that the administrator has authorised. This invocation may cost '
                    .'money, and nothing limits how much.',
                $selection->provider,
            ));

            return;
        }

        if (! $selection->simulated($simulated)) {
            throw OpenCodeException::engineeringProviderNotAuthorised(
                $selection->provider,
                array_values($authorised),
                array_values($simulated),
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Reporting
    |--------------------------------------------------------------------------
    */

    /** Four outcomes, printed one after another, and none of them folded. */
    private function report(InvocationOutcome $outcome): int
    {
        $this->newLine();

        foreach ($outcome->describe() as $label => $value) {
            $this->components->twoColumnDetail(
                ucfirst(str_replace('_', ' ', (string) $label)),
                match (true) {
                    is_bool($value) => $value ? 'yes' : 'no',
                    default => (string) ($value ?? 'none'),
                },
            );
        }

        if ($outcome->submission !== null) {
            $this->newLine();
            $this->components->twoColumnDetail('Submission', $outcome->submission->summary());
        }

        if ($outcome->supervised !== null) {
            $this->components->twoColumnDetail('Execution', $outcome->supervised->execution->summary());
        }

        if ($outcome->supervised?->interruption !== null) {
            $this->components->twoColumnDetail('Interruption', $outcome->supervised->interruption->summary());
        }

        foreach ($outcome->notes as $note) {
            $this->components->twoColumnDetail('Not established', $note);
        }

        $this->newLine();

        if ($outcome->successful()) {
            $this->components->info(sprintf('Invoked: %s', $outcome->summary()));
        } else {
            $this->components->error(sprintf('Not a clean invocation: %s', $outcome->summary()));
        }

        $this->conclude($outcome);

        return $outcome->successful() ? self::SUCCESS : self::FAILURE;
    }

    /** The one thing an operator has to take away from all of it. */
    private function conclude(InvocationOutcome $outcome): void
    {
        if (! $outcome->recorded) {
            $this->components->error(
                'The durable record could NOT be completed: this invocation no longer holds its workspace, which '
                    .'means something else resolved or abandoned it while it was running. What is above is this '
                    .'process\'s account and the row is somebody else\'s.'
            );
        }

        if ($outcome->serverUnresolved) {
            $this->components->error(
                'This workspace still claims an OpenCode server that was NOT confirmed stopped, and one may yet appear '
                    .'in its container. No instruction was submitted, and nothing will start there until it is '
                    .'resolved: stop it with "factory:opencode:server <request> --stop", and then, if the workspace '
                    .'is held, release it with "factory:opencode:hold <request> --release".'
            );

            return;
        }

        if ($outcome->publication?->credentialUnaccountedFor() === true) {
            $this->components->error(sprintf(
                'The repository credential given to this invocation has to be replaced: %s. %s Issue a new one, store '
                    .'it with "factory:repository:credentials", revoke the old one on GitHub, and only then release '
                    .'the workspace with "factory:opencode:hold <request> --release". Nothing was deleted, revoked or '
                    .'released for you.',
                $outcome->publication->credentialSummary(),
                $outcome->credentialHold === null
                    ? 'The workspace could NOT be recorded as held, so nothing will refuse the next invocation in it.'
                    : 'The workspace is HELD against further engineering execution.',
            ));

            return;
        }

        if ($outcome->requiresAdministrativeResolution()) {
            $this->components->error(sprintf(
                'This workspace is now HELD against further engineering execution: %s Inspect that container — what '
                    .'is still running in it is the evidence — and then release the hold deliberately with '
                    .'"factory:opencode:hold <request> --release".',
                (string) $outcome->hold()?->refusal(),
            ));

            return;
        }

        if ($outcome->mayStillBeRunning()) {
            $this->components->warn(
                'Engineering execution was NOT established stopped, or the server was not confirmed gone. Stopping '
                    .'this command does not stop in-container work: the study demonstrated a server and its tool '
                    .'processes outliving every host-side client. The invocation is recorded as exactly that, and '
                    .'nothing was retried.'
            );

            return;
        }

        if ($outcome->supervised?->interrupted() === true) {
            $this->components->warn(
                'Interrupted work is not finished work and is not reported as any. Nothing was resumed, retried or '
                    .'redispatched, and nothing will be: a resubmitted instruction is an engineering agent doing the '
                    .'work twice, with real file changes no retry can take back. Whatever the agent had already '
                    .'written to the checkout is still there, and the invocation records exactly that.'
            );

            return;
        }

        if (! $outcome->submitted()) {
            $this->components->warn(
                'No instruction was established to have reached the runtime, so nothing is running because of this '
                    .'invocation. It was deliberately NOT resubmitted: the record names the message it would have '
                    .'been recorded under, and reading that session is how an operator establishes whether the '
                    .'runtime has it.'
            );

            return;
        }

        $this->components->warn(
            'Execution completion is not achievement. That the runtime finished executing the instruction says '
                .'nothing about whether the engineering objective was met, whether the change is correct or whether '
                .'anything passes: evaluating an objective is a strategy\'s responsibility and a later milestone\'s.'
        );
    }

    /** The execution deadline this run was given, when the operator named one. */
    private function deadlineOption(): ?int
    {
        $deadline = (string) $this->option('deadline');

        return $deadline === '' || (int) $deadline < 1 ? null : (int) $deadline;
    }

    /** One option, as a value or as nothing at all. */
    private function optional(string $name): ?string
    {
        $value = (string) $this->option($name);

        return $value === '' ? null : $value;
    }
}
