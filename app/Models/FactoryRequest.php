<?php

namespace App\Models;

use App\Enums\FactoryRequestStatus;
use App\Execution\StrategyConstraints;
use App\Execution\StrategyResult;
use App\Intake\ImmutablePayloadException;
use App\Qualification\InputTooLargeException;
use App\Qualification\QualificationConfigurationException;
use App\Qualification\QualificationDecision;
use App\Qualification\UnavailableTargetException;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use Closure;
use Database\Factories\FactoryRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * A request submitted to the Factory.
 *
 * One entity holds both the immutable original submission (`payload`,
 * `external_id`, `submission_id`, `repository_id`, `target_ref`) and the
 * mutable qualification metadata (`status`, `strategy`,
 * `qualification_result`).
 *
 * Targeting is recorded twice, deliberately and not redundantly. The submitted
 * repository ID and the optional submitted reference live inside `payload`,
 * because they are part of what the caller sent and the original submission is
 * never rewritten. `repository_id` and `target_ref` are the Factory's own
 * durable decision: the association the pipeline works from, and the one
 * effective reference settled at admission — which for an omitted reference is
 * the repository's default branch as it stood then, and stays that way however
 * the registration changes afterwards.
 *
 * Nothing else about the repository is copied here. Its name, clone URL,
 * credential, verification record and development environment stay in the
 * registry, reached through {@see self::repository()}.
 *
 * A request recorded before repository targeting became mandatory has null in
 * both columns. Such a request is readable and preserved, and is not
 * executable: qualification refuses it rather than inventing a target, and so
 * does the execution preflight.
 *
 * The same row also carries this request's association with one workspace —
 * `workspace_id`, `workspace_path`, `source_commit`, `workspace_environment`,
 * `workspace_prepared_at` and `execution_failure`. There is no Workspace
 * model, no execution entity and no execution history table: a request has at
 * most one workspace, and the request's own status says where its preparation
 * got to. What is kept is the minimum needed to rebuild the Workspace and
 * PreparedWorkspace objects in a later process; no credential, no Repository
 * model and no subprocess environment is persisted here.
 */
#[Fillable(['external_id', 'submission_id', 'repository_id', 'target_ref', 'payload', 'payload_hash', 'status', 'strategy', 'qualification_result'])]
class FactoryRequest extends Model
{
    /** @use HasFactory<FactoryRequestFactory> */
    use HasFactory, HasUlids;

    /** Attributes that may never change once the request has been recorded. */
    public const IMMUTABLE_ATTRIBUTES = [
        'id', 'external_id', 'submission_id', 'repository_id', 'target_ref', 'payload', 'payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'qualification_result' => 'array',
            'status' => FactoryRequestStatus::class,
            'qualification_started_at' => 'datetime',
            'execution_received_at' => 'datetime',
            'workspace_environment' => 'array',
            'workspace_prepared_at' => 'datetime',
            'execution_failure' => 'array',
            'strategy_started_at' => 'datetime',
            'strategy_finished_at' => 'datetime',
            'strategy_constraints' => 'array',
            'strategy_result' => 'array',
            'strategy_resources' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $request): void {
            foreach (self::IMMUTABLE_ATTRIBUTES as $attribute) {
                if ($request->isDirty($attribute)) {
                    throw new ImmutablePayloadException($attribute);
                }
            }
        });
    }

    /**
     * The repository this request was admitted against.
     *
     * An ordinary relationship, and nothing more: no targeting service and no
     * repository selection abstraction. Null for a request recorded before
     * targeting became mandatory.
     *
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * The engineering invocations performed for this request.
     *
     * One-to-many, and the first such relation in the Factory. A request that
     * is continued across several prompts, or invoked again after an
     * interruption, is one request and several invocations: each keeps its own
     * account of what was asked, what ran and what was left behind, and
     * nothing collapses them onto the request row where the second would
     * overwrite the first.
     *
     * The request's own lifecycle is untouched by any of them. Nothing in
     * engineering invocation reads or writes `status`.
     *
     * @return HasMany<EngineeringInvocation, $this>
     */
    public function engineeringInvocations(): HasMany
    {
        // Newest first, and by identifier where the clock cannot separate
        // them: two invocations of one request may be opened inside the same
        // second, and a ULID is ordered by the moment it was generated.
        return $this->hasMany(EngineeringInvocation::class)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /** Whether this request carries the repository targeting new work requires. */
    public function hasTarget(): bool
    {
        return $this->repository_id !== null && filled($this->target_ref);
    }

    /** The repository ID exactly as it was submitted, which admission then confirmed. */
    public function submittedRepositoryId(): ?string
    {
        return $this->payload['repository_id'] ?? null;
    }

    /** The Git reference the caller submitted, or null if it relied on the default branch. */
    public function submittedRef(): ?string
    {
        return $this->payload['ref'] ?? null;
    }

    /** The natural-language request exactly as it was submitted. */
    public function originalRequest(): string
    {
        return $this->payload['request'];
    }

    /**
     * The submitted context, exactly as it arrived.
     *
     * Any JSON object or array, nested to any depth, with unknown fields
     * preserved. An empty array means no context was submitted — the two are
     * not distinguished, because nothing acts on the difference.
     */
    public function originalContext(): array
    {
        return $this->payload['context'] ?? [];
    }

    /**
     * Qualification has reached a decision that must not be revisited.
     *
     * Every status after `qualified` is in this list as well, and has to be: a
     * request that is being prepared or executed was accepted, and letting it
     * re-enter qualification would hand a request with a live workspace
     * back to the step that decides whether to accept it at all. The claim
     * guard in {@see self::claimForQualification()} enforces the same thing
     * independently, by admitting only `received` and `qualifying`.
     */
    public function hasTerminalQualification(): bool
    {
        return in_array($this->status, [
            FactoryRequestStatus::Qualified,
            FactoryRequestStatus::Preparing,
            FactoryRequestStatus::Prepared,
            FactoryRequestStatus::Executing,
            FactoryRequestStatus::Completed,
            FactoryRequestStatus::Unsuccessful,
            FactoryRequestStatus::Interrupted,
            FactoryRequestStatus::Denied,
        ], strict: true);
    }

    /** The working branch this request's workspace owns; null until one is reserved. */
    public function workingBranch(): ?string
    {
        return $this->workspace_id === null ? null : Workspace::branchName($this->workspace_id);
    }

    /**
     * Atomically take ownership of this request for qualification.
     *
     * The guard is the WHERE clause, not a read-then-write in PHP, so two
     * workers racing for the same request cannot both proceed. A request is
     * claimable when it is still `received`, when this very attempt already
     * holds it (an ordinary job retry), or when a previous claim has outlived
     * the lease because the worker holding it never came back.
     *
     * Returns false when the request is already decided or held by someone
     * else, in which case this attempt must do nothing at all.
     */
    public function claimForQualification(string $claimId, int $leaseSeconds): bool
    {
        $claimed = static::query()
            ->whereKey($this->getKey())
            ->where(function ($query) use ($claimId, $leaseSeconds): void {
                $query->where('status', FactoryRequestStatus::Received->value)
                    ->orWhere(fn ($query) => $query
                        ->where('status', FactoryRequestStatus::Qualifying->value)
                        ->where('qualification_claim_id', $claimId))
                    ->orWhere(fn ($query) => $query
                        ->where('status', FactoryRequestStatus::Qualifying->value)
                        ->where('qualification_started_at', '<=', now()->subSeconds($leaseSeconds)));
            })
            ->update([
                'status' => FactoryRequestStatus::Qualifying->value,
                'qualification_claim_id' => $claimId,
                'qualification_started_at' => now(),
                'updated_at' => now(),
            ]) === 1;

        if ($claimed) {
            $this->refresh();
        }

        return $claimed;
    }

    /**
     * Record a validated decision, ending qualification.
     *
     * Guarded by the same claim: a worker whose lease expired and was taken
     * over cannot come back and overwrite the decision of the worker that
     * replaced it.
     */
    public function recordQualificationDecision(QualificationDecision $decision, string $claimId): bool
    {
        return $this->writeQualificationOutcome($claimId, [
            'status' => $decision->accepted
                ? FactoryRequestStatus::Qualified->value
                : FactoryRequestStatus::Denied->value,
            'strategy' => $decision->strategy?->value,
            'qualification_result' => $this->encodeJson($decision->toArray()),
        ]);
    }

    /**
     * Record that qualification could not be completed for technical reasons.
     *
     * What is kept is deliberately thin: the exception type, a description the
     * Factory wrote itself, and the attempt count. Nothing derived from a
     * provider response, a request body or an exception's own message reaches
     * this column — see {@see self::safeFailureMessage()}.
     */
    public function recordQualificationFailure(?Throwable $exception, int $attempts, string $claimId): bool
    {
        return $this->writeQualificationOutcome($claimId, [
            'status' => FactoryRequestStatus::Failed->value,
            'strategy' => null,
            'qualification_result' => $this->encodeJson([
                'accepted' => null,
                'strategy' => null,
                'failure' => [
                    'type' => $exception === null ? 'Unknown' : class_basename($exception),
                    'message' => self::safeFailureMessage($exception),
                    'attempts' => $attempts,
                ],
            ]),
        ]);
    }

    /**
     * A failure description safe to persist and to serve over the API.
     *
     * Only messages the Factory composed itself are kept verbatim, and those
     * interpolate nothing but a configured provider name or an internal ID. Every other message
     * is replaced by the exception's class name alone.
     *
     * The AI SDK's exceptions are not treated as safe. Their messages are
     * written by the SDK, not by this application, and nothing stops one from
     * quoting the provider's response — which may echo the prompt, and with it
     * the submitted context. A qualification result is read back by callers
     * over the status endpoint, so it is the wrong place to take that chance.
     * Operational detail lives in the log and the failed-jobs table instead.
     */
    private static function safeFailureMessage(?Throwable $exception): string
    {
        if ($exception === null) {
            return 'Qualification did not complete.';
        }

        $authoredHere = $exception instanceof QualificationConfigurationException
            || $exception instanceof InputTooLargeException
            || $exception instanceof UnavailableTargetException;

        return $authoredHere
            ? $exception->getMessage()
            : sprintf('Qualification failed with a [%s].', class_basename($exception));
    }

    /*
    |--------------------------------------------------------------------------
    | Workspace preparation
    |--------------------------------------------------------------------------
    |
    | Four guarded writes, in the order preparation makes them. The first
    | claims the request and reserves its workspace identifier; the other three
    | are guarded by that identifier, so only the attempt that claimed the
    | request may record anything about its preparation. There is no execution
    | entity, no workspace table and no second state machine: this is the
    | request's own status column and a WHERE clause.
    |
    */

    /**
     * Atomically claim this qualified request for execution, reserving one
     * workspace.
     *
     * The guard is the WHERE clause rather than a read-then-write, so two
     * deliveries racing for the same request cannot both proceed and cannot
     * both allocate a workspace. Three conditions have to hold, and each rules
     * out a specific delivery the Factory must ignore:
     *
     * - still `qualified` — not already preparing, prepared, denied, failed or
     *   reset by an operator;
     * - no execution receipt — which also excludes a historical request whose
     *   handover was already consumed by the placeholder entry point that
     *   recorded receipt and did nothing else. Those are deliberately not
     *   picked up and prepared behind an operator's back;
     * - no workspace association — belt and braces with the unique index, and
     *   what makes a repeated claim with a *different* reserved identifier
     *   impossible.
     *
     * The reserved identifier doubles as the ownership token for everything
     * that follows. Nothing external has happened when this commits: no clone,
     * no container, not even a directory.
     */
    public function claimForExecution(string $workspaceId): bool
    {
        $claimed = static::query()
            ->whereKey($this->getKey())
            ->where('status', FactoryRequestStatus::Qualified->value)
            ->whereNull('execution_received_at')
            ->whereNull('workspace_id')
            ->update([
                'status' => FactoryRequestStatus::Preparing->value,
                'execution_received_at' => now(),
                'workspace_id' => $workspaceId,
                'updated_at' => now(),
            ]) === 1;

        $this->refresh();

        return $claimed;
    }

    /**
     * Record where the reserved workspace will be, before anything creates it.
     *
     * Written first so that a worker killed during a clone still leaves a
     * request that says which directory to go and look in. The path is derived
     * from the workspace identifier and the configured root, never supplied by
     * a caller.
     */
    public function recordWorkspaceLocation(string $workspaceId, string $path): bool
    {
        return $this->writePreparation($workspaceId, ['workspace_path' => $path]);
    }

    /**
     * Record the exact commit the source was acquired at.
     *
     * Persisted between checkout and provisioning, on purpose: a workspace
     * whose environment then fails still records what was acquired, and the
     * commit is what makes the checkout reconstructable.
     */
    public function recordAcquiredSource(string $workspaceId, string $commit): bool
    {
        return $this->writePreparation($workspaceId, ['source_commit' => $commit]);
    }

    /**
     * Record a prepared development environment, ending preparation.
     *
     * The one transition into `prepared`, and only the owning preparation may
     * make it. Prepared means the environment exists and passed readiness
     * verification — not that the requested engineering objective has been
     * achieved, and not that the environment is still running now.
     *
     * @param  array<string, mixed>  $environment  Non-sensitive environment metadata.
     */
    public function recordPreparedWorkspace(string $workspaceId, array $environment): bool
    {
        return $this->writePreparation($workspaceId, [
            'status' => FactoryRequestStatus::Prepared->value,
            'workspace_environment' => $this->encodeJson($environment),
            'workspace_prepared_at' => now(),
        ]);
    }

    /**
     * Record that preparation failed for operational reasons.
     *
     * Guarded exactly like the writes above, which is what stops a stale
     * delivery or an unrelated failure callback from marking a successfully
     * prepared request as failed, or touching another request's state at all.
     *
     * The qualification decision and the selected strategy are untouched. The
     * Factory accepted this work; it could not get an environment for it, and
     * those are different statements.
     *
     * @param  array<string, mixed>  $failure
     */
    public function recordExecutionFailure(string $workspaceId, array $failure): bool
    {
        return $this->writePreparation($workspaceId, [
            'status' => FactoryRequestStatus::Failed->value,
            'execution_failure' => $this->encodeJson($failure),
        ]);
    }

    /**
     * One guarded preparation write: this workspace, and still preparing.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function writePreparation(string $workspaceId, array $attributes): bool
    {
        $written = static::query()
            ->whereKey($this->getKey())
            ->where('status', FactoryRequestStatus::Preparing->value)
            ->where('workspace_id', $workspaceId)
            ->update($attributes + ['updated_at' => now()]) === 1;

        if ($written) {
            $this->refresh();
        }

        return $written;
    }

    /*
    |--------------------------------------------------------------------------
    | Strategy execution
    |--------------------------------------------------------------------------
    |
    | Two guarded writes: one claim, one result. The execution identifier is
    | the ownership token, exactly as the workspace identifier is for
    | preparation, and it is never cleared. Between the two the request is
    | `executing`, which is also what says its strategy owns the workspace.
    |
    */

    /** The request whose strategy owns this workspace, whether or not its process is still alive. */
    public static function executingIn(string $workspaceId): ?self
    {
        return static::query()
            ->where('workspace_id', $workspaceId)
            ->where('status', FactoryRequestStatus::Executing->value)
            ->first();
    }

    /**
     * Run something while nothing else may claim this request or admit an invocation to its workspace.
     *
     * The transaction begins with a write that changes nothing, rather than
     * with `SELECT … FOR UPDATE`, which SQLite does not have. Everything read
     * after it is current on SQLite, MySQL and PostgreSQL alike.
     *
     * @template T
     *
     * @param  Closure(self): T  $callback  Given this request as it now is.
     * @return T
     */
    public function whileLocked(Closure $callback): mixed
    {
        return $this->getConnection()->transaction(function () use ($callback): mixed {
            static::query()->whereKey($this->getKey())->toBase()->update(['id' => new Expression('id')]);

            return $callback(static::query()->findOrFail($this->getKey()));
        });
    }

    /**
     * Atomically claim this prepared request for its one strategy execution.
     *
     * The absent execution identifier is checked as well as the status, so a
     * request put back to `prepared` by hand is still not executed twice. The
     * strategy and the workspace are checked because the caller resolved an
     * implementation, and took the workspace's locks, from this copy of them.
     *
     * So is that the repository still takes work, and that no engineering
     * invocation in the workspace is unresolved. An identifier another request
     * already has is not claimed with either.
     */
    public function claimForStrategyExecution(string $executionId, ?StrategyConstraints $constraints = null): bool
    {
        try {
            $claimed = $this->whileLocked(fn (self $current): bool => $current->repository?->isAvailableForWork() === true
                && EngineeringInvocation::activeIn((string) $current->workspace_id) === null
                && static::query()
                    ->whereKey($this->getKey())
                    ->where('status', FactoryRequestStatus::Prepared->value)
                    ->where('strategy', $this->strategy)
                    ->where('workspace_id', $this->workspace_id)
                    ->whereNotNull('workspace_prepared_at')
                    ->whereNull('strategy_execution_id')
                    ->update([
                        'status' => FactoryRequestStatus::Executing->value,
                        'strategy_execution_id' => $executionId,
                        'strategy_started_at' => now(),
                        'strategy_constraints' => $constraints === null ? null : $this->encodeJson($constraints->toArray()),
                        'updated_at' => now(),
                    ]) === 1);
        } catch (UniqueConstraintViolationException) {
            $claimed = false;
        }

        $this->refresh();

        return $claimed;
    }

    /**
     * Record how the strategy ended, ending its execution.
     *
     * Requires this execution and a request that is still `executing`, so a
     * stale attempt cannot reach another's result and no terminal outcome is
     * ever replaced.
     *
     * @param  array<string, mixed>|null  $resources  What the execution used.
     */
    public function recordStrategyResult(
        string $executionId,
        StrategyResult $result,
        int $durationMs,
        ?array $resources = null,
    ): bool {
        $written = static::query()
            ->whereKey($this->getKey())
            ->where('status', FactoryRequestStatus::Executing->value)
            ->where('strategy_execution_id', $executionId)
            ->update([
                'status' => $result->outcome->requestStatus()->value,
                'strategy_result' => $result->toJson(),
                'strategy_resources' => $resources === null ? null : $this->encodeJson($resources),
                'strategy_finished_at' => now(),
                'strategy_duration_ms' => $durationMs,
                'updated_at' => now(),
            ]) === 1;

        if ($written) {
            $this->refresh();
        }

        return $written;
    }

    /*
    |--------------------------------------------------------------------------
    | Reconstructing what was prepared
    |--------------------------------------------------------------------------
    |
    | Strategy execution may happen in a different process from preparation, so
    | the two objects the Workspace Manager returns have to be rebuildable from
    | the persisted request. These two methods are that mechanism in full:
    | there is no workspace repository, no resource discovery and no lookup
    | service.
    |
    | Neither of them touches the filesystem, Docker or GitHub. `prepared` is a
    | record of a successful preparation that happened, not a promise that the
    | container is still running; a caller that is about to use the environment
    | has to establish that for itself.
    |
    */

    /**
     * The source checkout this request acquired, as it was recorded.
     *
     * Every field comes from this request: the reserved workspace identifier,
     * the resolved location, the persisted repository association, the
     * effective reference settled at admission and the commit it resolved to.
     * The working branch is re-derived from the workspace identifier by the
     * same naming convention that created it. Nothing is re-read from the
     * registry, so a repository whose default branch has since changed cannot
     * silently alter what this describes.
     */
    public function acquiredWorkspace(): ?Workspace
    {
        if ($this->workspace_id === null
            || $this->workspace_path === null
            || $this->source_commit === null
            || $this->repository_id === null) {
            return null;
        }

        return new Workspace(
            id: $this->workspace_id,
            repositoryId: $this->repository_id,
            path: $this->workspace_path,
            repositoryPath: Workspace::repositoryPathFor($this->workspace_path),
            reference: (string) $this->target_ref,
            commit: $this->source_commit,
            branch: Workspace::branchName($this->workspace_id),
        );
    }

    /**
     * The prepared development environment this request recorded.
     *
     * Null unless preparation actually completed: a request that failed
     * halfway has a workspace and no environment, and inventing one for it
     * would be claiming a container exists. Nothing is reprovisioned, and a
     * missing or stopped container is not repaired here.
     */
    public function preparedWorkspace(): ?PreparedWorkspace
    {
        $workspace = $this->acquiredWorkspace();
        $environment = $this->workspace_environment;

        if ($workspace === null || ! is_array($environment) || $environment === []) {
            return null;
        }

        return new PreparedWorkspace(
            workspace: $workspace,
            containerId: (string) ($environment['container_id'] ?? ''),
            containerWorkspaceFolder: (string) ($environment['container_workspace_folder'] ?? ''),
            remoteUser: (string) ($environment['remote_user'] ?? ''),
            configPath: (string) ($environment['config_path'] ?? ''),
            idLabels: (array) ($environment['id_labels'] ?? []),
            composeProject: (string) ($environment['compose_project'] ?? ''),
            readiness: (array) ($environment['readiness'] ?? []),
        );
    }

    /**
     * What is kept about a prepared environment, so it can be addressed again.
     *
     * Exactly the identities a later `devcontainer exec` or a release needs,
     * and nothing that is a credential, a Repository model or a subprocess
     * environment. The dev container tooling never receives a Factory secret
     * in the first place, so there is none here to withhold.
     *
     * @return array<string, mixed>
     */
    public static function environmentOf(PreparedWorkspace $prepared): array
    {
        return [
            'container_id' => $prepared->containerId,
            'container_workspace_folder' => $prepared->containerWorkspaceFolder,
            'remote_user' => $prepared->remoteUser,
            'config_path' => $prepared->configPath,
            'id_labels' => $prepared->idLabels,
            'compose_project' => $prepared->composeProject,
            'readiness' => $prepared->readiness,
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    private function writeQualificationOutcome(string $claimId, array $attributes): bool
    {
        $written = static::query()
            ->whereKey($this->getKey())
            ->where('status', FactoryRequestStatus::Qualifying->value)
            ->where('qualification_claim_id', $claimId)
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
     * @param  array<string, mixed>  $value
     */
    private function encodeJson(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
