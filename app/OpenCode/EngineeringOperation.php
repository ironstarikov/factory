<?php

namespace App\OpenCode;

use App\Execution\StrategyConstraintReached;
use App\Execution\StrategyExecution;
use App\Execution\WorkspaceOwnership;
use App\Models\EngineeringInvocation as InvocationRecord;
use App\Models\FactoryRequest;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * One Factory-managed engineering invocation, from a prepared workspace to a
 * durable account of what happened in it.
 *
 * Every component it uses already existed and none of them is reimplemented
 * here: installation, configuration, the server lifecycle, readiness
 * verification, native sessions, prompt submission, completion detection,
 * deadlines, interruption, holds and verified shutdown. What this adds is the
 * two things none of them could have: an **identity** that exists before the
 * work does and outlives the process doing it, and an **order** in which they
 * are called such that no step can start without the one before it having been
 * established.
 *
 * The order, and what each position is load-bearing for:
 *
 *  1. the workspace is eligible, not held and the caller's to use — a
 *     container whose execution state nobody could establish does not get
 *     another instruction stacked on whatever is in it, and a running
 *     strategy's workspace takes work only from that strategy, within its
 *     limits — and every provider it could use is simulated or authorised;
 *  2. the durable record is created — **before** anything external happens, so
 *     that a Factory killed at any later point leaves behind a row naming the
 *     workspace, the selection, the instruction and the native message
 *     identifier it was about to submit under;
 *  3. the runtime and its configuration are established in the container;
 *  4. a private server is started;
 *  5. it is verified engineering-ready, which a started server is not;
 *  6. the native event stream is subscribed to and the runtime confirms it,
 *     then a native session is created, or an authorised one continued;
 *  7. the submission intent is persisted, and only then is the prompt sent;
 *  8. execution is supervised to its deadline;
 *  9. work that reached the deadline is interrupted;
 * 10. what the runtime persisted about the invocation is read, while there is
 *     still a server to read it from;
 * 11. the server is stopped and its death confirmed;
 * 12. the events and the persisted state are reconciled into one record;
 * 13. every outcome above is recorded durably, independently.
 *
 * ## Four outcomes, never folded into one
 *
 * Submission, execution, interruption and shutdown are recorded separately and
 * reported separately. **An execution success must not conceal an unsuccessful
 * cleanup**: an invocation that finished the engineering work and could not
 * confirm its own server dead has left a process running in a container that
 * holds the engineering credentials, and {@see InvocationOutcome::successful()}
 * is conjunctive precisely so that cannot be reported as a clean run.
 *
 * ## Evidence is not an outcome
 *
 * Native events are collected from before the prompt until after the server
 * is stopped, in between the requests supervision makes. How complete that
 * collection is gets recorded beside the four outcomes and never among them:
 * failing to instrument an execution neither stops it, nor changes what it is
 * reported to have done, nor goes unsaid.
 *
 * The same holds for reconciling them with what the runtime persisted. It is
 * attempted however execution ended, it is bounded, and it uses the server
 * that is there: one that is already gone is not started again to be asked.
 *
 * ## One invocation per workspace, and no recovery
 *
 * The workspace's unresolved invocation — if it has one — refuses a new one,
 * and the refusal distinguishes a live Factory process still working from a
 * dead one that may have left engineering work running in the container. That
 * distinction is reported and never acted on: nothing here resumes, retries,
 * redispatches or adopts another invocation's work, because a resubmitted
 * instruction is an engineering agent doing the work twice, with real file
 * changes no retry can take back. The only way out of an interrupted
 * invocation is a human marking it abandoned.
 *
 * ## What it still is not
 *
 * Not a strategy, not a queue and not a job. It writes no Factory Request
 * status, and reads it only to establish whose workspace it is; it dispatches nothing; it evaluates no objective; it
 * interprets no event and calculates no cost. It is called with a request that
 * already has a prepared workspace, and it answers with an outcome.
 */
class EngineeringOperation
{
    public function __construct(
        private readonly OpenCodeInstallation $installation,
        private readonly OpenCodeConfiguration $configuration,
        private readonly OpenCodeServer $server,
        private readonly RuntimeReadiness $readiness,
        private readonly EngineeringInvocation $invocation,
        private readonly EventAcquisition $acquisition,
        private readonly ExecutionSupervision $supervision,
        private readonly ExecutionHolds $holds,
        private readonly EvidenceRecovery $recovery,
        private readonly ConclusionRetrieval $conclusions,
        private readonly EvidenceReconciliation $reconciliation,
        private readonly Publishing $publishing,
        private readonly ProviderAuthorisation $authorisation,
    ) {}

    /**
     * Perform one engineering invocation, and record what it did.
     *
     * @param  string  $agent  A primary agent the administrator's document declares.
     * @param  string  $prompt  The engineering instruction.
     * @param  string|null  $model  An authorised model reference, or null to inherit the agent's.
     * @param  string|null  $variant  An authorised variant, when it is not written into the reference.
     * @param  string|null  $sessionId  An existing native session to continue; one is created when omitted.
     * @param  int|null  $deadlineMs  This execution's deadline, in place of the configured one.
     * @param  bool  $publish  Whether this invocation may push its workspace's branch and open a pull request. The caller's own decision, and never derived from a prompt.
     * @param  StrategyExecution|null  $strategy  The strategy execution this is performed for; null for an administrative one.
     * @param  bool  $conclude  Whether the prompt asked for a conclusion that should be read back; see {@see ConclusionRetrieval}.
     *
     * @throws StrategyConstraintReached A strategy execution that may begin no more work. Nothing was begun either.
     * @throws OpenCodeException A refusal to begin at all: no prepared workspace, a held workspace, an unresolved
     *                           invocation, somebody else's workspace, an unauthorised selection or provider, or a record that could not be written. None of
     *                           them is an outcome, and in every one of them nothing has been installed, started or
     *                           submitted.
     */
    public function invoke(
        FactoryRequest $request,
        string $agent,
        string $prompt,
        ?string $model = null,
        ?string $variant = null,
        ?string $sessionId = null,
        ?int $deadlineMs = null,
        bool $publish = false,
        ?StrategyExecution $strategy = null,
        bool $conclude = false,
    ): InvocationOutcome {
        $startedAt = hrtime(true);

        $prepared = $request->preparedWorkspace();

        if ($prepared === null) {
            throw OpenCodeException::noPreparedEnvironment((string) $request->getKey());
        }

        $prepared = $strategy === null ? $prepared : $prepared->forStrategy($strategy->id);

        // 1. Eligibility. These refuse before anything exists, and the first
        //    three are about the container rather than about this request: a
        //    running strategy's is nobody else's to use, a held one may have
        //    engineering work running in it that nobody could account for, and
        //    an unresolved invocation may have a Factory process still
        //    performing it. Ownership is decided again when the record is
        //    opened, where nothing can change it in between.
        WorkspaceOwnership::refuse($prepared);
        $this->holds->refuse($prepared);
        $this->refuseWhenAlreadyInvoking($prepared);
        $alreadyAdmitted = $strategy?->admit($publish) ?? 0;

        $selection = $this->invocation->authorise($agent, $model, $variant);

        // Before any credential is read, and for every caller: what may cost
        // money is the administrator's decision and not a strategy's.
        $this->authorisation->require($selection);

        // The only place a repository credential is read for an invocation.
        $publishing = $publish ? $this->publishing->authorise($request, $prepared) : null;

        // 2. The identity, before the work. The message identifier is minted
        //    now and not at submission time, which is what makes it durable:
        //    the row names the instruction the runtime may end up holding even
        //    if this process never gets to send it.
        $messageId = SessionMessage::newIdentifier();
        $record = $this->open(
            $request, $prepared, $selection, $prompt, $messageId, $sessionId, $publish, $strategy?->id, $alreadyAdmitted,
        );

        return $this->perform(
            $record, $prepared, $selection, $prompt, $messageId, $sessionId, $deadlineMs, $startedAt, $publishing,
            $strategy, $conclude,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Admission
    |--------------------------------------------------------------------------
    */

    /**
     * Refuse a workspace that already has an engineering invocation in flight.
     *
     * The rule is "one active invocation per workspace", and *unresolved* is
     * what it is measured against rather than *running*. An invocation whose
     * Factory process died halfway is not running and is emphatically not
     * finished: it may have left an engineering agent working in a container,
     * and treating it as finished because nothing is polling it any more is
     * how two agents end up editing one checkout.
     *
     * @throws OpenCodeException
     */
    private function refuseWhenAlreadyInvoking(PreparedWorkspace $prepared): void
    {
        $active = InvocationRecord::activeIn($prepared->workspaceId());

        if ($active !== null) {
            throw OpenCodeException::invocationUnresolved(
                $prepared->workspaceId(),
                (string) $active->getKey(),
                $active->refusal(),
            );
        }
    }

    /**
     * Write the durable record, or refuse.
     *
     * The insert is the lock: `active_workspace_id` is unique, so two
     * processes that both passed the check above cannot both get a row. The
     * loser is told the same thing the check would have told it, because it is
     * the same fact arriving a moment later.
     *
     * @throws OpenCodeException
     */
    private function open(
        FactoryRequest $request,
        PreparedWorkspace $prepared,
        EngineeringSelection $selection,
        string $prompt,
        string $messageId,
        ?string $sessionId,
        bool $publish,
        ?string $strategyExecutionId,
        int $alreadyAdmitted,
    ): InvocationRecord {
        try {
            return InvocationRecord::open(
                $request, $prepared, $selection, $prompt, $messageId, $sessionId, $publish, $strategyExecutionId,
                $alreadyAdmitted,
            );
        } catch (QueryException $e) {
            $active = InvocationRecord::activeIn($prepared->workspaceId());

            if ($active !== null) {
                throw OpenCodeException::invocationUnresolved(
                    $prepared->workspaceId(),
                    (string) $active->getKey(),
                    $active->refusal(),
                );
            }

            throw OpenCodeException::invocationNotRecorded(
                $prepared->workspaceId(),
                'the insert was refused by the database',
            )->inWorkspace($prepared->workspaceId(), $prepared->containerId);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The invocation itself
    |--------------------------------------------------------------------------
    */

    /**
     * Everything that happens once there is a record to write it to.
     *
     * Structured so that from here on **no runtime or workspace failure
     * escapes as an exception**. An invocation with a durable record either
     * records what it did or records why it could not, because an exception
     * thrown past this point would leave a row holding a workspace with nobody
     * ever going to come back and release it.
     *
     * A programming error — anything that is not an OpenCode or workspace
     * failure — deliberately still escapes, and deliberately still leaves the
     * record holding its workspace. That is the same state an interrupted
     * Factory process leaves behind, it bars the workspace until a human looks
     * at the container, and inventing a tidy resolution for a case nobody
     * understood would be the one thing worse than the bar.
     */
    private function perform(
        InvocationRecord $record,
        PreparedWorkspace $prepared,
        EngineeringSelection $selection,
        string $prompt,
        string $messageId,
        ?string $sessionId,
        ?int $deadlineMs,
        int $startedAt,
        ?PublishingGrant $publishing,
        ?StrategyExecution $strategy,
        bool $conclude,
    ): InvocationOutcome {
        $notes = [];
        $running = null;
        $unresolved = false;
        $verified = null;
        $submission = null;
        $supervised = null;
        $shutdown = null;
        $collection = null;
        $collected = null;
        $persisted = null;
        $conclusion = null;
        $reconciled = null;
        $publication = null;
        $credentialHold = null;
        $delivered = false;
        $failure = null;
        $reason = null;
        $timings = new PhaseTimings($startedAt);

        try {
            // 3. The runtime and its configuration. Both are idempotent: a
            //    container that already has the approved version and the
            //    approved document gets them back without anything being
            //    copied or written.
            $configured = $timings->measure(PhaseTimings::PREPARATION, function () use ($prepared, $selection, $publishing) {
                if ($publishing !== null) {
                    $this->publishing->requirePrerequisites($prepared);
                }

                $this->installation->install($prepared);

                return $this->configuration->configure($prepared, $publishing, $selection->agent);
            });

            $record->recordRuntime(
                $configured,
                InvocationSnapshot::of($configured, $this->configuration->approved(), $selection)->toArray(),
            );

            // 4. The private server, and with it whatever it was authorised to
            //    be given. A start that fails may already have delivered it.
            $delivered = true;
            $running = $timings->measure(
                PhaseTimings::STARTUP, fn () => $this->server->start(
                    $prepared, $selection->agent, publishing: $publishing,
                ),
            );
            $record->recordServer($running);

            // 5. Readiness. A started server is not an engineering-ready one,
            //    and the difference was measured in seconds.
            $verified = $timings->measure(
                PhaseTimings::READINESS, fn () => $this->readiness->verify(
                    $prepared, $running, $selection->agent, $publishing,
                ),
            );
            $record->recordReadiness($verified);

            if (! $verified->engineeringReady()) {
                $failure = 'runtime_not_engineering_ready';
                $reason = sprintf(
                    'the runtime was not established engineering-ready (%s), so no session was created and no prompt '
                        .'was submitted: %s',
                    $verified->state,
                    (string) $verified->refusal(),
                );
            } elseif ($strategy?->permitsSubmission($publishing !== null) === false) {
                $failure = StrategyConstraintReached::DURATION;
                $reason = 'preparing the runtime left the strategy execution too little time for the work and for '
                    .'stopping it properly, so no session was created and no prompt was submitted';
            } else {
                // Asked again of the document readiness was just verified
                // against, which may not be the one that was authorised.
                $this->authorisation->require($selection);

                // Before the session as well as before the prompt: the
                // runtime replays nothing, so what is not being listened for
                // when it happens is not evidence later.
                $collection = $timings->measure(PhaseTimings::SUBSCRIPTION, fn () => $this->acquisition->begin(
                    $prepared, $running, (string) $record->getKey(), $sessionId !== null,
                ));
                $record->beginCollection();

                // 6 and 7. The submission intent is persisted before the
                //    prompt is sent, and that ordering is the point: an
                //    invocation found in "submitting" is one where the honest
                //    answer is that nobody knows whether the runtime has it.
                $record->intendSubmission($sessionId);

                $submission = $timings->measure(PhaseTimings::SUBMISSION, fn () => $this->invocation->submit(
                    $prepared,
                    $running,
                    $verified,
                    $selection,
                    $prompt,
                    $sessionId,
                    [NativeSessions::REQUEST_KEY => (string) $record->factory_request_id],
                    $messageId,
                ));
                $collection->drain();

                // The one legitimate way an uncertain submission changes: the
                // session is read for the identifier this invocation minted.
                // Nothing is resubmitted to find out.
                $submission = $this->invocation->resolve($prepared, $running, $submission);

                $record->recordSubmission($submission);

                // 8 and 9. Supervision observes to the deadline and
                //    interrupts what reaches it. Both outcomes come back side
                //    by side and neither overwrites the other.
                //    A strategy's deadline is worked out here, from what is
                //    left once everything before it has taken its time.
                if ($submission->accepted()) {
                    $deadlineMs = $strategy?->deadlineMs($deadlineMs, $publishing !== null) ?? $deadlineMs;
                    $supervised = $timings->measure(PhaseTimings::SUPERVISION, fn () => $this->supervision->execute(
                        $prepared, $running, $submission, $deadlineMs, $collection->drain(...),
                    ));
                    $record->recordExecution($supervised);
                }
            }
        } catch (OpenCodeException|WorkspaceException $e) {
            $failure = $e instanceof OpenCodeException ? ($e->type ?? 'opencode_failure') : 'workspace_unavailable';
            $reason = $e->getMessage();
            // No handle came back, and the workspace still claims a server:
            // that is a server nobody can account for and not one that was
            // never started.
            $unresolved = $running === null && $this->server->claimed($prepared);
        } finally {
            // 10. The persisted state, while there is a server to ask. An
            //     interruption that terminated it has already closed that
            //     door, which is recorded rather than undone.
            if ($running !== null && ($submission?->accepted() || $submission?->uncertain())) {
                $record->beginReconciliation();
                $persisted = $supervised?->interruption?->shutdown !== null
                    ? PersistedEvidence::unavailable('server_already_terminated')
                    : $timings->measure(PhaseTimings::RECOVERY, fn () => $this->recovery->recover(
                        $prepared, $running, $submission, fn () => $collection?->drain(),
                    ));

                // Only work that ran to its own end has a final message, and
                // what it says is asked of the server that is still there.
                if ($conclude && $supervised?->successful() === true) {
                    $conclusion = $timings->measure(PhaseTimings::CONCLUSION, fn () => $this->conclusions->retrieve(
                        $prepared, $running, $submission, $persisted,
                    ));
                    $collection?->drain();
                }
            }

            // 11. The server, whenever one was started. A failure anywhere
            //     above is exactly the case where a server left running
            //     matters most; an invocation refused before a server existed
            //     has nothing to stop and records no shutdown at all, because
            //     "not confirmed stopped" about a process that was never
            //     started is a false alarm.
            if ($running !== null || $supervised?->interruption?->shutdown !== null) {
                if ($supervised?->interruption?->shutdown === null) {
                    $collection?->expectServerStop();
                }

                [$shutdown, $note] = $timings->measure(
                    PhaseTimings::SHUTDOWN, fn () => $this->shutDown($prepared, $running, $supervised),
                );

                if ($note !== null) {
                    $notes[] = $note;
                }

                $record->recordShutdown($shutdown, $note);
            } elseif ($unresolved) {
                $notes[] = $note = 'the private server was NOT confirmed stopped: its launch was never resolved. Its '
                    .'ownership record was deliberately retained, which refuses the next start in this workspace '
                    .'until an operator resolves it.';

                $record->recordShutdown(null, $note, held: $this->holds->held($prepared));
            }

            // The stream ends with the server, so what is left of it is read
            // after the server is gone and before anything is released.
            if ($collection !== null) {
                $collected = $collection->finish();
                $record->recordCollection($collected);

                if (! $collected->transportReleased) {
                    $notes[] = 'the event subscription\'s own transport process was not confirmed gone from the '
                        .'container. It is a client that reads events and performs no engineering work';
                }
            }

            // 12. Reconciled last, against a journal nothing more will be
            //     written to.
            if ($persisted !== null && $submission !== null) {
                $reconciled = $timings->measure(PhaseTimings::MERGE, fn () => $this->reconciliation->reconcile(
                    (string) $record->getKey(),
                    $submission,
                    $persisted,
                    $collected,
                    settled: $supervised !== null && ! $supervised->mayStillBeRunning(),
                ));
                $record->recordReconciliation($reconciled);
            }

            // 13. What GitHub says, once nothing of this invocation's is left
            //     to change it.
            if ($publishing !== null && $delivered) {
                [$publication, $credentialHold, $because] = $timings->measure(PhaseTimings::PUBLICATION, fn () => $this->concludePublishing(
                    $prepared, $publishing, $reconciled, (string) $record->getKey(),
                ));
                $notes = [...$notes, ...$because];
                $record->recordPublication($publication, held: $credentialHold !== null);

                foreach ($because as $note) {
                    $record->note($note);
                }
            }
        }

        $notes = [...$notes, ...($supervised?->notes ?? [])];

        // 14. The record is released last, and only once everything above is
        //     written. Until it is, the workspace stays claimed by this
        //     invocation, which is what an interrupted Factory leaves behind.
        $record->recordMeasurements($timings->toArray());
        $recorded = $failure !== null && $submission === null
            ? $record->fail($failure, (string) $reason)
            : $record->resolve($failure, $reason);

        return new InvocationOutcome(
            invocationId: (string) $record->getKey(),
            factoryRequestId: (string) $record->factory_request_id,
            workspaceId: $prepared->workspaceId(),
            state: $record->state->value,
            selection: $selection,
            messageId: $messageId,
            readiness: $verified,
            submission: $submission,
            supervised: $supervised,
            shutdown: $shutdown,
            serverStarted: $running !== null,
            serverUnresolved: $unresolved,
            collection: $collected,
            reconciliation: $reconciled,
            publication: $publication,
            credentialHold: $credentialHold,
            conclusion: $conclusion,
            failure: $failure,
            reason: $reason,
            notes: $notes,
            recorded: $recorded,
            elapsedMs: (int) round((hrtime(true) - $startedAt) / 1_000_000),
        );
    }

    /**
     * Take the permission to publish back out of the container, and say what it
     * was used for.
     *
     * The token went with the server's environment. What may be left of it is
     * looked for, and anything short of a complete search that did not find it
     * holds the workspace. The ordinary configuration is then put back so that
     * nothing started later in this workspace inherits policies granted to this
     * invocation. Neither failing changes what was published, and neither is
     * silent.
     *
     * @return array{0: Publication, 1: ExecutionHold|null, 2: array<int, string>}
     */
    private function concludePublishing(
        PreparedWorkspace $prepared,
        PublishingGrant $publishing,
        ?ReconciliationOutcome $reconciled,
        string $invocationId,
    ): array {
        $notes = [];
        $residue = $this->publishing->residue(
            $publishing, $prepared, $this->configuration->statePath(), $this->server->logPath(),
        );

        $hold = $residue['state'] === Publication::RESIDUE_NONE_FOUND
            ? null
            : $this->holdForCredential($prepared, $publishing, $residue, $invocationId, $notes);

        try {
            $this->configuration->configure($prepared);
        } catch (OpenCodeException|WorkspaceException $e) {
            $notes[] = sprintf(
                'the ordinary configuration was not put back after publishing: %s The next invocation here installs '
                    .'its own before anything starts',
                $e->getMessage(),
            );
        }

        // Only evidence the runtime itself supplied in full says what an agent
        // did not do.
        $evidence = $reconciled?->record === null ? null : EvidenceRecord::read($invocationId);

        return [$this->publishing->verify(
            $publishing,
            $residue,
            ($evidence['persisted_state']['available'] ?? false) === true ? ($evidence['tools'] ?? []) : null,
        ), $hold, $notes];
    }

    /**
     * Bar the workspace until somebody has dealt with the credential.
     *
     * The next agent here would be able to read whatever was left. Nothing is
     * deleted and nothing is revoked: the one is evidence, and the other is the
     * administrator's to do.
     *
     * @param  array{state: string, found: array<int, string>, unsearched: array<int, string>, because: string|null}  $residue
     * @param  array<int, string>  $notes
     */
    private function holdForCredential(
        PreparedWorkspace $prepared,
        PublishingGrant $publishing,
        array $residue,
        string $invocationId,
        array &$notes,
    ): ?ExecutionHold {
        $found = $residue['state'] === Publication::RESIDUE_FOUND;

        $notes[] = $reason = ($found
            ? sprintf(
                'the repository credential for [%s] was FOUND in the container after invocation %s (%s). Treat it as '
                    .'disclosed to anything that can read that container',
                $publishing->repository,
                $invocationId,
                str_replace('_', ' ', implode(', ', $residue['found'])),
            )
            : sprintf(
                'whether the repository credential for [%s] was left in the container by invocation %s is not '
                    .'established: %s',
                $publishing->repository,
                $invocationId,
                (string) $residue['because'],
            )).'. Issue a new one, store it with "factory:repository:credentials" and revoke the old one on GitHub';

        try {
            return $this->holds->placeOrAnnotate($prepared, new ExecutionHold(
                workspaceId: $prepared->workspaceId(),
                containerId: $prepared->containerId,
                reason: $reason,
                state: $found ? ExecutionHold::CREDENTIAL_FOUND : ExecutionHold::CREDENTIAL_UNCERTAIN,
                notes: $found && $residue['because'] !== null ? [$residue['because']] : [],
                placedAt: time(),
            ));
        } catch (OpenCodeException $e) {
            $notes[] = sprintf(
                'the hold that should bar this workspace because of that credential could not be recorded: %s',
                $e->getMessage(),
            );

            return null;
        }
    }

    /**
     * Stop the server this invocation started, and say whether that was
     * established.
     *
     * Three cases, and the first is the one that would otherwise produce a
     * false alarm: an interruption that escalated already terminated the
     * server and confirmed its death inside the container, so signalling it
     * again would report "could not be confirmed stopped" about a process that
     * is demonstrably gone.
     *
     * A failure to stop is never allowed to replace the execution outcome, and
     * is never allowed to be silent either: it comes back as a note that is
     * both recorded and reported.
     *
     * @return array{0: ServerShutdown|null, 1: string|null}
     */
    private function shutDown(
        PreparedWorkspace $prepared,
        ?RunningServer $running,
        ?SupervisedExecution $supervised,
    ): array {
        if ($supervised?->interruption?->shutdown !== null) {
            return [$supervised->interruption->shutdown, null];
        }

        if ($running === null) {
            return [null, null];
        }

        try {
            return [$this->server->stop($prepared, $running->connection), null];
        } catch (Throwable $e) {
            return [null, sprintf(
                'the private server was NOT confirmed stopped: %s Its ownership record was deliberately retained, '
                    .'which refuses the next start in this workspace until an operator resolves it.',
                $e->getMessage(),
            )];
        }
    }
}
