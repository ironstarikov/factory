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

        // Who an engineering agent's commits are by. Not authentication.
        'author' => [
            'name' => env('FACTORY_GIT_AUTHOR_NAME', 'Dark Factory'),
            'email' => env('FACTORY_GIT_AUTHOR_EMAIL', 'factory@factory.invalid'),
        ],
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
    | Engineering runtime — OpenCode 2
    |--------------------------------------------------------------------------
    |
    | OpenCode 2 is the Factory's engineering runtime, and the Factory
    | distributes it itself: one exact version, one approved artifact per
    | distribution target, each with the SHA-256 digest published in that
    | release's own SHA256SUMS. Nothing here is derived at runtime. There is no
    | "latest" selector, no automatic update, and no path by which a Factory
    | Request or a repository can name a version, a URL or a digest — those
    | come from this file and this file only.
    |
    | Approving a newer release is a deliberate administrative act, documented
    | in the README: verify the release's SHA256SUMS and its SLSA provenance,
    | add the version below with the digests of every artifact to be approved,
    | and only then change FACTORY_OPENCODE_VERSION. Existing workspaces keep
    | the version they were installed with; nothing upgrades them implicitly.
    |
    */

    'opencode' => [
        // The one approved version. Exact, never a range or a tag.
        'version' => env('FACTORY_OPENCODE_VERSION', '2.7.0'),

        // Where release artifacts may be obtained from. A download is refused
        // unless its URL begins with one of these, so an approved release can
        // never be fetched from somewhere else.
        'sources' => [
            'https://github.com/anomalyco/opencode/releases/download/',
        ],

        // How one artifact's URL is built. Both placeholders are substituted
        // from the approved configuration below, never from a caller.
        'url' => 'https://github.com/anomalyco/opencode/releases/download/v{version}/{asset}',

        /*
        | Approved artifacts, by version and distribution target.
        |
        | The digests are the ones published in the release's own SHA256SUMS
        | asset, verified against GitHub's SLSA provenance attestation for that
        | release (workflow ".github/workflows/release.yml", commit
        | 970b8e7a32ed4846141088e528a2eba61fc5fb0a). They are archive digests;
        | the digest of the executable *inside* the archive is recorded when
        | the artifact is extracted, and the two are never conflated.
        |
        | In v2.7.0 upstream publishes the x64 "baseline" archives with content
        | identical to the ordinary x64 archives, so those digests repeat. That
        | is what the release contains; it is recorded, not corrected.
        */
        'releases' => [
            '2.7.0' => [
                'linux-arm64' => [
                    'asset' => 'opencode-linux-arm64.tar.gz',
                    'sha256' => '15ed34ebf68256a86b808ccbd99d32e9ab654186487c06d8199acb662edb498a',
                ],
                'linux-arm64-musl' => [
                    'asset' => 'opencode-linux-arm64-musl.tar.gz',
                    'sha256' => 'f20b75477ccf5240b260adece64540e8b597f7999ee1ff7c0eee8fa029814202',
                ],
                'linux-x64' => [
                    'asset' => 'opencode-linux-x64.tar.gz',
                    'sha256' => 'da3079ad0a80fa2c4c751ac5a14e1d6f7877f2529cbc417a039fe563e7171c60',
                ],
                'linux-x64-musl' => [
                    'asset' => 'opencode-linux-x64-musl.tar.gz',
                    'sha256' => '36e0e3b5ab6675c37cbbb5311b46c295526e64d3bff998725e2dffe44f352383',
                ],
                'linux-x64-baseline' => [
                    'asset' => 'opencode-linux-x64-baseline.tar.gz',
                    'sha256' => 'da3079ad0a80fa2c4c751ac5a14e1d6f7877f2529cbc417a039fe563e7171c60',
                ],
                'linux-x64-baseline-musl' => [
                    'asset' => 'opencode-linux-x64-baseline-musl.tar.gz',
                    'sha256' => '36e0e3b5ab6675c37cbbb5311b46c295526e64d3bff998725e2dffe44f352383',
                ],
            ],
        ],

        // The single file inside each archive. Nothing else is extracted, and
        // an archive containing anything else is refused.
        'executable' => 'opencode',

        /*
        | The Factory-owned host artifact cache.
        |
        | One verified executable per approved version and distribution target,
        | kept outside every repository checkout and outside every workspace,
        | because a 268 MB executable is downloaded once per host and copied
        | into as many containers as there are workspaces. Nothing in it is
        | ever deleted automatically.
        |
        |   {cache}/2.7.0/linux-arm64/opencode
        |   {cache}/2.7.0/linux-arm64/manifest.json
        */
        'cache' => env('FACTORY_OPENCODE_CACHE', storage_path('factory/artifacts/opencode')),

        // Where the executable is installed inside a prepared container. It is
        // root-owned and mode 0755: the development user executes it and does
        // not own it. Not configurable per repository, and never taken from a
        // caller.
        'install_path' => '/opt/factory/bin/opencode',

        /*
        | Timeouts, in seconds.
        |
        | The download bounds a 128 MB transfer over a link the Factory does not
        | choose; the installation timeout bounds each "docker cp" and each
        | "docker exec" the installation makes, of which the copy of a 268 MB
        | executable is the slow one. Both are ceilings, not budgets.
        */
        'download_timeout' => env('FACTORY_OPENCODE_DOWNLOAD_TIMEOUT', 900),
        'install_timeout' => env('FACTORY_OPENCODE_INSTALL_TIMEOUT', 600),

        /*
        |----------------------------------------------------------------------
        | Publishing
        |----------------------------------------------------------------------
        |
        | How long one check inside the container may take, in seconds: whether
        | it can publish, and whether the credential was left behind. The second
        | reads the whole checkout. Nothing here authorises publishing, which is
        | decided for one invocation by whoever starts it.
        |
        */
        'publishing' => [
            'timeout' => env('FACTORY_OPENCODE_PUBLISHING_TIMEOUT', 120),
        ],

        /*
        |----------------------------------------------------------------------
        | Native runtime configuration
        |----------------------------------------------------------------------
        |
        | OpenCode already has a configuration system, and the Factory uses it
        | rather than re-expressing it in PHP. One administrator-owned native
        | OpenCode 2 document — providers, models, variants, prices, agents,
        | subagents, permissions and mandatory policies — is validated on the
        | host and installed into a prepared container at the system location,
        | which the feasibility study demonstrated is the only delivery
        | mechanism a repository-local "opencode.json" cannot lift.
        |
        | The host-side path is administrator-owned and trusted. It is read from
        | this file and from nowhere else: not from a Factory Request payload,
        | not from a repository checkout, not from a command argument, and not
        | from anything an engineering model produces.
        |
        */
        'configuration' => [
            // The administrator-owned native configuration document, on the
            // Factory host. Plain JSON — see "format" in the README.
            'path' => env('FACTORY_OPENCODE_CONFIG', resource_path('opencode/opencode.json')),

            // Where it is installed inside a prepared container. Root-owned,
            // mode 0644, and never configurable per repository or per request.
            'system_path' => '/etc/opencode/opencode.json',

            /*
            | The native runtime state root inside a prepared container.
            |
            | HOME and the XDG directories of the OpenCode process are pointed
            | underneath it, so native session data lives outside the
            | repository checkout and outside the development user's ordinary
            | home. Each workspace has its own container, and therefore its own
            | state; nothing is shared between workspaces.
            |
            |   {state}/home/  config/  data/  cache/  state/
            */
            'state_path' => '/opt/factory/state/opencode',
        ],

        /*
        |----------------------------------------------------------------------
        | The private server process
        |----------------------------------------------------------------------
        |
        | One OpenCode server per invocation, started inside the workspace's own
        | container, bound to container-local loopback, and owned by PID. No
        | host port is published, no global background service is registered and
        | no port coordination is needed: two workspaces may bind the same port
        | because each binds it inside its own network namespace.
        |
        | None of this is configurable per repository or per request. A
        | repository cannot choose where its server listens, how long it may
        | take to start, or how long it may take to die.
        |
        */
        'server' => [
            // The interface the server binds inside the container. Loopback,
            // and not an operator decision: binding anything else would expose
            // an authenticated engineering runtime to every container on the
            // Docker bridge. Deliberately not read from the environment.
            'hostname' => '127.0.0.1',

            /*
            | The container-local port range one server is drawn from.
            |
            | Random within the range rather than fixed, so that a stale process
            | from an interrupted lifecycle cannot be mistaken for a new
            | server's listener, and so that nothing in a repository can predict
            | which port to occupy first. Ports are checked free inside the
            | container before one is recorded and used.
            */
            'port_range' => [4100, 4999],

            /*
            | Timeouts, in seconds.
            |
            | The startup deadline bounds the wait for the server's own endpoint
            | to answer — the study measured 0.4–0.8 s warm and 0.7 s with a
            | brand-new data directory running 81 schema migrations, so this is
            | a ceiling, not a budget. It deliberately does not cover provider
            | readiness, which is a different question answered in a different
            | milestone.
            |
            | The shutdown grace period is how long a SIGTERM is given before a
            | SIGKILL follows; the study measured ~300 ms on an idle server, and
            | termination during a long tool call was not measured.
            |
            | The command timeout bounds each individual "docker exec" the
            | lifecycle makes, none of which is long-running.
            */
            'startup_timeout' => env('FACTORY_OPENCODE_SERVER_STARTUP_TIMEOUT', 60),
            'shutdown_timeout' => env('FACTORY_OPENCODE_SERVER_SHUTDOWN_TIMEOUT', 15),
            'command_timeout' => env('FACTORY_OPENCODE_SERVER_COMMAND_TIMEOUT', 120),
        ],

        /*
        |----------------------------------------------------------------------
        | Runtime readiness
        |----------------------------------------------------------------------
        |
        | A started server is not an engineering-ready one. The feasibility
        | study measured "GET /api/info" answering 200 at 44 ms while the
        | default model still reported "service_starting" at 995 ms and the
        | Factory's own provider did not appear in "GET /api/provider" until
        | 4457 ms; provider resolution completed between 1.4 s and 8.2 s across
        | runs. Readiness verification asks the running runtime what it actually
        | resolved and compares that against the configuration that was
        | installed.
        |
        | None of this is configurable per repository or per request. A
        | repository cannot choose how long its own runtime is waited for, nor
        | what counts as ready.
        |
        */
        'readiness' => [
            /*
            | The readiness deadline, in seconds.
            |
            | How long the runtime may go on initialising — a required provider
            | still absent, the default model still reporting that a service is
            | starting — before verification reports a readiness timeout. The
            | study's worst measured provider resolution was 8.2 s, so this is a
            | generous ceiling and not a budget: a server that reaches it has
            | almost certainly failed to resolve something rather than been
            | slow, and reporting the two differently is the point.
            |
            | It bounds initialisation only. A runtime that has finished
            | initialising and resolved the wrong thing is reported as a
            | configuration mismatch immediately, without waiting for this.
            */
            'timeout' => env('FACTORY_OPENCODE_READINESS_TIMEOUT', 60),

            /*
            | The per-request deadline, in seconds.
            |
            | Each readiness read is one "docker exec" running the native client,
            | which costs Docker's ~250 ms plus the client's own ~100 ms and two
            | HTTP requests. These are small local reads, so the deadline is
            | deliberately much shorter than the transport's own default: a
            | configuration route that has not answered in this long is not
            | going to, and the readiness deadline above is what bounds the
            | retrying.
            */
            'request_timeout' => env('FACTORY_OPENCODE_READINESS_REQUEST_TIMEOUT', 15),
        ],

        /*
        |----------------------------------------------------------------------
        | The API transport
        |----------------------------------------------------------------------
        |
        | Communication with an already-running Factory-owned server, through
        | "docker exec" into the workspace's own container and container-local
        | loopback. The HTTP client is the pinned OpenCode executable itself,
        | because it is the only one guaranteed to be in a repository's own
        | image: of the prepared containers on the development host, one had
        | curl, two were Alpine with busybox wget and no curl, and one was
        | Debian slim with none of the three.
        |
        | None of this is configurable per repository or per request. A
        | repository cannot choose how long a request may take, how long a
        | stream may stay silent, or how its own server is addressed.
        |
        */
        'transport' => [
            /*
            | Timeouts, in seconds.
            |
            | A request deadline bounds one "docker exec": the native client
            | costs about 100 ms warm inside the container on top of Docker's
            | own ~250 ms per exec, and makes two HTTP requests rather than one
            | because it insists on a version handshake before each call. The
            | default is a ceiling for an API call, not a budget for model work.
            |
            | The stream idle timeout is how long a subscription may produce no
            | byte *at all* before it is declared gone. The native feed emits
            | heartbeat comments, so silence is evidence rather than ambiguity;
            | it must still be comfortably longer than the heartbeat interval.
            |
            | The stream shutdown grace period is how long a transport client
            | inside the container is given on SIGTERM before SIGKILL follows.
            | It applies to the client, never to the server.
            */
            'request_timeout' => env('FACTORY_OPENCODE_REQUEST_TIMEOUT', 60),
            'stream_idle_timeout' => env('FACTORY_OPENCODE_STREAM_IDLE_TIMEOUT', 120),
            'stream_shutdown_timeout' => env('FACTORY_OPENCODE_STREAM_SHUTDOWN_TIMEOUT', 10),

            /*
            | The largest single event a subscription will buffer, in bytes.
            |
            | One frame carries one event, and an event may quote a whole tool
            | result. A frame past this is discarded as it arrives and counted,
            | so that one event cannot exhaust the Factory's memory.
            */
            'stream_max_frame_bytes' => env('FACTORY_OPENCODE_STREAM_MAX_FRAME_BYTES', 16 * 1024 * 1024),
        ],

        /*
        |----------------------------------------------------------------------
        | Engineering invocation
        |----------------------------------------------------------------------
        |
        | Submitting one engineering prompt to a native OpenCode session on a
        | server that has been verified engineering-ready. One invocation per
        | workspace, no retries of any kind, and acceptance reported as
        | acceptance rather than as completion.
        |
        | None of this is configurable per repository or per request. A
        | repository cannot choose which model it runs on, how large an
        | instruction it may submit, or how long its own submission is waited
        | for.
        |
        */
        'invocation' => [
            /*
            | Timeouts, in seconds.
            |
            | The request deadline bounds the short session reads and writes —
            | creating a session, retrieving one, listing its messages, asking
            | which sessions are running — each of which is one "docker exec"
            | running the native client against container-local loopback.
            |
            | The prompt deadline bounds the submission itself. It is larger
            | because the runtime does more before it answers: the study
            | measured the prompt route answering with the *user message*, but
            | a cold runtime also generates a title on its small model first.
            | Overrunning it is not a failure that can be retried — the request
            | may well have been accepted — so the outcome is reported as
            | uncertain, deliberately, and the value is a ceiling chosen so
            | that reaching it means something is wrong rather than slow.
            */
            'request_timeout' => env('FACTORY_OPENCODE_INVOCATION_REQUEST_TIMEOUT', 30),
            'prompt_timeout' => env('FACTORY_OPENCODE_INVOCATION_PROMPT_TIMEOUT', 120),

            /*
            | The largest instruction that may be submitted, in bytes.
            |
            | Administrative and generous. A prompt travels over standard input
            | into the container and is an instruction, not a payload channel:
            | a repository-sized one is a sign that something other than a task
            | is being submitted, and the agent has a checkout it can read for
            | itself.
            */
            'max_prompt_bytes' => env('FACTORY_OPENCODE_MAX_PROMPT_BYTES', 65536),

            /*
            | How many of a session's messages are read back at once.
            |
            | The native message route pages, answers newest-first unless told
            | otherwise, and follows opaque cursors. Engineering invocation
            | reads one ascending page so that an operator can see what a
            | session contains; reading whole transcripts belongs with event
            | collection, which is a later milestone with a different shape.
            */
            'message_limit' => env('FACTORY_OPENCODE_MESSAGE_LIMIT', 200),

            /*
            | Real providers an administrator has authorised for engineering
            | work, which may cost money.
            |
            | None by default: having a provider in the approved document, and
            | a key for it, is not permission to spend. Every recorded
            | invocation is held to this, a strategy's included, and for every
            | provider it could use rather than only the selected one. It adds
            | a provider to what may be used and lifts no other restriction,
            | and it is an authorisation and not a budget.
            */
            'authorised_providers' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('FACTORY_OPENCODE_AUTHORISED_PROVIDERS', '')),
            ))),

            /*
            | Providers that are not real, and whose models cost nothing.
            |
            | A statement about the provider and never a way to permit a real
            | one. The prompt command accepts only these, because it records
            | nothing; a recorded invocation accepts these as well as the
            | authorised providers above.
            */
            'simulated_providers' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('FACTORY_OPENCODE_SIMULATED_PROVIDERS', 'sim')),
            ))),
        ],

        /*
        |----------------------------------------------------------------------
        | Engineering execution completion
        |----------------------------------------------------------------------
        |
        | Establishing that an accepted prompt has actually finished executing:
        | the root session, every descendant discovered recursively, every
        | outstanding background job, and anything waiting for a human.
        |
        | None of this is configurable per repository or per request. A
        | repository cannot shorten the settling window that keeps its own
        | subagents from being declared finished while they work, or raise the
        | ceiling that bounds how long the Factory watches it.
        |
        */
        'completion' => [
            /*
            | The settling window, in milliseconds.
            |
            | How long the whole session tree must be continuously quiet —
            | nothing running, no outstanding jobs — before completion is
            | declared. The feasibility study is the authority for the default:
            | a root session reported success three times over 870 ms while its
            | descendants were still working, because the runtime wakes a
            | parent again with each background result. 2 000 ms comfortably
            | exceeds that, and acting sooner was measured truncating an
            | invocation and under-reporting its cost by about fifty times.
            |
            | Lowering it below the observed activity window re-opens exactly
            | that failure. At least two separate observations are required
            | within it whatever the clock says, so a window one request could
            | satisfy would be measuring the transport rather than the runtime.
            */
            'settling' => env('FACTORY_OPENCODE_COMPLETION_SETTLING', 2000),

            /*
            | How long to wait between observations, in milliseconds.
            |
            | The study polled at ~250 ms. One observation is not one request:
            | it reads the session list, the job list, the active map and one
            | form route per session in the tree, each a separate container
            | execution of the native client — measured at roughly 60–150 ms
            | apiece — so a tree of four sessions costs the better part of a
            | second before this interval is waited at all. The interval is
            | therefore the pause *between* observations and not an observation
            | period, and the effective cadence is always slower than it.
            */
            'poll_interval' => env('FACTORY_OPENCODE_COMPLETION_POLL_INTERVAL', 250),

            /*
            | The overall observation ceiling, in seconds.
            |
            | The Factory's own, because the runtime has none: the study stalled
            | a provider response for 120 s and the session stayed `running`
            | with no native timeout firing. Reaching this stops the
            | *observation* and stops nothing else — the engineering work may
            | still be running inside the container, which is why a timeout is
            | reported as a timeout and never as a completion.
            */
            'timeout' => env('FACTORY_OPENCODE_COMPLETION_TIMEOUT', 1800),

            /*
            | How many sessions are read when discovering descendants.
            |
            | The native session list is one page. A workspace's runtime holds
            | every session the workspace ever created, so this is a ceiling on
            | the history read to find one invocation's children; descendants
            | the page does not carry are still reached through the background
            | job route, which names a parent and a child directly.
            */
            'session_limit' => env('FACTORY_OPENCODE_COMPLETION_SESSION_LIMIT', 200),

            /*
            | How many of the newest messages are read to anchor a prompt.
            |
            | Completion detection finds the submitted user message by its
            | native id among the newest messages of the root session, and
            | takes the runtime's own creation time for it as the boundary
            | between this prompt's activity and a continued session's history.
            | Small deliberately: it is read while polling, and the message it
            | is looking for is at the top.
            |
            | There is no fallback behind it. A prompt whose own message is not
            | found here is reported as an uncertain execution rather than
            | anchored on whatever user message happens to be newest — in a
            | continued session that is a different instruction, and anchoring
            | on it attributes a previous prompt's descendants and quiet to
            | this one. Raising this makes the boundary findable in a longer
            | conversation; it never makes one up.
            */
            'recent_messages' => env('FACTORY_OPENCODE_COMPLETION_RECENT_MESSAGES', 50),
        ],

        /*
        |----------------------------------------------------------------------
        | Engineering execution deadlines and interruption
        |----------------------------------------------------------------------
        |
        | Stopping engineering work that is running, and bounding how long it
        | may run at all. The runtime has no timeout of its own — the study
        | stalled a provider response for 120 s and the session stayed
        | "running" — and its interruption does not cascade: interrupting a
        | root killed its own shell process tree and left the descendant
        | subagent running, with its background job still outstanding.
        |
        | None of this is configurable per repository or per request. A
        | repository cannot extend its own deadline, decline to be interrupted,
        | or choose how long cleanup is given.
        |
        */
        'execution' => [
            /*
            | The overall engineering execution deadline, in seconds.
            |
            | A different thing from "completion.timeout", deliberately and by
            | name. That one bounds *observation*: reaching it stops watching
            | and stops nothing else. This one bounds the **work**: reaching it
            | begins a bounded interruption of the whole session tree and then
            | reports, separately, whether execution was established stopped.
            |
            | Generous, because it is a ceiling on an engineering task and not
            | a budget for one. An invocation that reaches it is one that is
            | not going to finish.
            */
            'deadline' => env('FACTORY_OPENCODE_EXECUTION_DEADLINE', 3600),

            /*
            | Whether a tree waiting for a human is interrupted at all.
            |
            | A session blocked on a permission request reports itself running
            | for ever, so nothing in the runtime will ever end it. Nothing in
            | the Factory answers permissions or fills in forms either — there
            | is no approval channel in this milestone and automatically
            | granting one would be the Factory approving tool use on a human's
            | behalf — so a blocked invocation left alone is an engineering
            | agent parked indefinitely holding a container.
            |
            | Interrupting it stops the work and preserves the pending request
            | verbatim in the outcome, which is the honest end. Set this false
            | where an operator is expected to answer it by hand instead; the
            | request stays pending and the server stays up.
            */
            'interrupt_when_blocked' => env('FACTORY_OPENCODE_INTERRUPT_WHEN_BLOCKED', true),

            /*
            |------------------------------------------------------------------
            | Bounded interruption
            |------------------------------------------------------------------
            |
            | Interrupting every session of the tree, descendants before their
            | parents, rechecking for sessions and jobs that appear while it is
            | happening, and then establishing whether execution actually
            | stopped. An accepted interruption request is not termination: the
            | route answers {"interrupted":true} for a session whose child goes
            | on working.
            |
            */
            'interruption' => [
                /*
                | The whole bounded interruption, in seconds.
                |
                | Short, because this is not work: it is a handful of local
                | POSTs and polls against container-local loopback. Reaching it
                | means native interruption did not establish that execution
                | stopped, which escalates to verified server termination.
                */
                'deadline' => env('FACTORY_OPENCODE_INTERRUPTION_DEADLINE', 60),

                /*
                | How long the tree must be continuously quiet before native
                | interruption is called confirmed, in milliseconds.
                |
                | Shorter than the completion settling window on purpose, and
                | for a different reason: completion is waiting for work that
                | may legitimately resume, and this is checking that work which
                | has been told to stop has stopped. At least two separate
                | observations are required within it whatever the clock says.
                */
                'settling' => env('FACTORY_OPENCODE_INTERRUPTION_SETTLING', 1000),

                /* The pause between observations while interrupting, in milliseconds. */
                'poll_interval' => env('FACTORY_OPENCODE_INTERRUPTION_POLL_INTERVAL', 250),

                /*
                | How many times the tree may be interrupted before escalating.
                |
                | A round interrupts every session it knows of, children first,
                | and then looks again. More than one round is needed because
                | the runtime creates descendants while all this is happening,
                | and a session discovered after the round that interrupted its
                | parent has never been told to stop. A ceiling exists because
                | a tree that keeps growing under interruption is a tree that
                | is not being interrupted, and saying so beats looping.
                */
                'rounds' => env('FACTORY_OPENCODE_INTERRUPTION_ROUNDS', 5),

                /*
                | The separate cleanup deadline, in seconds.
                |
                | Bounds everything after native interruption gives up:
                | verified termination of the server process inside the
                | container, and the probe that looks for processes it started
                | which outlived it. Separate from the interruption deadline
                | because cleanup must not inherit a budget that has already
                | been spent — an interruption that burned its whole deadline
                | is precisely the case where termination matters most.
                */
                'cleanup_deadline' => env('FACTORY_OPENCODE_CLEANUP_DEADLINE', 120),
            ],
        ],

        /*
        |----------------------------------------------------------------------
        | Native event collection
        |----------------------------------------------------------------------
        |
        | The evidence an invocation leaves behind: an append-only journal of
        | the safe, structured part of every native event, one file per
        | invocation. Collection is instrumentation. No value here can fail,
        | delay past its bounds, or change the outcome of engineering work.
        |
        */
        'collection' => [
            /*
            | Where the journals are kept, on the Factory host.
            |
            | Outside every workspace, because evidence outlives the workspace
            | it describes, and never mounted into a container. Nothing here is
            | deleted automatically.
            */
            'path' => env('FACTORY_OPENCODE_EVENT_JOURNALS', storage_path('factory/events')),

            /*
            | How long a subscription may take to be confirmed by the runtime,
            | in seconds. Measured at about 250 ms. Reaching it submits the
            | prompt anyway and records the collection as incomplete.
            */
            'subscription_timeout' => env('FACTORY_OPENCODE_SUBSCRIPTION_TIMEOUT', 15),

            /*
            | How many times a lost subscription is opened again.
            |
            | Opening another collects what happens *next*. The runtime replays
            | nothing, so it recovers nothing, and a collection that was ever
            | disconnected stays incomplete however many times this succeeds.
            */
            'resubscriptions' => env('FACTORY_OPENCODE_RESUBSCRIPTIONS', 3),

            /*
            | How long the last events are waited for once the server has been
            | stopped, in milliseconds. The stream ends with the server, so
            | this is a ceiling and not a delay.
            */
            'final_drain' => env('FACTORY_OPENCODE_FINAL_DRAIN', 3000),

            /*
            | The largest one journal may grow, in bytes. Past it events are
            | still drained and counted, and no longer recorded.
            */
            'max_journal_bytes' => env('FACTORY_OPENCODE_MAX_JOURNAL_BYTES', 256 * 1024 * 1024),
        ],

        /*
        |----------------------------------------------------------------------
        | Evidence reconciliation
        |----------------------------------------------------------------------
        |
        | What the runtime persisted about an invocation is read once, after
        | execution has ended and before the server is stopped, and reconciled
        | with its event journal into one credential-free record. As with
        | collection, no value here can change the outcome of the work.
        |
        */
        'reconciliation' => [
            /*
            | Where the reconciled records are kept, on the Factory host, one
            | file per invocation. Nothing here is deleted automatically.
            */
            'path' => env('FACTORY_OPENCODE_EVIDENCE', storage_path('factory/evidence')),

            /*
            | How long reading persisted state may take altogether, in seconds.
            | It is time the server is kept running after the work is over.
            | Each request takes about 200 ms and a session needs at least one;
            | reaching this keeps what was read and records the rest as unread.
            */
            'deadline' => env('FACTORY_OPENCODE_RECONCILIATION_DEADLINE', 60),

            // Records per request. The pinned runtime refuses more than 200.
            'page_size' => env('FACTORY_OPENCODE_RECONCILIATION_PAGE', 50),
        ],

        /*
        |----------------------------------------------------------------------
        | Dedicated engineering credentials
        |----------------------------------------------------------------------
        |
        | Engineering provider keys are separate from the Laravel AI
        | qualification credentials, deliberately and by name: nothing here may
        | be called OPENAI_API_KEY or ANTHROPIC_API_KEY, because those are
        | names the dev container tooling actively removes from every
        | subprocess environment, and that prohibition is not relaxed for
        | engineering work.
        |
        | Each entry maps the variable name the *native configuration* refers to
        | — as "providers.<id>.env" and "{env:NAME}" — to the host variable its
        | value is read from. Both default to the same name, which is the
        | ordinary case; they are separable so an operator whose secret store
        | uses different names renames within this namespace.
        |
        | Adding a provider is one native configuration block plus one line
        | here. No PHP changes, no provider adapter, no registry.
        |
        | Both halves must begin with FACTORY_ENGINEERING_ — the credential name
        | and the host variable it is read from — which is what keeps a
        | credential mapping from ever naming PATH, HOME, a Docker setting, an
        | OPENCODE_* configuration variable or another Factory secret.
        | Constraining only the name would still have allowed
        | FACTORY_ENGINEERING_DEEPSEEK_API_KEY => APP_KEY.
        |
        | A missing value is not a configuration error: a provider nobody has
        | selected needs no key. It becomes an error when an invocation
        | actually needs that provider — before any model executes.
        |
        */
        'credentials' => [
            // The simulated provider the administrative prompt command is
            // restricted to. Its "key" authenticates nothing real: it exists
            // so that a simulated provider is configured exactly the way a
            // paid one is, and so that the experiments that exercise
            // engineering invocation need no special case.
            'FACTORY_ENGINEERING_SIM_API_KEY' => env('FACTORY_ENGINEERING_SIM_SOURCE', 'FACTORY_ENGINEERING_SIM_API_KEY'),
            'FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => env('FACTORY_ENGINEERING_DEEPSEEK_SOURCE', 'FACTORY_ENGINEERING_DEEPSEEK_API_KEY'),
            'FACTORY_ENGINEERING_OPENROUTER_API_KEY' => env('FACTORY_ENGINEERING_OPENROUTER_SOURCE', 'FACTORY_ENGINEERING_OPENROUTER_API_KEY'),
            'FACTORY_ENGINEERING_ANTHROPIC_API_KEY' => env('FACTORY_ENGINEERING_ANTHROPIC_SOURCE', 'FACTORY_ENGINEERING_ANTHROPIC_API_KEY'),
            'FACTORY_ENGINEERING_OPENAI_API_KEY' => env('FACTORY_ENGINEERING_OPENAI_SOURCE', 'FACTORY_ENGINEERING_OPENAI_API_KEY'),
        ],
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
    | "api_key" is qualification's own key for that provider. Empty leaves the
    | provider's usual one, such as OPENAI_API_KEY. It stays on this host: an
    | engineering key is delivered into containers under a name of its own, and
    | an operator may give both names the same value.
    |
    | Leaving the model empty uses the cheapest text model the provider
    | offers, which is what this three-field classification needs.
    |
    */

    'qualification' => [
        'provider' => env('FACTORY_QUALIFICATION_PROVIDER', 'openai'),

        'model' => env('FACTORY_QUALIFICATION_MODEL'),

        'api_key' => env('FACTORY_QUALIFICATION_API_KEY'),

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
        'lease' => env('FACTORY_QUALIFICATION_LEASE', 21600),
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
    | Then it executes the request's strategy there, when the Factory has an
    | implementation of it.
    |
    | Execution gets a queue of its own, defaulting to "execution", because one
    | job can occupy a worker for hours and intake and qualification must not
    | queue behind it. That means a worker has to be running on it — see the
    | README for the startup commands.
    |
    | The job timeout bounds the *whole* attempt, and has to cover:
    |
    |   preparation (git.timeout + devcontainer.provision_timeout)      2400
    |   the longest strategy's maximum_duration                        14400
    |   what an invocation begun at its end may add: the first download
    |   and installation of the runtime, and stopping it properly       1878
    |   the margin below, for everything too short to be listed          600
    |                                                                  19278
    |
    | App\Execution\ExecutionTimeouts does that sum. A strategy is not executed
    | under timeouts that do not fit it, and "factory:doctor" says so first. The
    | sum is of ceilings and is not a guarantee: several commands run under the
    | same ceiling, so an attempt can still reach its timeout.
    |
    | One attempt only, which is not configurable. Preparation clones
    | repositories and builds containers, so an automatic retry would repeat
    | both; recovery is an explicit administrative decision.
    |
    */

    'execution' => [
        // Queue that the execution entry point is dispatched onto.
        'queue' => env('FACTORY_EXECUTION_QUEUE', 'execution'),

        // Per-attempt limit for preparation and the strategy together, in
        // seconds. Fixed when a job is dispatched.
        'job_timeout' => env('FACTORY_EXECUTION_JOB_TIMEOUT', 19800),

        // What the job is given beyond the steps that are counted, in seconds:
        // container inspections, GitHub requests, and recording what happened.
        'margin' => env('FACTORY_EXECUTION_MARGIN', 600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Strategy execution
    |--------------------------------------------------------------------------
    |
    | What one strategy execution may use. Settled when it begins and recorded
    | on the request, so changing this changes only what begins afterwards.
    | Nobody submitting a request has a say in it.
    |
    | The defaults are provisional. They were chosen to stop something that has
    | gone wrong, and not from what strategies were measured to need.
    |
    */

    'strategy' => [
        'limits' => [
            /*
            | How long a whole execution may take, in seconds.
            |
            | Cooperative. It decides whether an invocation may begin and how
            | long the runtime may then work, keeping back enough to stop it
            | properly. It does not stop PHP that is running; the execution
            | job's timeout does, and has to be raised with this.
            */
            'maximum_duration' => env('FACTORY_STRATEGY_MAXIMUM_DURATION', 14400),

            // Every invocation that was admitted counts, however it ended.
            'maximum_invocations' => env('FACTORY_STRATEGY_MAXIMUM_INVOCATIONS', 10),

            /*
            | The estimated cost, in US dollars, from which no further
            | invocation is admitted. Written as a decimal string.
            |
            | Not a cap: an invocation that is running is not stopped by it,
            | and an estimate is not what a provider bills.
            */
            'expenditure_threshold' => env('FACTORY_STRATEGY_EXPENDITURE_THRESHOLD', '10.00'),
        ],

        /*
        | Limits of one strategy's own, by its identifier. Any it leaves out
        | are the ones above, for example:
        |
        |   'FixBug' => ['maximum_invocations' => 4],
        */
        'overrides' => [],

        // The least working time worth beginning an invocation for, in seconds.
        'minimum_work' => env('FACTORY_STRATEGY_MINIMUM_WORK', 60),

        /*
        | Whether features are implemented, and what delivering one takes.
        |
        |   disabled      requests are still qualified and prepared, and no more
        |   local         an accepted commit in the workspace. Nothing is published
        |   pull_request  that commit, in an open pull request, verified on GitHub
        |
        | This alone authorises publishing, for the one invocation that delivers.
        | Anything else is refused. Enabling it executes what is prepared from
        | then on, and nothing that was prepared before.
        |
        | A rejection with something to act on may be corrected as many times as
        | "maximum_corrections" says. Each costs up to two more invocations, and
        | zero disables it.
        |
        | Who implements a feature, and who then reviews it. Corrections and the
        | delivery are the engineering agent's.
        |
        | Primary agents and models the OpenCode configuration declares. A
        | model left empty is the one configured for that agent. The review is
        | independent because it is a new session that is not told what the
        | first one said, whichever agent and model it uses.
        */
        'implement_feature' => [
            'mode' => env('FACTORY_IMPLEMENT_FEATURE_MODE', 'disabled'),
            'maximum_corrections' => env('FACTORY_IMPLEMENT_FEATURE_MAXIMUM_CORRECTIONS', 1),
            'engineering' => [
                'agent' => env('FACTORY_IMPLEMENT_FEATURE_AGENT', 'factory-primary'),
                'model' => env('FACTORY_IMPLEMENT_FEATURE_MODEL'),
            ],
            'review' => [
                'agent' => env('FACTORY_IMPLEMENT_FEATURE_REVIEW_AGENT', 'factory-primary'),
                'model' => env('FACTORY_IMPLEMENT_FEATURE_REVIEW_MODEL'),
            ],
        ],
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
    |       < execution job timeout (19800)
    |         < queue retry-after (20400, "queue.connections.*.retry_after")
    |           < qualification claim lease (21600)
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
    | worker is killed mid-attempt is not redelivered for nearly six hours,
    | rather than within a few minutes. The alternative is a second queue
    | connection pointed at the same database with its own retry-after, which is
    | an operator's decision and not a default. Nothing is lost either way — the
    | job stays reserved in the table — only the time before it is picked up
    | again.
    |
    | The execution job enforces its own part before it executes a strategy. The
    | rest are configuration defaults, and an operator who changes one is
    | expected to keep the ordering.
    | "php artisan factory:doctor" asserts it without provisioning a workspace
    | or consuming a queue job, so an incompatible configuration is a failed
    | check rather than a preparation redelivered halfway through a build.
    |
    */

];
