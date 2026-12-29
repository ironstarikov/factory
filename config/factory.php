<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Intake
    |--------------------------------------------------------------------------
    |
    | The HTTP intake endpoint accepts remote work for the Factory, so it is
    | never unauthenticated. Requests must present the shared secret below as
    | a bearer token. When no secret is configured the endpoint refuses every
    | request rather than falling open.
    |
    */

    'intake' => [
        'token' => env('FACTORY_INTAKE_TOKEN'),

        // Queue that the queue-based intake entry point is dispatched onto.
        'queue' => env('FACTORY_INTAKE_QUEUE', 'default'),

        // Maximum size of one encoded intake envelope, in bytes. Context is
        // where a request carries its specifications, logs, schemas and code
        // excerpts, so the limit is generous rather than tight: 1 MiB. It is
        // measured on the encoded envelope, so it bounds the whole submission
        // rather than any one field, and it applies identically to both entry
        // points. It is an intake limit only and says nothing about what an AI
        // provider's context window can accept.
        'max_payload_bytes' => env('FACTORY_INTAKE_MAX_PAYLOAD_BYTES', 1048576),
    ],

    /*
    |--------------------------------------------------------------------------
    | Workspace
    |--------------------------------------------------------------------------
    |
    | Root directory under which the Factory will keep its working copies. It
    | is provisioned by the sysadmin and owned by the identity that runs the
    | Factory workers; nothing in the application creates or repairs it. The
    | default lives under the application's storage directory, which is outside
    | the document root and therefore not publicly reachable.
    |
    | "php artisan factory:doctor" reports whether it exists, is a directory,
    | is writable by the diagnosing identity, and how much space it has.
    |
    */

    'workspace' => [
        'root' => env('FACTORY_WORKSPACE_ROOT', storage_path('factory/workspaces')),
    ],

    /*
    | Each workspace is one directory under that root, named after a generated
    | ULID and created 0700, holding the repository checkout at
    | "{root}/{workspace-id}/repository". The Factory creates the individual
    | workspace directories and nothing above them.
    */

    /*
    |--------------------------------------------------------------------------
    | Diagnostics
    |--------------------------------------------------------------------------
    |
    | Every external command the Doctor runs is bounded by this timeout, so an
    | unreachable daemon or a hung CLI surfaces as a failed check rather than a
    | diagnostic run that never returns.
    |
    */

    'doctor' => [
        'timeout' => env('FACTORY_DOCTOR_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Repository registry
    |--------------------------------------------------------------------------
    |
    | The Factory works only on repositories an administrator has registered
    | with "php artisan factory:repository:add", each with its own GitHub
    | personal access token. Every GitHub call made on a repository's behalf is
    | bounded by this timeout, so an unreachable GitHub surfaces as a failed
    | registration rather than a command that never returns.
    |
    */

    'repositories' => [
        'timeout' => env('FACTORY_GITHUB_TIMEOUT', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Git
    |--------------------------------------------------------------------------
    |
    | Every Git subprocess the Workspace Manager runs is bounded by this
    | timeout. It is deliberately not the Doctor's or the registry's: those
    | bound a version banner and a metadata request, where ten or fifteen
    | seconds is generous, whereas this one has to bound a full clone of a
    | repository whose size the Factory does not get to choose.
    |
    | Ten minutes is the default. It is a ceiling, not a budget: a clone that
    | reaches it has almost certainly stalled rather than merely been large,
    | but a genuinely large repository on a slow link is a reason to raise it.
    | The same value bounds the cheap local operations — reference resolution,
    | branch creation, verification — which finish in milliseconds; giving each
    | of those a timeout of its own would be configuration without a question
    | behind it.
    |
    */

    'git' => [
        'timeout' => env('FACTORY_GIT_TIMEOUT', 600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Development environments
    |--------------------------------------------------------------------------
    |
    | A workspace's development environment is provisioned from the acquired
    | repository's own ".devcontainer/devcontainer.json", through the standard
    | Dev Container CLI, and every one of those operations is bounded here.
    |
    | These are deliberately not the Doctor's timeouts, and deliberately not
    | the Git one either. Provisioning builds or pulls an image, installs the
    | repository's features and then runs its own preparation hooks —
    | dependencies, local configuration, development databases — which can take
    | far longer than any metadata request or clone, so half an hour is the
    | default ceiling. A development command gets fifteen minutes, which is a
    | test suite rather than a greeting. Release only stops and removes
    | containers, which is quick, and the same value bounds every short Docker
    | inspection the Factory makes.
    |
    | A ceiling is not a budget: an environment that reaches one has almost
    | certainly stalled rather than merely been slow.
    |
    | Workspace preparation runs both from an administrative command and on the
    | execution queue, so the timeouts below sit inside the execution job's own
    | wall-clock limit: that limit must exceed them, and the queue's retry-after
    | (or an SQS visibility timeout) must exceed it in turn — see the ordering
    | documented further down. A worker killed halfway through a container build
    | leaves containers behind that nothing will release on its own, and the
    | request that owns them stays "preparing" for an operator to deal with.
    |
    */

    'devcontainer' => [
        // Seconds "devcontainer up", and the configuration read that precedes
        // it, may take.
        'provision_timeout' => env('FACTORY_DEVCONTAINER_PROVISION_TIMEOUT', 1800),

        // Seconds one "devcontainer exec" command may take.
        'command_timeout' => env('FACTORY_DEVCONTAINER_COMMAND_TIMEOUT', 900),

        // Seconds one Docker inspection, stop or removal may take.
        'release_timeout' => env('FACTORY_DEVCONTAINER_RELEASE_TIMEOUT', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Qualification
    |--------------------------------------------------------------------------
    |
    | Qualification classifies a recorded request against the supported
    | strategy catalogue using the Laravel AI SDK. The provider named here must
    | exist in "ai.providers" and must have an API key configured; without one
    | the job fails the request immediately rather than retrying against a
    | provider that can never answer.
    |
    | Leaving the model empty uses the cheapest text model the provider
    | offers, which is what this three-field classification needs.
    |
    */

    'qualification' => [
        'provider' => env('FACTORY_QUALIFICATION_PROVIDER', 'openai'),

        'model' => env('FACTORY_QUALIFICATION_MODEL'),

        // Queue that the qualification job is dispatched onto.
        'queue' => env('FACTORY_QUALIFICATION_QUEUE', 'default'),

        // How long to wait for the provider to answer, in seconds.
        'timeout' => env('FACTORY_QUALIFICATION_TIMEOUT', 60),

        // Per-attempt limit for the whole job. It must exceed the provider
        // timeout above, so a slow provider surfaces as a retryable provider
        // error rather than as a worker killed mid attempt, and it must stay
        // below the queue's retry-after, so the backend never redelivers a
        // job that is still running. See the ordering note below.
        'job_timeout' => env('FACTORY_QUALIFICATION_JOB_TIMEOUT', 120),

        // Bounded retries for technical failures. A denial never retries.
        'tries' => env('FACTORY_QUALIFICATION_TRIES', 3),

        // Seconds to wait before each subsequent attempt.
        'backoff' => [10, 30],

        // How long a claim on a request stays valid. A worker that dies mid
        // qualification leaves the request in "qualifying"; once the claim is
        // this old, a new attempt may reclaim it, so an interrupted
        // qualification is recoverable by re-dispatching the job.
        'lease' => env('FACTORY_QUALIFICATION_LEASE', 7200),
    ],

    /*
    |--------------------------------------------------------------------------
    | Execution
    |--------------------------------------------------------------------------
    |
    | The execution entry point receives qualified work and acquires a complete,
    | independent development environment for it: it claims the request, checks
    | out its registered repository at the effective reference the request was
    | admitted against, and provisions the environment that checkout declares.
    | It runs no strategy.
    |
    | Execution gets a queue of its own, defaulting to "execution", because a
    | preparation can occupy a worker for the better part of an hour and intake
    | and qualification must not queue behind one. That means a worker has to be
    | running on it — see the README for the startup commands.
    |
    | The job timeout bounds the *whole* attempt: source acquisition,
    | configuration interpretation, provisioning and readiness verification
    | together. It is therefore necessarily larger than any one of the Git and
    | Dev Container timeouts above — a single subprocess timeout is not the
    | preparation time budget — and it must stay below the queue's retry-after,
    | or the backend will redeliver a preparation that is still running.
    |
    | Ninety minutes is the default. It is an operational ceiling, not a promise
    | that every supported repository can prepare within it: a repository whose
    | own build and preparation hooks take longer than this is a repository an
    | operator has to raise the limit for, deliberately.
    |
    | One attempt only, which is not configurable. Preparation clones
    | repositories and builds containers, so an automatic retry would repeat
    | both; recovery is an explicit administrative decision.
    |
    */

    'execution' => [
        // Queue that the execution entry point is dispatched onto.
        'queue' => env('FACTORY_EXECUTION_QUEUE', 'execution'),

        // Per-attempt limit for the whole of workspace preparation.
        'job_timeout' => env('FACTORY_EXECUTION_JOB_TIMEOUT', 5400),
    ],

    /*
    |--------------------------------------------------------------------------
    | Internal pipeline handovers
    |--------------------------------------------------------------------------
    |
    | Intake scheduling qualification, and qualification scheduling execution,
    | are internal handovers, and each is committed in the same database
    | transaction as the record it belongs to. That requires the default queue
    | connection ("queue.default") to use the "database" driver, to store its
    | jobs on the same database connection as factory requests, and not to
    | dispatch after commit.
    |
    | App\Queue\InternalQueue asserts all three before anything is written, so
    | an incompatible configuration fails clearly instead of silently degrading
    | to a non-atomic handover. The driver is not configurable here on purpose:
    | the requirement is a property of the guarantee, not a preference.
    |
    | Incoming requests are a separate concern. An external broker may one day
    | deliver them; it would not change how the Factory hands work between its
    | own steps.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Timeout ordering
    |--------------------------------------------------------------------------
    |
    | The job timeouts above and the queue's own retry-after are one chain, and
    | the defaults keep it in order:
    |
    |   provider timeout (60)
    |     < qualification job timeout (120)
    |       < execution job timeout (5400)
    |         < queue retry-after (5700, "queue.connections.*.retry_after")
    |           < qualification claim lease (7200)
    |
    | Each step exists for a reason. A provider slower than its timeout must
    | surface as an error the attempt can retry, not as a worker killed
    | mid-flight. A queue backend that leases work redelivers a reserved job
    | once its retry-after elapses whether or not the original worker is still
    | running, so a retry-after shorter than the longest job timeout duplicates
    | slow attempts — and for execution a duplicate delivery means a second
    | worker starting on work with live external side effects. The claim lease
    | is last because it only protects a request whose worker never came back;
    | it must outlive every attempt plus its backoff, or a live attempt's claim
    | could be taken from under it.
    |
    | The retry-after is a property of the *connection*, not of one queue, so
    | raising it for execution raises it for intake and qualification too. On a
    | shared connection that is the trade: a short-lived qualification job whose
    | worker is killed mid-attempt is not redelivered for an hour and a half,
    | rather than within a few minutes. The alternative is a second queue
    | connection pointed at the same database with its own retry-after, which is
    | an operator's decision and not a default. Nothing is lost either way — the
    | job stays reserved in the table — only the time before it is picked up
    | again.
    |
    | None of this is enforced at runtime: these are configuration defaults, and
    | an operator who changes one is expected to keep the ordering.
    | "php artisan factory:doctor" asserts it without provisioning a workspace
    | or consuming a queue job, so an incompatible configuration is a failed
    | check rather than a preparation redelivered halfway through a build.
    |
    */

];
