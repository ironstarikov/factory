<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\EngineeringInvocation;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\ExecutionOutcome;
use App\OpenCode\ExecutionSupervision;
use App\OpenCode\InterruptionOutcome;
use App\OpenCode\NativeSession;
use App\OpenCode\NativeSessions;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\PromptSubmission;
use App\OpenCode\RunningServer;
use App\OpenCode\RuntimeReadiness;
use App\OpenCode\ServerReadiness;
use App\OpenCode\SupervisedExecution;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Illuminate\Console\Command;
use Throwable;

/**
 * Create or continue a native OpenCode session in one prepared environment and,
 * optionally, submit one engineering prompt to it.
 *
 * Administrative and experimental: it exists so native sessions and prompt
 * submission can be exercised by hand against a real container, and it is the
 * minimum needed to do that. The Factory's own execution will call
 * EngineeringInvocation directly.
 *
 * **It owns a whole invocation, and it has to.** The server password is
 * generated when the server starts, lives in memory inside the connection
 * handle, and is gone when this process exits — so there is no "prompt the
 * server I started earlier" verb here and there could not be one. The session,
 * on the other hand, outlives all of it: OpenCode persists it in the
 * workspace's own data directory, so the id this command prints can be handed
 * back to a later run with `--session=` and the conversation continues, across
 * as many private servers as an operator cares to start.
 *
 * **It records nothing durably, and that is the difference between it and
 * `factory:opencode:invoke`.** That command creates a durable invocation
 * before anything external happens and records every outcome; this one holds
 * nothing, which is exactly what makes it the right tool for exercising the
 * native boundary by hand and the wrong one for performing work the Factory
 * has to account for.
 *
 * **It refuses to spend money.** A selection whose provider is not one of the
 * administrator's declared simulated providers is refused before a server is
 * even started: token accounting and cost reconciliation do not exist yet, and
 * an administrative command is not where unrestricted paid engineering
 * execution belongs in any case.
 *
 * The prompt is read from a file the operator names, because a prompt on a
 * command line is a prompt in the host process table. The agent, the model and
 * the variant are named explicitly and authorised against the administrator's
 * own document; no port, password, container ID, host path, provider,
 * credential, endpoint or timeout is accepted.
 *
 * It never changes the request's lifecycle status, and **it never reports
 * acceptance as completion**: a prompt the runtime took is a prompt the runtime
 * took. With `--await` it goes on to *observe* execution — the root session,
 * every descendant discovered recursively, outstanding background jobs and
 * anything waiting for a human — and reports that as a separate outcome,
 * produced by a separate component against separate native routes. Without it,
 * acceptance is where the command stops. Neither outcome says the engineering
 * objective was achieved, which is a question nothing in this milestone
 * answers.
 *
 * **With `--await` the work also has a deadline**, and reaching it stops the
 * work rather than merely stopping the watching. The execution outcome and the
 * interruption outcome are then printed one after the other and neither
 * overwrites the other: a run that was interrupted is never reported as a
 * successful completion, and the command's exit status says so. Nothing is
 * approved, answered, resumed, retried or redispatched, and where the
 * container's execution state could not be established the workspace is left
 * **held** — with the container, the checkout and the native session state
 * exactly as they were, because they are the evidence.
 */
class SubmitEngineeringPrompt extends Command
{
    protected $signature = 'factory:opencode:prompt
        {request : The Factory Request identifier}
        {--agent= : The configured primary agent to invoke}
        {--model= : An authorised model, as "provider/model" or "provider/model#variant"}
        {--variant= : An authorised model variant, when it is not written into the model reference}
        {--session= : An existing native session to continue; one is created when omitted}
        {--file= : A file containing the prompt text; nothing is submitted when omitted}
        {--await : Observe the accepted prompt through to a terminal, quiescent execution state}
        {--deadline= : The execution deadline in seconds, in place of the configured one}
        {--messages : Print the session\'s messages afterwards}
        {--keep : Leave the server running instead of stopping it}';

    protected $description = 'Create or continue a native OpenCode session in a prepared workspace and submit one engineering prompt';

    /**
     * Whether this run's own interruption already terminated the server.
     *
     * Stopping it again would report "the server could not be confirmed
     * stopped" about a server whose termination was confirmed inside the
     * container a moment earlier, which is a false alarm on the one path where
     * an operator most needs to believe the report.
     */
    private bool $serverAlreadyTerminated = false;

    public function handle(
        OpenCodeServer $server,
        RuntimeReadiness $readiness,
        EngineeringInvocation $invocation,
        ExecutionSupervision $supervision,
    ): int {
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

        $prompt = null;

        if ($this->option('file') !== null && (string) $this->option('file') !== '') {
            $file = (string) $this->option('file');

            if (! is_file($file) || ! is_readable($file)) {
                $this->components->error(sprintf('No readable prompt file at [%s].', $file));

                return self::FAILURE;
            }

            $prompt = (string) file_get_contents($file);
        }

        try {
            $selection = $invocation->authorise(
                (string) $this->option('agent'),
                $this->option('model') === null || (string) $this->option('model') === ''
                    ? null
                    : (string) $this->option('model'),
                $this->option('variant') === null || (string) $this->option('variant') === ''
                    ? null
                    : (string) $this->option('variant'),
            );

            $this->refuseUnlessSimulated($selection);
        } catch (OpenCodeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($selection->describe() as $label => $value) {
            $this->components->twoColumnDetail(ucfirst(str_replace('_', ' ', (string) $label)), (string) $value);
        }

        $running = null;

        try {
            $running = $server->start($prepared, $selection->agent);

            $this->components->info(sprintf(
                'Started a private OpenCode server for workspace [%s] at %s (container-local). Establishing '
                    .'engineering readiness before anything is submitted.',
                $running->workspaceId(),
                $running->url(),
            ));

            $verified = $readiness->verify($prepared, $running, $selection->agent);

            $this->components->twoColumnDetail('Readiness', $verified->state);

            if (! $verified->engineeringReady()) {
                $this->components->error(sprintf(
                    'This runtime is NOT ready for engineering work, so nothing was submitted: %s.',
                    (string) $verified->refusal(),
                ));

                return self::FAILURE;
            }

            return $prompt === null
                ? $this->reportSession($invocation, $prepared, $running, $selection, $request->getKey())
                : $this->reportSubmission($invocation, $supervision, $prepared, $running, $verified, $selection, $prompt, $request->getKey());
        } catch (OpenCodeException|WorkspaceException $e) {
            $this->components->error(sprintf('Could not invoke engineering work for [%s]. %s', $id, $e->getMessage()));
            $this->components->twoColumnDetail('Request status', $request->status->value.' (unchanged)');

            return self::FAILURE;
        } finally {
            if ($running !== null && ! $this->option('keep')) {
                $this->shutDown($server, $prepared, $running);
            }
        }
    }

    /**
     * Refuse any provider the administrator has not declared simulated.
     *
     * @throws OpenCodeException
     */
    private function refuseUnlessSimulated(EngineeringSelection $selection): void
    {
        /** @var array<int, string> $simulated */
        $simulated = (array) config('factory.opencode.invocation.simulated_providers');

        if (! $selection->simulated($simulated)) {
            throw OpenCodeException::engineeringNotSimulated($selection->provider, array_values($simulated));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Reporting
    |--------------------------------------------------------------------------
    */

    /**
     * Create or retrieve a session and report it, submitting nothing.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function reportSession(
        EngineeringInvocation $invocation,
        PreparedWorkspace $prepared,
        RunningServer $running,
        EngineeringSelection $selection,
        string $requestId,
    ): int {
        $session = $invocation->session(
            $prepared,
            $running,
            $selection,
            $this->sessionOption(),
            [NativeSessions::REQUEST_KEY => $requestId],
        );

        $this->describeSession($session);

        $this->components->info(sprintf(
            'No prompt file was given, so nothing was submitted. Session %s is persisted by the runtime in this '
                .'workspace\'s own data directory and survives this server: hand it back with --session=%s, with or '
                .'without a new private server, to continue it.',
            $session->id,
            $session->id,
        ));

        $this->showMessages($invocation, $prepared, $running, $session->id);

        return self::SUCCESS;
    }

    /**
     * Submit one prompt and report precisely what became of it.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function reportSubmission(
        EngineeringInvocation $invocation,
        ExecutionSupervision $supervision,
        PreparedWorkspace $prepared,
        RunningServer $running,
        ServerReadiness $verified,
        EngineeringSelection $selection,
        string $prompt,
        string $requestId,
    ): int {
        $supervised = null;

        $submission = $invocation->submit(
            $prepared,
            $running,
            $verified,
            $selection,
            $prompt,
            $this->sessionOption(),
            [NativeSessions::REQUEST_KEY => $requestId],
        );

        $this->newLine();

        foreach ($submission->describe() as $label => $value) {
            if ($label === 'selection') {
                continue;
            }

            $this->components->twoColumnDetail(
                ucfirst(str_replace('_', ' ', (string) $label)),
                is_bool($value) ? ($value ? 'yes' : 'no') : (string) ($value ?? 'none'),
            );
        }

        $this->newLine();

        if ($submission->accepted()) {
            $this->components->info(sprintf('Accepted: %s', $submission->summary()));

            if ($this->option('await')) {
                $supervised = $this->superviseExecution($supervision, $prepared, $running, $submission);
            } else {
                $this->components->warn(
                    'Acceptance is not completion. The native prompt route answers with the user message, and the '
                        .'study measured a root session reporting success three times over 870 ms while its '
                        .'descendants were still working. Nothing was waited for here: pass --await to observe the '
                        .'session tree through to a terminal, quiescent state.'
                );
            }
        } elseif ($submission->uncertain()) {
            $this->components->error(sprintf('Uncertain: %s', $submission->summary()));

            $this->components->warn(
                'It was deliberately NOT resubmitted. A retried POST against a session API is a duplicated '
                    .'instruction, which means an engineering agent doing the work twice — with real file changes and '
                    .'real tool calls that no retry can take back. Read the session\'s messages to establish whether '
                    .'the runtime has it.'
            );
        } else {
            $this->components->error(sprintf('Rejected: %s', $submission->summary()));
        }

        if ($submission->sessionId !== null) {
            $this->showMessages($invocation, $prepared, $running, $submission->sessionId);
        }

        // With --await the exit status is about the *execution*, not the
        // submission: a prompt that was accepted and then failed, blocked or
        // could not be observed to completion is not a successful run of this
        // command, and an operator scripting it should not have to parse prose
        // to find that out.
        return $submission->accepted() && ($supervised === null || $supervised->successful())
            ? self::SUCCESS
            : self::FAILURE;
    }

    /**
     * Observe an accepted prompt to its deadline, and stop it if the deadline
     * is what it reaches.
     *
     * Reported as two outcomes, never folded into one: the execution outcome
     * says what the runtime did with the instruction, and the interruption
     * outcome says what the Factory then did to the runtime. Different
     * components, different native routes, and different things to act on.
     *
     * Nothing here approves a permission, answers a form, retries, resumes or
     * redispatches anything.
     */
    private function superviseExecution(
        ExecutionSupervision $supervision,
        PreparedWorkspace $prepared,
        RunningServer $running,
        PromptSubmission $submission,
    ): ?SupervisedExecution {
        $deadline = $this->deadlineOption();

        $this->newLine();
        $this->components->info(sprintf(
            'Observing execution: the root session, every descendant discovered recursively, outstanding background '
                .'jobs and anything waiting for a human, until the whole tree is quiet across the settling window of '
                .'%d ms or the execution deadline of %d s passes. Reaching the deadline begins a bounded '
                .'interruption of the whole tree, descendants first.',
            (int) config('factory.opencode.completion.settling'),
            $deadline ?? (int) config('factory.opencode.execution.deadline'),
        ));

        try {
            $supervised = $supervision->execute(
                $prepared,
                $running,
                $submission,
                $deadline === null ? null : $deadline * 1000,
            );
        } catch (OpenCodeException|WorkspaceException $e) {
            $this->components->error(sprintf('Execution could not be observed: %s', $e->getMessage()));

            return null;
        }

        $this->reportOutcome($supervised->execution);

        if ($supervised->interrupted()) {
            $this->serverAlreadyTerminated = $supervised->interruption?->shutdown !== null;

            $this->reportInterruption($supervised);
        }

        foreach ($supervised->notes as $note) {
            $this->components->twoColumnDetail('Not established', $note);
        }

        $this->newLine();

        $this->concludeExecution($supervised);

        return $supervised;
    }

    /** What the runtime did with the prompt. */
    private function reportOutcome(ExecutionOutcome $outcome): void
    {
        $this->newLine();

        foreach ($outcome->describe() as $label => $value) {
            // The lists are printed one per line below, where they are legible.
            if (in_array($label, ['blocked_on', 'outstanding_jobs', 'failures', 'notes'], true)) {
                continue;
            }

            $this->components->twoColumnDetail(
                ucfirst(str_replace('_', ' ', (string) $label)),
                match (true) {
                    is_bool($value) => $value ? 'yes' : 'no',
                    is_array($value) => $value === [] ? 'none' : implode(', ', array_map('strval', $value)),
                    default => (string) ($value ?? 'none'),
                },
            );
        }

        foreach ($outcome->failures as $failure) {
            $this->components->twoColumnDetail('Execution failure', $failure);
        }

        foreach ($outcome->blockedOn as $pending) {
            $this->components->twoColumnDetail('Waiting for a human', $pending->summary());
        }

        foreach ($outcome->notes as $note) {
            $this->components->twoColumnDetail('Not established', $note);
        }

        $this->newLine();

        match (true) {
            $outcome->successful() => $this->components->info(sprintf('Completed: %s', $outcome->summary())),
            $outcome->state === ExecutionOutcome::FAILED => $this->components->error(
                sprintf('Completed with failures: %s', $outcome->summary()),
            ),
            $outcome->blocked() => $this->components->error(sprintf('Blocked: %s', $outcome->summary())),
            $outcome->timedOut() => $this->components->error(sprintf('Timed out: %s', $outcome->summary())),
            default => $this->components->error(sprintf('Uncertain: %s', $outcome->summary())),
        };
    }

    /** What the Factory then did to the runtime, and what that established. */
    private function reportInterruption(SupervisedExecution $supervised): void
    {
        $interruption = $supervised->interruption;

        if ($interruption === null) {
            return;
        }

        $this->newLine();
        $this->components->warn(sprintf('Interrupting, because %s.', rtrim((string) $supervised->interruptedBecause, '. ')));
        $this->newLine();

        foreach ($interruption->describe() as $label => $value) {
            if (in_array($label, ['interrupts', 'blocked_on', 'outstanding_jobs', 'server_shutdown', 'notes'], true)) {
                continue;
            }

            $this->components->twoColumnDetail(
                ucfirst(str_replace('_', ' ', (string) $label)),
                match (true) {
                    is_bool($value) => $value ? 'yes' : 'no',
                    is_array($value) => $value === [] ? 'none' : implode(', ', array_map('strval', $value)),
                    default => (string) ($value ?? 'none'),
                },
            );
        }

        foreach ($interruption->interrupts as $interrupt) {
            $this->components->twoColumnDetail(
                sprintf('Interrupted (depth %d)', $interrupt->depth),
                $interrupt->summary(),
            );
        }

        foreach ($interruption->blockedOn as $pending) {
            $this->components->twoColumnDetail('Left unanswered', $pending->summary());
        }

        foreach ($interruption->notes as $note) {
            $this->components->twoColumnDetail('Not established', $note);
        }

        $this->newLine();

        match ($interruption->state) {
            InterruptionOutcome::QUIET,
            InterruptionOutcome::INTERRUPTED => $this->components->info(sprintf('Interrupted: %s', $interruption->summary())),
            InterruptionOutcome::TERMINATED => $this->components->warn(sprintf('Terminated: %s', $interruption->summary())),
            default => $this->components->error(sprintf('Uncertain: %s', $interruption->summary())),
        };
    }

    /** The one thing an operator has to take away from all of it. */
    private function concludeExecution(SupervisedExecution $supervised): void
    {
        if ($supervised->requiresAdministrativeResolution()) {
            $this->components->error(sprintf(
                'This workspace is now HELD against further engineering execution: %s Inspect that container — what '
                    .'is still running in it is the evidence — and then release the hold deliberately with '
                    .'"factory:opencode:hold <request> --release".',
                (string) $supervised->hold()?->refusal(),
            ));

            return;
        }

        if ($supervised->mayStillBeRunning()) {
            $this->components->warn(
                'Engineering execution was NOT established stopped. Stopping this command does not stop in-container '
                    .'work: the study demonstrated a server and its tool processes outliving every host-side client. '
                    .'Stopping the server below terminates the process performing the work; the session, its messages '
                    .'and everything already written to the checkout remain.'
            );

            return;
        }

        if ($supervised->interrupted()) {
            $this->components->warn(
                'Interrupted work is not finished work and is not reported as any. Nothing was resumed, retried or '
                    .'redispatched, and nothing will be: a resubmitted instruction is an engineering agent doing the '
                    .'work twice, with real file changes no retry can take back. Whatever the agent had already '
                    .'written to the checkout is still there.'
            );

            return;
        }

        $this->components->warn(
            'Execution completion is not achievement. That the runtime finished executing the prompt says nothing '
                .'about whether the engineering objective was met, whether the change is correct or whether anything '
                .'passes: evaluating an objective is a strategy\'s responsibility and a later milestone\'s.'
        );
    }

    /** The execution deadline this run was given, when the operator named one. */
    private function deadlineOption(): ?int
    {
        $deadline = (string) $this->option('deadline');

        return $deadline === '' || (int) $deadline < 1 ? null : (int) $deadline;
    }

    /** The session's own facts, as the runtime reports them. */
    private function describeSession(NativeSession $session): void
    {
        $this->newLine();

        foreach ($session->describe() as $label => $value) {
            $this->components->twoColumnDetail(
                ucfirst(str_replace('_', ' ', (string) $label)),
                (string) $value,
            );
        }
    }

    /**
     * The session's messages, when the operator asked for them.
     *
     * A failure here is reported and never allowed to replace the submission
     * outcome: whether the prompt was accepted is established, and being
     * unable to list the conversation afterwards does not unestablish it.
     */
    private function showMessages(
        EngineeringInvocation $invocation,
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $sessionId,
    ): void {
        if (! $this->option('messages')) {
            return;
        }

        $this->newLine();

        try {
            $messages = $invocation->messages($prepared, $running, $sessionId);
        } catch (OpenCodeException|WorkspaceException $e) {
            $this->components->warn(sprintf('The session\'s messages could not be listed: %s', $e->getMessage()));

            return;
        }

        if ($messages === []) {
            $this->components->twoColumnDetail('Messages', 'none yet');

            return;
        }

        foreach ($messages as $message) {
            $this->components->twoColumnDetail(
                sprintf('%s %s', $message->type, $message->model === null ? '' : '('.$message->model.')'),
                $message->summary(),
            );
        }
    }

    private function sessionOption(): ?string
    {
        $session = (string) $this->option('session');

        return $session === '' ? null : $session;
    }

    /**
     * Stop the server this command started.
     *
     * Handed the connection, so a handle belonging to any other server is
     * refused rather than honoured. A failure here is reported and never
     * allowed to replace the submission outcome itself.
     *
     * Stopping the server does not stop the engineering work in the sense an
     * operator might hope: it terminates the process that was performing it.
     * The session, its messages and everything written to the checkout remain,
     * because they are the runtime's and the repository's.
     */
    private function shutDown(OpenCodeServer $server, PreparedWorkspace $prepared, RunningServer $running): void
    {
        if ($this->serverAlreadyTerminated) {
            $this->newLine();
            $this->components->info(
                'The server was already terminated by this run\'s own interruption, and its death was verified '
                    .'inside the container then. Nothing further was signalled.'
            );

            return;
        }

        try {
            $shutdown = $server->stop($prepared, $running->connection);

            $this->newLine();
            $this->components->info(sprintf(
                'The server (process %s) is confirmed stopped. Native session state, the data directory, the '
                    .'configuration and the container are untouched, so any session created here can be continued by '
                    .'a later server in this workspace.',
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
