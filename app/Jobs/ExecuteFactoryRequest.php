<?php

namespace App\Jobs;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Execution\ExecutionFailure;
use App\Execution\ExecutionTimeouts;
use App\Execution\PreparationNotRecorded;
use App\Execution\StrategyDidNotConclude;
use App\Execution\StrategyExecutionRefused;
use App\Execution\StrategyExecutor;
use App\Execution\StrategyResolver;
use App\Intake\UnavailableRepositoryException;
use App\Models\EngineeringInvocation;
use App\Models\FactoryRequest;
use App\Models\Repository;
use App\Workspaces\GitReference;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The execution entry point: where qualified work acquires somewhere to work,
 * and has its strategy executed there.
 *
 * It claims one accepted, qualified request, acquires its registered
 * repository's source at the effective reference qualification was admitted
 * against, provisions the development environment that checkout declares, and
 * records the result on the request. Then, if the Factory has an
 * implementation of the strategy that is enabled, it hands the request to
 * {@see StrategyExecutor}. A strategy the Factory only recognises leaves the
 * request `prepared`: it has an environment, and nothing has been attempted in
 * it. This job grants no permission to publish and holds no methodology.
 *
 * Like qualification, it takes nothing but a request ID:
 *
 *   ExecuteFactoryRequest::dispatch($factoryRequest->id);
 *
 * Everything it acts on it reads from the persisted request. The queue payload
 * is never a source of work information: a strategy identifier, a repository
 * credential, a Git reference or natural-language instructions arriving through
 * the message would be a second, unvalidated route into execution, and only
 * what qualification committed is authoritative. What the message does carry is
 * the workspace identifier this delivery would reserve and the identifier its
 * strategy execution would have, which the job generates for itself — internal
 * tokens, not work information, and fixed at construction so that a redelivery
 * and the failure callback agree on them. **Holding them proves nothing about
 * who is working**: a redelivery holds them too. See {@see self::failed()}.
 *
 * Eligibility is re-checked on delivery, because the message proves only that
 * something once dispatched it. A request that no longer exists, is not
 * `qualified`, carries an unsupported strategy or carries a decision that is
 * not an acceptance is rejected and acknowledged: redelivery cannot make any of
 * those true, so retrying would only repeat the same rejection.
 *
 * The order of what follows is the whole design:
 *
 * 1. **Claim**, atomically, reserving a workspace identifier. Nothing external
 *    has happened yet, and a duplicate delivery stops here.
 * 2. **Preflight** the repository, from persisted registry facts alone.
 * 3. **Record** where the workspace will be, before it exists.
 * 4. **Acquire** the source, then record the exact commit — before provisioning.
 * 5. **Provision** the environment, then record it and become `prepared`.
 * 6. **Execute** the strategy, if there is one to execute. Only the delivery
 *    that did everything above gets here.
 *
 * An executable strategy is refused before the claim when the configured
 * timeouts could not contain it. Finding that out from a killed worker leaves
 * engineering work running that nobody is watching.
 *
 * Every write after the claim is guarded by the reserved identifier and by the
 * request still being `preparing`, so only the attempt that claimed the request
 * can record anything about it, and a stale delivery cannot overwrite a
 * prepared request or touch another request's state.
 *
 * One attempt, no automatic retries, and no automatic recovery of any kind. A
 * clone, a build or a readiness check that failed is not retried: it has
 * external side effects and repeating it would multiply them. A worker killed
 * abruptly leaves the request `preparing` or `executing`, which is an observable
 * interrupted state requiring an operator — nothing reclaims it, nothing expires
 * the claim and nothing rebuilds the environment. The queue eventually delivers
 * the message again, which fails it and changes nothing else.
 */
class ExecuteFactoryRequest implements ShouldQueue
{
    use Queueable;

    /**
     * One attempt. Workspace preparation clones repositories and builds
     * containers; an automatic second attempt would do both again.
     */
    public int $tries = 1;

    /**
     * Wall-clock limit for the whole attempt, read by the worker from here.
     *
     * It bounds the *sum* of preparation and the strategy, and it must stay
     * below the queue's retry-after; see {@see ExecutionTimeouts}. Fixed when
     * the job is dispatched, so that is the value a strategy is held to.
     */
    public int $timeout;

    /**
     * The workspace this delivery would reserve, and its ownership token.
     *
     * Generated when the job is **constructed**, not when it runs, and
     * serialised with the message — exactly like the qualification claim ID. A
     * redelivery of the same message therefore carries the same token, so the
     * failure callback can establish ownership, and the claim's "no workspace
     * association" guard is what actually stops a second workspace from being
     * allocated.
     */
    public readonly string $workspaceId;

    /**
     * The identity this delivery's strategy execution would have.
     *
     * A different identity from the workspace's, generated at the same moment
     * and for the same reason. It entitles nobody to a second execution.
     * Missing from a message dispatched before it existed.
     */
    public readonly string $strategyExecutionId;

    /**
     * The workspace this process claimed, while the attempt that did is not over.
     *
     * In memory on purpose: the failure callback runs on a fresh copy of the
     * message, so nothing serialised can tell it whether it is running inside
     * the attempt that did the work.
     */
    private static ?string $claimedHere = null;

    public function __construct(
        public readonly string $factoryRequestId,
        ?string $workspaceId = null,
    ) {
        $this->workspaceId = $workspaceId ?? (string) Str::ulid();
        $this->strategyExecutionId = (string) Str::ulid();
        $this->timeout = (int) config('factory.execution.job_timeout');

        $this->onQueue(config('factory.execution.queue'));
    }

    public function handle(WorkspaceManager $workspaces, StrategyResolver $strategies, StrategyExecutor $executor): void
    {
        self::$claimedHere = null;

        $request = FactoryRequest::find($this->factoryRequestId);

        if ($request === null) {
            Log::warning('Rejected an execution delivery for an unknown factory request.', [
                'factory_request_id' => $this->factoryRequestId,
            ]);

            return;
        }

        if (! $this->isEligible($request)) {
            return;
        }

        $unavailable = $strategies->unavailable($request->strategy);

        if ($unavailable === null && ! $this->configurationPermitsExecution($request, $strategies)) {
            return;
        }

        if (! $request->claimForExecution($this->workspaceId)) {
            // Either a redelivery of a claim already made, or the request moved
            // out of `qualified` between the checks above and the write. Both
            // mean this delivery must do nothing — and in particular must not
            // allocate a workspace of its own.
            Log::info('Ignored a duplicate execution delivery for a factory request.', [
                'factory_request_id' => $request->id,
                'status' => $request->status->value,
                'workspace_id' => $request->workspace_id,
                'execution_received_at' => $request->execution_received_at?->toIso8601String(),
            ]);

            return;
        }

        Log::info('Claimed a qualified factory request for workspace preparation.', [
            'factory_request_id' => $request->id,
            'strategy' => $request->strategy,
            'workspace_id' => $this->workspaceId,
        ]);

        self::$claimedHere = $this->workspaceId;

        if (! $this->prepare($request, $workspaces)) {
            return;
        }

        if ($unavailable !== null) {
            Log::info('Left a factory request prepared: its strategy is not one the Factory executes.', [
                'factory_request_id' => $request->id,
                'strategy' => $request->strategy,
                'reason' => $unavailable,
            ]);

            return;
        }

        $this->executeStrategy($request, $executor);
    }

    /**
     * Whether the strategy's own settings are usable, this attempt has time for
     * it, and the queue would wait for that.
     *
     * Asked before anything is claimed, so a refused request stays `qualified`
     * and can be dispatched again once the configuration is put right.
     */
    private function configurationPermitsExecution(FactoryRequest $request, StrategyResolver $strategies): bool
    {
        try {
            $strategies->resolve($request->strategy);

            $problem = ExecutionTimeouts::for(
                (string) $request->strategy, $this->timeout, $this->job?->getConnectionName(),
            )->problem();

            if ($problem === null) {
                return true;
            }

            throw StrategyExecutionRefused::incompatibleTimeouts($problem);
        } catch (StrategyExecutionRefused $refusal) {
            $this->refused($request, $refusal);

            return false;
        }
    }

    /**
     * Execute the strategy in the environment this attempt has just prepared.
     *
     * What the executor records is the outcome. All that is decided here is
     * what the queue is told: a strategy that concluded is a job that worked,
     * whether or not it satisfied the objective, and everything an operator has
     * to look at is a failed job. An exception from the executor means the
     * outcome was not recorded; it is left to the worker, which fails the job.
     */
    private function executeStrategy(FactoryRequest $request, StrategyExecutor $executor): void
    {
        try {
            $result = $executor->execute($request, $this->strategyExecutionId ?? '');
        } catch (StrategyExecutionRefused $refusal) {
            $this->refused($request, $refusal);

            return;
        }

        if (StrategyDidNotConclude::describes($result)) {
            $this->fail(new StrategyDidNotConclude($request->id, $this->strategyExecutionId, $result));
        }
    }

    /** Nothing was executed, and the request is as it was. An operator has to know. */
    private function refused(FactoryRequest $request, StrategyExecutionRefused $refusal): void
    {
        Log::error('Refused to execute the strategy of a factory request.', [
            'factory_request_id' => $request->id,
            'status' => $request->status->value,
            'strategy' => $request->strategy,
            'reason' => $refusal->reason,
            'detail' => $refusal->getMessage(),
        ]);

        $this->fail($refusal);
    }

    /**
     * Acquire and provision this request's development environment.
     *
     * Reached only by the attempt that claimed the request. Every failure in
     * here is operational: it is recorded under `execution_failure`, the
     * qualification decision and the selected strategy are left alone, and the
     * job is reported as failed so that it appears in the failed-jobs table
     * rather than being quietly acknowledged.
     *
     * @return bool Whether the environment exists and the request says so.
     */
    private function prepare(FactoryRequest $request, WorkspaceManager $workspaces): bool
    {
        try {
            $repository = $this->admittedRepository($request);

            $workspace = $this->acquire($request, $repository, $workspaces);

            $this->provision($request, $workspace, $workspaces);

            return true;
        } catch (WorkspaceException $exception) {
            $this->failPreparation(
                $request,
                // The fallback phase covers only the failures the Workspace
                // Manager raises before it has entered a stage of its own, and
                // all of those happen while claiming the workspace directory.
                ExecutionFailure::fromWorkspace($exception, ExecutionFailure::WORKSPACE_ALLOCATION),
                $exception,
            );
        } catch (UnavailableRepositoryException $exception) {
            $this->failPreparation(
                $request,
                ExecutionFailure::repositoryUnavailable($exception->reason, $exception->getMessage()),
                $exception,
            );
        } catch (PreparationNotRecorded $exception) {
            // The environment, or the checkout, is real and the request does
            // not say so. Nothing is deleted and nothing is recorded over the
            // top of whoever did move the request: this is reported, loudly,
            // and left for an operator.
            Log::error('A factory request could not record its workspace preparation.', [
                'factory_request_id' => $request->id,
                'workspace_id' => $this->workspaceId,
                'status' => $request->fresh()?->status->value,
                'reason' => $exception->getMessage(),
            ]);

            $this->fail($exception);
        }

        return false;
    }

    /*
    |--------------------------------------------------------------------------
    | Repository availability preflight
    |--------------------------------------------------------------------------
    */

    /**
     * The registered repository this request was admitted against, if the
     * Factory may still work on it.
     *
     * Persisted facts only, and the same ones intake and qualification already
     * ask for: an association, an effective reference, a registration that is
     * enabled, a recorded successful verification and a stored credential. No
     * GitHub call, no clone, no credential decryption and no AI — the Workspace
     * Manager performs the identity and access checks itself, with the
     * repository's own credential, and duplicating them here would cost a round
     * trip to learn nothing new. Comprehensive repository verification is not
     * repeated either: it is an onboarding decision, not a per-request one.
     *
     * Administrative availability is a gate on *beginning* work. A repository
     * disabled after this point does not terminate a preparation already under
     * way, and nothing monitors it for one.
     *
     * @throws UnavailableRepositoryException
     */
    private function admittedRepository(FactoryRequest $request): Repository
    {
        $repositoryId = (string) $request->repository_id;
        $repository = $request->repository()->first();

        if ($repository === null) {
            // Either a request recorded before repository targeting became
            // mandatory, or one whose registration has since been removed.
            // Neither becomes executable by being delivered.
            throw UnavailableRepositoryException::notRegistered($repositoryId);
        }

        if (! $repository->enabled) {
            throw UnavailableRepositoryException::disabled($repositoryId);
        }

        if (! $repository->hasBeenVerified()) {
            throw UnavailableRepositoryException::notVerified($repositoryId);
        }

        if (! $repository->hasCredentials()) {
            throw UnavailableRepositoryException::withoutCredentials($repositoryId);
        }

        // The effective reference was validated at admission and is immutable,
        // so this is a guard rather than a decision; it is asked because the
        // alternative is handing an unusable value to Git.
        if (! GitReference::isValid((string) $request->target_ref)) {
            throw UnavailableRepositoryException::unusableDefaultBranch($repositoryId);
        }

        return $repository;
    }

    /*
    |--------------------------------------------------------------------------
    | Source acquisition
    |--------------------------------------------------------------------------
    */

    /**
     * Acquire the request's registered repository at its effective reference.
     *
     * The reference is passed explicitly and comes from the request, never from
     * the repository's *current* default branch: a request admitted against
     * `main` stays admitted against `main` however the registration changes
     * afterwards.
     *
     * The workspace location is persisted before anything creates it, and the
     * acquired commit before anything is provisioned from it. A guarded write
     * that does not apply stops preparation where it stands — the workspace is
     * kept exactly as it is, for an operator to inspect.
     *
     * @throws WorkspaceException
     * @throws PreparationNotRecorded
     */
    private function acquire(
        FactoryRequest $request,
        Repository $repository,
        WorkspaceManager $workspaces,
    ): Workspace {
        $path = Workspace::pathFor($this->workspaceId);

        if (! $request->recordWorkspaceLocation($this->workspaceId, $path)) {
            throw PreparationNotRecorded::workspaceLocation();
        }

        $workspace = $workspaces->checkout($repository, (string) $request->target_ref, $this->workspaceId);

        if (! $request->recordAcquiredSource($this->workspaceId, $workspace->commit)) {
            throw PreparationNotRecorded::acquiredSource($workspace->commit);
        }

        Log::info('Acquired the source for a factory request.', [
            'factory_request_id' => $request->id,
            'workspace_id' => $workspace->id,
            'source_commit' => $workspace->commit,
            'branch' => $workspace->branch,
        ]);

        return $workspace;
    }

    /*
    |--------------------------------------------------------------------------
    | Environment provisioning
    |--------------------------------------------------------------------------
    */

    /**
     * Provision the environment the acquired checkout declares, and record it.
     *
     * The same Workspace Manager operation the administrative prepare command
     * uses, with the same Development Environment Contract checks and the same
     * readiness verification. Every accepted request gets the identical
     * process: there are no strategy-dependent workspace profiles.
     *
     * The environment is deliberately left running afterwards, whatever becomes
     * of the strategy. Releasing it is an explicit act of an operator's, with
     * "php artisan factory:workspace:release".
     *
     * @throws WorkspaceException
     * @throws PreparationNotRecorded
     */
    private function provision(
        FactoryRequest $request,
        Workspace $workspace,
        WorkspaceManager $workspaces,
    ): void {
        $prepared = $workspaces->provision($workspace);

        if (! $request->recordPreparedWorkspace($this->workspaceId, FactoryRequest::environmentOf($prepared))) {
            throw PreparationNotRecorded::preparedEnvironment($prepared);
        }

        Log::info('Prepared a development environment for a factory request.', [
            'factory_request_id' => $request->id,
            'workspace_id' => $workspace->id,
            'container_id' => $prepared->shortContainerId(),
            'source_commit' => $workspace->commit,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Failure
    |--------------------------------------------------------------------------
    */

    /**
     * Record one operational preparation failure, and report the job failed.
     *
     * The write is guarded by the same ownership token as every other
     * preparation write, so it cannot mark a prepared request as failed and
     * cannot reach a request this attempt does not own. Nothing is cleaned up:
     * the checkout, the working branch, the container and any retained
     * diagnostics are all left where they are.
     */
    private function failPreparation(
        FactoryRequest $request,
        ExecutionFailure $failure,
        Throwable $exception,
    ): void {
        $recorded = $request->recordExecutionFailure(
            $this->workspaceId,
            $failure->toArray(now()->toIso8601String()),
        );

        Log::error('Workspace preparation failed for a factory request.', [
            'factory_request_id' => $request->id,
            'workspace_id' => $this->workspaceId,
            'phase' => $failure->phase,
            'type' => $failure->type,
            'container_id' => $failure->containerId,
            'diagnostics_path' => $failure->diagnosticsPath,
            'recorded' => $recorded,
            // The Workspace Manager writes its own sentences and forwards no
            // subprocess output, so this is safe to log in full — including the
            // host paths the API representation withholds.
            'reason' => $exception->getMessage(),
        ]);

        $this->fail($exception);
    }

    /**
     * Mark a preparation failed once the queue has given up on this job.
     *
     * Reached after a timeout, after an uncaught failure, and after this job
     * failed itself above — and also when a message whose first delivery never
     * ended is delivered again. That one carries the same identifiers, and the
     * worker that has them may still be working or may be dead. Nothing here
     * can tell, so only a callback running inside the process that made the
     * claim writes anything.
     *
     * The write is the same guarded one as every other, so a callback for a
     * request that has since been prepared, and a second call after
     * {@see self::failPreparation()} recorded the specific failure, write
     * nothing either.
     *
     * A request found `executing` is left that way even by its own attempt.
     * After a timeout this process is about to be killed, and what its strategy
     * left working in the container is not known. That status is what keeps the
     * workspace from being given to anything else.
     */
    public function failed(?Throwable $exception): void
    {
        $request = FactoryRequest::find($this->factoryRequestId);

        if ($request === null) {
            return;
        }

        if (self::$claimedHere !== $this->workspaceId) {
            Log::warning('An execution delivery failed without having claimed its factory request. Nothing was changed.', [
                'factory_request_id' => $request->id,
                'status' => $request->status->value,
                'exception' => $exception === null ? null : $exception::class,
            ]);

            return;
        }

        self::$claimedHere = null;

        if ($request->status === FactoryRequestStatus::Executing) {
            Log::error('An execution attempt ended and the outcome of its strategy is not recorded. The request keeps its workspace until an operator resolves it.', [
                'factory_request_id' => $request->id,
                'workspace_id' => $request->workspace_id,
                'strategy_execution_id' => $request->strategy_execution_id,
                'unresolved_invocation_id' => EngineeringInvocation::activeIn((string) $request->workspace_id)?->getKey(),
                'exception' => $exception === null ? null : $exception::class,
            ]);

            return;
        }

        $failure = ExecutionFailure::fromThrowable($exception);

        if (! $request->recordExecutionFailure($this->workspaceId, $failure->toArray(now()->toIso8601String()))) {
            return;
        }

        Log::error('An execution attempt failed and recorded an operational failure.', [
            'factory_request_id' => $request->id,
            'workspace_id' => $this->workspaceId,
            'phase' => $failure->phase,
            'type' => $failure->type,
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Eligibility
    |--------------------------------------------------------------------------
    */

    /**
     * Whether the persisted request really is accepted, qualified work.
     *
     * Each rejection is logged with the fact that failed, so an operator can
     * tell a mis-dispatched request from one that was reset underneath a
     * message still sitting in the queue.
     */
    private function isEligible(FactoryRequest $request): bool
    {
        if ($request->status !== FactoryRequestStatus::Qualified) {
            Log::warning('Rejected an execution delivery for a factory request that is not qualified.', [
                'factory_request_id' => $request->id,
                'status' => $request->status->value,
            ]);

            return false;
        }

        if (QualificationStrategy::tryFrom((string) $request->strategy) === null) {
            Log::warning('Rejected an execution delivery for a factory request with an unsupported strategy.', [
                'factory_request_id' => $request->id,
                'strategy' => $request->strategy,
            ]);

            return false;
        }

        if (($request->qualification_result['accepted'] ?? null) !== true) {
            Log::warning('Rejected an execution delivery for a factory request whose decision is not an acceptance.', [
                'factory_request_id' => $request->id,
            ]);

            return false;
        }

        return true;
    }
}
