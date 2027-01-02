<?php

namespace App\OpenCode;

/**
 * What one whole engineering invocation did, reported without folding.
 *
 * Four independent accounts, side by side and none of them derived from
 * another: what became of the **submission**, what the runtime did with it in
 * **execution**, what the Factory then did to the runtime in **interruption**,
 * and whether the server was confirmed **stopped** afterwards. Every one of
 * them is produced by a different component against different native routes,
 * and the single most important property of this object is that it refuses to
 * reduce them to one verdict.
 *
 * ## An execution success must not conceal an unsuccessful cleanup
 *
 * That is the rule {@see self::successful()} exists to enforce, and it is not
 * a theoretical concern. An invocation whose prompt completed, whose tree went
 * quiet and whose server could not then be confirmed dead has done the
 * engineering work *and* left a process running in a container with the
 * engineering credentials in its environment. Reporting that as success
 * because the interesting half went well is how the uninteresting half stops
 * being looked at.
 *
 * So success here means all of: the prompt was accepted, execution completed
 * without failures, nothing was interrupted, the server is confirmed stopped,
 * and the workspace was not left held. Anything else is reported as what it
 * is.
 *
 * ## It says nothing about achievement
 *
 * A completed invocation is one the runtime finished executing. Whether the
 * engineering objective was met, whether the change is correct and whether
 * anything passes are questions for a strategy and for the milestone that
 * evaluates objectives. Nothing here attempts any of them.
 */
final readonly class InvocationOutcome
{
    public function __construct(
        /** The durable invocation record this is the outcome of. */
        public string $invocationId,
        public string $factoryRequestId,
        public string $workspaceId,
        /** The durable state the record was left in. */
        public string $state,
        /** The selection it was authorised under. */
        public ?EngineeringSelection $selection = null,
        /** The native message identifier minted before anything was submitted. */
        public ?string $messageId = null,
        /** The readiness verification, when one was reached. */
        public ?ServerReadiness $readiness = null,
        /** What became of the prompt, when one was submitted. */
        public ?PromptSubmission $submission = null,
        /** What the runtime did with it, and what the Factory did to the runtime. */
        public ?SupervisedExecution $supervised = null,
        /** Whether the private server was confirmed stopped. */
        public ?ServerShutdown $shutdown = null,
        /**
         * Whether a private server was ever started for this invocation.
         *
         * An invocation refused before a server existed has nothing to stop,
         * and must not be reported as one whose cleanup failed: the two look
         * identical from the shutdown outcome alone, and only one of them
         * leaves a process in a container.
         */
        public bool $serverStarted = false,
        /**
         * Whether the workspace was left claiming a server that never came
         * back as a running one.
         *
         * A launch that was not seen to finish is not the same as no launch,
         * and the absence of a handle on it is not its shutdown.
         */
        public bool $serverUnresolved = false,
        /**
         * How much of the native event stream was collected, when any was.
         *
         * About the evidence and not about the work, which is why nothing
         * below reads it except to report it.
         */
        public ?CollectionOutcome $collection = null,
        /**
         * How far that was reconciled with what the runtime persisted, when a
         * prompt may have reached it. About the evidence too.
         */
        public ?ReconciliationOutcome $reconciliation = null,
        /**
         * What an invocation authorised to publish published.
         *
         * Null when it was not authorised, or never reached a server that
         * could have. Publishing nothing is not a failure. Leaving the
         * credential behind, or not knowing whether it was, needs a human.
         */
        public ?Publication $publication = null,
        /** The hold placed because of that credential, when one was. */
        public ?ExecutionHold $credentialHold = null,
        /**
         * What the agent reported about its work, when it was asked to and
         * the execution ended by itself. A claim, and no part of whether the
         * invocation went well.
         */
        public ?InvocationConclusion $conclusion = null,
        /** The named failure that ended the invocation early, when one did. */
        public ?string $failure = null,
        /** One sentence about it, written by the Factory. */
        public ?string $reason = null,
        /** Everything that could not be established, verbatim. @var array<int, string> */
        public array $notes = [],
        /** Whether every outcome above was durably recorded. */
        public bool $recorded = false,
        public int $elapsedMs = 0,
    ) {}

    /** Whether the runtime took the prompt. */
    public function submitted(): bool
    {
        return $this->submission?->accepted() === true;
    }

    /**
     * Whether this invocation went well, in every part.
     *
     * Deliberately conjunctive. See the class docblock: a clean execution with
     * an unconfirmed shutdown is not a successful invocation, and this is the
     * method that refuses to say it is.
     */
    public function successful(): bool
    {
        return $this->submitted()
            && $this->supervised?->successful() === true
            && $this->cleanlyStopped()
            && ! $this->requiresAdministrativeResolution();
    }

    /**
     * Whether the private server this invocation started is confirmed gone.
     *
     * An invocation that never started one answers true, because there is
     * nothing of this invocation's running anywhere. An interruption that
     * escalated to verified termination also counts: the server's death was
     * confirmed inside the container then, and signalling it again would
     * produce a false alarm about a process that is already dead. Everything
     * else needs this invocation's own shutdown to say so.
     */
    public function cleanlyStopped(): bool
    {
        if ($this->serverUnresolved) {
            return false;
        }

        if (! $this->serverStarted) {
            return true;
        }

        if ($this->supervised?->interruption?->confirmedTermination() === true) {
            return true;
        }

        return $this->shutdown !== null
            && ($this->shutdown->terminatedGracefully || $this->shutdown->forced || $this->shutdown->alreadyStopped);
    }

    /** Whether anything may still be executing in the container. */
    public function mayStillBeRunning(): bool
    {
        return $this->supervised?->mayStillBeRunning() === true || ! $this->cleanlyStopped();
    }

    /** Whether a human has to look at the container before anything else runs in it. */
    public function requiresAdministrativeResolution(): bool
    {
        return $this->serverUnresolved
            || $this->supervised?->requiresAdministrativeResolution() === true
            || $this->publication?->credentialUnaccountedFor() === true;
    }

    /** The hold this invocation left on the workspace, when it left one. */
    public function hold(): ?ExecutionHold
    {
        return $this->credentialHold ?? $this->supervised?->hold();
    }

    /** What this invocation amounts to, in one sentence an operator can act on. */
    public function summary(): string
    {
        if ($this->failure !== null && $this->submission === null) {
            return sprintf(
                'engineering invocation %s did not reach a submission: %s. It is durably recorded as having stopped '
                    .'there, and nothing was retried.',
                $this->invocationId,
                (string) $this->reason,
            );
        }

        if (! $this->submitted()) {
            return sprintf(
                'engineering invocation %s submitted no prompt the runtime was established to have taken: %s',
                $this->invocationId,
                (string) $this->submission?->summary(),
            );
        }

        if ($this->supervised === null) {
            return sprintf(
                'engineering invocation %s submitted its prompt and its execution was not observed. Acceptance is '
                    .'not completion, and nothing here establishes that the work finished or stopped.',
                $this->invocationId,
            );
        }

        return sprintf(
            'engineering invocation %s: %s The server %s.',
            $this->invocationId,
            rtrim($this->supervised->summary(), ' '),
            $this->cleanlyStopped()
                ? 'is confirmed stopped'
                : 'was NOT confirmed stopped, which an execution outcome does not and cannot cover',
        );
    }

    /**
     * What an operator may be shown. The prompt text is never here.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'invocation_id' => $this->invocationId,
            'factory_request_id' => $this->factoryRequestId,
            'workspace_id' => $this->workspaceId,
            'state' => $this->state,
            'message_id' => $this->messageId ?? 'none minted',
            'readiness' => $this->readiness?->state ?? 'not reached',
            'submission' => $this->submission?->outcome ?? 'none',
            'execution' => $this->supervised?->execution->state ?? 'not observed',
            'interruption' => $this->supervised?->interruption?->state ?? 'none',
            'server_started' => $this->serverStarted,
            'server_stopped' => $this->cleanlyStopped(),
            'event_collection' => $this->collection?->summary() ?? 'not begun',
            'evidence_reconciliation' => $this->reconciliation?->summary() ?? 'not begun',
            'publication' => $this->publication?->summary() ?? 'none',
            'credential_residue' => $this->publication?->credentialSummary() ?? 'not searched for',
            'workspace_held' => $this->requiresAdministrativeResolution(),
            'durably_recorded' => $this->recorded,
            'failure' => $this->failure,
            'successful' => $this->successful(),
            'elapsed_ms' => $this->elapsedMs,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
