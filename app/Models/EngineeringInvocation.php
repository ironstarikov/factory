<?php

namespace App\Models;

use App\Enums\EngineeringInvocationState;
use App\Enums\FactoryRequestStatus;
use App\OpenCode\CollectionOutcome;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\InvocationOutcome;
use App\OpenCode\InvocationSnapshot;
use App\OpenCode\OpenCodeException;
use App\OpenCode\PromptSubmission;
use App\OpenCode\Publication;
use App\OpenCode\ReconciliationOutcome;
use App\OpenCode\RunningServer;
use App\OpenCode\RuntimeConfiguration;
use App\OpenCode\ServerReadiness;
use App\OpenCode\ServerShutdown;
use App\OpenCode\SupervisedExecution;
use App\Workspaces\PreparedWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;

/**
 * One engineering invocation the Factory performed, durably.
 *
 * Not to be confused with {@see \App\OpenCode\EngineeringInvocation}, which is
 * the component that submits one prompt to one native session. That one is a
 * boundary and holds nothing; this one is the account of what crossing it did,
 * and is the only part of an invocation that outlives the process performing
 * it.
 *
 * ## What it is for
 *
 * Three questions, none of which could be answered before it existed.
 *
 * **What was asked, and of what.** The instruction verbatim, the authorised
 * selection decomposed into agent, provider, model and variant, the exact
 * runtime version and executable digest it ran against, and the digest and
 * fingerprint of the configuration that was installed. A later milestone
 * reconciling what an invocation cost needs every one of those, and none of
 * them can be recovered from a container that has been released.
 *
 * **Whether it is finished.** An invocation is finished when it says so — not
 * when the Factory process that was running it disappears. The two are
 * distinguishable here and deliberately: a record left in a non-terminal state
 * whose owning host process is gone is an interrupted Factory, and is reported
 * as one rather than quietly treated as a failure or quietly resumed.
 *
 * **Whether anything was left running.** Submission, execution, interruption
 * and shutdown are four independent outcomes in four columns. A successful
 * execution with an unconfirmed shutdown is both of those things at once, and
 * nothing here lets the first hide the second.
 *
 * ## What it is not
 *
 * It is not a queue, a state machine or a scheduler. Nothing reads a state and
 * decides what to do next; every write is made by the step that reached it.
 * Nothing resumes, retries or redispatches an invocation from this table —
 * the only way out of an interrupted one is {@see self::abandon()}, which is a
 * human saying they have looked at the container.
 *
 * It holds no credential. The configuration snapshot is assembled from an
 * allowlist in {@see InvocationSnapshot}, so there is nothing in
 * it to redact rather than a redaction to trust.
 *
 * ## How it is written
 *
 * Every durable write is a conditional UPDATE guarded by two things: the
 * invocation's own key, and its still holding `active_workspace_id`. That
 * column is both the one-invocation-per-workspace lock and the ownership
 * token — an invocation that has been resolved, failed or abandoned by
 * somebody else cannot have anything written to it afterwards, including by
 * the process that created it.
 */
class EngineeringInvocation extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'state' => EngineeringInvocationState::class,
            'explicit_model' => 'boolean',
            'continued_session' => 'boolean',
            'prompt_bytes' => 'integer',
            'session_anchor' => 'integer',
            'descendant_session_ids' => 'array',
            'configuration_snapshot' => 'array',
            'server_pid' => 'integer',
            'owner' => 'array',
            'submission' => 'array',
            'execution' => 'array',
            'interruption' => 'array',
            'shutdown' => 'array',
            'shutdown_confirmed' => 'boolean',
            'held' => 'boolean',
            'collection' => 'array',
            'reconciliation' => 'array',
            'measurements' => 'array',
            'publishing' => 'boolean',
            'publication' => 'array',
            'notes' => 'array',
            'prepared_at' => 'datetime',
            'server_started_at' => 'datetime',
            'ready_at' => 'datetime',
            'submission_intended_at' => 'datetime',
            'submitted_at' => 'datetime',
            'execution_finished_at' => 'datetime',
            'interrupted_at' => 'datetime',
            'shutdown_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * The request this invocation was performed for.
     *
     * @return BelongsTo<FactoryRequest, $this>
     */
    public function factoryRequest(): BelongsTo
    {
        return $this->belongsTo(FactoryRequest::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Opening one
    |--------------------------------------------------------------------------
    */

    /**
     * Create the record, before anything external to the Factory happens.
     *
     * No runtime is installed, no server is started and nothing is sent when
     * this commits. That is the point: an invocation interrupted at the worst
     * possible moment still names its workspace, its selection, the prompt it
     * was going to submit and the native identifier it was going to submit it
     * under — which is enough to go and look, and enough to refuse a second
     * invocation in the same workspace until a human has.
     *
     * The insert is also the lock. `active_workspace_id` is unique, so a
     * second unresolved invocation for the same workspace is refused by the
     * database rather than by a check that two processes could both pass.
     *
     * Whose workspace it is gets decided in the same transaction. A running
     * strategy's admits only its own execution, and only while the number of
     * invocations it has made is still the number its limits were checked
     * against.
     *
     * @param  string  $messageId  The native message identifier this prompt will be submitted under.
     * @param  string|null  $sessionId  An existing native session this invocation will continue.
     * @param  bool  $publishing  Whether it was authorised to publish. Never changed afterwards.
     * @param  string|null  $strategyExecutionId  The strategy execution it is performed for; null for an administrative one.
     * @param  int  $alreadyAdmitted  How many that execution had made when it was permitted this one.
     *
     * @throws OpenCodeException When the workspace is not this caller's.
     */
    public static function open(
        FactoryRequest $request,
        PreparedWorkspace $prepared,
        EngineeringSelection $selection,
        string $prompt,
        string $messageId,
        ?string $sessionId = null,
        bool $publishing = false,
        ?string $strategyExecutionId = null,
        int $alreadyAdmitted = 0,
    ): self {
        $invocation = new self;

        $invocation->forceFill([
            'factory_request_id' => $request->getKey(),
            'strategy_execution_id' => $strategyExecutionId,
            'workspace_id' => $prepared->workspaceId(),
            'container_id' => $prepared->containerId,
            'active_workspace_id' => $prepared->workspaceId(),
            'state' => EngineeringInvocationState::Created,
            'agent' => $selection->agent,
            'provider' => $selection->provider,
            'model' => $selection->model,
            'variant' => $selection->variant,
            'explicit_model' => $selection->explicitModel,
            'prompt' => $prompt,
            'prompt_sha256' => hash('sha256', $prompt),
            'prompt_bytes' => strlen($prompt),
            'native_message_id' => $messageId,
            'native_session_id' => $sessionId,
            'continued_session' => $sessionId !== null,
            'held' => false,
            'publishing' => $publishing,
            'owner' => self::currentOwner(),
        ]);

        $request->whileLocked(function (FactoryRequest $current) use ($invocation, $prepared, $strategyExecutionId, $alreadyAdmitted): void {
            $executing = $current->status === FactoryRequestStatus::Executing;

            if ($strategyExecutionId === null && $executing) {
                throw OpenCodeException::workspaceOwnedByStrategy($prepared->workspaceId(), $current->id);
            }

            if ($strategyExecutionId !== null) {
                if (! $executing || $current->strategy_execution_id !== $strategyExecutionId) {
                    throw OpenCodeException::strategyExecutionNotCurrent($prepared->workspaceId());
                }

                if (static::query()->where('strategy_execution_id', $strategyExecutionId)->count() !== $alreadyAdmitted) {
                    throw OpenCodeException::strategyAdmissionOvertaken($prepared->workspaceId());
                }
            }

            $invocation->save();
        });

        return $invocation;
    }

    /**
     * The Factory host process performing this invocation.
     *
     * The same three facts the server ownership record keeps, for the same
     * reason and read the same way: a host, a process id and when it was
     * recorded. Only answerable on the host that wrote it.
     *
     * @return array{host: string, pid: int, started_at: string}
     */
    private static function currentOwner(): array
    {
        return [
            'host' => (string) gethostname(),
            'pid' => getmypid() === false ? 0 : (int) getmypid(),
            'started_at' => now()->toIso8601String(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Recording what happened
    |--------------------------------------------------------------------------
    |
    | One guarded write per boundary crossed, in the order they are crossed.
    | Each returns whether it was applied; false means this invocation no
    | longer holds its workspace, which is a thing to report and never a thing
    | to work around.
    |
    */

    /** The runtime and configuration this invocation will actually run against. */
    public function recordRuntime(RuntimeConfiguration $configured, array $snapshot): bool
    {
        return $this->write([
            'state' => EngineeringInvocationState::Preparing->value,
            'container_id' => $configured->containerId,
            'opencode_version' => $configured->version,
            'executable_sha256' => $configured->executableSha256,
            'configuration_digest' => $configured->configurationDigest,
            'configuration_fingerprint' => $configured->fingerprint,
            'configuration_snapshot' => $this->encodeJson($snapshot),
            'prepared_at' => now(),
        ]);
    }

    /** The private server that was started for it. */
    public function recordServer(RunningServer $running): bool
    {
        return $this->write([
            'state' => EngineeringInvocationState::Starting->value,
            'server_pid' => $running->pid(),
            'server_started_at' => now(),
        ]);
    }

    /**
     * That the runtime was verified engineering-ready.
     *
     * Only a verified readiness is recorded as one. A server that started and
     * did not resolve its providers is a server that was started, and the
     * absence of `ready_at` on the record says exactly that rather than
     * leaving a reader to infer it from a missing submission.
     */
    public function recordReadiness(ServerReadiness $readiness): bool
    {
        return $readiness->engineeringReady()
            ? $this->write(['ready_at' => now()])
            : $this->note(sprintf(
                'the runtime was not established engineering-ready (%s), so nothing was submitted: %s',
                $readiness->state,
                (string) $readiness->refusal(),
            ));
    }

    /**
     * That a prompt is about to be sent.
     *
     * Written **before** the submission and never after it, which is the whole
     * reason it is a separate write: an invocation found in this state may or
     * may not have reached the runtime, and the difference between "intended"
     * and "sent" is the difference between a question that can be answered by
     * reading the session and one that can be answered by assuming.
     */
    public function intendSubmission(?string $sessionId): bool
    {
        return $this->write(array_filter([
            'state' => EngineeringInvocationState::Submitting->value,
            'native_session_id' => $sessionId,
            'submission_intended_at' => now(),
        ], fn ($value) => $value !== null));
    }

    /** What became of the prompt. */
    public function recordSubmission(PromptSubmission $submission): bool
    {
        return $this->write([
            'state' => ($submission->accepted()
                ? EngineeringInvocationState::Executing
                : EngineeringInvocationState::Submitting)->value,
            'native_session_id' => $submission->sessionId,
            'native_message_recorded' => $submission->messageId,
            'continued_session' => $submission->continued,
            'submission' => $this->encodeJson($submission->describe()),
            'submission_outcome' => $submission->outcome,
            'submitted_at' => now(),
        ]);
    }

    /**
     * What the runtime did with it, and what the Factory then did to the
     * runtime.
     *
     * Two outcomes, two columns, neither derived from the other. An execution
     * that was interrupted is recorded as the execution it was *and* as the
     * interruption it took; nothing collapses them into a single verdict.
     */
    public function recordExecution(SupervisedExecution $supervised): bool
    {
        $execution = $supervised->execution;
        $interruption = $supervised->interruption;

        return $this->write(array_filter([
            'execution' => $this->encodeJson($execution->describe()),
            'execution_state' => $execution->state,
            'session_anchor' => $execution->anchor,
            'descendant_session_ids' => $this->encodeJson($execution->descendants),
            'execution_finished_at' => now(),
            'interruption' => $interruption === null ? null : $this->encodeJson($interruption->describe()),
            'interruption_state' => $interruption?->state,
            'interrupted_at' => $interruption === null ? null : now(),
            'held' => $supervised->hold() !== null,
        ], fn ($value) => $value !== null));
    }

    /**
     * Whether the server this invocation started was confirmed stopped.
     *
     * Recorded even — especially — when the execution succeeded. An invocation
     * that did the engineering work and could not confirm that its own server
     * died is not a clean one, and reading only the execution column would say
     * it was.
     *
     * @param  bool  $held  Whether the workspace was held because of it.
     */
    public function recordShutdown(?ServerShutdown $shutdown, ?string $because = null, bool $held = false): bool
    {
        return $this->write(array_filter([
            'shutdown' => $shutdown === null ? null : $this->encodeJson($shutdown->describe()),
            'shutdown_confirmed' => $shutdown !== null
                && ($shutdown->terminatedGracefully || $shutdown->forced || $shutdown->alreadyStopped),
            'shutdown_at' => now(),
            'held' => $held ? true : null,
            'notes' => $because === null ? null : $this->encodeJson([...($this->notes ?? []), $because]),
        ], fn ($value) => $value !== null));
    }

    /** That native events are being collected, before there is an account of them. */
    public function beginCollection(): bool
    {
        return $this->write(['collection_state' => CollectionOutcome::COLLECTING]);
    }

    /** How much of the native event stream was collected. Never read as an outcome of the work. */
    public function recordCollection(CollectionOutcome $collection): bool
    {
        return $this->write([
            'collection_state' => $collection->state,
            'collection' => $this->encodeJson($collection->describe()),
        ]);
    }

    /**
     * What evidence this invocation left, wherever it can be read from.
     *
     * An interrupted Factory process never reported its collection, so its
     * journal is asked instead. A live one is still writing, and is only said
     * to be collecting.
     */
    public function eventCollection(): string
    {
        if ($this->collection_state === null) {
            return 'none';
        }

        if ($this->collection_state === CollectionOutcome::COLLECTING) {
            return $this->isResolved() || $this->ownerAlive() === false
                ? CollectionOutcome::fromJournal((string) $this->getKey())?->summary() ?? 'its journal is missing'
                : CollectionOutcome::COLLECTING;
        }

        return (new CollectionOutcome(
            state: (string) $this->collection_state,
            reasons: (array) ($this->collection['reasons'] ?? []),
            counts: (array) ($this->collection['counts'] ?? []),
        ))->summary();
    }

    /** That persisted state is being read, before there is an account of it. */
    public function beginReconciliation(): bool
    {
        return $this->write(['reconciliation_state' => ReconciliationOutcome::RECONCILING]);
    }

    /** How far the evidence was reconciled. Never read as an outcome of the work. */
    public function recordReconciliation(ReconciliationOutcome $reconciliation): bool
    {
        return $this->write([
            'reconciliation_state' => $reconciliation->state,
            'reconciliation' => $this->encodeJson($reconciliation->describe()),
        ]);
    }

    /**
     * How far this invocation's evidence was reconciled.
     *
     * An interrupted Factory process never finished, and nothing finishes it
     * later: the events it had collected are still in the journal, and the
     * server it would have asked is not started again to be asked.
     */
    public function evidenceReconciliation(): string
    {
        return match (true) {
            $this->reconciliation_state === null => 'none',
            $this->reconciliation === null => $this->isResolved() || $this->ownerAlive() === false
                ? 'never finished'
                : (string) $this->reconciliation_state,
            default => (new ReconciliationOutcome(
                state: (string) $this->reconciliation_state,
                reasons: (array) ($this->reconciliation['reasons'] ?? []),
                counts: (array) ($this->reconciliation['counts'] ?? []),
            ))->summary(),
        };
    }

    /**
     * What was published, and what anybody can say about it. Never read as an
     * outcome of the work.
     *
     * @param  bool  $held  Whether the workspace was held because of the credential.
     */
    public function recordPublication(Publication $publication, bool $held = false): bool
    {
        return $this->write(array_filter([
            'publication' => $this->encodeJson($publication->toArray()),
            'held' => $held ? true : null,
        ], fn ($value) => $value !== null));
    }

    /** What this invocation published, in one phrase. */
    public function publicationSummary(): string
    {
        return match (true) {
            ! $this->publishing => 'not authorised',
            $this->publication === null => $this->isResolved() && $this->state !== EngineeringInvocationState::Abandoned
                ? 'authorised, and no credential was delivered'
                : 'authorised, and never verified',
            default => implode(', ', array_filter([
                (string) $this->publication['state'],
                isset($this->publication['commit']) ? $this->publication['branch'].' at '.substr((string) $this->publication['commit'], 0, 12) : null,
                $this->publication['pull_request']['url'] ?? null,
                match ($this->publication['credential_residue']['state'] ?? null) {
                    Publication::RESIDUE_FOUND => 'credential FOUND in the container',
                    Publication::RESIDUE_NONE_FOUND => null,
                    default => 'credential residue not established',
                },
            ])),
        };
    }

    /**
     * How long the Factory's own steps took.
     *
     * Written immediately before the invocation is released, and the one
     * write here that may fail without consequence: a workspace is not left
     * claimed because a stopwatch could not be recorded.
     *
     * @param  array<string, mixed>  $measurements
     */
    public function recordMeasurements(array $measurements): bool
    {
        try {
            return $this->write(['measurements' => $this->encodeJson($measurements)]);
        } catch (QueryException) {
            return false;
        }
    }

    /** One sentence the Factory wrote about something it could not establish. */
    public function note(string $note): bool
    {
        return $this->write(['notes' => $this->encodeJson([...($this->notes ?? []), $note])]);
    }

    /**
     * End the invocation, whatever its outcomes were.
     *
     * Releases the workspace, which is what makes the next invocation
     * possible. "Resolved" says the invocation accounted for itself; it says
     * nothing whatever about whether the engineering objective was met, and
     * the outcome columns are where that is read.
     *
     * A named failure may be recorded alongside it. An invocation that
     * submitted a prompt and then failed to observe it is still an invocation
     * that happened — it resolved, and it resolved badly — and recording that
     * as {@see self::fail()} would say it never got that far.
     */
    public function resolve(?string $failure = null, ?string $message = null): bool
    {
        $attributes = [
            'state' => EngineeringInvocationState::Resolved->value,
            'active_workspace_id' => null,
            'resolved_at' => now(),
        ];

        if ($failure !== null) {
            $attributes['failure'] = $failure;
        }

        if ($message !== null) {
            $attributes['notes'] = $this->encodeJson([...($this->notes ?? []), $message]);
        }

        return $this->write($attributes);
    }

    /**
     * End it on an operational failure that stopped it recording an outcome.
     *
     * The workspace is released, because nothing is running on this
     * invocation's behalf that was not already recorded; a container that
     * *may* still be running something is held separately, by the hold
     * mechanism, which is a statement about the container and not about this
     * row.
     *
     * The sentence kept is one the Factory composed itself, exactly as the
     * request's own failure recording requires.
     */
    public function fail(string $type, string $message): bool
    {
        return $this->write([
            'state' => EngineeringInvocationState::Failed->value,
            'failure' => $type,
            'notes' => $this->encodeJson([...($this->notes ?? []), $message]),
            'active_workspace_id' => null,
            'resolved_at' => now(),
        ]);
    }

    /**
     * An operator resolving an invocation whose Factory process never returned.
     *
     * The only way out of an interrupted invocation, and deliberately a human
     * one. Nothing is resumed, retried or redispatched by it: it records that
     * a person has looked, releases the workspace, and leaves every outcome
     * column exactly as the interrupted process left it — including empty.
     */
    public function abandon(string $because): bool
    {
        return $this->write([
            'state' => EngineeringInvocationState::Abandoned->value,
            'notes' => $this->encodeJson([...($this->notes ?? []), $because]),
            'active_workspace_id' => null,
            'resolved_at' => now(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Reading one
    |--------------------------------------------------------------------------
    */

    /** The unresolved invocation of one workspace, when there is one. */
    public static function activeIn(string $workspaceId): ?self
    {
        return static::query()->where('active_workspace_id', $workspaceId)->first();
    }

    /** Whether this invocation is finished with, however it ended. */
    public function isResolved(): bool
    {
        return $this->state->resolved();
    }

    /**
     * Why it is not established that nothing of this invocation is left
     * running or unaccounted for, as a stable slug; null when it is.
     *
     * Read from the record alone, and the durable half of what
     * {@see InvocationOutcome} says to whoever performed it. A
     * failed or interrupted invocation that was seen to stop is settled.
     */
    public function unsettled(): ?string
    {
        $residue = $this->publication['credential_residue']['state'] ?? null;

        return match (true) {
            ! $this->isResolved() => 'invocation_unresolved',
            // Somebody dealt with the container. Nobody knows what was done in it.
            $this->state === EngineeringInvocationState::Abandoned => 'invocation_abandoned',
            $this->shutdown_confirmed !== true
                && ($this->server_started_at !== null || $this->shutdown_at !== null) => 'shutdown_not_confirmed',
            $this->submission_outcome === PromptSubmission::UNCERTAIN,
            $this->submission_outcome === null && $this->submission_intended_at !== null => 'submission_uncertain',
            $this->submission_outcome === PromptSubmission::ACCEPTED
                && ($this->interruption['may_still_be_running']
                    ?? $this->execution['may_still_be_running']
                    ?? true) !== false => 'execution_not_established_stopped',
            // Where the hold was recorded, the hold is what says so, and for as long as it is there.
            $this->publication !== null && ! $this->held
                && $residue !== Publication::RESIDUE_NONE_FOUND => 'credential_unaccounted_for',
            default => null,
        };
    }

    /**
     * Whether the Factory process that was performing this invocation is still
     * alive.
     *
     * Read exactly the way the server ownership record's is, and reported the
     * same way: null means "not answerable from here", which is a different
     * thing from "no". It is never acted on automatically — a refusal is
     * driven by the record existing, not by this — because a PID may have been
     * reused and because adopting somebody else's in-flight engineering work
     * is the thing that must not happen by accident.
     */
    public function ownerAlive(): ?bool
    {
        $owner = $this->owner ?? [];

        if (($owner['host'] ?? null) !== (string) gethostname()) {
            return null;
        }

        $pid = (int) ($owner['pid'] ?? 0);

        if (! function_exists('posix_kill') || $pid <= 0) {
            return null;
        }

        if (posix_kill($pid, 0)) {
            return true;
        }

        // EPERM: the process is there and belongs to somebody else, which is a
        // live process and a recycled PID at the same time. Either way it is
        // not evidence that the owner is gone.
        return posix_get_last_error() === 1;
    }

    /**
     * Why this unresolved invocation bars another one, in one sentence.
     *
     * Three different situations, and an operator has to be able to tell them
     * apart before doing anything: a live Factory process is still working, a
     * dead one left work that may still be running in the container, and a
     * record written on another host cannot be judged from here at all.
     */
    public function refusal(): string
    {
        $alive = $this->ownerAlive();
        $owner = $this->owner ?? [];

        $who = sprintf(
            'process %s on %s',
            (string) ($owner['pid'] ?? 'unknown'),
            (string) ($owner['host'] ?? 'an unrecorded host'),
        );

        return match (true) {
            $alive === true => sprintf(
                'it is still being performed by a live Factory process (%s), and it reached "%s"',
                $who,
                $this->state->value,
            ),
            $alive === null => sprintf(
                'it was performed by %s, which cannot be checked from this host, and it reached "%s"',
                $who,
                $this->state->value,
            ),
            $this->state->mayHaveSubmitted() => sprintf(
                'the Factory process performing it (%s) is gone and it reached "%s" — a prompt may have reached the '
                    .'runtime, so engineering work may still be running in that container',
                $who,
                $this->state->value,
            ),
            default => sprintf(
                'the Factory process performing it (%s) is gone and it reached "%s", before anything was submitted',
                $who,
                $this->state->value,
            ),
        };
    }

    /**
     * What an operator may be shown. The prompt text is never here.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'invocation_id' => (string) $this->getKey(),
            'factory_request_id' => (string) $this->factory_request_id,
            'strategy_execution_id' => $this->strategy_execution_id ?? 'none, administrative',
            'workspace_id' => (string) $this->workspace_id,
            'container_id' => substr((string) $this->container_id, 0, 12),
            'state' => $this->state->value,
            'agent' => (string) $this->agent,
            'model' => $this->provider.'/'.$this->model.($this->variant === null ? '' : '#'.$this->variant),
            'prompt_sha256' => substr((string) $this->prompt_sha256, 0, 12),
            'prompt_bytes' => (int) $this->prompt_bytes,
            'native_message_id' => (string) $this->native_message_id,
            'native_message_recorded' => $this->native_message_recorded ?? 'none reported',
            'native_session_id' => $this->native_session_id ?? 'none',
            'continued_session' => (bool) $this->continued_session,
            'session_anchor' => $this->session_anchor ?? 'not established',
            'descendants' => $this->descendant_session_ids ?? [],
            'opencode_version' => $this->opencode_version ?? 'not recorded',
            'configuration_fingerprint' => substr((string) $this->configuration_fingerprint, 0, 12),
            'submission_outcome' => $this->submission_outcome ?? 'none',
            'execution_state' => $this->execution_state ?? 'none',
            'interruption_state' => $this->interruption_state ?? 'none',
            'shutdown_confirmed' => $this->shutdown_confirmed,
            'event_collection' => $this->eventCollection(),
            'evidence_reconciliation' => $this->evidenceReconciliation(),
            'publishing' => $this->publicationSummary(),
            'held' => (bool) $this->held,
            'failure' => $this->failure ?? 'none',
            'resolved_at' => $this->resolved_at?->toIso8601String() ?? 'not resolved',
        ];
    }

    /**
     * One guarded write: this invocation, and still holding its workspace.
     *
     * The guard is the WHERE clause rather than a read-then-write, so an
     * invocation that another process has already resolved, failed or
     * abandoned cannot have anything written to it afterwards — including by
     * the process that opened it, which is the case that actually happens when
     * an operator abandons an invocation a hung Factory process is still
     * nominally performing.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function write(array $attributes): bool
    {
        $written = static::query()
            ->whereKey($this->getKey())
            ->where('active_workspace_id', $this->workspace_id)
            ->update($attributes + ['updated_at' => now()]) === 1;

        if ($written) {
            $this->refresh();
        }

        return $written;
    }

    /**
     * One JSON column, encoded the way a query builder UPDATE needs it.
     *
     * The guarded writes above go through the query builder rather than the
     * model, so the array casts do not apply and the value is encoded here.
     *
     * @param  array<mixed>  $value
     */
    private function encodeJson(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
