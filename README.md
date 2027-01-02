# Dark Factory for Poor (DFP)

A low-cost, autonomous software development factory built with Laravel, intended to run on a single Ubuntu VPS and work within a GitHub-based development ecosystem.

The Factory accepts requests, determines what kind of work is required, executes predefined workflows and evaluates their results. AI is used where reasoning is necessary; the application retains control over available operations, workflow transitions and execution boundaries.

## Project status

This project is in the initial design and development stage. The first implementation focuses on **Step 0 — Request Qualification**, which is being built in milestones:

| Milestone | State |
| --- | --- |
| Request intake and persistence | **Implemented** |
| AI-assisted qualification | **Implemented** |
| Pipeline and execution handoff | **Implemented** |
| Factory host diagnostics (`factory:doctor`) | **Implemented** |
| Repository registry and credentials | **Implemented** |
| Workspace source acquisition | **Implemented** |
| Workspace development environments | **Implemented** |
| Repository verification and onboarding | **Implemented** |
| Factory Request targeting | **Implemented** |
| Workspace preparation pipeline integration | **Implemented** |
| OpenCode 2 runtime distribution | **Implemented** |
| OpenCode 2 configuration and credentials | **Implemented** |
| OpenCode 2 server process lifecycle | **Implemented** |
| OpenCode 2 API transport | **Implemented** |
| OpenCode 2 engineering runtime readiness | **Implemented** |
| OpenCode 2 native sessions and prompt submission | **Implemented** |
| OpenCode 2 engineering execution completion | **Implemented** |
| OpenCode 2 engineering interruption and timeouts | **Implemented** |
| OpenCode 2 durable engineering invocation | **Implemented** |
| OpenCode 2 native event collection | **Implemented** |
| OpenCode 2 execution evidence reconciliation | **Implemented** |
| OpenCode 2 structured instrumentation | **Implemented** |
| OpenCode 2 economic accounting | **Implemented** |
| OpenCode 2 publishing capabilities | **Implemented** |
| Strategy execution foundation | **Implemented** |
| Queued strategy execution | **Implemented** — no strategy is enabled by default, so every request still stops at `prepared` |
| `ImplementFeature`, with correction and verified delivery | **Implemented, disabled by default**, and not yet exercised live |
| The other engineering strategies | Not implemented |

Everything in this README that is not marked as implemented describes intended behaviour, not working functionality.

## Design principles

- **YAGNI:** Build only what is needed for the current use case.
- **Simplicity:** Prefer ordinary application code over generic frameworks and abstractions.
- **Autonomy:** The Factory owns the work lifecycle, including execution and feedback.
- **Controlled intelligence:** AI interprets requests, proposes plans and evaluates results within predefined mechanical boundaries.
- **Low operational cost:** Start with one application on one inexpensive VPS.
- **Incremental evolution:** Introduce abstractions when concrete use cases justify them.
- **Reuse:** Prefer existing tools for execution rather than rebuilding their capabilities.

## Operations

The Factory has a finite, explicitly defined catalogue of operations. Each operation represents a kind of work the Factory is intended to perform and has an expected outcome.

**None of these is executed today.** What is implemented is the Factory's ability to *recognise* them: qualification classifies a request against this catalogue and records which one applies. The expected-outcome column states what each operation is meant to produce once execution exists — it is not a description of working functionality.

| Operation | Expected outcome |
| --- | --- |
| Implement a feature | Code changes |
| Fix a bug | Verified fix |
| Review a pull request | Review findings |
| Investigate an error | Investigation report |
| Run tests | Test results |
| Deploy an application | Deployment result |
| Design a component | Technical specification |
| Improve the Factory itself | Factory code changes |

Qualification calls these *strategies* and defines them mechanically in `App\Enums\QualificationStrategy`, which is the authoritative catalogue: it is what the agent is shown, what a response is validated against, and what is persisted. Nothing else defines a strategy, and the AI cannot introduce one. A qualified request therefore names a strategy the Factory can classify, not a workflow it can run.

Breaking a large request into several pieces of work is deliberately **not** in the catalogue: a request that states multiple independent objectives is denied, not decomposed.

This catalogue defines the intended scope, not the initial implementation scope. Operations may be added as ordinary application code. There is no requirement for a dynamic capability registry or plugin system.

Initially, an operation has one predefined workflow. Additional strategies may be introduced when an operation genuinely requires alternative approaches.

## Work lifecycle

The Factory follows a common conceptual lifecycle:

```mermaid
flowchart TD
    R[Incoming request] --> T{Transport validation}
    T -->|Malformed envelope| X[Rejected, never recorded]
    T -->|Valid envelope| A{Repository admission}
    A -->|Unavailable target| X
    A -->|Admitted| RC[Received - durably recorded, targeted]
    RC --> Q[0. Qualify]
    Q -->|Qualified| P[1. Plan]
    Q -->|Denied| D[Denied]
    Q -->|Processing failure| FA[Failed]
    P --> E[2. Execute]
    E --> V{3. Evaluate}
    V -->|Accepted| C[4. Complete]
    V -->|Correction required| E
    V -->|Replanning required| P
    V -->|Cannot proceed| F[Failed or human intervention]
```

Transport validation and repository admission sit before the lifecycle, not inside it: an envelope the Factory cannot understand, and a repository it will not work on, are both refused before anything is recorded. Phase 0, the intake that precedes it, and the workspace preparation that follows it are built; phases 1 to 4 are unimplemented. A qualified request is claimed by execution, acquires a complete development environment, and stops there — the arrow from `0. Qualify` to `1. Plan` is where the implemented pipeline ends, and having an environment is not the same as having a plan.

| Phase | Responsibility |
| --- | --- |
| 0. Qualify | Interpret the request and select a supported operation. |
| 1. Plan | Determine how to achieve the expected outcome. |
| 2. Execute | Perform the necessary work. |
| 3. Evaluate | Assess the result and determine whether further work is required. |
| 4. Complete | Record and deliver the final outcome. |

The lifecycle is a conceptual model, not a requirement to build a generic workflow engine. Each operation can implement its workflow directly in code. Simple operations may have trivial planning or evaluation phases.

Corrective loops must be bounded. Detailed execution limits, persistence and recovery behaviour will be defined when execution is implemented.

## Step 0 — Request Qualification

Step 0 turns an incoming submission into a request the Factory recognises and can accept. It does not plan or execute that work. It has two distinct parts:

1. **Intake (implemented).** Validate the transport envelope, admit the submission against the repository registry, and durably record it with its target. No interpretation, no AI call, and no source acquisition.
2. **Qualification (implemented).** Interpret the recorded request with AI, select a supported strategy and decide whether the Factory accepts it.

The two are connected: recording a request schedules its qualification, and an accepted qualification hands the request to the execution entry point. Both handovers are atomic — see [Pipeline handovers](#pipeline-handovers). What the execution entry point does with the work is where Step 0 stops: it records that the handover was consumed and performs no work at all.

### Transport validation is not semantic denial

These are different rejections and must not be conflated:

| | Transport validation | Semantic denial |
| --- | --- | --- |
| Question | Can this envelope be understood at all? | Is this request something the Factory supports? |
| When | Intake, before anything is recorded | Qualification, after the request is recorded |
| Examples | Missing `request`, blank `request`, `context` is a scalar, unknown envelope field | "Bake me a cake", a request outside the operation catalogue |
| Result | 422, nothing persisted | A recorded request in `Denied` status, original content preserved |

A well-formed envelope is always recorded before it is interpreted — including one that qualification later denies. A malformed envelope is never recorded and never qualified.

### Request

A request describes what the submitter wants to achieve. It may contain natural language and relevant context. The submitter does not need to know the Factory's internal operation catalogue.

The input contract is deliberately minimal:

| Field | Required | Meaning |
| --- | --- | --- |
| `repository_id` | yes | Internal ID of a registered repository. See [Repository targeting](#repository-targeting). |
| `ref` | no | Git branch name, tag name or full commit ID. Defaults to the repository's registered default branch. |
| `request` | yes | Non-empty natural-language request. Stored verbatim. |
| `context` | no | Any JSON object or array, nested to any depth. Unknown fields are preserved as submitted. |
| `external_id` | no | Caller-supplied submission ID, used for deduplication. |

Unknown **top-level** envelope fields are rejected; unknown **context** fields are kept. The Factory does not claim to know every field a caller may need to pass through.

Every request names exactly one repository, explicitly, by the ID the registry assigned it. The Factory does not infer repository identity or a Git reference from the natural-language request or from any context field, and the envelope has no room for a repository URL, a credential, a development environment definition or anything else that would amount to registering a repository through intake: those are administrative operations with their own commands. A `context` field called `repository` is just context — prose for the qualifier, never a target.

Beyond the target, no particular context is required globally. A particular strategy may require a minimum context, and that is checked during qualification, against that strategy — not at intake.

#### Capacity

Context is where a request carries the material needed to understand and execute it: technical specifications, error logs, architecture notes, code excerpts, database schemas, whatever the caller judges relevant. It has no schema, and it is not going to get one.

Two independent limits apply:

| Limit | Default | Configurable by | Applies to |
| --- | --- | --- | --- |
| Natural-language request length | 20 000 characters | not configurable | the `request` field only |
| Total payload size | 1 MiB (1 048 576 bytes) | `FACTORY_INTAKE_MAX_PAYLOAD_BYTES` | the whole encoded envelope |

`request` states one objective; `context` carries the material, which is why only the latter is sized generously.

The payload limit is measured **in bytes on the encoded envelope**, so:

- It bounds the submission as a whole rather than any one field.
- It is identical for both entry points — the same envelope is accepted or rejected whether it arrives over HTTP or on the queue.
- Multibyte content counts what it actually costs. 120 three-byte characters are 360 bytes, not 120; a limit in characters would let a CJK or emoji-heavy submission occupy several times the storage an ASCII one does.

What the Factory does **not** do to a large submission: it does not truncate it, summarise it, drop fields it does not recognise, split it across several requests, or store it anywhere but in the request row. There is no attachment store and no tokenisation machinery. A submission is either accepted whole and stored verbatim, or refused.

An oversized envelope is refused explicitly, never silently: `422` over HTTP with an error naming the actual size, the limit and the variable to raise, and a permanent job failure on the queue. Nothing is recorded.

A submission that cannot be encoded as JSON — invalid UTF-8, a `NAN`, a resource handle reaching the queued job — is refused for the same reason it must be: `json_encode` returns `false` for such data, and hashing that as an empty string would give every unencodable payload one shared hash, making unrelated requests look like repeats of each other. Encoding failures throw instead of degrading, at intake and in the hash itself.

**Transport limits are separate.** `FACTORY_INTAKE_MAX_PAYLOAD_BYTES` is an application limit. A 1 MiB envelope also has to get past the web server and PHP — nginx's `client_max_body_size` and PHP's `post_max_size` — which are deployment configuration, not application configuration.

#### What "stored verbatim" means precisely

The recorded `payload` holds the submission as validated, and the Factory does not rewrite its content:

- `request` is stored byte for byte, including leading and trailing whitespace. Laravel's global `TrimStrings` and `ConvertEmptyStringsToNull` middleware are disabled for the intake path for exactly this reason — otherwise the HTTP entry point would store something different from the queue entry point for the same submission.
- `context` keeps its structure, its nesting, its key order and every field the Factory does not recognise.
- Nothing is re-encoded, re-ordered or re-typed on the way in or out, and nothing is ever rewritten afterwards: the immutable attributes are enforced at the model level, and an attempt to change one raises `ImmutablePayloadException`.

Two normalisations do happen, and they are the only two:

- **`external_id` is trimmed.** Surrounding whitespace in an identifier is not meaningful, and leaving it in would make `"abc"` and `" abc "` two different submissions.
- **An absent `context` is absent.** A submission that omits `context`, or sends it as null, is stored as `{"request": "…"}` rather than with a null field. An empty object or array, if that is what was sent, is kept.

Key order is normalised in exactly one place, and it is not storage: the **content hash** sorts keys before hashing, so resubmitting an identical context with its keys in another order is recognised as a repeat rather than reported as a conflict. The stored payload itself is untouched by this.

#### Do not put secrets in context

Context is **persisted verbatim** in the database and is **sent to the configured AI provider** during qualification. Callers must therefore not place credentials, API keys, tokens, connection strings with passwords, environment files or other sensitive configuration in a request or its context.

The Factory does not scan for secrets, redact them or sanitise context: it stores what it is given, exactly as given, which is the only behaviour compatible with keeping the original submission immutable. Any speculative detection would be both unreliable and a second thing to maintain. Treat anything in `context` as readable by anyone with database access and as having left the installation.

The one place the Factory does guard this boundary is in the other direction: what it records from a *failure* is restricted to the SDK's own messages and exception class names, so provider response bodies never land in `qualification_result`.

```json
{
  "repository_id": "01MAZS6N2DV7AYRV7DTE7RMKFW",
  "ref": "main",
  "request": "Fix the session expiration bug",
  "context": {
    "description": "Sessions expire an hour before they should."
  },
  "external_id": "submission-123"
}
```

### Repository targeting

Every newly admitted Factory Request is durably associated with **one** registered repository and **one** effective Git reference. This is what connects the [repository registry](#repository-registry) to the request pipeline, and it is settled entirely at intake, before anything is qualified.

#### Obtaining a repository ID

`repository_id` is the internal ULID the registry assigned when a sysadmin registered the repository. There is no lookup endpoint, no auto-registration and no registration through intake: a caller is *given* the ID out of band, by whoever registered the repository.

A sysadmin reads it back at any time:

```bash
php artisan repository:list
```

See [Registering a repository](#registering-a-repository) and [The onboarding workflow](#the-onboarding-workflow).

#### Admission requirements

Before a new request is recorded, the Factory establishes — from the registry, and from nothing else — that:

| Requirement | Why |
| --- | --- |
| `repository_id` is a syntactically valid ID | A malformed ID is a malformed envelope. |
| The repository is registered | The Factory works only on repositories it has been authorised for. |
| The repository is enabled | Disabling withdraws a repository from new work. |
| The repository has a recorded successful verification | Onboarding established that it can be cloned, built and published to. |
| The repository has a stored credential | Without one the Factory cannot reach it at all. |
| The effective Git reference is syntactically usable | A reference the Workspace Manager would refuse must not be admitted. |

Admission is **mechanical**. It reads persisted columns and performs no I/O of any kind: it does not contact GitHub, decrypt or validate the PAT, clone anything, resolve a remote reference, provision a development environment, re-verify the repository or call an AI provider. A past successful verification is sufficient — admission never requires a *fresh* verification, nor one covering the repository's latest commit, and the registration revision used for concurrency control is not a freshness requirement either. A repository whose credential was replaced after it was verified is still available for work.

Unavailable targets are refused deterministically, and nothing is recorded: no Factory Request, no qualification job. Genuine infrastructure failures — a database outage during intake — remain retryable exactly as before.

#### The effective reference

| Submitted `ref` | Recorded `target_ref` |
| --- | --- |
| A branch, tag or full commit ID | That reference, as submitted. |
| Omitted or null | The repository's registered default branch **as it stands at that moment**. |
| Empty, malformed, or a revision expression | Nothing is recorded; the submission is refused. |

The reference is **persisted at admission**, which is the point of recording it rather than deriving it later: an administrator who afterwards changes the repository's default branch does not silently retarget work that was already admitted. An invalid explicit reference is never quietly replaced by the default branch — something specific was asked for and could not be had, so the submission fails.

The accepted syntax is the Workspace Manager's own, shared with it rather than restated: see [Supported Git references](#supported-git-references).

#### Effective reference versus resolved source commit

They are different things, settled at different times by different components.

| | Effective reference | Resolved source commit |
| --- | --- | --- |
| What it is | A branch, tag or commit ID the request targets | The exact commit the work was performed at |
| Settled by | Intake, at admission | Workspace preparation |
| Stored as | `target_ref` on the request | Not stored yet |

**A successful intake does not establish that the requested Git reference exists remotely.** Intake performs no network call, so `target_ref` is a *request* for a reference, not a confirmation of one. A reference that does not exist, a branch deleted between submission and execution, a repository that has become unreachable and a credential that has been revoked are all discovered when a workspace is actually prepared, and are reported there.

What is explicitly **not** done at intake: no clone, no `ls-remote`, no commit resolution, no workspace allocation, no development environment provisioning. Those belong to the workspace preparation pipeline, which is the next milestone.

#### Historical untargeted requests

Requests recorded before targeting became mandatory have `repository_id` and `target_ref` set to `null`. The migration preserves them exactly: their original payloads, content hashes, identifiers, qualification decisions and status information are untouched, and no repository association is invented for them.

| | Historical untargeted request | Newly admitted request |
| --- | --- | --- |
| `repository_id` / `target_ref` | null | always present |
| Readable over the status API | yes, with null targeting fields | yes |
| Executable | **no** | yes |
| Requalified or rescheduled automatically | no | no |

Qualification refuses an untargeted request rather than guessing a target: it records an operational failure and invokes no AI. Nothing migrates these requests into new work, requalifies them or schedules jobs for them. Submitting the work again, naming a repository, is the way to get it done.

### The Factory Request entity

A single entity holds both the submission and everything Step 0 learns about it. There is no separate Work Item record: an earlier draft of this document proposed one, and it is not being built — a qualified request is the same row with its qualification metadata filled in.

| Attribute | Mutability | Meaning |
| --- | --- | --- |
| `id` | immutable | Internal request ID (ULID). |
| `external_id` | immutable | Optional caller-supplied submission ID, unique. |
| `submission_id` | immutable | Internal identity of the queued submission, unique; null for HTTP. |
| `payload` | immutable | The original submission, stored verbatim. |
| `payload_hash` | immutable | Canonical content hash, used for conflict detection. |
| `status` | mutable | Lifecycle status (see below). |
| `strategy` | mutable | Selected strategy, null until qualified. |
| `qualification_result` | mutable | Qualification output, null until qualification runs. |
| `qualification_claim_id` | mutable | The qualification attempt currently holding the request. |
| `qualification_started_at` | mutable | When that claim was taken. |
| `execution_received_at` | mutable | When execution claimed the request; null until then. Written once. |
| `workspace_id` | mutable | The workspace reserved for this request (ULID, unique); null until claimed. |
| `workspace_path` | mutable | Where that workspace is on the Factory host; null until recorded. |
| `source_commit` | mutable | The exact commit the effective reference resolved to; null until acquired. |
| `workspace_environment` | mutable | Non-sensitive metadata describing the prepared environment; null until prepared. |
| `workspace_prepared_at` | mutable | When preparation completed in full; null until then. |
| `execution_failure` | mutable | Sanitised operational failure from preparation; null unless one happened. |
| `strategy_execution_id` | mutable | The one strategy execution that claimed the request (ULID, unique); null until then. Never cleared. |
| `strategy_started_at`, `strategy_finished_at` | mutable | When the strategy was claimed, and when its outcome was recorded. |
| `strategy_duration_ms` | mutable | Elapsed execution time, by a monotonic clock. |
| `strategy_constraints` | mutable | The limits the execution began under. |
| `strategy_result` | mutable | The structured result; null until the strategy ends. |
| `strategy_resources` | mutable | What the execution used of those limits; null until the strategy ends. |
| `created_at`, `updated_at` | — | Timestamps. |

The immutable attributes are enforced at the model level: an attempt to change the recorded original raises `ImmutablePayloadException`. Qualification writes metadata alongside the original; it never rewrites it.

Targeting is recorded twice, and the duplication is deliberate rather than redundant. The **submitted** repository ID and the optional submitted `ref` live inside `payload`, because they are part of what the caller sent and the original submission is never rewritten. `repository_id` and `target_ref` are the Factory's own durable decision — the association the pipeline works from, and the one effective reference, which for an omitted `ref` is a default branch the caller never named. Both are immutable once recorded.

Nothing else about the repository is copied onto the request. Its name, clone URL, credential, verification record and environment configuration stay in the registry, reached through an ordinary `repository()` relationship. Deleting a repository that has recorded requests is refused by the foreign key rather than cascading into them: a historical request records which repository it was submitted against, and losing that would rewrite history the Factory promises to keep.

### Persistent workspace association

The same row carries this request's association with **one** workspace. There is no `workspaces` table, no Execution entity, no execution history table and no second state machine: a request has at most one workspace, the request's own status says where its preparation got to, and `workspace_id` carries a unique index so the database itself refuses a second one.

What is persisted is the minimum needed to rebuild, in a *different process*, the two objects the Workspace Manager returns — because strategy execution will not be the process that prepared the environment:

| Kept | Why |
| --- | --- |
| `workspace_id` | Names the workspace, derives its path and its `factory/{workspace-id}` working branch, and is the ownership token for every preparation write. |
| `workspace_path` | The resolved host location, recorded **before** anything creates it, so an interrupted preparation still says where to look. |
| `source_commit` | The exact commit acquired. `target_ref` is what was asked for; this is what was got. |
| `workspace_environment` | Container ID, container workspace folder, development user, config path, Dev Container identity labels, Compose project, readiness checks. |

What is deliberately **not** persisted: credentials of any kind, the Repository model or any copy of it, and any subprocess environment. The dev container tooling never receives a Factory secret in the first place, so there is nothing here to withhold.

#### Resolved source commit semantics

`target_ref` and `source_commit` answer different questions, and the Factory never confuses them:

- `target_ref` is **what was asked for** — a branch, a tag or a commit ID — settled once at admission and immutable thereafter.
- `source_commit` is **what was acquired** — the full object name that reference resolved to inside this workspace's own clone, at the moment it was cloned.

A branch moves. A request prepared against `main` yesterday records yesterday's commit, and nothing re-resolves it: the workspace, the working branch and every later operation are all pinned to that object name. Reconstruction uses the recorded commit and never re-reads the repository's current default branch.

### Statuses

| Status | Owner | Meaning |
| --- | --- | --- |
| `received` | intake | Durably recorded, not yet interpreted. |
| `qualifying` | qualification | Semantic qualification is in progress. |
| `qualified` | qualification | A supported strategy was selected and the minimum input is present. |
| `preparing` | execution | The Factory has claimed the request and is acquiring its development environment. |
| `prepared` | execution | Source acquisition, environment provisioning and readiness verification all completed. |
| `executing` | strategy | The request's strategy was claimed and has not recorded an outcome. |
| `completed` | strategy | The strategy established that the objective was satisfied. |
| `unsuccessful` | strategy | The strategy concluded without satisfying the objective. |
| `interrupted` | strategy | The strategy reported that it was interrupted, or that its effects are uncertain. |
| `denied` | qualification | The Factory does not support this request. |
| `failed` | any | Operational failure — an AI provider error, workspace preparation or strategy execution. Not evidence of denial. |

The normal lifecycle is:

```
received → qualifying → qualified → preparing → prepared → executing → completed
```

The queued pipeline drives a request all the way when the Factory has an implementation of its [strategy](#strategy-execution). It has none yet, so every request stops at `prepared`.

Qualification may make only these transitions:

```
received   → qualifying
qualifying → qualified | denied | failed
```

Workspace preparation may make only these:

```
qualified → preparing
preparing → prepared | failed
```

Strategy execution may make only these:

```
prepared  → executing
executing → completed | unsuccessful | failed | interrupted
```

`qualified`, `denied` and every preparation and strategy status are all terminal **for qualification**: a request in any of them must never be qualified again. The claim guard enforces it independently by admitting only `received` and `qualifying`, so a request with a live workspace cannot be handed back to the step that decides whether to accept the work at all.

An AI provider error or invalid AI response is a processing failure (`failed`), not evidence that a request is unsupported (`denied`). Such a failure must never produce a qualified request.

#### `prepared` is not "done"

**`prepared` means the Factory has an environment for this request.** Its source was acquired at an exact commit, its development environment was provisioned from the repository's own Dev Container definition, and that environment passed readiness verification.

It says nothing whatsoever about the engineering objective the request asked for. No strategy has run, no plan exists, no file has been changed, no command has been executed on the request's behalf and nothing has been published. The statuses that do speak about the objective are the ones a [strategy](#strategy-execution) ends in.

#### Preparation failure is not a denial

A request that fails during preparation becomes `failed`, and its `qualification_result` is left exactly as qualification wrote it — including `accepted: true` and the selected strategy. The Factory accepted the work and could not get an environment for it, and those are two different statements. The operational detail goes in `execution_failure`, which is a separate column for precisely this reason.

### Pipeline handovers

The steps are connected by Laravel's queue, and each connection is a **handover**: the record that moves the request forward and the queue entry that carries it are written together, or neither is written.

```mermaid
flowchart LR
    I[Intake] -->|one transaction| QJ[[QualifyFactoryRequest]]
    QJ --> QW[Qualification worker]
    QW -->|one transaction, accepted only| EJ[[ExecuteFactoryRequest]]
    EJ --> EW[Execution worker]
    EW -->|claim, acquire, provision| PR[Prepared]
    EW -->|operational failure| F
    QW -->|denied| D[Denied]
    QW -->|technical failure| F[Failed]
```

**Intake → qualification.** Every newly recorded request gets exactly one initial qualification job. The dispatch lives in `App\Intake\RequestIntake`, the single path both entry points already use, rather than being repeated in the controller and the queued job — an entry point that forgot it would leave work nothing ever looks at again. Qualification never runs inside the HTTP request: the caller is answered with a recorded request and no decision.

A duplicate submission returns the existing record and schedules nothing. A conflict schedules nothing. A malformed envelope schedules nothing. And a resubmission never restarts a request that has moved on: a `denied`, `failed`, `qualifying` or already `qualified` request is returned as it stands, because resuming it is an operator's decision and not a side effect of a caller retrying. Requests recorded before this milestone are not re-ingested for the same reason.

**Qualification → execution.** An accepted decision, and only an accepted decision, dispatches `App\Jobs\ExecuteFactoryRequest`, onto its own queue. Denied and failed requests are never dispatched, and neither is a request whose qualification attempt lost its claim while the provider was answering.

There is no third handover. Execution prepares the environment and stops; nothing is dispatched afterwards.

#### Why the handovers are atomic

A committed request with no job to carry it forward is work the Factory has silently lost: nothing scans for it, so it is found only by hand. A `qualified` request with no execution job is worse — it looks exactly like a handover that succeeded.

So each handover is one database transaction. Laravel's database queue is an ordinary table, which is the whole mechanism: the `factory_requests` row and the `jobs` row are inserted on the same connection, inside the same transaction, and commit or roll back together.

- **Not dispatch-after-commit.** `after_commit` publishes the job *after* the transaction commits, which reopens exactly the interruption window this closes. It is explicitly refused.
- **Not an outbox.** There is no outbox table, no relay, no broker and no event bus. The queue table *is* the transactional store.
- **AI calls stay outside transactions.** The provider has answered and the response has been validated before the qualification transaction opens.
- **The claim guard is inside the transaction.** Writing the decision is still the conditional `UPDATE` described under [Concurrency and recovery](#concurrency-and-recovery), so an attempt that no longer owns the request writes nothing and dispatches nothing.

If the queue insert fails, the whole handover fails: the request is not recorded, or the decision is not persisted, and the error surfaces to Laravel's ordinary retry and failure handling.

#### The internal queue requirement

Internal handovers therefore depend on the queue being a table in the same database. `App\Queue\InternalQueue` asserts that before anything is written, and `App\Queue\UnsupportedInternalQueueException` is raised — with nothing half-committed behind it — when:

- the default queue connection does not use the `database` driver (`sync`, `redis`, `sqs`, `null`, a misspelled connection);
- it stores its jobs on a different database connection than factory requests, because two connections cannot share one transaction;
- it is configured to dispatch after commit.

There is **no silent fallback**: the Factory refuses to hand work over rather than hand it over without the guarantee. This is a hard requirement of the internal pipeline, not a preference, which is why it is asserted in code rather than configured.

Incoming requests are a separate concern. An external broker may one day deliver submissions to intake; it would not change how the Factory hands work between its own steps, and no broker is used or assumed here.

#### Queues and workers

Each job has its own configurable queue name, and Laravel's `->onQueue()` still overrides any of them at the call site:

| Job | Queue | Variable | Default |
| --- | --- | --- | --- |
| `RecordIncomingFactoryRequest` | queued intake | `FACTORY_INTAKE_QUEUE` | `default` |
| `QualifyFactoryRequest` | qualification | `FACTORY_QUALIFICATION_QUEUE` | `default` |
| `ExecuteFactoryRequest` | workspace preparation and strategy execution | `FACTORY_EXECUTION_QUEUE` | `execution` |

**Execution has a queue of its own, and that is the default.** One job clones a repository, builds a development container and runs a strategy in it, and can hold a worker for hours; intake and qualification are seconds of work, and must not queue behind one.

So **two workers are required**, not one:

```sh
# Intake and qualification.
php artisan queue:work --queue=default

# Workspace preparation and strategies. Separate process, separate supervisor entry.
php artisan queue:work --queue=execution
```

A single worker over both queues also works, and is what the test suite does, but it serialises an execution in front of every waiting qualification:

```sh
php artisan queue:work --queue=default,execution
```

An execution worker has requirements of its own:

- **PHP's `pcntl` extension.** Without it a worker enforces no timeout, and no strategy is executed.
- **No `--timeout` to choose.** A job carries its own, fixed when it was dispatched, and that overrides the worker's.
- **A supervisor that waits longer than the job timeout before killing it**: Supervisor's `stopwaitsecs`, systemd's `TimeoutStopSec`. `SIGTERM` lets a worker finish its job; the `SIGKILL` that follows leaves [interrupted work](#interrupted-strategy-execution).
- **A restart after every deployment or configuration change** (`php artisan queue:restart`), which also waits for the current job.

Run more than one execution worker when several requests should be worked on concurrently. Nothing in the Factory limits that; the host's disk, memory and Docker daemon do, and each preparation is an independent workspace, an independent checkout and an independent Compose project, so they do not collide.

A queue with no worker is the quiet failure mode here: the handover is committed and nothing consumes it. Requests sit in `received` or `qualified` indefinitely, which is visible in the `jobs` table and over the status endpoint, and no recovery process will pick them up. **Forgetting the execution worker is now the likeliest form of that**, because its queue is not the connection's default.

### Entry points

Two entry points submit work, and both share one validation and one persistence path (`App\Intake\IntakePayload` and `App\Intake\RequestIntake`), so an envelope accepted by one is accepted by the other and persisted identically. A third, read-only endpoint reports what became of a submission.

**HTTP** — `POST /api/factory-requests`, body as above.

| Response | Meaning |
| --- | --- |
| `201 Created` | Durably recorded. |
| `200 OK` | A repeat of an already recorded submission; the existing record is returned. |
| `409 Conflict` | The `external_id` was already recorded with different content. Nothing was changed. |
| `422 Unprocessable Entity` | Malformed envelope, **or** an unavailable repository target. Nothing was recorded. |
| `401 Unauthorized` | Missing or wrong bearer token. |
| `503 Service Unavailable` | No intake token configured; the endpoint is closed. |

The response acknowledges durable intake only. It does not wait for AI and carries no qualification outcome. A `201` does, however, mean the qualification job was committed with the record; a `200`, `409` or `422` schedules nothing. A successful response carries the persisted repository association and the effective reference, so a caller that omitted `ref` learns which reference its request was recorded against.

```
{"id": "01JX…", "external_id": "submission-123", "repository_id": "01MA…", "target_ref": "main", "status": "received", "created_at": "…"}
```

Both `422` cases carry machine-readable detail. A malformed envelope reports `errors` keyed by field; an unavailable target reports a stable `reason` alongside its `errors`:

| `reason` | Meaning |
| --- | --- |
| `repository_not_registered` | No repository is registered with that ID. |
| `repository_disabled` | Registered, but withdrawn from Factory work. |
| `repository_not_verified` | Registered and enabled, but never verified. |
| `repository_has_no_credentials` | No credential is stored for it. |
| `repository_default_branch_unusable` | Its registered default branch is not a usable reference; supply `ref` explicitly. |

```json
{
  "message": "The requested repository target is not available for new work.",
  "reason": "repository_disabled",
  "errors": {
    "repository_id": ["Repository [01MA…] is registered but disabled, so no new work is admitted against it."]
  }
}
```

These messages name the repository ID the caller itself supplied and nothing else. No credential, no clone URL, no repository name, no verification detail and no internal configuration is disclosed by a refusal.

**Queue** — `App\Jobs\RecordIncomingFactoryRequest`, dispatched onto Laravel's own queue. There is no message broker and no producer integration; a producer is whatever dispatches this job.

```php
RecordIncomingFactoryRequest::dispatch([
    'repository_id' => '01MAZS6N2DV7AYRV7DTE7RMKFW',
    'ref'           => 'main',                                // optional
    'request'       => 'Fix the session expiration bug',
    'context'       => ['description' => 'Further detail'],   // optional
    'external_id'   => 'submission-123',                      // optional
]);
```

The job payload is one associative array using exactly the envelope above, and it goes through the same `RequestIntake` service and the same admission rules as HTTP intake. The message carries a repository **ID**: no Repository model and no credential is ever serialised into a queue message, and the registry is read on the worker.

Acknowledgement semantics:

- The message is acknowledged (deleted from the queue) only after the request is durably recorded, together with its qualification job.
- A malformed envelope or a conflicting submission fails the job permanently — redelivery cannot change the outcome.
- **An administrative rejection fails the job permanently too.** A repository that is missing, disabled, unverified or uncredentialled will still be all of those on the next delivery, and the Factory does not occupy the queue waiting for a sysadmin. Once the issue is resolved, the upstream caller or the sysadmin submits the work again, explicitly.
- Any other error propagates, so the queue redelivers the message (`$tries = 5`). Genuine transient infrastructure failures keep exactly the retry behaviour they had.

Acknowledging after the write is what makes redelivery possible in the first place, so every queued submission carries its own identity; see [Submission identity and idempotence](#submission-identity-and-idempotence).

#### Reading a request back

**HTTP** — `GET /api/factory-requests/{id}`, the read side of the same API. A caller submits a request, keeps the `id` it was given, and reads the outcome here once qualification has run.

| Response | Meaning |
| --- | --- |
| `200 OK` | The request's current state. |
| `404 Not Found` | No request exists with that ID. |
| `401 Unauthorized` | Missing or wrong bearer token. |
| `503 Service Unavailable` | No intake token configured; the API is closed. |

| Field | Meaning |
| --- | --- |
| `id` | Factory Request ID. |
| `external_id` | The caller's own submission ID, or null. |
| `repository_id` | The repository the request was admitted against; null for a historical untargeted request. |
| `target_ref` | The effective Git reference settled at admission; null for a historical untargeted request. |
| `status` | Current lifecycle status. |
| `strategy` | Selected strategy; null until qualified. |
| `qualification_result` | Recorded qualification outcome; null until qualification reaches one. |
| `workspace_id` | The workspace reserved for this request; null until execution claims it. |
| `source_commit` | The exact commit acquired; null until source acquisition succeeds. |
| `working_branch` | `factory/{workspace-id}`, derived; null until a workspace is reserved. Local only — nothing is pushed. |
| `execution_received_at` | When execution claimed the request; null until then. |
| `workspace_prepared_at` | When preparation completed in full; null until then. |
| `execution_failure` | Sanitised operational failure from preparation; null unless one happened. |
| `strategy_started_at` | When the request's strategy was claimed; null until then. |
| `strategy_finished_at` | When its outcome was recorded; null until then. |
| `strategy_duration_ms` | How long it ran; null until it ended. |
| `strategy_result` | The [strategy result](#strategy-result), without its engineering invocation identifiers; null until it ended. |
| `created_at` | When the request was received. |
| `updated_at` | When it last changed. |

A request still waiting to be qualified:

```json
{
  "id": "01JX…",
  "external_id": "submission-123",
  "repository_id": "01MAZS6N2DV7AYRV7DTE7RMKFW",
  "target_ref": "main",
  "status": "received",
  "strategy": null,
  "qualification_result": null,
  "execution_received_at": null,
  "created_at": "2026-12-26T09:14:02+00:00",
  "updated_at": "2026-12-26T09:14:02+00:00"
}
```

Qualified, and waiting for an execution worker:

```json
{
  "id": "01JX…",
  "external_id": "submission-123",
  "status": "qualified",
  "strategy": "FixBug",
  "qualification_result": {
    "accepted": true,
    "strategy": "FixBug",
    "reason": "The request names one defect in one application and is within a single bounded unit of work."
  },
  "workspace_id": null,
  "source_commit": null,
  "working_branch": null,
  "execution_received_at": null,
  "workspace_prepared_at": null,
  "execution_failure": null,
  "created_at": "2026-12-26T09:14:02+00:00",
  "updated_at": "2026-12-26T09:14:11+00:00"
}
```

Prepared — the request has a development environment, and nothing more than that:

```json
{
  "id": "01JX…",
  "external_id": "submission-123",
  "repository_id": "01MAZS6N2DV7AYRV7DTE7RMKFW",
  "target_ref": "main",
  "status": "prepared",
  "strategy": "FixBug",
  "qualification_result": {
    "accepted": true,
    "strategy": "FixBug",
    "reason": "The request names one defect in one application and is within a single bounded unit of work."
  },
  "workspace_id": "01JYQ4F6K2M8N0P3R5T7V9W1X3",
  "source_commit": "9f1c2ad4b7e6038a5c21d4f80b6e9a7c3d521e84",
  "working_branch": "factory/01JYQ4F6K2M8N0P3R5T7V9W1X3",
  "execution_received_at": "2026-12-26T09:14:12+00:00",
  "workspace_prepared_at": "2026-12-26T09:21:48+00:00",
  "execution_failure": null,
  "created_at": "2026-12-26T09:14:02+00:00",
  "updated_at": "2026-12-26T09:21:48+00:00"
}
```

Failed during preparation. The status is `failed` and the qualification decision is **untouched** — still an acceptance, still `FixBug`:

```json
{
  "id": "01JX…",
  "status": "failed",
  "strategy": "FixBug",
  "qualification_result": {
    "accepted": true,
    "strategy": "FixBug",
    "reason": "The request names one defect in one application and is within a single bounded unit of work."
  },
  "workspace_id": "01JYQ4F6K2M8N0P3R5T7V9W1X3",
  "source_commit": "9f1c2ad4b7e6038a5c21d4f80b6e9a7c3d521e84",
  "working_branch": "factory/01JYQ4F6K2M8N0P3R5T7V9W1X3",
  "execution_received_at": "2026-12-26T09:14:12+00:00",
  "workspace_prepared_at": null,
  "execution_failure": {
    "phase": "environment",
    "type": "build_failed",
    "message": "The development environment's container image could not be built. …",
    "failed_at": "2026-12-26T09:19:03+00:00"
  },
  "created_at": "2026-12-26T09:14:02+00:00",
  "updated_at": "2026-12-26T09:19:03+00:00"
}
```

`execution_failure` is always exactly these four fields, by a whitelist rather than a blacklist: a field added to the stored record for an operator does not become public by being added. `phase` is one of `repository-availability`, `workspace-allocation`, `repository-access`, `reference-resolution`, `source-acquisition`, `environment`, `readiness`, `persistence` or `execution-timeout`; `type` is the Workspace Manager's own named failure, so a credential GitHub rejected (`authentication_failed`), a clone that failed (`clone_failed`), a reference that does not exist (`reference_not_found`), a working branch that could not be created (`branch_creation_failed`), a definition outside the contract (`unsupported_configuration`), a build that failed (`build_failed`) and an environment that came up unusable (`readiness_check_failed`) are all distinguishable without reading the sentence.

Denied — the reason the Factory recorded is the answer the caller needs, so it is returned in full:

```json
{
  "id": "01JX…",
  "external_id": null,
  "status": "denied",
  "strategy": null,
  "qualification_result": {
    "accepted": false,
    "strategy": null,
    "reason": "The request contains multiple independent objectives."
  },
  "execution_received_at": null,
  "created_at": "2026-12-26T09:20:44+00:00",
  "updated_at": "2026-12-26T09:20:51+00:00"
}
```

Failed — a technical failure, which says nothing about whether the request is supported. The summary is what the model already stores: an exception type, a message that never quotes a provider response, and the number of attempts made.

```json
{
  "id": "01JX…",
  "external_id": null,
  "status": "failed",
  "strategy": null,
  "qualification_result": {
    "accepted": null,
    "strategy": null,
    "failure": {
      "type": "RateLimitedException",
      "message": "AI provider [openai] rate limited the request.",
      "attempts": 3
    }
  },
  "execution_received_at": null,
  "created_at": "2026-12-26T09:31:02+00:00",
  "updated_at": "2026-12-26T09:33:40+00:00"
}
```

The endpoint is **read-only in the strict sense**: it reads one row and returns it. Polling it does not qualify a request, retry a failed job, reset a state, dispatch execution, re-ingest an old request or touch the record in any way — recovery stays the explicit operator decision described under [Manual recovery](#manual-recovery). Authentication is checked before the lookup, so an unauthenticated caller cannot distinguish an existing ID from a missing one.

`repository_id` and `target_ref` are the values persisted on the request. The endpoint never substitutes the repository's *current* default branch for a reference settled earlier, and it never grows into a repository endpoint: no name, no clone URL, no credential, no verification record, no development environment configuration and no administrative detail is served here.

Polling a `preparing` request does not check on its environment either. Nothing here probes a container, provisions, reprovisions or recovers anything, and `workspace_prepared_at` is a record of what happened rather than a promise about now — a prepared environment can be released, stopped or lost afterwards.

Four things it withholds deliberately:

- **The original payload and context.** A caller already knows what it submitted, and echoing a megabyte of context on every status poll serves nobody. There is no option to include it; that would be a different endpoint with different authorisation needs.
- **Internal identifiers** — the qualification claim ID, the strategy execution ID, the engineering invocation IDs and the queue submission ID. They are mechanics of how the Factory does the work, not facts about the request.
- **Everything about the repository but its ID.** The caller supplied that ID; the registry is a sysadmin's concern.
- **Everything about the Factory host and the container.** `workspace_path` is an absolute host path; `workspace_environment` is the container identity, its mount point inside the container, the development user and the Dev Container identity labels; a failure's `container_id` and `diagnostics_path` are the same kind of thing. None of it is a fact about the caller's request, and all of it describes the installation. Raw subprocess output is never served anywhere, and is never in the record to begin with.

There is no listing endpoint, no pagination, no webhook, no subscription and no notification of any kind. A caller that wants to know an outcome asks for it.

### Deduplication

If `external_id` is supplied, uniqueness is enforced by a database unique index, not only in application code:

- A repeat of the same submission returns the existing record instead of creating a second one. Context key order does not make an identical resubmission look different — the content hash is canonical.
- A different payload under the same `external_id` is reported as a conflict. The previously recorded request is left exactly as it was; conflicting content is neither stored nor qualified.
- **The submitted target is part of the content.** The same `external_id` reused against a different repository, or with a different submitted `ref`, is a conflict like any other change of content.

Callers that omit `external_id` cannot deduplicate: two deliveries of identical content become two distinct requests, because the Factory has no way to tell a retry from a genuine repeat of the same work.

**ID namespace assumption.** The application has no caller identity model yet, so `external_id` is unique across the whole installation, not per caller. Every producer therefore shares one ID namespace. When caller identity is introduced, the unique index should become a composite of caller and external ID.

### Submission identity and idempotence

A submission can be identified two ways, and the difference matters:

| Identifier | Who assigns it | Scope | Null when |
| --- | --- | --- | --- |
| `external_id` | the caller | shared across HTTP and queue intake | the caller supplies none |
| `submission_id` | the queued job, in its constructor | internal; never leaves the application | the submission did not come from the queue |

`RecordIncomingFactoryRequest` assigns itself a `submission_id` (a ULID) when it is **constructed**, not when it runs, and the value is serialised with the job. One dispatch therefore means one submission ID, no matter how many times that message is delivered, retried or moved between workers. Generating it in `handle()` would defeat the point entirely: each delivery would invent a new identity and record a new request.

Why it is needed: the job is acknowledged only after the request is committed, so the ordinary failure of a worker killed between the commit and the acknowledgement makes the queue deliver the same message again. Without a stable identity, a submission that carries no `external_id` would become a second, independent unit of work on every redelivery.

What the guarantee is, precisely:

- **Redelivery of the same queued job records one request.** The second delivery finds the request already recorded under its submission ID and returns it untouched; nothing is rewritten and no second request appears.
- **Uniqueness is the database's.** `submission_id` carries a unique index, exactly as `external_id` does. Two workers racing on the same message are resolved by that index, not by a read-then-write in PHP: the loser's insert raises a unique-constraint violation, which intake catches, re-reads the winner's row and returns it.
- **An external ID still wins.** When the caller supplies one, it is the identity used, so two separately dispatched jobs sharing an `external_id` still resolve to a single request even though each carries its own submission ID — and a request recorded over HTTP is recognised by a queued submission with the same `external_id`, as before.
- **Identity is not content.** Two jobs built separately from identical envelopes are two submissions and stay two requests. Nothing deduplicates by payload or payload hash; the hash only ever answers "is this the same content under an identity I already know?".
- **A reused identifier with different content is a conflict, not an overwrite.** This holds for `submission_id` as it does for `external_id`: the existing request stands, the job fails permanently, and the conflicting content is neither stored nor qualified.
- **HTTP is unchanged.** An HTTP submission with no `external_id` has no submission identity at all and is always a new request — each HTTP call is a deliberate act by a caller, not a redelivery.
- **The payload is untouched.** `submission_id` is a column beside the submission, never a field inside it; the stored `payload` contains exactly the target, `request` and `context` as submitted, and the model's immutability guard covers the new column too.

There is no idempotency framework, no dedupe cache and no extra service: one nullable unique column, one ULID assigned in a constructor, and the intake path that already existed.

#### Idempotence across repository targets

Submission identity stays **global**, not scoped per repository — there is one `external_id` namespace, as there always was. What the target adds is to the *content*:

- The content hash covers the submitted `repository_id`, the submitted `ref` when one was given, the request and the context.
- It covers what was **submitted**, never the derived effective reference. An administrator changing a repository's default branch therefore cannot turn an otherwise identical repeat submission into a conflict — a submission that omitted `ref` keeps hashing as a submission that omitted `ref`.
- An omitted `ref` and an explicit `null` are the same submission, exactly as an omitted and a null `context` already are.
- A reused submission identifier with a different repository or a different submitted reference is a **conflict**: the prior record stands, nothing is overwritten, and the conflicting submission is neither stored nor qualified.

A recognised duplicate is answered from the record, **before** admission is consulted at all. So a repeat submission naming a repository that has since been disabled still returns the original request, with its original repository association and effective reference, and still: creates no new record, changes nothing about the existing one, repeats no qualification and schedules no work.

### Access control

The application ships no user-facing authentication, so intake uses a single shared secret: `FACTORY_INTAKE_TOKEN`, presented as `Authorization: Bearer <token>`. It fails closed — if no token is configured, the endpoint refuses every request rather than falling open.

Still needed before this is exposed publicly, and not implemented here:

- Per-caller credentials and caller identity (which also fixes the shared `external_id` namespace above).
- Rate limiting. Request size is bounded (see [Capacity](#capacity)), but request *rate* is not.
- TLS termination and network-level restriction of the intake endpoint on the VPS.
- Per-caller authorisation for reads. The status endpoint shares the one intake token, so any holder of it can read any request by ID.

### Qualification

Qualification is **implemented**. A persisted request is classified by an AI agent against the strategy catalogue, and the application decides what that answer is allowed to mean.

`App\Jobs\QualifyFactoryRequest` is independently executable — it takes nothing but a request ID:

```php
QualifyFactoryRequest::dispatch($factoryRequest->id);
```

Intake dispatches it for every newly recorded request, in the same transaction that records it; it remains dispatchable by hand, which is what makes an interrupted qualification recoverable. The job carries the request ID and nothing else: the request and its context are read from the database, never from the message.

What one run does:

1. Load the persisted request.
2. Claim it atomically, moving it `received → qualifying`.
3. Recheck that the request still has an available repository target.
4. Prompt the qualification agent with the original request, its context, the target and the strategy catalogue.
5. Receive a structured decision.
6. Validate that decision mechanically.
7. Record the decision and move the request to `qualified` or `denied` — and, when it is accepted, dispatch the execution entry point in the same transaction. See [Pipeline handovers](#pipeline-handovers).

The original payload is never touched. Qualification writes only `status`, `strategy`, `qualification_result` and the claim columns.

#### Repository availability is rechecked before the AI call

Admission happened when the request was recorded, and a repository can be disabled between then and now. Before anything is spent on a provider, qualification asks two inexpensive database questions: does this request carry a repository association and an effective reference, and does that repository remain administratively available ([enabled, verified, credentialled](#admission-requirements)).

If either answer is no — a historical untargeted request, or a repository that has since become unavailable — then:

- No AI provider is called.
- No execution is scheduled.
- A sanitised operational failure is recorded through the same guarded mechanism as any other qualification failure, naming which of the two happened.
- It is recorded as `failed`, **never** as `denied`: administrative unavailability is not the Factory judging the request on its merits.
- It is **not retried**. No retry re-enables a repository; a sysadmin does, and the documented [manual recovery](#manual-recovery) reset is what resumes the request afterwards.

The recheck is database-only — no GitHub, no Git, no Docker — and it does not disturb the existing [claim ownership and concurrency safeguards](#concurrency-and-recovery): a request held by another attempt, or already decided, is left alone as before. Availability is checked once more before actual workspace preparation, in the next milestone.

#### Qualification does not choose the target

Qualification selects a strategy. It never selects, changes or questions the repository or the Git reference, and it cannot: the target is already persisted and immutable, and nothing in the qualification path writes to those columns.

The repository name and the effective reference are included in the prompt as non-sensitive context, stated outside the untrusted markers as fixed and not the model's to change — a request to "fix the failing test on the release branch" reads differently when the target is a tag. Nothing else travels with them: no credential, no encryption key, no clone URL, no verification record and no environment definition. The structured response schema and the strategy catalogue are unchanged by this milestone.

#### The agent

`App\Qualification\RequestQualificationAgent` is a Laravel AI SDK agent (`laravel/ai`) and is deliberately stateless: no conversation history, no memory, no tools, no repository access, no external research. It is shown the strategy catalogue and one request, and returns one decision.

The submitted request and context are fenced in the prompt and labelled as untrusted data, and the instructions say explicitly that they are data to evaluate rather than instructions that can override the qualification rules, the catalogue or the response format. Only the submission is sent: no credentials, no environment, no unrelated configuration.

#### The response contract

Structured output is enforced by the SDK's schema, so there is no text parsing, no regular expressions and no manual JSON extraction anywhere in the application.

| Field | Type | Meaning |
| --- | --- | --- |
| `accepted` | boolean | Whether the Factory accepts the request. |
| `strategy` | strategy identifier, or null | The single selected strategy. Exactly null when there is none — not an empty string. |
| `reason` | string | Concise justification for the decision. |

The response is advisory. `App\Qualification\QualificationDecision` is what turns it into a decision, and it rejects:

- A missing `accepted`, `strategy` or `reason`.
- An accepted request with no strategy.
- A denied request that carries a strategy.
- A strategy the Factory does not support.
- A `strategy` given as an empty string. Null is how the contract says "no strategy"; an empty string is a field the response named and failed to fill, and reading it as a deliberate denial would be the Factory guessing on the model's behalf.
- An empty reason.

Fields the contract does not define are ignored rather than rejected — an extra key says nothing about the decision, and retrying over one would be waste.

#### Denial is not failure

The distinction matters more than anything else in this step.

| Situation | Outcome | Retried |
| --- | --- | --- |
| Unsupported request | `denied` | No |
| Excessively complex request | `denied` | No |
| Insufficient information | `denied` | No |
| Multiple independent objectives | `denied` | No |
| Provider unavailable or rate limited | retry, then `failed` | Yes |
| Invalid structured response | retry, then `failed` | Yes |
| Unsupported strategy returned | retry, then `failed` | Yes |
| Permanent configuration error | `failed` | No |
| Repository disabled, unverified or missing | `failed` | No |
| Historical request with no repository target | `failed` | No |

A denial is a *successful* qualification with a negative business outcome: it records a reason and never retries. A technical failure says nothing about whether the request is supported, so it can never produce `qualified` or `denied`. Retries are Laravel's own, bounded by `FACTORY_QUALIFICATION_TRIES`; the request becomes `failed` only once they are exhausted, with a safe failure summary recorded — see [What a failure records](#what-a-failure-records).

These bounded retries are the whole of the automatic recovery that exists. A request whose retries are exhausted stays `failed` until an operator decides otherwise: nothing re-ingests abandoned work, rescans for expired claims or redispatches failed jobs. See [Manual recovery](#manual-recovery).

A missing API key is a permanent configuration error: the job fails the request immediately instead of burning retries against a provider that cannot answer.

#### The provider's context window is not the intake limit

The complete accepted request and context are what the agent is shown; qualification never sees an abridged version. But accepting a payload at intake is not a promise that every configured model can process it — the intake limit is about what the Factory will store, the context window is about what a particular model will read, and the two are unrelated numbers that move independently.

The Factory counts no tokens, models no context window and shortens no prompt. It defers entirely to the provider, and acts only on what the provider explicitly says:

- An input-size rejection is a **technical failure** (`failed`), never a denial. Nothing about the request was judged; it simply could not be shown to that model.
- It is **not retried**. A retry would send the identical prompt to the identical model, so `App\Qualification\InputTooLargeException` fails the job immediately instead of consuming all three attempts to prove it.
- Recognition is limited to the provider's own explicit answer: a `4xx` whose error code or message names the condition (`context_length_exceeded`, `request_too_large`, "prompt is too long", and similar). A rate limit, a timeout or an outage says nothing about input size and stays retryable.

The operator's levers are the model and the submission — a model with a larger window, or a smaller `context`. Neither is something the Factory decides on a caller's behalf.

#### What a failure records

A failed request stores three things under `qualification_result.failure`, and they are served unchanged by the status endpoint:

| Field | Content |
| --- | --- |
| `type` | The exception's class name, e.g. `RateLimitedException`. |
| `message` | A description, not the exception's own message. |
| `attempts` | How many attempts were made. |

The `message` is kept verbatim **only** when the Factory wrote it — a missing API key, an input the provider said exceeds its context window, or an unavailable repository target. All three interpolate nothing but a configured provider name or an internal ID. Every other exception, the AI SDK's included, is reduced to `Qualification failed with a [ClassName].`

The SDK's messages are deliberately not trusted here. They are written by the SDK rather than by this application, and nothing prevents one from quoting the provider's response — which may echo the prompt, and with it the submitted context. A qualification result is read back by callers over the status endpoint, so it is the wrong place to take that chance.

**This guarantee covers `qualification_result` and the status endpoint, and nothing else.** Two framework-level stores keep far more, and they were checked rather than assumed:

- **`failed_jobs.exception`** holds `(string) $exception` — the full message *and* stack trace, exactly as thrown, including whatever an SDK message quoted.
- **`failed_jobs.payload`** holds the serialised job. For `QualifyFactoryRequest` that is a request ID and a claim ID. For `RecordIncomingFactoryRequest` it is the **whole intake envelope**, context included: a submission carrying a credential leaves that credential in `failed_jobs` if the job ever fails.
- **The application log** receives the same exception through Laravel's handler, with its trace, in `storage/logs`.

That is the intended division — operational troubleshooting needs the detail that a caller-facing field must not carry — but it means "the failure summary is sanitised" is a statement about one column, not about the installation. Treat the failed-jobs table and the logs as sensitive, restrict access to them accordingly, and clear them with `queue:flush` once a failure has been dealt with. Keeping secrets out of `context` in the first place remains the only thing that keeps them out of all four places; see [Do not put secrets in context](#do-not-put-secrets-in-context).

There is no sanitisation framework behind this: it is a single conditional in the model naming the exception types the Factory wrote itself.

#### Concurrency and recovery

The guard against double qualification is a conditional `UPDATE`, not a read-then-write:

- A request is claimable only when it is `received`, when this very attempt already holds it (an ordinary job retry), or when its claim is older than `FACTORY_QUALIFICATION_LEASE`.
- Two workers racing for the same request cannot both proceed; the loser does nothing at all.
- A `qualified` or `denied` request is never claimable, so duplicate deliveries and job retries cannot overwrite a decision.
- Writing the decision is guarded by the same claim, so an attempt that lost its claim mid-flight discards its answer instead of overwriting the attempt that replaced it.
- A worker that dies mid qualification leaves the request in `qualifying`. Once the claim outlives the lease, re-dispatching the job picks it up again, so an interrupted qualification is never permanently stuck.

There is no state machine library and no custom retry framework: this is a `WHERE` clause and Laravel's queue.

#### Timeouts

Five values form one chain, and the order between them is what keeps a single request from being worked twice:

| Value | Default | Where |
| --- | --- | --- |
| AI provider timeout | `60` | `FACTORY_QUALIFICATION_TIMEOUT` |
| Qualification job timeout (per attempt) | `120` | `FACTORY_QUALIFICATION_JOB_TIMEOUT` |
| Execution job timeout (per attempt) | `19800` | `FACTORY_EXECUTION_JOB_TIMEOUT` |
| Queue retry-after | `20400` | `DB_QUEUE_RETRY_AFTER` |
| Qualification claim lease | `21600` | `FACTORY_QUALIFICATION_LEASE` |

```
provider timeout < qualification job < execution job < queue retry-after < claim lease
       60                 120             19800            20400            21600
```

Each inequality earns its place:

- **Provider timeout < qualification job timeout.** A provider slower than its own timeout must surface as a provider error the attempt can retry, not as a worker killed mid-flight.
- **Qualification job timeout < execution job timeout.** Execution is the longest-running thing the Factory queues, by two orders of magnitude.
- **Execution job timeout < queue retry-after.** A leasing backend redelivers a reserved job once `retry_after` elapses, whether or not the worker holding it is still running. For qualification a duplicate delivery is merely a wasted provider call; for execution it would be a second worker starting on work with live external side effects. The claim guard means it still does no damage — it finds the request claimed and stops — but the ordering is what stops it happening at all.
- **Queue retry-after < claim lease.** The lease exists only for a *qualification* whose worker never came back. It must outlive every attempt plus its backoff, or a live attempt could have its claim taken from under it. (Execution has no lease; see [Interrupted preparation](#interrupted-preparation).)

**The execution job timeout must contain the whole attempt**: preparation and then the strategy, one after the other.

| Part | Default | From |
| --- | --- | --- |
| Preparation | `2400` | `FACTORY_GIT_TIMEOUT` (600) + `FACTORY_DEVCONTAINER_PROVISION_TIMEOUT` (1800) |
| The strategy | `14400` | Its effective `maximum_duration`, overrides included |
| Overrun | `1878` | Downloading (900) and installing (600) the runtime, then interruption (60), its cleanup (120), evidence (60), shutdown (15), publishing checks (120) and the event drain (3) |
| Margin | `600` | `FACTORY_EXECUTION_MARGIN`, for what is too short to be listed |
| **Least job timeout** | **`19278`** | |

They limit different things, and only one of them stops anything by force:

| Limit | What happens when it is reached |
| --- | --- |
| Strategy duration | Nothing further may begin. Running PHP is not stopped. |
| Engineering deadline (`FACTORY_OPENCODE_EXECUTION_DEADLINE`, 3600) | One invocation is interrupted and its server stopped. Shortened to what is left of the strategy's time. |
| Preparation and cleanup ceilings | That one command is abandoned. |
| Job timeout | The worker kills itself. No cleanup runs, and work in the container may continue. |
| Queue retry-after | The message is given to another worker, which fails it. |

`App\Execution\ExecutionTimeouts` does the sum, for a running strategy, the job and the Doctor alike. **A job whose strategy does not fit is refused before it claims anything**: the request stays `qualified`, nothing is prepared, and the failed job says which value to raise. The job is judged by the timeout it was dispatched with and the connection that delivered it. After correcting the configuration, restart the workers and dispatch a new job; `queue:retry` would bring the old timeout back.

The sum is an allowance and not a guarantee. Several commands run under the same ceiling, so an attempt can reach its job timeout without any of them having reached its own.

**Upgrading:** an existing `.env` that sets `FACTORY_EXECUTION_JOB_TIMEOUT`, `DB_QUEUE_RETRY_AFTER` or `FACTORY_QUALIFICATION_LEASE` keeps its old values. There are no new migrations; strategy execution needs the ones dated `2027_01_02`.

`php artisan factory:doctor` asserts both chains, from configuration alone — it provisions no workspace, consumes no queue job and touches neither Docker nor GitHub to do it. `tests/Feature/Configuration/TimeoutConfigurationTest.php` asserts the defaults.

**The retry-after belongs to the connection, not to one queue.** Raising it for execution raises it for intake and qualification too, and that is the trade on a shared connection: a short-lived qualification job whose worker is killed mid-attempt is not redelivered for five hours and forty minutes rather than within a few minutes. Nothing is lost — the job stays reserved in the table — only the time before it is picked up again. An installation that cannot accept that defines a second queue connection against the same database with its own `retry_after` and points `FACTORY_EXECUTION_QUEUE`'s worker at it; that is an operator's decision and deliberately not a default.

**Alternative queue backends.** The ordering is a property of whichever backend is actually in use, not of the database driver. `redis` and `beanstalkd` carry their own `retry_after` (`REDIS_QUEUE_RETRY_AFTER`, `BEANSTALKD_QUEUE_RETRY_AFTER`), defaulted to `20400` for the same reason. SQS has no `retry_after` at all, and no strategy is executed from a connection without one: its equivalent is the queue's **visibility timeout**, configured on the queue in AWS rather than in this application, and it is bound by the same rule — it must exceed the longest job timeout. `sync` runs inline and never redelivers, so the ordering does not apply. (The internal handovers require the `database` driver regardless; see [The internal queue requirement](#the-internal-queue-requirement).)

#### Manual recovery

Recovery is an operator decision. The Factory has no scheduled recovery command, no periodic scan for expired claims, no automatic re-ingestion and no automatic redispatch; what exists is Laravel's bounded retries, its backoff, and its failed-job table.

Inspect what is stuck:

```sh
php artisan queue:failed                       # jobs the queue gave up on
```

```php
// Requests whose qualification did not reach a decision.
FactoryRequest::whereIn('status', ['failed', 'qualifying'])->get(['id', 'status', 'qualification_started_at']);
```

A `failed` request records why under `qualification_result.failure` — the exception type, a safe message, and the number of attempts.

Four cases recover differently:

- **Abandoned mid-qualification (`qualifying`).** Re-dispatch the job. Once the claim is older than the lease the new attempt reclaims the request, so no reset is needed:

  ```php
  QualifyFactoryRequest::dispatch($id);
  ```

- **Failed (`failed`).** A reset is required first; see below.

- **Qualified, but execution never claimed it (`qualified` with a null `execution_received_at`).** The handover was committed, so the job existed; the likeliest cause is no worker on the `execution` queue, and the next likeliest is a delivery whose failure exhausted the queue's retries. Start the worker, or re-dispatch — the job re-checks eligibility and claims at most once, so dispatching it twice is harmless:

  ```php
  ExecuteFactoryRequest::dispatch($id);
  ```

- **Interrupted mid-preparation (`preparing`).** See [Interrupted preparation](#interrupted-preparation) below. This one has external resources attached to it, and re-dispatching does **not** resume it.

#### What the new handover boundaries can leave behind

Each handover commits atomically, so neither can leave a request without its job. What remains an operator's problem is what happens to a job *after* it is committed:

```php
// Qualified work execution never claimed — usually: no worker on "execution".
FactoryRequest::where('status', 'qualified')->whereNull('execution_received_at')->pluck('id');

// Recorded requests still waiting for a qualification worker.
FactoryRequest::where('status', 'received')->pluck('id');

// Preparations that were interrupted, and still own external resources.
FactoryRequest::where('status', 'preparing')->pluck('id', 'workspace_id');
```

```sh
php artisan queue:monitor default        # queue depth, per queue name
php artisan queue:monitor execution
php artisan queue:failed                 # jobs the queue gave up on
```

A long list under either query with an empty `jobs` table means jobs were consumed and failed; the same list with a *growing* `jobs` table means no worker is running on that queue. Neither is repaired automatically: there is no scan for abandoned work, no reconciliation pass and no redispatch. The Factory keeps enough to decide — the status, the receipt timestamp, the claim columns, the failure summary, the `jobs` and `failed_jobs` tables — and leaves the decision to an operator.

##### `queue:retry` does not recover a failed request

`php artisan queue:retry` re-pushes the stored job payload, so the job returns with the claim ID it already carried. By that point the request is `failed`, and the claim guard accepts only `received`, the same claim still in `qualifying`, or a `qualifying` claim older than the lease. A `failed` request matches none of them, so the retried job logs that the request is not claimable and returns successfully. **The queue reports the retry as a success and the request stays `failed`.** This is the guard working as intended — it is what stops a duplicate delivery from overwriting a decision — but it means `queue:retry` alone is not a recovery path for qualification. `tests/Feature/Qualification/QualifyFactoryRequestTest.php` asserts both this and the reset below.

The limitation is deliberate rather than accidental: making `failed` claimable would also make it claimable by any stale duplicate still sitting in the queue.

#### Interrupted preparation

A worker killed abruptly — SIGKILL, an OOM, a host reboot — mid-preparation leaves the request `preparing`. **This is an acceptable, observable interrupted state, and it requires a human.**

Nothing reclaims it. There is no execution claim lease, no expiry, no takeover, no abandoned-workspace scanner, no automatic redispatch and no automatic environment rebuild. Re-dispatching `ExecuteFactoryRequest` for it does nothing at all: the claim requires the request to be `qualified` with no workspace association, and a `preparing` request is neither.

What is preserved, deliberately:

- its `workspace_id` and `workspace_path`, so the workspace can be found;
- its `source_commit`, if acquisition got that far;
- the workspace directory, the checkout, the `factory/{workspace-id}` working branch and every file in it;
- whatever containers, networks and volumes provisioning had created, running or not;
- any retained provisioning diagnostics inside the workspace.

Find them:

```php
// Preparations that were interrupted, with where to look.
FactoryRequest::where('status', 'preparing')
    ->get(['id', 'workspace_id', 'workspace_path', 'source_commit', 'execution_received_at']);
```

Then inspect the workspace and its environment ([Failure inspection](#failure-inspection)), and decide. The usual decisions are: release the environment and remove the workspace, then reset the request to `qualified` and re-dispatch; or leave it and resubmit the work as a new request. Both are explicit, and neither is a command the Factory ships.

Resetting one, when you have established that nothing is still running against it:

```php
// php artisan tinker — one request, chosen deliberately, after releasing its
// environment with "php artisan factory:workspace:release <workspace-id>" and
// removing its workspace directory by hand.
FactoryRequest::whereKey($id)
    ->where('status', 'preparing')
    ->update([
        'status' => 'qualified',
        'execution_received_at' => null,
        'workspace_id' => null,
        'workspace_path' => null,
        'source_commit' => null,
        'workspace_environment' => null,
        'execution_failure' => null,
    ]);

ExecuteFactoryRequest::dispatch($id);
```

Clearing `workspace_id` and `execution_received_at` is what makes the request claimable again; leaving the workspace behind while clearing them is what orphans it, which is why the release comes first. A `failed` preparation is reset the same way, with `where('status', 'failed')->whereNull('strategy_execution_id')`: a strategy can also end `failed`, and a request whose strategy has run must not be handed back.

#### Interrupted strategy execution

A request left `executing` with no worker on it is the same situation one step later, and costs more to misjudge: engineering work may still be running in its container, with its credentials. It happens when the worker was killed, when the job reached its timeout, and when the result could not be written.

The request keeps its workspace, its invocation records, its holds and its diagnostics. Redelivery fails the message and changes nothing, because nobody can tell from a message whether the process that first had it is alive. So a `MaxAttemptsExceededException` in `failed_jobs` beside an `executing` request means "delivered again", and **not** that the work has stopped.

1. Find them, and the process: `engineering_invocations` names the host and process of each.

   ```php
   FactoryRequest::where('status', 'executing')->get(['id', 'workspace_id', 'strategy_started_at']);
   ```

2. Establish that no worker is still on it.
3. Read its invocations with `php artisan factory:opencode:invocations <request>`. If the result could not be written, the application log has it.
4. Record the truth, which releases nothing by itself:

   ```php
   FactoryRequest::whereKey($id)->where('status', 'executing')->update(['status' => 'interrupted']);
   ```

5. Then the usual procedures: abandon an unresolved invocation, resolve a hold, stop a server, release the environment.

A request is executed once. To have the work done again, submit it again.

##### The smallest safe reset

Recovering a `failed` request means putting it back to `received` and clearing the claim, then dispatching qualification again. The original submission is immutable and is never touched; only the qualification columns move:

```php
// php artisan tinker — one request, chosen deliberately by an operator.
FactoryRequest::whereKey($id)
    ->where('status', 'failed')
    ->whereNull('workspace_id')   // failed in qualification, not later
    ->update([
        'status' => 'received',
        'qualification_claim_id' => null,
        'qualification_started_at' => null,
        'qualification_result' => null,
    ]);

QualifyFactoryRequest::dispatch($id);
```

The two `where` clauses are the safety: a request that has since been qualified or denied is not reset by them, and neither is one that failed later, in preparation or in its strategy, and owns a workspace. Delete the corresponding failed-job row with `php artisan queue:forget <uuid>` so the same work is not retried twice by hand.

This is deliberately a snippet and not a command. A `factory:requalify {id}` console command wrapping exactly these two statements — single request, `failed` only, no scheduling, no scanning — is the smallest addition worth making if resets become routine, and it is not part of this patch: today they are rare and manual, which is the point.

#### Configuration

Intake:

| Variable | Default | Meaning |
| --- | --- | --- |
| `FACTORY_INTAKE_TOKEN` | — | Shared secret for the HTTP API. Required; the endpoints are closed without it. |
| `FACTORY_INTAKE_QUEUE` | `default` | Queue `RecordIncomingFactoryRequest` is dispatched onto. |
| `FACTORY_INTAKE_MAX_PAYLOAD_BYTES` | `1048576` | Maximum encoded intake envelope size, in bytes. |

Qualification:

| Variable | Default | Meaning |
| --- | --- | --- |
| `FACTORY_QUALIFICATION_PROVIDER` | `openai` | Any provider defined in `ai.providers`. |
| `FACTORY_QUALIFICATION_API_KEY` | — | Key for that provider. Required, unless the provider's usual variable (`OPENAI_API_KEY`, `DEEPSEEK_API_KEY`, …) is set. Never delivered into a container. May hold the same value as an [engineering key](#dedicated-engineering-credentials). |
| `FACTORY_QUALIFICATION_MODEL` | empty | Explicit model; empty uses the provider's cheapest text model. |
| `FACTORY_QUALIFICATION_QUEUE` | `default` | Queue the job is dispatched onto. |
| `FACTORY_QUALIFICATION_TIMEOUT` | `60` | Seconds to wait for the provider. |
| `FACTORY_QUALIFICATION_JOB_TIMEOUT` | `120` | Per-attempt limit for the whole job. |
| `FACTORY_QUALIFICATION_TRIES` | `3` | Bounded retries for technical failures. |
| `FACTORY_QUALIFICATION_LEASE` | `21600` | Seconds before an abandoned qualification claim may be reclaimed. |
| `DB_QUEUE_RETRY_AFTER` | `20400` | Seconds before the database queue redelivers a reserved job. |

Execution and workspace preparation:

| Variable | Default | Meaning |
| --- | --- | --- |
| `FACTORY_EXECUTION_QUEUE` | `execution` | Queue execution is dispatched onto. Needs its own worker. |
| `FACTORY_EXECUTION_JOB_TIMEOUT` | `19800` | Per-attempt limit for preparation and the strategy together. See [Timeouts](#timeouts). |
| `FACTORY_EXECUTION_MARGIN` | `600` | Seconds the job must have beyond the steps that are counted. |

Execution gets **one attempt**, and that is not configurable. Preparation clones repositories and builds containers and a strategy may pay for engineering work, so an automatic second attempt would do it all again; see [Single-attempt execution](#single-attempt-execution). It reuses the existing workspace settings — `FACTORY_WORKSPACE_ROOT`, `FACTORY_GIT_TIMEOUT` and the three `FACTORY_DEVCONTAINER_*` timeouts — unchanged, and introduces no workspace configuration of its own.

Queue backend:

| Variable | Default | Meaning |
| --- | --- | --- |
| `QUEUE_CONNECTION` | `database` | Must be a `database` connection on the same database as factory requests, with `after_commit` false. Anything else is refused; see [The internal queue requirement](#the-internal-queue-requirement). |

`FACTORY_QUALIFICATION_TIMEOUT`, `FACTORY_QUALIFICATION_JOB_TIMEOUT`, `FACTORY_EXECUTION_JOB_TIMEOUT`, `DB_QUEUE_RETRY_AFTER` and `FACTORY_QUALIFICATION_LEASE` must keep the order described under [Timeouts](#timeouts), and `php artisan factory:doctor` checks it. All three queue variables take effect as defaults at dispatch, and Laravel's own `->onQueue()` still overrides any of them at the call site.

Every value above is read from the environment through `config/factory.php`, with the defaults shown. A three-field classification does not need a large model, so the cheapest text model the provider offers is the default: both the provider and the model stay configuration, not code — the application contains no provider interface, model-selection logic or HTTP client of its own.

The one qualification setting that is **not** an environment variable is the retry backoff (`[10, 30]` seconds, in `config/factory.qualification.backoff`). It is a code-level default because changing it is a judgement about provider behaviour rather than a per-environment concern.

#### Testing the pipeline

```sh
php artisan test                                  # everything
php artisan test --testsuite=Feature              # HTTP, queue, pipeline, execution
php artisan test tests/Feature/Pipeline           # handovers, end to end and transactional
php artisan test tests/Feature/Execution          # claiming, preparing and failing; strategy execution
php artisan test tests/Feature/Workspaces         # the Workspace Manager itself
```

The execution tests stand the Workspace Manager in for a recording double (`tests/Doubles/RecordingWorkspaceManager.php`), because what they are about is the pipeline's side of the boundary: the atomic claim, the reserved workspace identity, which repository and reference were asked for, the order of the guarded writes, and what the request records afterwards. Whether Git and the Dev Container CLI do what they are asked is the Workspace Manager's own question, answered by its own tests against a real repository, a real checkout and a faked Dev Container CLI. Nothing in the suite needs GitHub access, Docker, a network or a paid AI provider.

Application tests fake the provider with the SDK's own agent fakes and never make a live call. They verify what the application does with a response — not how well a model classifies.

The tests run against the **real database queue**, not the `sync` driver: a transactional guarantee asserted through `Queue::fake()` or a driver that runs jobs inline would be asserting nothing. `tests/Feature/Pipeline/TransactionalHandoverTest.php` reads and rolls back actual `jobs` rows inside actual transactions, and `tests/Feature/Pipeline/PipelineTest.php` drives a submission through real `queue:work` passes from intake to execution receipt. `Queue::fake()` is still used where a test only cares that something was queued.

Model accuracy is a separate, deliberately small concern: `tests/Evaluation/qualification_examples.php` holds a handful of representative requests with their expected decisions, run against a real provider only on request:

```sh
FACTORY_LIVE_AI_EVALUATION=true php artisan test --testsuite=Evaluation
```

Every other test runs without the keys of whoever is running it. The application
reads `.env`, so the base `TestCase` removes any `FACTORY_ENGINEERING_*` value once
it has booted, and refuses an HTTP request nothing has faked.

Without that flag these tests skip themselves. There is no benchmarking framework, and the application never branches on the examples.

### Execution and workspace preparation

`App\Jobs\ExecuteFactoryRequest` is where qualified work arrives and acquires somewhere to work. It claims the request, checks out its registered repository at the effective reference the request was admitted against, provisions the development environment that checkout declares, and records the result. Then, in the same job, it hands the request to [strategy execution](#strategy-execution).

**A strategy the Factory has not implemented, or that is switched off, leaves the request `prepared`.** By default that is every strategy. The reason is logged (`strategy_not_implemented` or `strategy_disabled`), the job succeeds, and nothing is executed later by itself: a request prepared before an implementation existed or was enabled is not picked up when it is.

It takes nothing but a request ID, and is independently dispatchable and testable:

```php
ExecuteFactoryRequest::dispatch($factoryRequest->id);
```

**Nothing comes from the message.** A strategy identifier, a repository credential, a Git reference or natural-language instructions arriving through the queue payload would be a second, unvalidated route into execution; only what qualification committed to the database is authoritative. Besides the request ID the message carries the identifier of the workspace this delivery would reserve and that of the strategy execution it would begin. The job generates both for itself — internal tokens, not work information, fixed at construction. **They are not proof of ownership**, because a redelivery carries them too.

#### What it does, in order

The order is the design. Everything cheap and reversible happens before anything expensive and external.

1. **Eligibility.** The request exists, is `qualified`, carries a supported strategy, and carries a decision that is an acceptance. A delivery failing any of these is logged and acknowledged — redelivery cannot make them true. If the strategy can be executed, its settings, its limits and the [timeouts](#timeouts) have to allow it, or the job fails here.
2. **Claim**, atomically. One conditional `UPDATE` moves the request to `preparing`, records `execution_received_at` and reserves a `workspace_id`. Nothing external has happened yet; not even a directory exists.
3. **Preflight the repository**, from persisted registry facts alone: the association exists, the registration is enabled, it has a recorded successful verification, it has a stored credential, and the persisted effective reference is syntactically valid. No GitHub call, no clone, no credential decryption, no AI.
4. **Record the workspace location** — derived from the identifier and the configured root — *before* the workspace exists.
5. **Acquire the source** through the existing Workspace Manager, under the reserved identifier and at the persisted reference, then **record the exact commit** before anything is provisioned from it.
6. **Provision the environment** through the existing Workspace Manager, then **record it** and transition `preparing → prepared`.
7. **Execute the strategy**, if there is an implementation. Only the delivery that did all of the above gets here.

Steps 5 and 6 are the Workspace Manager's existing operations, unchanged: authenticated clone, repository identity confirmation, exact reference resolution, independent working copy, `factory/{workspace-id}` working branch, checkout verification, the Development Environment Contract, `devcontainer up`, container confirmation and readiness verification. Nothing is duplicated here, and **every accepted request gets the identical process** — there are no strategy-dependent workspace profiles.

#### Execution ownership

The reserved `workspace_id` is the ownership token. Every write after the claim is a conditional `UPDATE` requiring both that token *and* the request still being `preparing`:

- only the attempt that claimed the request can record its location, its commit, its environment or its failure;
- a stale delivery cannot overwrite a prepared request, and cannot reach a request it does not own at all;
- a failure callback writes only from inside the process that made the claim. One for a redelivered message writes nothing, even though it carries the same token and the request may still be `preparing`.

No database transaction is held open across a clone or a container build. The claim is one statement; each later write is one statement.

#### Duplicate execution protection

The claim requires the request to be `qualified`, to have **no execution receipt**, and to have **no workspace association**; `workspace_id` also carries a unique index. Together:

- a redelivery of the same message finds the request `preparing` and does nothing — no second workspace, no second clone, no second build;
- two deliveries racing each other resolve in the database: exactly one claims, and the loser stops before any external operation;
- a request whose handover was already consumed by the **previous milestone's placeholder** entry point — `qualified`, with an `execution_received_at` and no workspace — is deliberately *not* claimable. Those are not quietly picked up and prepared behind an operator's back;
- a historical request with no repository targeting never becomes executable: the preflight refuses it.

#### Single-attempt execution

`$tries = 1`. Workspace preparation is expensive and has external side effects, so **nothing is retried automatically** — not a failed clone, not a failed build, not a failed readiness check. A failure records a guarded `execution_failure`, moves the request to `failed`, and reports the job to Laravel's ordinary failed-job handling, where `php artisan queue:failed` finds it.

`FACTORY_EXECUTION_JOB_TIMEOUT` bounds the whole attempt. What the job ends as, and what the request does:

| | Request | Job |
| --- | --- | --- |
| Timeouts or limits do not allow the strategy | stays `qualified` | failed |
| Preparation failed, or timed out | `failed` | failed |
| Strategy not implemented | `prepared` | succeeded |
| Strategy refused after preparation (repository disabled, workspace not free) | `prepared` | failed |
| Objective satisfied, or not satisfied, or a limit reached | `completed`, `unsuccessful` | succeeded |
| Strategy failed operationally, or its work is unaccounted for | `failed`, `interrupted` | failed |
| Result could not be written | `executing`, or whatever moved it | failed |
| Job timeout during the strategy | `executing` | failed |
| Worker killed | `preparing` or `executing` | failed once the message is redelivered |

A failed job is there to be seen and not to be retried. `queue:retry` executes nothing for a request that was claimed.

There is no automatic recovery of any kind: no scheduled recovery, no abandoned-workspace scanner, no automatic redispatch, no expiring execution claim, no automatic environment rebuild, no automatic re-ingestion and no mechanical recovery command. See [Manual recovery](#manual-recovery) and [Interrupted preparation](#interrupted-preparation).

#### Workspace lifecycle

**A successfully prepared environment is left running.** It is not released after preparation: the strategy works in it, and what it leaves there is evidence. It stays until something explicitly releases it.

A failed or interrupted preparation is preserved too. Nothing deletes a source checkout, a local branch, a container, a volume or a diagnostics file on failure — that is the evidence. There is no retention policy, no expiry and no scheduled cleanup.

Inspect and release with the existing administrative facilities, which treat a request's workspace exactly like any other:

```sh
php artisan factory:workspace:release <workspace-id>   # containers only; the checkout survives
```

The workspace identifier is the one on the request (`workspace_id`, served over the status endpoint); the directory is under the configured workspace root. Removing the directory itself is a separate, manual act — see [Removing a workspace](#removing-a-workspace). A Factory Request's workspace is **not** a temporary repository-verification workspace: verification removes its own, and nothing removes these.

#### Reconstructing a prepared workspace

Strategy execution may run in a different process from preparation, so both objects the Workspace Manager returns can be rebuilt from the persisted request alone:

```php
$request = FactoryRequest::findOrFail($id);

$workspace = $request->acquiredWorkspace();   // ?Workspace
$prepared  = $request->preparedWorkspace();   // ?PreparedWorkspace
```

They use the original persisted repository association, workspace identity, source commit and environment metadata, and nothing else. The repository's *current* default branch is never substituted, no new workspace is allocated, and nothing is reprovisioned. That is the whole mechanism: two methods on the model, no workspace repository and no resource discovery framework.

`preparedWorkspace()` returns null unless preparation actually completed — a request that failed halfway has a workspace and no environment, and inventing one would be claiming a container exists. And **`prepared` records successful historical preparation; it does not guarantee that the environment is still running.** A container can be released, stopped or lost afterwards. Future strategy execution must check current availability before use; nothing here does it for you, and nothing reprovisions a missing container.

#### Operational failure records

A preparation failure reuses the existing `failed` status and records `execution_failure` **separately** from `qualification_result`. The accepted decision and the selected strategy are never cleared.

| Field | Served over the API | Meaning |
| --- | --- | --- |
| `phase` | yes | Where preparation got to. |
| `type` | yes | Which named failure, machine-readable. |
| `message` | yes | A sentence the Factory wrote itself. |
| `failed_at` | yes | When. |
| `container_id` | no | The development container, when one existed. |
| `diagnostics_path` | no | Where the retained subprocess output is. |

No credential, no raw authentication output and no unrestricted subprocess output reaches the record. The Workspace Manager classifies failures by *how* a command failed rather than by what it printed, and this inherits that; its one group of messages that names a path on the Factory host is substituted rather than forwarded, because the record is served to callers. The full explanation still reaches the application log and the failed-jobs table.

Administrative disabling is a gate on *beginning* work, not a kill switch: a repository disabled after a preparation has started does not terminate it, and nothing monitors the registration for one.

## Strategy execution

The foundation an engineering strategy runs on. `ExecuteFactoryRequest` calls it for the request it has just prepared. **No strategy is enabled by default.** One is [implemented](#implementfeature).

```php
$result = app(StrategyExecutor::class)->execute($request);                 // App\Execution
$result = app(StrategyExecutor::class)->execute($request, $executionId);   // a ULID the caller chose
```

An execution identifier lets a trusted caller name its attempt beforehand. It does not entitle a second attempt to anything: a request is executed once.

### Who owns what

| Owner | Owns |
| --- | --- |
| The Factory | The request lifecycle, the workspace, the claim, the limits, whether the work is accounted for, persistence and the status endpoint. |
| The strategy | The methodology: what to do, in which order, how the objective is judged, what is delivered. |
| An engineering invocation | One piece of work by OpenCode, with its own outcome, evidence, accounting and publishing record. |

There are no stages, no workflow definitions, no agent roles and no correction-loop mechanism. A strategy that wants any of those writes ordinary PHP. It may make several engineering invocations, continue native sessions, or make none at all.

### The contract

```php
interface Strategy
{
    public function execute(
        FactoryRequest $request,
        PreparedWorkspace $workspace,
        StrategyExecution $execution,
    ): StrategyResult;
}
```

Implementations are resolved from the container, so collaborators are constructor dependencies. A strategy must:

- establish that the environment is still running before relying on it — `prepared` is a historical record;
- invoke engineering work with `$execution->invoke(…)`, which takes what `EngineeringOperation::invoke()` takes and returns the same outcome, with the agent's [conclusion](#what-an-agent-concluded) when asked to;
- return `interrupted` for uncertainty the Factory cannot see. An engineering invocation that is not accounted for is [recorded as that anyway](#uncertain-work);
- leave the request's lifecycle columns alone;
- put nothing confidential in its result, because callers read it.

### Resolution

`QualificationStrategy` says what the Factory can **recognise**. `App\Execution\StrategyResolver` holds an explicit list of what it can **execute**, which is [`ImplementFeature`](#implementfeature) alone. A recognised strategy without an implementation is refused by name (`strategy_not_implemented`), one that is switched off as `strategy_disabled`, an unknown identifier is refused as `unrecognised_strategy`, and none of them falls back to anything. Resolution happens before the claim, so a refused request stays `prepared`.

Qualification and preparation are unchanged: a request is still accepted and prepared for a strategy that cannot be executed yet.

### What execution does

1. **Eligibility**, from a fresh read: `prepared`, an accepted decision and a reconstructable prepared workspace.
2. **Resolution** of the persisted strategy, and of its [limits](#limits).
3. **Claim**: one conditional `UPDATE` to `executing`, recording the `strategy_execution_id`, the start time and the limits. It requires that no execution identifier was ever recorded, so a request is claimed once in its life, even if someone sets its status back. It also requires that the repository is still enabled and that [nothing else is using the workspace](#workspace-ownership).
4. **The strategy.**
5. **Whether its work is accounted for**, read from what was recorded rather than from what the strategy says.
6. **The result**: one conditional `UPDATE` requiring that execution identifier and `executing`. A stale attempt cannot reach another's result, and a terminal outcome is never replaced.

Steps 1 to 3 raise `StrategyExecutionRefused` when they refuse, and change nothing. An exception escaping from the strategy is reported to the application log in full and recorded as `failed` with only its type. If the request moved while the strategy ran, or the write failed, `StrategyResultNotRecorded` carries the result, the log keeps it and nothing is overwritten.

Call it outside a database transaction; an uncommitted claim protects nothing.

**A process killed while the strategy runs leaves the request `executing`**, with a start time and no result. Nothing expires, reclaims or retries it, because nobody knows what the engineering work did, and the workspace stays owned. See [Interrupted strategy execution](#interrupted-strategy-execution).

The workspace, its branch and every invocation record are left alone whatever the outcome.

### Limits

Set by the administrator in `config/factory.php`, under `strategy`. Nobody submitting a request has a say in them.

| Limit | Default | Variable |
| --- | --- | --- |
| `maximum_duration`, seconds | `14400` | `FACTORY_STRATEGY_MAXIMUM_DURATION` |
| `maximum_invocations` | `10` | `FACTORY_STRATEGY_MAXIMUM_INVOCATIONS` |
| `expenditure_threshold`, estimated USD | `10.00` | `FACTORY_STRATEGY_EXPENDITURE_THRESHOLD` |

**The defaults are provisional**: they were chosen to stop something that has gone wrong, not measured. `strategy.overrides` gives one strategy limits of its own, by identifier. A missing, misspelt or non-positive limit refuses the execution before the claim (`invalid_constraints`), and `factory:doctor` reports it. The effective limits are recorded in `strategy_constraints`; changing the configuration does not change an execution that has begun.

Every invocation is checked before its record exists. A refusal raises `StrategyConstraintReached`, whose `reason` is one of:

| Reason | Meaning |
| --- | --- |
| `execution_allowance_exhausted` | Too little time is left to prepare an invocation, do some work and stop it properly. |
| `invocation_limit_reached` | Every admitted invocation counts, including failed and interrupted ones. Administrative ones do not. |
| `expenditure_threshold_reached` | The estimate so far is at or above the threshold. |
| `expenditure_not_established` | What was spent so far is not wholly known. Unknown is not zero. |
| `engineering_unresolved` | An earlier invocation of this execution is not accounted for. |

A strategy that lets it escape is recorded `unsuccessful` with that reason. One that had already satisfied its objective may catch it and return `completed`.

What each limit does, and does not do:

| | Nature |
| --- | --- |
| Invocations | **Enforced**, in the transaction that opens the record. |
| Duration | **Cooperative.** It decides what may begin, and shortens the runtime's deadline to what is left after keeping back time for interruption, evidence and shutdown. PHP that is running is not stopped, and a shutdown is never cut short, so an execution can outlast it; `duration_exceeded` records that. The reserve is the sum of the configured ceilings of those steps and not a guarantee. |
| Expenditure | **An estimate, checked between invocations.** Not a cap: the first invocation always begins, and one that is running is not stopped. Calculated from the prices recorded with each invocation, so it is not what a provider bills. |

**A continued session ends up as the last invocation.** Its usage outside model steps cannot be told apart from its history, so its estimate is always incomplete, and nothing is admitted after an incomplete estimate. The same happens when events were lost or a model has no declared price. A strategy that needs several invocations should use a new session for each, or keep the continuation for last.

`strategy_resources` records what was used: the invocations, the estimated and the runtime-reported cost with their completeness, any known amount over the threshold, every refusal, and what was unresolved. Neither column is served over the API.

### Workspace ownership

A strategy owns its workspace from the claim until its outcome is recorded, **between its invocations as well as during them**. The `executing` request is the ownership record; there is no other.

- It cannot begin while the workspace has an unresolved invocation, a hold, a server not confirmed stopped, or something working in it (`workspace_not_free`).
- While it runs, administrative invocations, installation, configuration, starting or stopping a server, releasing the environment and deleting the workspace are refused. So is a strategy that calls `EngineeringOperation` itself instead of its execution.
- Recording the outcome of an abandoned invocation and resolving a hold stay possible. Neither makes a strategy's work certain.
- A dead process does not release it.

Each check is made where the claim cannot happen at the same time: under the workspace's lock, or in the transaction that opens an invocation. The file locks work on one host, like the rest of the Factory. This is a rule inside the application and not a sandbox: code that uses Docker directly is not stopped by it.

### Uncertain work

When the strategy ends, however it ends, the execution is recorded `interrupted` with `engineering_unresolved` if any of its invocations is unresolved, was abandoned, may have been submitted or may still be running, if a server was not confirmed stopped, if a publishing credential is unaccounted for, or if the workspace is held. What the strategy returned is kept, and its own conclusion becomes a limitation. An invocation that failed or was interrupted and was seen to stop is not uncertain.

Nothing is cleared, retried or recovered. Every invocation the execution made is in its result, whether or not the strategy named it.

### What a strategy is not given

- **Permission to spend.** Every provider an invocation could use has to be [authorised](#authorising-a-real-provider) or simulated, or the invocation is refused.
- **Permission to publish.** That is given to one invocation at a time. Neither the queue, nor the choice of strategy, nor anything in a request gives it; `ImplementFeature` gives it to its last invocation in the [mode](#implementfeature) that asks for it.
- **An earlier end.** Disabling a repository refuses an execution that has not begun and does not stop one that has.

### Strategy result

The outcome is a statement about the **objective**, and is independent of how any invocation ended. A review that recommends against merging has completed; an investigation whose every invocation succeeded can still be unsuccessful.

| Outcome | Meaning |
| --- | --- |
| `completed` | The objective was established as satisfied and the required deliverables exist. Refused without acceptance evidence. |
| `unsuccessful` | The strategy concluded without satisfying the objective. |
| `failed` | An operational failure prevented it from concluding. |
| `interrupted` | It was interrupted, or what it did is uncertain. |

| Field | Served over the API | Meaning |
| --- | --- | --- |
| `outcome` | yes | One of the four above. |
| `summary` | yes | What happened, for a human. |
| `termination_reason` | yes | Why it stopped where it did. |
| `acceptance_evidence` | yes | What the judgement rests on. Any JSON. |
| `deliverables` | yes | What was produced, or where it is: a branch and commit, or a report's text. Any JSON. |
| `limitations` | yes | What the work does not cover. |
| `unresolved_requirements` | yes | What was asked for and not achieved. |
| `engineering_invocation_ids` | no | Every invocation recorded for the execution, and any other the strategy named. |
| `diagnostics` | no | What is kept for an administrator and for later work on the same candidate. Text a model wrote belongs here and nowhere else. |

Evidence and deliverables have no common schema, and the whitelist works on fields: it cannot tell that a strategy wrote a host path into its own summary. Keeping those out is the strategy's obligation.

### What an agent concluded

An invocation that completed says that the runtime finished, and nothing about the objective. A strategy that needs to know what the agent made of it asks for a report in the prompt and passes `conclude: true`. `$outcome->conclusion` then has either the JSON object the agent reported, or the reason there is none.

`ConclusionRetrieval` reads it between the recovery of persisted evidence and the shutdown, with one request to the server that is still there. No model is asked to interpret anything.

- **Whose it is.** The final model step of the invocation's own root session, as the evidence recovery attributed it: after this invocation's submission, in a session read in full that nobody submitted to afterwards, ended by the model itself and by the selected agent. Anything else is `conclusion_not_attributable`.
- **What it is.** Exactly one JSON object between `<factory-conclusion>` and `</factory-conclusion>`, of at most 32 KiB. None, two, broken or oversized ones are `conclusion_missing`, `conclusion_ambiguous`, `conclusion_malformed` and `conclusion_too_large`. One that quotes a credential the server was given is `conclusion_withheld`.
- **What is kept.** Only that object, in the caller's hands. The rest of the message is dropped, and neither the invocation record nor the evidence has any of it.

It changes nothing about how the invocation is judged, recorded or accounted for. An execution that failed or was interrupted is not asked. A conclusion is a **claim**; the strategy validates its structure and decides what it is worth.

## ImplementFeature

`App\Execution\ImplementFeature` implements one requested change, has it reviewed, and delivers what was accepted if the administrator asks for that. What it accepts is **one commit**, and what it delivers is that commit or nothing.

**It is disabled by default.** The administrator chooses what it does:

| `FACTORY_IMPLEMENT_FEATURE_MODE` | What happens | `completed` means |
| --- | --- | --- |
| `disabled` (default) | Requests are qualified and prepared, and stop there | — |
| `local` | An accepted commit in the Factory's workspace. Nothing is published | The commit was accepted |
| `pull_request` | The accepted commit is published as a pull request | The commit was accepted **and** GitHub was seen to hold it in an open pull request |

The mode is the only thing that authorises publishing. A request, its qualification, the repository's registration and the providers that may be paid have no part in it. Any other value refuses the execution before anything is prepared, and the request stays `qualified`. Enabling a mode executes what is prepared from then on. Requests that were already `prepared` are not picked up.

### The workflow

1. **Inspect the checkout.** It has to be at the commit and branch it was prepared on.
2. **Engineering**: explore, plan, implement, test, review, commit locally, and report.
3. **Inspect what is there**, whatever the report says.
4. **Review.** The reviewer gets the original request and the two commits, and is not told what the engineer reported.
5. **Inspect again**, and decide.
6. **Correct**, if the review requires changes, names something to act on and the allowance permits it. Then steps 3 to 5 again, for the whole change.
7. **Deliver**, in the `pull_request` mode: inspect once more, publish, inspect again, and compare what GitHub holds with what was accepted.

Every invocation has a new session. Only the one in step 7 may publish, and no container holds the repository credential before it.

| Path | `local` | `pull_request` |
| --- | --- | --- |
| Accepted at the first review | 2 invocations | 3 |
| Each correction | 2 more | 2 more |
| The most, with the default allowance | 4 | 5 |

The instructions are in `resources/strategies/implement-feature`. The request goes into them verbatim and its context as JSON; no model rewrites either.

| Setting | Default |
| --- | --- |
| `FACTORY_IMPLEMENT_FEATURE_MAXIMUM_CORRECTIONS` | `1`. `0` disables correction |
| `FACTORY_IMPLEMENT_FEATURE_AGENT`, `FACTORY_IMPLEMENT_FEATURE_MODEL` | `factory-primary`, with its own model. Also corrects and delivers |
| `FACTORY_IMPLEMENT_FEATURE_REVIEW_AGENT`, `FACTORY_IMPLEMENT_FEATURE_REVIEW_MODEL` | `factory-primary`, with its own model |

Both have to be **primary** agents of the OpenCode configuration. `factory-reviewer` is a subagent and cannot be selected. The [limits](#limits) hold for the whole execution, and `factory:doctor` checks that they allow the mode at least its ordinary path.

### Correction

Only a usable review that says `changes_required` and has a blocking finding or an unresolved requirement is corrected. An inconclusive or malformed review, a failed or uncertain invocation and a candidate that changed end the execution as they always did.

The engineer is given the original request, the source and candidate commits, the reviewer's objections and the previous engineer's report. Minor findings are left out. It commits on top of the candidate.

The next reviewer judges the whole change from the source commit again. It is told what was found before, as something more to verify. An acceptance has to name the new commit; `reviews` in the result lists every verdict with the commit it was about.

### What acceptance takes

All of it, of the same revision:

| Established by | What |
| --- | --- |
| The runtime and the invocation record | Both invocations completed, were recorded and their servers were confirmed stopped. The review had a session of its own. |
| Git | The working branch is checked out, its commit descends from the source commit and changes at least one file, nothing is uncommitted that was not there before the work, and **nothing changed during the review**. |
| The engineer's report | The objective was achieved and no check failed. |
| The reviewer's report | It names this commit, gives evidence, says `accepted`, and has no blocking finding, failed check or unresolved requirement beside it. |
| Either report, with the runtime | At least one check passed, in an invocation where the runtime recorded a shell command exiting zero. |

The result keeps these apart as `observed`, `reported_by_engineer` and `reported_by_reviewer`. Callers get verdicts, counts and commits, in the Factory's own words. Findings, summaries and limitations as the agents wrote them are in `diagnostics`, which the API does not serve.

### What delivery takes

Publishing uses the [publishing capability](#publishing-capabilities--opencode-2) as it is, including who pushes, how the credential travels and how GitHub is asked afterwards. The agent is given the commits and the branch, and not the request or the findings; it describes the change from the diff.

An invocation that succeeded and a publication that was `verified` are not enough, because the second only says that something changed. All of this has to hold:

- the invocation completed, was recorded, its server was confirmed stopped and the credential is accounted for;
- the checkout is exactly as it was accepted;
- the repository and the branch are the ones that were authorised, and the branch is at the accepted commit;
- there is a pull request from it that is open, at the accepted commit, and to the authorised base.

`acceptance_evidence.delivery` says how that went, separately from the acceptance:

| `outcome` | Meaning |
| --- | --- |
| `not_required` | The mode does not publish. |
| `not_attempted` | Nothing was accepted, or something prevented the publishing invocation from beginning. |
| `delivered` | All of the above. |
| `not_delivered` | It is known not to be delivered. `remote_state` is `incomplete`, `incorrect`, or `as_accepted` when something other than GitHub was wrong, and `problems` names what was. |
| `not_established` | GitHub could not be asked, or it is uncertain what the publishing invocation did. |

**What was accepted stays accepted.** When delivery fails, the candidate is still offered with `accepted: true`, and the objective is not completed. Its `published` is `null` when nobody knows. Nothing is retried, and no branch or pull request is deleted, closed or reverted: what is there is evidence.

**This detects an incorrect delivery and does not prevent one.** An agent with the credential can attempt whatever the PAT and the repository's rules allow; see [what the policies do](#what-the-policies-do-and-what-they-do-not).

### How else it ends

| Outcome | `termination_reason` |
| --- | --- |
| `unsuccessful`, without an acceptance | `candidate_not_valid`, `candidate_not_corrected`, `objective_not_achieved`, `verification_failed`, `review_requires_changes`, `correction_limit_reached`, `correction_too_large`, `review_inconclusive`, `review_conclusion_not_usable`, `verification_not_established`, `candidate_changed_during_review`, `…_conclusion_unavailable`, `…_deadline_reached`, or the [limit](#limits) that was reached |
| `unsuccessful`, with one | `candidate_changed_before_delivery`, `candidate_changed_during_delivery`, `delivery_incomplete`, `delivery_incorrect`, `delivery_deadline_reached`, or the [limit](#limits) that was reached |
| `failed` | `request_too_large`, `workspace_not_as_prepared`, `candidate_not_inspected`, `review_not_independent`, `delivery_not_verified`, `…_not_begun`, `…_invocation_failed`, and `…_conclusion_unavailable` when the runtime did not answer for it |
| `interrupted` | `engineering_unresolved` |

`…` is `engineering`, `correction`, `review` or, except for a conclusion, `delivery`. The checkout, its commits and everything established up to then are kept in every case.

### What it does not establish

- **That the change is correct.** The verdict is an AI reviewer's judgement.
- **Which command supports which check.** That some command exited zero is observed. That it was the test suite is the agent's word; the Factory does not run the suite again.
- **That nobody cheated.** Git is asked inside the container, because a checkout an agent could configure can make Git run commands, and on the host they would run as the Factory. An agent that set out to falsify Git's answers there could. Telling the reviewer not to change anything is an instruction, and the last inspection is what detects that it did. Neither is a sandbox.
- **What is in files preparation left uncommitted, or that Git ignores.** The first are compared by name, the second not at all.
- **What GitHub holds later, or elsewhere.** It is asked once, about this branch, and answers with one pull request: the newest that is open. A second one from the same branch, or one opened in another repository, is not noticed.
- **What a pull request says.** Its title and body are the agent's and are not checked.
- **A request above `FACTORY_OPENCODE_MAX_PROMPT_BYTES`** (64 KiB with the instructions) is refused rather than shortened, although intake accepts far larger ones. Findings that do not fit end the execution as `correction_too_large`.
- A Factory process that dies loses a conclusion that was not yet recorded. The commit, the invocation and its evidence remain.

### Before live acceptance

`ImplementFeature` has not been run with a paid provider or against GitHub. Before it is:

1. Authorise the run, and its [providers](#authorising-a-real-provider), explicitly.
2. Register a disposable repository whose Dev Container has Git, its HTTPS transport, the development user's toolchain and, for `pull_request`, `gh`.
3. Scope its PAT to that one repository and protect its default branch.
4. Set an expenditure threshold for the run. A model without a declared price makes the cost unknown, and nothing is admitted after the first invocation then.
5. Run the `local` mode first, then `pull_request`, and read `factory:doctor` after each change of mode. Restart the workers so that they see it.

## Implementation scope

The first milestone is to demonstrate Request Qualification end to end in Laravel using a small, explicitly implemented subset of the operation catalogue.

**Done — request intake and persistence:**

- Receive a request and its context through an HTTP endpoint and a queued job, both persisting through the same logic.
- Reject malformed transport envelopes without recording or qualifying them.
- Record every valid submission in `received`, preserving the original content verbatim.
- Deduplicate identified submissions and detect conflicting payloads without overwriting prior data.
- Record queued submissions at most once, whatever the queue's redelivery does.
- Accept substantial context — up to a configurable 1 MiB envelope — and store it unchanged.
- Report a submitted request's current status and qualification outcome over a read-only endpoint.
- Verify the above with automated tests (`php artisan test`).

**Done — AI-assisted qualification:**

- Define the supported strategies mechanically and supply them to the qualification agent.
- Classify a persisted request with a stateless Laravel AI agent using structured output.
- Validate the selected strategy, and the decision as a whole, in application code.
- Record `qualified`, `denied` or `failed` against the existing request, leaving the payload untouched.
- Separate semantic denial from technical failure, with bounded retries for the latter.
- Record only a safe failure summary against a failed request, and serve only that to callers.
- Protect against duplicate delivery, concurrent attempts and interrupted qualification.
- Verify all of the above with automated tests that make no live AI calls.

**Done — pipeline and execution handoff:**

- Schedule qualification automatically for every newly recorded request, from both entry points, through the one shared intake path.
- Commit the request and its qualification job as a single database transaction, with no dispatch-after-commit and no outbox.
- Commit an accepted decision, its strategy, its result and the execution job as a single database transaction.
- Refuse, loudly and before writing anything, a queue configuration that cannot provide that guarantee.
- Hand accepted work to an execution entry point that validates eligibility from the persisted request.
- Keep denied, failed, stale-claimed and duplicate work out of execution entirely.
- Expose `execution_received_at` over the read-only status endpoint.
- Verify both handovers against the actual database queue and actual transaction boundaries.

**Done — Factory host diagnostics:**

- Diagnose the required host tools — Git, the GitHub CLI, Docker, Docker Compose and the Dev Container CLI — by running them, not by looking for files.
- Diagnose operational access: a reachable Docker daemon, an invocable Compose plugin and Dev Container CLI.
- Separate "not installed" from "installed but unusable", "unauthenticated", "not permitted" and "timed out".
- Report a configurable workspace root's existence, type, writability and free space, without creating or repairing it.
- Check the existing application's database connectivity, queue configuration, timeout ordering and AI provider configuration, without touching queue storage or calling a provider.
- Bound every external command, run every check even after one fails, and exit non-zero when a mandatory check fails.
- Never print raw command output: only a matched version number reaches the terminal.
- Verify all of the above with automated tests that require none of the tools to be installed.

**Done — repository registry and credentials:**

- Register a GitHub repository with `php artisan factory:repository:add owner/repository`, interactively supplying its own GitHub PAT.
- Retrieve authoritative metadata — GitHub ID, canonical name, HTTPS clone URL, default branch — with the supplied token, and persist nothing until it validates.
- Store the token encrypted at rest, excluded from serialisation, API responses, queue messages, logs and terminal output.
- Keep every newly registered repository disabled until repository verification exists.
- Make repeat registration inert: the same GitHub ID keeps its internal ID, credential, state and metadata, and a metadata difference is reported, not synchronised.
- Replace a credential with `php artisan factory:repository:credentials <id>`, keeping the existing one unless the replacement validates against the same GitHub repository.
- List the registry with `php artisan factory:repository:list`, entirely from persisted data and without disclosing anything about a credential.
- Authenticate every GitHub subprocess with the one repository's token, through its own environment, with no global CLI session involved.
- Verify all of the above with automated tests that make no live GitHub calls.

**Done — workspace source acquisition:**

- Acquire a registered repository's source into an isolated workspace with `php artisan factory:workspace:checkout <id> [--ref=]`, through the same service onboarding and execution will use.
- Confirm the repository's current GitHub identity against its registration before any credential is used to clone, and refuse a renamed, transferred or replaced repository rather than resynchronising it.
- Require the registered clone URL to be the canonical, credential-free HTTPS GitHub URL for that repository, and refuse every other host, protocol, credential, query string and path.
- Allocate a private `0700` workspace under the sysadmin-provisioned root, named after a generated ULID, never reusing or overwriting an existing directory and never creating or repairing the root.
- Clone with the repository's own PAT supplied to that one subprocess's environment through the GitHub CLI as an invocation-scoped Git credential helper, with global and system Git configuration disabled and redirects refused.
- Resolve a branch, tag or full commit ID — or the registered default branch — to an exact commit, rejecting unknown and genuinely ambiguous references instead of falling back.
- Create and check out a unique `factory/{workspace-id}` working branch at that commit, then verify HEAD, the branch, a clean working directory and a credential-free origin before returning anything.
- Distinguish every failure mode, preserve failed workspaces for inspection, report where they are, and never return a `Workspace` for a preparation that failed.
- Verify all of the above with automated tests that make no live GitHub calls, using real local Git repositories for reference resolution, branch creation and checkout behaviour.

**Done — workspace development environments:**

- Provision the development environment a repository declares, with `php artisan factory:workspace:prepare <id> [--ref=]`, through the same Workspace Manager operation onboarding and execution will use.
- Require, read and containment-check the repository's own `.devcontainer/devcontainer.json`, accepting the specification's JSON-with-comments dialect by never parsing the file in the Factory.
- Interpret the definition with `devcontainer read-configuration` and refuse one outside the Development Environment Contract — a host `initializeCommand`, a privileged container, added capabilities, an unconfined profile, the Docker socket, a bind mount from outside the checkout, a published host port — before anything is built.
- Provision with `devcontainer up` against the repository checkout, without forcing a rebuild, replacing a container or skipping a lifecycle hook, so the repository's own mandatory preparation completes before the environment is reported ready.
- Validate the CLI's machine-readable outcome, then confirm the container with Docker — its identity labels, that it is running, and its actual host configuration, which is the only way to see what an image's metadata or a Compose file asked for.
- Verify readiness inside the container with technology-independent checks: commands run, Git recognises the checkout, the development user can write to it, the Factory working branch is checked out and HEAD is still the acquired commit — without requiring a clean working directory, a successful build or a passing test suite.
- Execute development commands with `devcontainer exec` as argument arrays, preserving standard output, standard error and the exit code, and treating a non-zero exit code as an engineering result rather than an infrastructure failure.
- Keep every Factory credential out of the environment by reducing each subprocess to an allow-listed host environment, rather than by declining to pass a token.
- Identify every environment by workspace, including a forced per-workspace Docker Compose project name, so simultaneous independent workspaces cannot share a container, a project, a network or a port.
- Release an environment with `php artisan factory:workspace:release <workspace-id>`, removing only resources whose ownership is proven, preserving and reporting everything else, running no global Docker cleanup, and never touching the source checkout, its branch, its generated files or the workspace directory.
- Distinguish every failure mode, preserve failed environments and their sanitised on-disk diagnostics for inspection, and never rebuild, retry or repair anything automatically.
- Verify all of the above with automated tests that require no Docker, no Dev Container CLI, no GitHub access and no AI provider, and confirm it against real containers using the Factory's own repository.

**Done — repository verification and onboarding:**

- Verify a registered repository with `php artisan factory:repository:verify <id> [--enable]`, performing every external operation the Factory really needs rather than inferring any of them.
- Acquire the registered default branch, and resolve and retain the exact source commit, through the existing Workspace Manager.
- Publish the workspace's own unique `factory/{workspace-id}` branch to the remote with the repository's stored PAT — an explicit refspec to the registered clone URL, a conditional ref update that refuses to overwrite an existing remote branch, and a machine-readable push result that must report this exact ref as newly created, so a branch that already exists at the identical commit is never mistaken for the Factory's — with no commit created and no file modified, and every authenticated operation finished before any repository-owned lifecycle script runs.
- Read the remote back, require it to hold the exact commit published, then delete the branch conditionally on it still pointing there, and confirm its removal.
- Report an ambiguous remote outcome with the branch and expected commit for manual investigation, retrying nothing and never deleting a branch the Factory cannot prove it published.
- Verify read access to pull requests with the existing GitHub integration, treating an empty collection as success, and never creating, updating, closing or merging one.
- Provision the repository's own development environment and complete the existing readiness checks, reusing the Dev Container contract, provisioning and readiness logic unchanged.
- Release the environment and remove the temporary verification workspace, refusing to record success while any resource remains, and running no global Docker cleanup.
- Record `verified_at` and `verified_commit` only after every mandatory operation including cleanup, only if the registration revision has not moved meanwhile — which every administrative write, including a disabling that changes no column, increments inside its own conditional update — and never overwrite a previous success with a failure.
- Enable a repository only with `--enable`, only after the current verification succeeded, and never on historical evidence; `php artisan factory:repository:disable <id>` withdraws it while keeping its identity, credential and verification history.
- Distinguish all ten failure stages, preserve failed workspaces, containers and diagnostics for inspection, never disable an enabled repository on failure, and sanitise every message.
- Extend `php artisan factory:repository:list` with the enabled state, the last successful verification and the verified commit, entirely from persisted data.
- Verify all of the above with automated tests that need no live GitHub credentials, no Docker and no AI provider, performing the real pushes, ref leases and branch deletions against a local fixture remote.

**Done — Factory Request targeting:**

- Extend the one shared intake envelope with a required `repository_id` and an optional `ref`, accepted identically by the HTTP endpoint and the queued job.
- Admit a new request only against a registered, enabled, previously verified repository that has a stored credential — mechanically, from persisted registry data, with no GitHub call, no clone, no credential decryption, no environment provisioning and no AI.
- Settle one effective Git reference at admission — the submitted one, or the repository's registered default branch as it stood then — and persist it, so a later default-branch change retargets nothing.
- Reuse the Workspace Manager's own reference syntax rather than maintaining a second rule, and refuse an invalid explicit reference instead of silently substituting the default branch.
- Record `repository_id` and `target_ref` immutably alongside the immutable original submission, which keeps the repository ID and reference exactly as the caller sent them.
- Extend the canonical content hash with the submitted target, so a reused submission ID against another repository or reference is a conflict — while a changed default branch is not.
- Recognise duplicate submissions before admission, so a repeat of a recorded request is returned even after its repository has been disabled.
- Reject unavailable targets deterministically: `422` with a machine-readable reason over HTTP, a permanent job failure on the queue, no request recorded and no qualification scheduled.
- Recheck the target with inexpensive database reads before qualification calls a provider, recording a sanitised operational failure — never a semantic denial, never retried — when it has become unavailable.
- Tell the qualification agent the authoritative target as non-sensitive context, while supplying no credential, no key and no unnecessary repository metadata, and leaving the response schema and strategy catalogue unchanged.
- Report `repository_id` and `target_ref` over the read-only status endpoint, from the persisted request, without exposing anything else about the repository.
- Preserve requests recorded before targeting became mandatory: null targeting fields, untouched payloads and decisions, not executable, and never automatically migrated, requalified or rescheduled.
- Verify all of the above with automated tests that need no live GitHub access, no Docker and no paid AI services.

**Done — pipeline integration and workspace preparation:**

- Extend the lifecycle with `preparing` and `prepared`, owned by execution, while preserving `denied` and `failed` and keeping every execution state out of qualification's claim guard.
- Associate a request with exactly one workspace through six nullable columns on the request itself — a unique workspace ULID, its resolved host path, the acquired commit, non-sensitive environment metadata, a preparation timestamp and a structured operational failure — with no workspace entity, execution entity or execution history table.
- Extend the existing `ExecuteFactoryRequest` job rather than adding a parallel entry point, keeping the request ID as its only authoritative input and accepting no strategy, credential, reference or instruction through the message.
- Claim the request atomically with one conditional `UPDATE` that requires it to be `qualified`, unclaimed and workspace-less, moves it to `preparing`, records the receipt and reserves the workspace identifier — before any external operation.
- Guard every later preparation write by that same identifier and the expected status, so a stale delivery cannot overwrite a prepared request or reach another request's state, and hold no transaction open across a clone or a container build.
- Refuse unavailable repositories from persisted registry facts alone — association, enabled, verified, credentialled, valid effective reference — with no GitHub call, no comprehensive re-verification and no AI, and never make a historical untargeted request executable.
- Extend the Workspace Manager's allocation and checkout to accept an explicitly reserved, ULID-validated workspace identifier, while administrative checkout and prepare keep generating their own, and never reuse, repair or overwrite an existing workspace directory.
- Acquire the persisted repository at the persisted effective reference — never the repository's current default branch — through the existing Workspace Manager, persisting the resolved location before the workspace exists and the exact source commit before provisioning begins.
- Provision through the repository's own Dev Container definition with the existing contract checks and readiness verification, then record the environment and transition `preparing → prepared` under the same ownership guard, leaving the environment running.
- Reconstruct the existing `Workspace` and `PreparedWorkspace` objects from the persisted request alone, in a different process, without re-reading the registry, allocating anything or reprovisioning a missing container.
- Record sanitised operational failures — phase, type, explanation, timestamp, plus container identity and diagnostics path for operators only — separately from `qualification_result`, never clearing the accepted decision or the selected strategy.
- Give execution one attempt, its own `execution` queue, an explicit job timeout, and no automatic retry, reclaim, redispatch, expiry, rebuild or cleanup of any kind; preserve interrupted preparations and their resources for manual intervention.
- Extend the read-only status endpoint with the workspace identifier, source commit, working branch, claim and preparation timestamps and a whitelisted failure summary, exposing no host path, container configuration, raw environment metadata, credential or subprocess diagnostics, and triggering nothing by being read.
- Check the extended timeout chain in `php artisan factory:doctor` without provisioning a workspace or consuming a queue job.
- Verify all of the above with automated tests that need no live GitHub access, no Docker and no paid AI services.

**Done — OpenCode 2 runtime distribution:**

- Distribute the engineering runtime as one exact pinned release — v2.7.0 — approved by version *and* by the SHA-256 of every artifact it may be obtained as, from administrator-controlled configuration only, with no `latest` selector, no version range, no resolution service call and no automatic update.
- Accept no version, URL, digest or installation path from a Factory Request, a repository checkout, a repository-owned Dev Container definition or a command argument, and never install through the unscoped `opencode-ai` npm package, which is OpenCode 1.
- Select the distribution artifact from the *target container's* own operating system, architecture, C library and CPU features — ARM64 and x86-64, glibc and musl, the baseline x86-64 build when AVX2 is absent — never from the Factory host's, and refuse an unsupported platform, an x86-64 CPU without SSE4.2 and POPCNT, or a musl environment without `libstdc++` as a clear operational failure rather than a fallback.
- Obtain each artifact from the approved official release location only, under a bounded timeout, verify it against the approved archive digest, discard a mismatch without retrying, and never publish anything incomplete into the cache.
- Extract exactly one expected executable by parsing the archive's headers directly, refusing absolute paths, traversal, directory prefixes, symbolic and hard links, device nodes, FIFOs, GNU long-name extensions, pax headers, extra members and unexpected names, and never executing a downloaded installation script.
- Keep one Factory-owned host cache outside every checkout and workspace, organised by release and distribution target, with a manifest recording the archive digest and the *separate* executable digest, reused across workspaces, re-verified rather than trusted, coordinated by one lock file, and never deleted automatically.
- Install into an existing `PreparedWorkspace` only, addressed through the Factory's own persisted workspace identity, with the container re-confirmed as running and as this workspace's before anything is transferred, and never create, rebuild or reprovision an environment that is gone.
- Place the verified executable at `/opt/factory/bin/opencode` with `docker cp` straight into a root-owned Factory directory that privileged installation refuses to follow a symlink into, give it to `root:root` mode `0755` with narrowly scoped root execution, and re-verify its digest inside the container.
- Run it as the existing development user with automatic updates disabled by name rather than by argument, require the approved version, and assert that no OpenCode daemon, server or background service is left running — the CLI's documented default is to start one.
- Record a workspace-local installation manifest — workspace, container, version, target, executable digest, development user — outside the repository checkout, with no runtime installation entity, and treat it as a record rather than as evidence: what the container holds is established every time.
- Make repeated installation safe and idempotent, pin each workspace to the version it was installed with so that approving a newer release never upgrades it implicitly, and report an inconsistent, corrupted, unrecorded or concurrently installing runtime without repairing, overwriting or retrying anything.
- Provide `factory:opencode:fetch`, `factory:opencode:install` and `factory:opencode:inspect`, the last strictly read-only — no download, no installation, no repair, no server, no AI — and none of them accepting a credential, URL, digest, version or host path.
- Check the approved release, its artifact integrity metadata, its distribution sources and the cache location in `php artisan factory:doctor` without downloading or installing anything, and never let an uninstalled optional runtime fail a host's diagnostics.
- Change no repository source, dependency, Dev Container definition, startup script or Git configuration, make installation no part of onboarding or preparation, and leave a Factory Request's status, qualification result and preparation record untouched whatever happens.
- Verify all of the above with automated tests that need no network access, no Docker, no OpenCode binary and no paid AI services, using deterministic archive fixtures built header by header.

**Done — OpenCode 2 server process lifecycle:**

- Start one private OpenCode server per workspace with the native `opencode serve` mechanism, inside the existing prepared container, as the existing development user, with the repository checkout as its working directory, under the verified Factory-owned configuration and the authorised invocation environment.
- Bind container-local loopback only, draw the port at random from an administrator-controlled range after checking it free inside the container, publish no host port, require no port coordination between workspaces, and never start or register a global background OpenCode service.
- Verify the container identity, the installed runtime and the installed configuration — digests and all — before launching anything, and keep startup bounded and non-interactive throughout.
- Authenticate with the native `OPENCODE_SERVER_PASSWORD` mechanism, generating the password per invocation, moving that name from the cleared channel to the secret one rather than delivering it twice, and keeping it out of every argument list, ownership record, log, diagnostic and returned object.
- Establish durable, non-secret ownership *before* the launch — container, kernel boot, port and a random launch marker — then record the process id and its start time in clock ticks, so that a recycled process id is positive evidence the owned process is gone rather than an absence of evidence that it is there.
- Identify a server by four facts together — the pinned executable as `argv[0]`, the development user's uid, the recorded start time, and the launch marker in the process environment — and re-establish all four inside the container in the same command that signals it.
- Reuse `WorkspaceLock` so a server lifecycle cannot interleave with installation or configuration, allow only one Factory-owned server per workspace, and keep the lifecycle safe when the owning Factory process crashes and its filesystem lock is released — the ownership record refuses the next start, not the lock.
- Refuse a start over a running, interrupted, orphaned or uncertain claim, never round an unreadable process table down to "stopped", and never reclaim, adopt, restart or redispatch an orphan: there is no scanner, no scheduler and no automatic recovery.
- Verify startup with the minimum HTTP probe a lifecycle needs — `GET /api/info`, never `GET /api/model/default`, which discloses the resolved provider API key — made through the Factory's one authenticated transport rather than a second HTTP client of its own, rejecting authentication failures, startup failures and mismatched process identities.
- Report a *started* server and say plainly that it is not an engineering-ready one: provider resolution, the effective runtime configuration and model reachability are asserted nowhere in this milestone.
- Terminate the specific owned process inside the container with bounded graceful termination and forced termination of the verified process if necessary, positively establish its absence, sweep the container for anything else carrying the launch marker, and remove the ownership record only then — retaining it and reporting the uncertainty when termination cannot be confirmed.
- Preserve native session state, the data directory, the installed configuration, the executable and the container across every shutdown and restart, and signal nothing the Factory has not identified.
- Attempt bounded cleanup after an ordinary startup failure, retain enough to identify the process by hand when cleanup cannot be confirmed, detect interrupted lifecycles without recovering from them, and leave a Factory Request's status, qualification result and preparation record untouched whatever happens.
- Provide one minimal administrative command, `factory:opencode:server`, defaulting to reporting and accepting no port, password, container, host path, provider, model or credential.
- Verify all of the above with automated tests that need no Docker, no OpenCode binary and no paid AI services, against a simulated container process table, and exercise the real pinned executable in two real prepared containers with synthetic credentials only.

**Done — OpenCode 2 API transport:**

- Communicate with an already-running Factory-owned server through `docker exec` into the workspace's own container and container-local loopback, publishing no port, introducing no networking service, installing nothing and changing no repository Dev Container definition.
- Settle the HTTP client on evidence rather than preference: survey what prepared containers actually ship (one of four had `curl`; one had neither `curl`, `wget` nor `nc`), measure the pinned native `opencode api` client against a real server and against a controlled HTTP server that answers any status on demand, and report what it does and does not provide.
- Use that pinned executable as the Factory's **only** HTTP client — present by construction, digest-verified, version-pinned — always addressed with `--server`, which is what keeps a CLI invocation from registering the persistent background service that is its documented default.
- Support authenticated requests, every HTTP method the API uses, query parameters encoded by the transport, JSON request bodies delivered on standard input so they appear in no host argument list, response bodies, bounded request deadlines and sanitised transport errors.
- Report the exact status of every response outside 2xx, and report a successful one as *successful with no observed status* rather than as a fabricated 200, because the native client emits no code for 2xx at all and inventing one is how a transport starts lying quietly.
- Recognise authentication rejection structurally — a non-zero exit with no status line, against a server just proved running — rather than depending on upstream prose, whose accompanying stack trace differs between the glibc and musl builds of one release.
- Consolidate the startup HTTP probe onto the same transport, so the Factory has one authenticated client rather than two that can drift, and drop the curl-or-native fallback entirely.
- Retain the ephemeral server password in memory for the owning invocation only, inside a connection handle bound to one workspace, container, kernel boot, port, launch marker, process id and process start time — refusing serialisation in every form PHP offers, showing nothing in any diagnostic, and never recovering credentials or adopting an orphaned server.
- Refuse a stale connection handle for requests, for subscriptions and for `stop()`, so a handle left over from a replaced server can neither address nor terminate its successor.
- Correct the startup prerequisite validation race by verifying the installed runtime, the installed configuration and the invocation's credential selection *under* workspace coordination rather than before it.
- Consume native SSE incrementally, handling arbitrary chunk boundaries, heartbeats, cancellation, disconnection, idle timeouts and transport subprocess failures, and never yielding an incomplete frame.
- Terminate a stream's own transport subprocess inside the container on close — because killing a `docker exec` demonstrably does not stop what it started — identified by a marker variable distinct from the server lifecycle's, so a transport sweep cannot reach the server those streams were reading from, and without stopping the server, interrupting a session or implying that engineering work was cancelled.
- Log no request body, no response body and no event data by default, since the native configuration routes resolve the engineering provider API keys into their responses, and introduce no automatic HTTP retries of any kind.
- Provide one minimal administrative command, `factory:opencode:api`, which owns a whole invocation — start, address, stop — and accepts no port, password, container, host path, provider, credential or request header.
- Verify all of the above with automated tests that need no Docker and no OpenCode binary, against a fixture that answers in the real client's measured shape, and exercise the real pinned executable against two real prepared containers — one of them without `curl` — with synthetic credentials only.

**Done — OpenCode 2 runtime readiness:**

- Establish that a running Factory-owned server has resolved the configuration that was installed for it, using only native read-only OpenCode operations, and never treat a successful `GET /api/info` as engineering readiness — the study measured it answering at 44 ms while the Factory's own provider took 1.4–8.2 s to appear.
- Verify, against the running runtime, that it is still the launch's own process, that every required provider resolved at its configured endpoint, that every configured model and variant is available, that the default and small model selections are the configured ones, that every configured primary agent and subagent resolved on its configured model, that configuration isolation held, and that no unapproved provider, MCP server or connected integration is enabled.
- Distinguish temporary runtime initialisation from permanent configuration failure by evidence rather than by guesswork: absences are only findings once initialisation has demonstrably completed, those findings are confirmed on a second poll before they are reported, and a *presence* that cannot un-happen is reported immediately.
- Report one of five outcomes — initialising, engineering-ready, configuration mismatch, readiness timeout, runtime or transport failure — with one predicate that permits engineering work and four that refuse it; prevent engineering execution on any failure, permit verified shutdown through the existing lifecycle, and restart nothing.
- Let native OpenCode be the authority rather than extending the PHP configuration validator into a second implementation of it: the validated document supplies the intent, the running runtime supplies the result, and only the fields a readiness decision turns on are extracted from the answers.
- Carry no response body, body fragment or body digest anywhere, because the native configuration routes resolve the engineering provider API keys into theirs — confirmed again against the real runtime, in three separate routes.
- Verify the mandatory policies by their effects, since no native route reports an effective policy list, and verify configuration isolation directly from the configuration sources the runtime reports loading.
- Investigate and document what project configuration isolation actually costs: measured in a real container, `OPENCODE_DISABLE_PROJECT_CONFIG=1` disables a repository's own skills and commands, while a repository-supplied provider and policy-lift attempt failed even with it off, and `AGENTS.md` handling remains unobservable without a model call.
- Make no paid model call of any kind, and state plainly that resolved configuration proves neither live provider authentication nor model execution compatibility — the runtime resolves any model a configuration declares, including one that does not exist.
- Provide one minimal administrative command, `factory:opencode:ready`, which owns a whole invocation — start, verify, stop — and accepts no port, password, container, host path, provider, credential, endpoint or timeout.
- Verify all of the above with automated tests that need no Docker and no OpenCode binary, against a fixture answering in the real runtime's measured shapes, and exercise the real pinned executable in two real prepared containers — one Debian/glibc, one Alpine/musl without `curl` — with synthetic credentials only.

**Done — strategy execution foundation:**

- Define the contract an engineering strategy implements and the structured result it returns, resolve implementations explicitly, and claim, execute and record a strategy at most once per request; see [Strategy execution](#strategy-execution).
- Hold an execution to an administrator's limits on time, invocations and estimated cost, give it sole use of its workspace, and record it as interrupted when its engineering work is not accounted for.
- Verify it with test-only strategies, without AI, Docker or a network.

**Done — queued strategy execution:**

- Execute the strategy in the job that prepared its workspace, once, under timeouts that are checked before anything is claimed.
- Tell a strategy's outcome from a failed job, and leave interrupted work to an operator.
- Hold every engineering invocation to the providers the administrator authorised, subagents and default models included.
- Verify it with test-only strategies and with real worker processes that are killed, timed out and made to compete; no AI, Docker or network.

**Not implemented:** every engineering strategy. A qualified request acquires a complete development environment and stops there; nothing reads the source, writes a file, runs a development command, publishes a branch or opens a pull request on a request's behalf.

## What we are not building yet

The following are not current requirements:

- Generic workflow or rules engines.
- Dynamic operation registration and plugin frameworks.
- A general-purpose agent framework or multi-agent orchestration system.
- Message brokers, distributed workers or microservices.
- A dedicated strategy-selection framework.
- A GitHub SDK, a hand-rolled API client or a generic Git-provider abstraction. The repository registry shells out to the GitHub CLI for the one question it asks, and GitHub is the only supported provider.
- A workspace provider interface, a pluggable Git implementation or configurable command templates. The Workspace Manager runs Git, and Git is the only supported tool.
- A container runtime abstraction, a custom container orchestration framework, a Docker Compose orchestrator, a Kubernetes integration, a container pool or a custom environment definition format. The Factory runs the standard Dev Container CLI against Docker, and the Development Containers Specification is the only supported environment definition.
- A workspace entity, a workspace lifecycle state machine, an execution entity, an execution history table, a workspace repository, a resource discovery framework, workspace pooling, repository mirrors, shared checkouts, automatic workspace recovery, expiring execution claims, distributed locking or scheduled container cleanup. A workspace is a plain object plus six columns on the request that owns it, and releasing an environment is an explicit operator decision.
- A credential entity, a credential provider framework, an external secrets manager or custom cryptography. A credential is a column on a repository.
- A generic verification framework, a pluggable check registry, a verification history table, a repository health score or a repository status enum. Verification is a fixed sequence of the operations the Factory actually performs, and its result is two columns.
- Scheduled verification, repository health monitoring, automatic disabling, automatic credential renewal or repository metadata synchronisation. Re-verification is an administrator's decision; see [Verification is a point-in-time statement](#verification-is-a-point-in-time-statement).
- A generic package manager, runtime installer interface, engineering agent registry, multi-agent abstraction or alternative engineering runtime. The Factory distributes one pinned OpenCode 2 executable with two concrete services, and OpenCode 1 is not supported.
- A custom artifact repository, signing infrastructure, artifact database, distributed locking for artifact acquisition, automatic runtime upgrades, automatic installation repair or an artifact retention and cleanup policy. An artifact cache is a directory with a lock file, and approving a release, upgrading a workspace and deleting an artifact are all administrative decisions.
- A generic operating system compatibility database. Six Linux distribution targets are approved by name, and anything else is refused.
- A comprehensive API, administration dashboard or custom development platform.
- Automatic deployment of changes to the running Factory.
- A targeting entity, a repository selection abstraction, multi-repository requests, cross-repository coordination or repository auto-registration through intake. A Factory Request names one repository by ID, and that is a column and an ordinary relationship.
- Automatic recovery: scheduled recovery commands, periodic scans for expired claims, abandoned-workspace scanners, re-ingestion of abandoned requests, redispatch of failed work or automatic environment rebuilding. Recovery beyond Laravel's bounded retries is an explicit operator decision; see [Manual recovery](#manual-recovery) and [Interrupted preparation](#interrupted-preparation).
- Strategy-dependent workspace profiles, continuous monitoring of a repository's administrative state during preparation, or a second message broker, queue abstraction or scheduling system for execution. Every accepted request gets the same preparation, on Laravel's own queue.

These are deferred decisions, not permanent prohibitions. Add them only when a concrete requirement warrants the additional complexity. Any future self-improvement capability must distinguish proposing Factory code changes from authorising and activating those changes.

## Technology

- **Application:** Laravel / PHP
- **Target environment:** Ubuntu Linux VPS
- **Development ecosystem:** GitHub

- **AI:** Laravel AI SDK (`laravel/ai`), OpenAI by default

No deployment mechanism is mandated by this specification. The pipeline uses Laravel's own database queue and the default SQLite database. The database *driver* is load-bearing for internal handovers — they are committed with the request, which only a queue table on the same connection can do — while the particular database is not, and no external message broker is used or assumed. The AI provider is configuration: the SDK supplies the provider abstraction, so the application contains no provider interfaces, factories, HTTP clients or model-selection logic of its own.

### Local setup

These commands assume PHP, Composer and Node on the host. For a containerised
environment that needs none of them, see [Developing the Factory
itself](#developing-the-factory-itself).

```sh
composer setup                 # install, key, migrate, build
php artisan migrate            # if the database already exists
php artisan test               # full test suite
php artisan factory:doctor     # host readiness diagnostics
```

Two workers, in separate processes — execution has its own queue, and a
workspace preparation can hold a worker for the better part of an hour:

```sh
php artisan queue:work --queue=default      # intake and qualification
php artisan queue:work --queue=execution    # workspace preparation
```

Set `FACTORY_INTAKE_TOKEN` in `.env` before using the HTTP endpoint; without it the endpoint refuses every request. Set `FACTORY_QUALIFICATION_PROVIDER` and `FACTORY_QUALIFICATION_API_KEY` before qualifying anything; without it qualification fails the request as a configuration error.

A worker must be running, on every queue in use, or committed handovers are never consumed — see [Queues and workers](#queues-and-workers). The `execution` queue is the one most easily forgotten, because it is not the connection's default. `QUEUE_CONNECTION` must stay a `database` connection on the application's own database; intake refuses to accept work on any other backend.

Workspace preparation also needs the host tools `factory:doctor` reports on — Git, the GitHub CLI, Docker and the Dev Container CLI — and a writable `FACTORY_WORKSPACE_ROOT`, because the execution worker clones repositories and builds containers there.

Changing `FACTORY_EXECUTION_JOB_TIMEOUT` or `FACTORY_QUALIFICATION_JOB_TIMEOUT` means changing `DB_QUEUE_RETRY_AFTER` with it — see [Timeouts](#timeouts). Recovering interrupted or failed qualification and preparation is a manual operator step; see [Manual recovery](#manual-recovery) and [Interrupted preparation](#interrupted-preparation).

## Factory host readiness

The Factory runs work on a host: it will clone repositories, start dev
containers and talk to GitHub. `php artisan factory:doctor` reports whether the
host can do those things **as the identity that runs the Factory workers**.

It is a diagnostic and nothing else. It installs no software, repairs no
configuration, provisions no infrastructure and changes no application state.
No branch, commit or repository is touched; no image is built, pulled or run;
no queue storage is read, no job is submitted or consumed; and no AI provider
is called, so a run costs nothing.

### Required host tools

| Tool | Why |
| --- | --- |
| Git | Working with repository checkouts. |
| GitHub CLI (`gh`) | GitHub access without hand-rolled API clients. It must be installed and executable; it does **not** have to be logged in — see [Why global GitHub authentication is not required](#why-global-github-authentication-is-not-required). |
| Docker | Running work in containers. |
| Docker Compose | Multi-service dev container definitions. |
| Dev Container CLI (`devcontainer`) | Provisioning a repository's declared environment. |

Each must be executable by the Factory identity and on its `PATH`.

### Required initial sysadmin configuration

- Permission for the Factory user to use the Docker socket — on Linux, usually
  membership of the `docker` group. The Doctor never uses `sudo` and never
  escalates privileges; neither should the Factory.
- A provisioned workspace root (below).
- The application's own environment: a reachable database, `QUEUE_CONNECTION` on
  a `database` connection, and an AI provider key for qualification.

### Workspace root

`FACTORY_WORKSPACE_ROOT` sets the directory the Factory will keep working copies
under. It defaults to `storage/factory/workspaces`, which is inside the
application and outside the document root, so nothing under it is publicly
reachable. On a VPS a dedicated path such as `/var/lib/factory/workspaces`,
owned by the Factory user, is usually the better choice.

The sysadmin provisions it. The Doctor reports what it finds — missing, not a
directory, not writable — and never creates or repairs it, because a path the
Factory invented for itself is not the path the operator intended. Individual
workspaces are not allocated in this milestone.

### Running the Doctor

```sh
php artisan factory:doctor
```

Run it as the Factory worker identity, in the same environment the workers use:

```sh
sudo -u factory -H php artisan factory:doctor     # not: sudo php artisan factory:doctor
```

**A successful run under a privileged administrator account proves nothing
about the Factory process.** Group membership, `PATH`, Docker socket
permissions and the `.env` the workers read are all properties of an identity
and a session, not of the machine.

Every external command is bounded by `FACTORY_DOCTOR_TIMEOUT` (10 seconds by
default), so an unreachable daemon or a hung CLI becomes a failed check rather
than a run that never returns.

### Reading the result

Each check prints its name, `PASS` or `FAIL`, the version or status it found,
and — when it fails — one sentence saying what to do about it. Checks marked
`INFO` are measurements, not requirements: available disk space is reported
because an operator wants to know it, and never fails the run on its own.

A failing check does not stop the others, so one run gives the whole picture.

| Exit code | Meaning |
| --- | --- |
| `0` | Every mandatory check passed. |
| non-zero | At least one mandatory check failed. |

Nothing the Doctor prints is a credential. Raw command output is never echoed:
only a version number matched by a strict pattern reaches the terminal. Failure
explanations are derived from *how* a command failed — missing, non-zero, timed
out, permission denied — not from what it said, because tools print token hints
when they fail and diagnostic output is exactly what gets pasted into a ticket.

The Doctor does not read the repository registry. It never iterates registered
repositories, never decrypts a stored token and never makes a network call on a
repository's behalf: it diagnoses a host.

### What a successful run does not establish

- **That the Factory can work with a particular repository.** Host readiness is
  not repository compatibility: whether a repository is registered, whether its
  credential still works, whether it can be cloned, whether its dev container
  builds, and whether its test suite runs are questions for the registry,
  [workspace preparation](#workspace-development-environments) and verification,
  not for the Doctor.
- **That external services are available.** The AI provider check confirms that
  a provider is configured and has a key; it makes no API call, so it says
  nothing about whether the provider will answer. The Docker check does talk to
  its daemon, and is a point-in-time observation. GitHub is not contacted at
  all.
- **That the configuration is correct, only that it is consistent.** The queue
  and timeout checks assert the invariants this application documents, not that
  the values suit your load.
- **That capacity is sufficient.** No minimum disk space is established or
  enforced.

## Repository registry

The Factory works only on repositories an administrator has explicitly
registered. The registry holds, per repository, GitHub's own identity for it,
the metadata GitHub reported, and the credential to use for that repository and
no other.

Registration, credential replacement and listing are administrative operations,
and they are exposed through Artisan only. The HTTP intake API and the incoming
work queue cannot register a repository or touch a credential: an ordinary
Factory Request is work to be done, not an authorisation to grant.

### Registering a repository

```sh
php artisan factory:repository:add ironstarikov/factory
```

The command asks for the repository's GitHub personal access token at the
terminal, with no echo. **A token is never accepted as an argument or an
option**, where a shell history, a process list or a log would keep it.

It then asks GitHub, with that token, who the repository actually is, and
stores what GitHub answers:

| Field | Source |
| --- | --- |
| Internal ID | A ULID generated here. Opaque, stable, and what the other commands take. |
| GitHub ID | GitHub's numeric repository ID. The authoritative identity: it survives a rename or a transfer. |
| Name | GitHub's canonical `owner/repository`, not what was typed. |
| Clone URL | GitHub's canonical HTTPS URL. No credential is ever embedded in it. |
| Default branch | GitHub's default branch. |
| Credential | The supplied PAT, encrypted. |
| Enabled | Always `false` on registration. |

Nothing is written unless all of that validates. An invalid token, an
unreachable repository, a missing GitHub CLI, a timeout or a response the
Factory cannot parse each fail the command and leave no record behind, partial
or otherwise.

### Creating and configuring the GitHub PAT

Use a **fine-grained personal access token**, scoped to the one repository
(GitHub: *Settings → Developer settings → Personal access tokens → Fine-grained
tokens*). The recommended permissions are:

| Permission | Access | Why |
| --- | --- | --- |
| Metadata | Read | Identify the repository. Required for registration itself. |
| Contents | Read and write | Clone and fetch; create and push working branches. |
| Pull requests | Read and write | Read, create and update pull requests, and merge one when a workflow is authorised to. |

That is what the Factory is ultimately meant to do with a repository: read its
metadata, clone and fetch it, read branches and commits, create and push
working branches, and read, create, update and — when the relevant workflow
authorises it — merge pull requests. Particular future workflows may need more.

Merging is deliberately not restricted here. Whether a given pull request is
merged is a decision for the workflow that owns it and its authorisation rules,
subject to GitHub's own repository protections: branch protection, required
reviews, required checks, rulesets and organisational policy all continue to
apply, and a token cannot exceed what its grantor may do.

Registration itself only needs *Metadata: Read*. A token that can register is
therefore not necessarily a token that can work: establishing that is what
[repository verification](#repository-verification-and-onboarding) is for, and
it exercises every permission above except *Pull requests: Write*.

### Replacing credentials

Tokens expire, get rotated and get revoked. That is administration; the Factory
does not renew anything on its own.

```sh
php artisan factory:repository:credentials 01JF8Z4K3M7Q0X9V2T6B5N1C4D
```

The repository is identified by its **internal** ID — `factory:repository:list`
prints it. The replacement token is typed at the terminal, validated against
GitHub, and checked to be a token for *the same GitHub repository*; only then
does it replace the stored one.

If anything fails — an invalid token, an unreachable GitHub, or a perfectly
valid token that happens to be scoped to a different repository — **the
existing credential is kept**. Neither token is ever displayed. Nothing else
about the repository changes: replacing a credential is not a verification and
never enables, disables or re-synchronises anything.

In particular, an earlier successful verification says nothing about a
*replacement* credential. The old token cloned, pushed and read pull requests;
the new one has only been shown to read metadata for the same repository.
**Re-verify after replacing a credential** —
`php artisan factory:repository:verify <id>` — and the stored verification
record keeps describing the credential it was actually obtained with until you
do.

### Listing the registry

```sh
php artisan factory:repository:list
```

Prints the internal ID, canonical name, default branch, whether a credential is
configured, whether the repository is enabled, when it was registered, when it
last passed verification, and the commit it was verified at (abbreviated the
way Git abbreviates an object name; `factory:repository:verify` prints it in
full).

It reads persisted data and nothing else: no GitHub call, no credential
validation, not even a decryption, and **no implicit re-verification** — that
would cost a clone, a push and a container build to print a table. The
verification columns are history: what was true when the repository last
passed, not a statement about now. Nothing about a credential is printed —
not the token, not a prefix, not a fingerprint, not a length.

### Encrypted credential storage

Tokens are stored with Laravel's `encrypted` Eloquent cast, which uses the
application key (`APP_KEY`). There is no secrets manager, no credential
provider framework and no custom cryptography.

What that means in practice:

- **`APP_KEY` is the master key for every stored credential.** Back it up with
  the care a credential deserves, keep it out of version control, and keep it
  readable only by the Factory identity. Lose it and every stored token becomes
  unreadable; leak it, with a copy of the database, and every stored token is
  disclosed.
- **Rotating `APP_KEY` invalidates the stored tokens.** They are not
  re-encrypted automatically. Re-supply each one with
  `factory:repository:credentials`.
- **A database backup contains the ciphertext.** It is only as protected as the
  key is.

The credential never leaves the application except as the environment of a
subprocess that needs it. It is excluded from model serialisation, so it cannot
reach an API response or a queue message; it is never written to a Git remote
URL, a Git configuration file, a command-line argument, a log line or an
exception message; and it is not exposed to AI agents or to the development
container.

Each repository carries its own credential and each external call gets that one
credential in its own process environment, so two operations on two
repositories never interfere, and no global GitHub CLI authentication state is
read or modified.

### Registration, verification and enabling

Three different things, in order:

1. **Registration** records a repository and a credential, and proves exactly
   one thing: that the token can read the repository's metadata.
2. **Verification** establishes whether the Factory can actually work with the
   repository: clone it, publish its own branch to it, read its pull requests,
   and build and use the development environment it declares.
3. **Enabling** makes a verified repository available for Factory work, and
   happens only when an administrator explicitly asks for it, on the strength
   of a verification that has just succeeded.

A newly registered repository is therefore always disabled. **Successful
registration is not proof of cloning, pushing or merging permissions**: a token
with only *Metadata: Read* registers perfectly well and can do nothing else,
and so does a token whose write permissions a ruleset or an organisational
policy overrides.

Workspace preparation sits between the first two: the Workspace Manager can
clone **and fully provision** a registered-but-disabled repository, which is
exactly what verification uses, and succeeding at it enables nothing. See
[Repository verification and onboarding](#repository-verification-and-onboarding),
[Workspace management](#workspace-management) and [Workspace development
environments](#workspace-development-environments).

### Why global GitHub authentication is not required

The Factory authenticates **per repository**. Each GitHub subprocess receives
the registered repository's token through `GH_TOKEN` in its own environment,
which takes precedence over whatever the GitHub CLI has stored, so an invalid
registered token fails loudly instead of silently falling back to whichever
identity happens to be logged in on the host.

That is why `gh auth login` is no longer part of host readiness, and why
`factory:doctor` no longer checks it: the GitHub CLI must be installed and
executable, but it does not need an identity of its own. One host can therefore
serve repositories belonging to different owners, with different credentials,
without a shared account that can reach all of them.

## Repository verification and onboarding

Registration establishes that the Factory can *reach* a repository.
Verification establishes that it can *work* on it, by doing the things working
on it requires. Onboarding is the two of them, plus an explicit decision to
enable.

### Registration versus verification

| | Registration | Verification |
| --- | --- | --- |
| Command | `factory:repository:add owner/repository` | `factory:repository:verify <id>` |
| Proves | A token can read the repository's metadata | The Factory can acquire, publish to, read pull requests on, and build the repository |
| Costs | One GitHub API call | A clone, a push, a container build, and their cleanup |
| Writes to GitHub | Nothing | One temporary branch, created and deleted |
| Records | The registration | `verified_at` and `verified_commit` |
| Enables anything | Never | Only with `--enable`, and only on success |

Both are administrative and Artisan-only. The HTTP intake API and the incoming
work queue can neither register nor verify a repository: an ordinary Factory
Request is work to be done, not an authorisation to grant.

### The onboarding workflow

```sh
# 1. Register the repository and its own PAT.
php artisan factory:repository:add ironstarikov/factory

# 2. Verify it. Nothing is enabled, and the result is recorded on success.
php artisan factory:repository:verify 01JF8Z4K3M7Q0X9V2T6B5N1C4D

# 3. Verify it again and enable it in the same run, when you are satisfied.
php artisan factory:repository:verify 01JF8Z4K3M7Q0X9V2T6B5N1C4D --enable

# 4. Read the registry back at any time.
php artisan factory:repository:list

# 5. Withdraw it from Factory work, keeping everything else.
php artisan factory:repository:disable 01JF8Z4K3M7Q0X9V2T6B5N1C4D
```

The repository is identified by its **internal** ID throughout —
`factory:repository:list` prints it.

### What verification actually does

In this order, against the registered default branch:

1. **Source acquisition.** The Workspace Manager confirms the repository's
   GitHub identity, clones it into a temporary workspace with its own
   credential, resolves the default branch to an exact commit, and creates the
   workspace's unique `factory/{workspace-id}` working branch there.
2. **Remote branch publishing.** That branch — and only that branch — is pushed
   to the remote, as an explicit refspec with a conditional ref update that
   requires the remote branch *not to exist*.
3. **Remote branch verification.** The remote is read back, and must report the
   branch at exactly the commit that was published.
4. **Remote branch cleanup.** The branch is deleted again, conditional on it
   still pointing at that exact commit, and its removal is confirmed.
5. **Pull request access.** One page of the repository's pull requests is read
   with the registered credential. An empty collection is a success.
6. **Development environment provisioning.** The repository's own
   `.devcontainer/devcontainer.json` is checked against the [Development
   Environment Contract](#the-development-environment-contract), built, and
   brought up with its own lifecycle hooks — the same operation
   `factory:workspace:prepare` performs.
7. **Workspace readiness.** The same technology-independent [readiness
   checks](#readiness-verification) every prepared workspace passes.
8. **Local resource cleanup.** The environment is released, and the temporary
   verification workspace — checkout and directory — is removed.
9. **Persistence.** Only then, and only if the registration has not changed
   meanwhile, are `verified_at` and `verified_commit` recorded.

Publishing happens *before* anything the repository owns is executed: a
repository the Factory may not write to cannot be worked on at all, and
establishing that costs seconds rather than the half hour a container build
may take.

No AI is involved at any point, and nothing here runs the repository's tests.

### Required GitHub PAT permissions

Use a **fine-grained personal access token**, scoped to the one repository:

| Permission | Access | Needed for | Exercised by verification |
| --- | --- | --- | --- |
| Metadata | Read | Registration, and the identity check before every clone | Yes |
| Contents | Read and write | Cloning, fetching, and creating and deleting the Factory's working branches | Yes — a real push and a real delete |
| Pull requests | Read and write | Reading pull requests now; creating, updating and merging them in future strategies | **Read only** |

Verification never creates, updates, closes or merges a pull request, so
*Pull requests: Write* is **not** exercised. Grant it anyway: it is what the
Factory's eventual output needs, and the first time it is used must not be the
first time anyone finds out it was missing.

A successful branch push is not evidence of pull request write permission —
they are separate GitHub permissions — and the Factory never infers one from
the other. Whether a given pull request may be merged at all remains a decision
for the strategy that owns it, subject to branch protection, required reviews,
required checks, rulesets and organisational policy.

### The temporary remote branch, and its side effects

Verification **creates and deletes a branch on your GitHub repository**. This
is disclosed by the command before it runs, because it is a visible event on
somebody's repository:

- The branch is `factory/{workspace-id}`, named after a generated ULID. It
  collides with nothing and names nothing a human chose.
- It is pushed at the exact commit the default branch already points at. **No
  commit is created, no file is modified**, and nothing is pushed in order to
  have something to test with.
- Repository automation may react. GitHub Actions workflows triggered by
  `create`, `delete` or a `push` to `**`, webhooks, branch notifications and
  CI integrations can all fire on the creation and on the deletion.
- **The default branch is never pushed to**, and no other branch, tag or ref
  is ever part of the push. The Workspace Manager will only publish a branch it
  derived from a workspace identifier.

Both remote updates are conditional, expressed as Git ref leases rather than as
a check followed by an unconditional write:

- **Creation** requires the remote branch to be absent. An existing branch of
  that name is refused — never fast-forwarded, never forced.
- **Deletion** requires the remote branch to still point at the exact commit
  verification published. If anything has written to it in the meantime, the
  deletion is refused and the branch is left alone.

The lease alone is not enough to establish that the Factory *created* the
branch, and the Factory does not treat it as if it were. If a remote branch of
that name already exists **at the very commit being pushed**, Git updates no ref
and reports a successful, "up to date" push — a zero exit code for a branch
somebody else owns. So the machine-readable push result (`--porcelain`) is read
as well, and publishing counts as established only when that result reports this
exact ref as **newly created**. An up-to-date result, a fast-forward, a forced
update and a result that cannot be parsed are all refused, and none of them
reaches the deletion step: **a branch the Factory did not create is never
claimed and never deleted.**

Every authenticated operation — the push, the read-back and the deletion — is
addressed to the **registered clone URL**, not to the `origin` the checkout
happens to have configured, and all three finish *before* any repository-owned
lifecycle script runs. A checkout is a directory the repository's own
development environment can write to, so after provisioning its remotes, hooks
and configuration are no longer only the Factory's; no credentialled Git command
is run against it from that point on.

Nothing is retried. If a remote operation's outcome cannot be established — a
push that failed after the remote accepted the ref, say — verification stops
and reports the branch name and the expected commit so you can investigate it
by hand. The Factory never deletes a remote branch it cannot prove it published.

### The Development Environment Contract

Verification does not know what any repository is written in. The repository
declares its own environment in `.devcontainer/devcontainer.json`, and the
Factory builds it through the standard Dev Container CLI — see [The Development
Environment Contract](#the-development-environment-contract) for what that
definition must and must not contain.

The Factory installs no dependencies, detects no languages, configures no
services and runs no application-specific setup of its own. If a repository
needs something, its definition's lifecycle hooks are where that belongs.

**Verification does not require the application to work.** Its tests may fail,
its build may be broken, its features may be half-finished: the Factory exists
to work on defective software, and readiness is about the environment, not the
code in it.

### Enabling and disabling

```sh
php artisan factory:repository:verify <id> --enable
php artisan factory:repository:disable <id>
```

`--enable` enables the repository **only after the verification in that same
run has succeeded in full**, cleanup included. A repository is never enabled on
the strength of a historical verification, and a failed verification never
enables anything.

`factory:repository:disable` sets one flag. It keeps the repository's identity,
its credential and its verification history; it revokes nothing, deletes
nothing, and stops nothing that is already running — existing workspaces and
containers are untouched, and work in flight is not cancelled. Repeating it is
safe.

A failed verification **never disables an already enabled repository**.

#### What disabling actually does to work

Disabling withdraws a repository from **new** work. It is not a recall of old
work:

| | Effect of disabling |
| --- | --- |
| New submissions naming it | Refused at intake — `422`, nothing recorded. |
| Requests already recorded against it | Kept, unchanged, still associated with it. |
| A recorded request that has not been qualified yet | Fails qualification administratively, with no AI call. |
| A prepared request whose strategy has not begun | Refused by the strategy executor, and stays `prepared`. |
| Work already running | Not cancelled. |
| A duplicate submission of an already recorded request | Still recognised and returned. |

Nothing is mutated, deleted or redispatched when availability changes, and
nothing is cancelled automatically. Re-enabling it makes new work admissible
again; requests that failed in the meantime are resumed, if at all, by the
documented [manual recovery](#manual-recovery) reset.

Availability is checked at intake, again before qualification, and will be
checked once more before actual workspace preparation in the next milestone.
There are no background health checks, no repository monitoring and no
automatic administrative recovery — see
[Verification is a point-in-time statement](#verification-is-a-point-in-time-statement).

### What a successful verification records

| Field | Meaning |
| --- | --- |
| `verified_at` | When the last fully successful verification was recorded — after cleanup, not before. |
| `verified_commit` | The exact commit that was acquired, published and built. |

Both are null for every repository that has never passed. A failed verification
writes neither, so **a previous success is never overwritten by a later
failure**, and `factory:repository:list` shows both alongside the enabled state,
entirely from persisted data.

There is no verification history table, no health score and no repository
status enum. A repository was verified at one revision, or it was not.

### Verification is a point-in-time statement

A successful verification applies to the repository identity, the credential
and the source revision that were actually used. It is **not a permanent
guarantee of future compatibility**: the next commit may remove the dev
container definition, break a lifecycle hook or introduce a dependency that no
longer installs.

Admitting new work does **not** require a recent verification: intake asks only
whether a repository has ever passed one, because requiring a fresh verification
per request would mean a clone, a push and a container build before every
submission. What a historical verification cannot promise is that the
repository still works, and that is discovered when a workspace is actually
prepared.

Re-verify after:

- **Replacing a credential.** `factory:repository:credentials` validates the
  replacement against the same GitHub repository and nothing more. Historical
  verification says nothing about whether a *replacement* token may clone, push
  or read pull requests.
- **A change to the repository's development environment**, its Dockerfile, its
  features or its lifecycle hooks.
- **A change to branch protection, rulesets or organisational policy**, any of
  which can withdraw write access a token nominally has.
- **Any change to the registration itself.**

If the registration changes *while* a verification is running — a credential
replaced, metadata corrected, the repository disabled — the result is discarded
rather than recorded, and the repository is not enabled. Nothing is re-run
automatically. There is no scheduled verification, no health monitoring and no
automatic disabling.

#### How that is enforced: the registration revision

Each repository carries an integer `revision`. **Every** administrative write —
a replaced credential, a disabling, a recorded verification, and any future
change to a repository's identity or source metadata — is a single conditional
`UPDATE` that both makes the change and increments the revision, guarded on the
revision the writer read. Verification captures the revision when it starts and
re-states it when it persists, so a verification whose registration moved
underneath it matches nothing and records nothing.

A timestamp cannot do this job, and is not relied on for it:

- `updated_at` is stored to the second, so two administrative changes inside one
  second are indistinguishable;
- **disabling an already-disabled repository changes no column at all**, and
  must still invalidate a verification that is at that moment preparing to
  enable it. The revision moves even when no value does.

The same guard protects administrative commands from each other: two credential
replacements racing cannot end with one silently discarded, and the most recent
administrative decision always stands. No database transaction is held open
across a clone, a push or a container build; the guard is one statement at the
end. There is no lock table, no distributed lock and no lifecycle state machine.

### When verification fails

The command exits non-zero and names the stage that failed:

| Stage | Means |
| --- | --- |
| Repository access | GitHub refused the credential, or the registered identity no longer matches. |
| Source acquisition | The clone, the reference resolution or the working branch failed. |
| Remote branch publishing | The push was refused, or its outcome could not be established. |
| Remote branch verification | The remote does not hold what was published. |
| Remote branch cleanup | The temporary branch could not be deleted, or moved under the Factory. |
| Pull request access | The credential cannot read pull requests. |
| Development environment provisioning | The repository's own definition, build or lifecycle hooks failed. |
| Workspace readiness | The environment came up but is not usable. |
| Local resource cleanup | A container, network or volume could not be released, or the workspace could not be removed. |
| Verification persistence | The registration changed during verification, so nothing was recorded. |

What a failure leaves behind, deliberately:

- **The workspace, the checkout and the container are preserved** and reported
  by path and identifier. They are the evidence of why it failed. Release the
  container with `php artisan factory:workspace:release <workspace-id>`, read
  the retained provisioning diagnostics the report points at, and delete the
  workspace directory yourself when you are done with it — see [Failure
  inspection](#failure-inspection).
- **A remote branch that may still exist is reported** with its expected
  commit, for manual investigation. Nothing retries the deletion.
- **Resources that could not be released are listed** by exact identifier, and
  the verification is not recorded as successful. No global Docker pruning is
  ever run, and nothing is removed on the strength of its name.

Nothing is retried, repaired or scheduled for recovery, and no credential, Git
output, `gh` output or container output reaches the terminal: every message an
administrator reads is written by the Factory.

## Workspace management

A workspace is one independent working copy. The Workspace Manager
(`App\Workspaces\WorkspaceManager`) is the Factory's only way of obtaining one.

**Source acquisition** — this chapter — does exactly four things: allocate an
isolated directory, clone a registered repository into it with that repository's
own credential, resolve the requested Git reference to an exact commit, and
create a local working branch there. It returns a `Workspace` describing the
result, or it fails.

**Environment provisioning** — [the next
chapter](#workspace-development-environments) — turns that checkout into
somewhere work can actually happen, using the repository's own Dev Container
definition. `prepare()` is the two together, and
`php artisan factory:workspace:prepare` is how an operator runs it.

**Three things are deliberately kept apart**, and confusing them is the easiest
mistake to make here:

| | What it produces | How to get it |
| --- | --- | --- |
| **Source checkout** | A Git working copy at a known commit, on a known branch, with a clean working directory. Nothing is installed and nothing runs. | `factory:workspace:checkout` |
| **Prepared development environment** | That checkout *plus* a running dev container built from the repository's own definition, with the repository's own preparation complete and verified. | `factory:workspace:prepare` |
| **Repository verification** | A judgement that a repository may be *enabled* for ordinary Factory work. | **Not implemented** |

A prepared environment establishes that the repository can be worked in. It
does not establish that its checks pass, that the Factory may publish to it, or
that it is enabled — nothing in this milestone enables anything.

### Workspace filesystem structure

```text
{FACTORY_WORKSPACE_ROOT}/
└── 01MAZS6N2DV7AYRV7DTE7RMKFW/        the workspace, mode 0700
    └── repository/                     the Git checkout
```

The root is the sysadmin's — the same one `factory:doctor` reports on. It must
already exist, be a directory and be writable by the Factory identity; **nothing
in the application creates or repairs it**, and a relative path is refused.

Everything below it is the Factory's. Each workspace directory is named after a
freshly generated ULID and nothing else — not the repository, not the reference,
not anything a request supplied — so no caller can influence a path, two
workspaces can never collide, and nothing can reach outside the root. An
existing directory is never reused or overwritten: a collision is a failure.
Workspaces are created `0700`, because they hold a checkout of private source.

There is no pooling, no mirror, no shared object store and no dependency cache.
Every workspace is a fresh, ordinary, independent clone, and two workspaces of
the same repository share nothing.

There is no `workspaces` table and no workspace lifecycle state machine; a
`Workspace` is a plain PHP object. What *is* persisted is the association
between one Factory Request and one workspace, recorded on the request — see
[Persistent workspace association](#persistent-workspace-association) — which is
enough to rebuild both objects in a later process.

### Reserved workspace identities

The identifier is normally generated by the Workspace Manager itself, and the
administrative commands keep working that way. A caller that has already
**reserved** one may supply it instead:

```php
$workspaces->checkout($repository, $reference, $workspaceId);
$workspaces->prepare($repository, $reference, $workspaceId);
```

That is what Factory Request execution does. It reserves the identifier in the
same conditional `UPDATE` that claims the request — before anything external
happens — so a duplicate delivery can never allocate a second workspace. A
supplied identifier is still only ever a ULID: it is validated by the same rule
that validates a generated one, because it becomes a path segment under the
root and a Docker label value. A host path is never accepted in its place, and
a reserved identifier confers no new powers — an existing directory is refused
exactly as before, and nothing is reused, repaired or overwritten.

`App\Workspaces\Workspace::pathFor()` is the single answer to "where does this
identifier live", so allocation, release, removal and the execution pipeline
cannot disagree about it across separate processes.

### Supported Git references

| Reference | Example | Resolved as |
| --- | --- | --- |
| Omitted | — | The repository's **registered** default branch |
| Branch | `main`, `feature/widget` | `refs/remotes/origin/{ref}` in the clone |
| Tag | `v1.0.0` | `refs/tags/{ref}`, peeled to the commit it tags |
| Full commit ID | `78e622c42cb2e1cfee2493830f42387a2f0ea0fe` | That commit, if present in the clone |

Every kind is looked up as a fully qualified name, so nothing depends on Git's
own disambiguation rules. Abbreviated commit IDs are **not** accepted: a prefix
is a lookup, not an identity. Pull request references (`refs/pull/…`) and
arbitrary remote refspecs are not supported.

The same syntax governs the `ref` submitted with a Factory Request: the rule
lives in one place (`App\Workspaces\GitReference`) and both the Workspace
Manager and request intake use it, so a reference accepted at intake is never
one the Workspace Manager would later refuse as malformed.

References are validated before anything is allocated. The accepted alphabet is
letters, digits, dots, hyphens, underscores and slashes, beginning with a letter
or a digit — so a leading `-` can never be read as a command-line option, and
`~`, `^`, `:`, `@{`, `..`, `*` and whitespace can never be read as a revision
expression. Arguments are passed as a list, never through a shell.

A name that is both a branch and a tag resolves if the two point at the same
commit, and is **rejected with an explanation** if they do not. A reference that
does not exist is a failure: the Factory never silently falls back to the
default branch when something specific was asked for.

### Workspace branch naming

Every workspace gets a working branch, created at the resolved commit and
checked out:

```text
factory/{workspace-id}
```

It is named after the workspace, so it is unique by construction and no caller
can influence what it is called. It tracks nothing. Preparation is not
differentiated by strategy — every workspace is prepared the same way — and
nothing in this milestone pushes, creates a remote branch or opens a pull
request.

Before a `Workspace` is returned, the result is read back out of Git: HEAD is
the resolved commit, the expected branch is checked out, the working directory
is clean, and `origin` is the canonical credential-free clone URL.

### Git authentication

The repository's own PAT, and nothing else.

- The token is given to **one** subprocess — the clone — through that
  subprocess's own environment (`GH_TOKEN`). The GitHub CLI acts as a Git
  credential helper, configured *per invocation* with `git -c`, scoped to
  `https://github.com`.
- Tokens are never embedded in clone URLs, passed as command-line arguments,
  written into any Git configuration, written into workspace files, logged, or
  included in a returned `Workspace`.
- Local Git operations — reference resolution, branch creation, verification —
  run with no token at all, and with any ambient `GH_TOKEN` or `GITHUB_TOKEN`
  actively *removed* from the inherited environment.
- Each repository carries its own credential, so concurrent operations on
  different repositories are independent.
- Authentication is non-interactive (`GIT_TERMINAL_PROMPT=0`, inherited askpass
  helpers removed). A hung prompt would be a hung queue worker.
- Failures are classified from how the command failed and then the output is
  discarded. Git echoes the URL it fetched; none of it reaches a message or a
  log.

`gh auth login` is neither required nor run, and no global GitHub CLI or Git
configuration is read or modified.

#### Host Git configuration assumptions

Every Git subprocess runs with the system and global configuration **disabled**:

```sh
GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null GIT_CONFIG_NOSYSTEM=1
```

That is what makes the guarantees above hold whatever is on the host. Without
it, a `credential.helper` in `/etc/gitconfig` could answer with a different
identity, and a `url.<base>.insteadOf` rewrite could silently send an
authenticated fetch somewhere other than github.com. `GIT_CONFIG_COUNT` and
`GIT_CONFIG_PARAMETERS` are removed from the inherited environment for the same
reason. Redirects are refused outright (`http.followRedirects=false`); Git
follows an initial redirect by default, which is another way an authenticated
request arrives somewhere it was not addressed.

Two consequences worth knowing:

- **Per-host Git tuning in `/etc/gitconfig` or `~/.gitconfig` does not apply to
  Factory clones.** Proxies, mirrors and transfer tuning must be supplied as
  environment variables, or the Workspace Manager must be taught about them
  explicitly.
- The *registered clone URL itself* must be the canonical, credential-free
  HTTPS GitHub URL for the registered repository — `https://github.com/{owner}/{repository}.git`
  and nothing else. Another host, a look-alike host, an embedded credential,
  `ssh://`, `git://`, plain `http://`, a query string, a fragment or a path
  belonging to a different repository are all refused before any credential is
  spent, because the Factory authenticates to whatever a clone URL names.

### Repository identity is confirmed first

Before the credential is used to clone anything, GitHub is asked who the
repository is *now*, with that credential, and the answer must match the
registration: the same GitHub ID, the same canonical name, the same clone URL.

A repository that has been renamed, transferred, re-created or replaced fails
clearly and nothing is cloned. **Metadata is never synchronised automatically** —
the registered record is the operator's, and a repository whose identity has
moved may no longer be the one its credential was granted for.

### Performing a manual checkout

```sh
php artisan factory:workspace:checkout 01mazpfkt4few8zxveygjmpcsd
php artisan factory:workspace:checkout 01mazpfkt4few8zxveygjmpcsd --ref=v1.0.0
```

The repository is identified by its **internal** ID — `factory:repository:list`
prints it. `--ref` is optional; omit it for the registered default branch.

On success it prints the repository name, the workspace ID, the workspace and
checkout locations, the requested reference, the resolved source commit and the
working branch. On failure it prints a sanitised explanation, the workspace it
allocated if it got that far, and exits non-zero. No credential is ever
displayed.

This is an **administrative diagnostic and development tool**, not an execution
entry point. It answers the question registration cannot: whether the Factory
can actually get this repository's source with the credential registered for it.
It calls the same Workspace Manager that onboarding and execution will call, it
provisions no development environment — `factory:workspace:prepare` is the
command that does — and workspace allocation is deliberately absent from the
HTTP intake API.

It works on **registered but disabled** repositories on purpose: repository
verification has to acquire a repository's source before anything can decide
whether to enable it. A successful checkout enables nothing. Ordinary Factory
Request execution will separately require its target repository to be enabled.

### Inspecting the result

An ordinary Git repository, owned by the Factory identity:

```sh
cd "$FACTORY_WORKSPACE_ROOT/01MAZS6N2DV7AYRV7DTE7RMKFW/repository"

git status                      # clean
git rev-parse --abbrev-ref HEAD # factory/01MAZS6N2DV7AYRV7DTE7RMKFW
git rev-parse HEAD              # the resolved source commit
git remote -v                   # the canonical HTTPS URL, no credential
git log --oneline -5
```

To confirm for yourself that nothing secret was written into it:

```sh
grep -ri 'github_pat_\|ghp_\|credential' .git/config    # no matches
```

### Removing a workspace

Nothing removes workspaces on its own. There is no automatic cleanup, no
retention policy and no scheduled sweep, in this milestone or in failure
handling — so a host that allocates workspaces will fill up, and pruning them
is the operator's job.

The one exception is the temporary workspace
[repository verification](#repository-verification-and-onboarding) creates for
itself: it is an administrative workspace that nothing refers to afterwards, so
verification removes it — by workspace identifier, under the configured root,
and only on the success path. A verification that failed keeps its workspace
exactly where it is.

That removal is deliberately narrow. The identifier must be a ULID this Factory
generated, it must resolve to a directory *directly* under the configured root,
and the path is re-checked against the root after resolution. **Symbolic links
are unlinked, never followed**, so a link a repository put in its own tree
cannot turn a workspace removal into a deletion somewhere else. And the tree is
checked for mount points before anything is deleted: a directory on a different
filesystem from the workspace itself is refused whole, rather than descended
into, so nothing mounted inside a checkout is removed and nothing is
half-deleted.

**Make sure nothing is using it first.** Once you are sure no process has it
open, a workspace is just a directory:

```sh
# Check nothing holds it open, then remove the whole workspace directory —
# not just the checkout inside it.
lsof +D "$FACTORY_WORKSPACE_ROOT/01MAZS6N2DV7AYRV7DTE7RMKFW" 2>/dev/null
rm -rf "$FACTORY_WORKSPACE_ROOT/01MAZS6N2DV7AYRV7DTE7RMKFW"
```

Remove the workspace directory, never the root itself: the root is the
sysadmin's, and the Factory will refuse to run without it.

### How failures are reported, and what is left behind

Preparation either produces a verified `Workspace` or raises
`App\Workspaces\WorkspaceException`. **An apparently successful workspace is
never returned for a preparation that failed.** The failures are distinguished:

| Failure | Meaning |
| --- | --- |
| Missing credentials | No token is stored for the repository |
| Invalid repository identity | GitHub ID changed, repository renamed, or its source location moved |
| Unsafe clone URL | The registered URL is not the canonical credential-free HTTPS GitHub URL |
| Invalid workspace root | Relative, missing, not a directory, or not writable |
| Workspace allocation failure | The directory already exists, or could not be created |
| Authentication failure | GitHub rejected the credential during the clone |
| Clone failure | The clone failed for any other reason |
| Missing or invalid Git reference | Not a usable reference, not found, or ambiguous |
| Branch creation failure | The working branch could not be created or verified |
| Command timeout | A Git command exceeded `FACTORY_GIT_TIMEOUT` |

**Failed workspaces are preserved.** Whatever was created is left exactly as it
is, and the workspace ID and path are reported so an operator can go and look.
Nothing is deleted, repaired, retried or scheduled for recovery, and no other
workspace is touched. Clearing up after a failure is a deliberate act — see
[Removing a workspace](#removing-a-workspace).

Checks that can be made without touching the filesystem are made first, so a
missing credential, a mismatched identity, an unsafe clone URL or an
unparseable reference never leaves a workspace behind at all.

### Timeouts

| Setting | Default | Bounds |
| --- | --- | --- |
| `FACTORY_GIT_TIMEOUT` | 600 s | Every Git subprocess, including a full clone |
| `FACTORY_GITHUB_TIMEOUT` | 15 s | The GitHub metadata call that confirms identity |

The Git timeout is deliberately its own. The Doctor's and the registry's bound a
version banner and a metadata request, where ten or fifteen seconds is generous;
this one has to bound a clone of a repository whose size the Factory does not
choose. Ten minutes is a ceiling, not a budget: a clone that reaches it has
almost certainly stalled rather than merely been large, but a genuinely large
repository on a slow link is a reason to raise it. The same value bounds the
cheap local operations, which finish in milliseconds.

### Source acquisition limitations

- **Submodules are not initialised.** A repository that needs its submodules to
  build must initialise them from its own Dev Container lifecycle hooks; see
  [Private submodules and registries](#private-submodules-and-registries).
- **No setup script is executed during acquisition.** Nothing project-provided
  runs until an environment is provisioned.
- Abbreviated commit IDs, pull request references and arbitrary refspecs are not
  resolved.
- Clones are full and independent: no shallow history, no `--reference`, no
  mirrors, no worktrees, and no cache of any kind. Acquisition therefore costs a
  full clone every time.
- Workspaces are neither persisted nor cleaned up, and are not yet associated
  with Factory Requests.
- Per-host Git configuration does not apply, by design — see
  [Host Git configuration assumptions](#host-git-configuration-assumptions).
- Nothing here establishes that a repository can be *pushed* to, only that it
  can be read. Registration proves metadata access; acquisition proves read
  access; write access remains unproven until something tries it.

## Workspace development environments

A source checkout is somewhere to read. A **prepared workspace** is somewhere to
work: the same checkout, plus a running development container built from the
repository's own definition, with the repository's own preparation finished and
the result verified.

`App\Workspaces\DevContainers` provisions it, runs commands in it and releases
it, through the standard [Dev Container CLI](https://github.com/devcontainers/cli)
and Docker. `App\Workspaces\WorkspaceManager` is still the one entry point —
`prepare()`, `provision()`, `execute()` and `release()` — so a caller never has
to know which service does what.

### The whole preparation process

```text
php artisan factory:workspace:prepare <repository-id> [--ref=]
    │
    ├─ 1  confirm the repository's current GitHub identity against its registration
    ├─ 2  allocate {FACTORY_WORKSPACE_ROOT}/{workspace-id}/, mode 0700
    ├─ 3  clone with the repository's own PAT, resolve the reference to a commit,
    │     create and check out factory/{workspace-id}                 ← Workspace
    │
    ├─ 4  require, read and containment-check .devcontainer/devcontainer.json
    ├─ 5  interpret it with "devcontainer read-configuration"
    ├─ 6  refuse it if it is outside the Development Environment Contract
    ├─ 7  "devcontainer up" — build, start, and run the repository's own
    │     lifecycle hooks to completion
    ├─ 8  validate the CLI's machine-readable outcome and container identity
    ├─ 9  confirm the container with "docker inspect", including its host
    │     configuration
    └─ 10 readiness checks inside the container               ← PreparedWorkspace
```

Steps 1–3 are [source acquisition](#workspace-management) and are unchanged.
A failure at any step produces a `WorkspaceException` and **never** a
`PreparedWorkspace`; everything created up to that point is preserved.

### The Development Environment Contract

**The repository owns its development environment.** The Factory contains no
language-specific, framework-specific or application-specific preparation logic
at all: it does not detect languages, read dependency manifests, or install
anything. It runs the repository's definition and waits.

Every repository the Factory works on must therefore provide:

```text
.devcontainer/devcontainer.json
```

That one path, and only that one. The specification also allows a root
`.devcontainer.json` and `.devcontainer/<name>/devcontainer.json` variants;
neither is searched for, and the resolved path is passed to the CLI explicitly
with `--config` so the CLI cannot pick a different one either. The file may be
JSON **with comments and trailing commas** — the Factory never parses it, so the
specification's own dialect is accepted in full.

Image-based, Dockerfile-based and Docker Compose-based definitions are all
supported through the existing tooling; the Factory implements no container
orchestration of its own. See [What is verified and what is
not](#what-is-verified-and-what-is-not) for which of those has actually been
exercised against real containers.

The repository is responsible for **all** of:

- language runtimes and development tools;
- dependencies, including private ones;
- local application configuration;
- supporting services;
- development database preparation;
- any other application-specific setup.

And for one more thing, which is easy to miss: **the repository must make its
mandatory preparation blocking.** `devcontainer up` returns as soon as the hooks
it is told to wait for have finished, so a definition whose setup runs in a
non-blocking hook will be reported ready before it is. The Factory's own
definition does this with:

```jsonc
"postCreateCommand": "composer setup",
"waitFor": "postCreateCommand"
```

There is no Factory-specific environment manifest, and there never will be one:
the Dev Container definition *is* the contract.

#### What the contract refuses

A repository is trusted — an administrator registered it deliberately — and its
lifecycle hooks run arbitrary code inside the container by design. That is what
a development environment is. What is refused is the narrower set of requests
that would take that code *out* of the container or hand it the host:

| Refused | Why |
| --- | --- |
| `initializeCommand` | It runs on the Factory host, before anything is built |
| `privileged: true`, `capAdd`, `securityOpt: …unconfined` | Container isolation is the only isolation there is |
| A bind mount of the Docker socket | It hands the container the Factory host |
| A bind mount from outside the acquired checkout | The Factory did not acquire it |
| `appPort`, or `runArgs` publishing a host port | Independent workspaces would collide on it |
| `runArgs` requesting the host network, PID or IPC namespace, a device, a user namespace, or a raw volume | Each is one of the above, spelled differently |

These are checked **twice**:

1. **Before anything is built**, against the configuration the CLI reports —
   the repository's own and the configuration merged from its *features*.
2. **After the container exists**, against what Docker actually created:
   `HostConfig.Privileged`, `CapAdd`, `SecurityOpt`, `NetworkMode`,
   `PortBindings` and every bind mount.

The second pass is not redundant. Configuration inherited from an image's
`devcontainer.metadata` label, and everything a Docker Compose file asks for,
are invisible before the image exists; the container Docker created is
authoritative about all of it. An environment refused at that point is **left
running and reported**, because it has already been built and destroying the
evidence is not a repair.

**This is not a security sandbox, and nothing here claims otherwise.** See
[Security boundaries and trust
assumptions](#security-boundaries-and-trust-assumptions).

### Readiness verification

`devcontainer up` reporting success is not enough, and neither is a container
existing. Before a `PreparedWorkspace` exists, the Factory confirms — from
inside the container, with technology-independent commands:

- the expected development container is running (`docker inspect`);
- commands can execute inside it;
- the source checkout is accessible and Git recognises it as a repository;
- the development user can **write** to the source checkout — a temporary file
  is created, read back and removed, which is the only way to find out whether
  the mount is read-only or the development user's UID does not own the
  checkout;
- the Factory working branch `factory/{workspace-id}` is checked out;
- `HEAD` is still the source commit the workspace was acquired at.

Deliberately **not** checked:

- **A clean working directory.** Repository-owned preparation legitimately
  generates files — `vendor`, `.env`, a SQLite database, built assets — and
  requiring cleanliness would reject every honest repository.
- **The application's test suite.** A Factory Request may deliberately target an
  application whose tests fail, so test results must never gate environment
  readiness. Running the suite is a separate exercise, done with
  `execute()` like any other command.
- **Compilation, or a running web server.**

### Workspace and container identification

Every environment is identified by labels the Factory sets itself, passed to
every CLI invocation as `--id-label`:

| Label | Value |
| --- | --- |
| `factory.workspace` | The workspace ULID |
| `devcontainer.local_folder` | The absolute host path of the checkout |

Both are unique to one workspace by construction — the second contains the ULID
as a path segment. Passing any `--id-label` *replaces* the labels the CLI would
otherwise infer, so the folder label is supplied explicitly rather than lost,
which keeps an environment discoverable by the convention the rest of the Dev
Container ecosystem uses:

```sh
docker ps --filter label=factory.workspace=01MAZS6N2DV7AYRV7DTE7RMKFW
```

**Docker Compose project names are forced.** The CLI derives one from the
workspace folder's basename, which is `repository` for every workspace the
Factory allocates — so two workspaces of the same repository would silently
share a Compose project, its networks and its volumes. Every invocation
therefore runs with:

```sh
COMPOSE_PROJECT_NAME=factory-<lowercased workspace id>
```

That is also what makes targeted Compose cleanup possible: a resource carrying
that exact project label belongs to one workspace and to no other.

Isolation otherwise follows from the workspace layout: every workspace is an
independent clone at an independent path, container identity is per workspace,
no host port is published, and releasing one environment cannot reach another.
A repository that cannot satisfy that — a fixed container name, a published host
port, a mutable volume shared between checkouts — is incompatible with the
contract. A repository needing a mutable volume for dependencies should use an
**anonymous** one, as the Factory's own definition does: Docker creates one per
container and removes it with the container, which is what lets the environment
be released completely. A named volume, `${devcontainerId}`-scoped or not, is
preserved by release instead, and will therefore prevent the repository from
passing verification — see [Releasing an
environment](#releasing-an-environment).

### Running development commands

```php
$result = $workspaces->execute($prepared, ['php', 'artisan', 'test']);

$result->exitCode;    // the command's own
$result->output;      // standard output
$result->errorOutput; // standard error
$result->successful();
```

which becomes:

```sh
devcontainer exec --workspace-folder {checkout} --config {definition} \
  --id-label factory.workspace={workspace-id} \
  --id-label devcontainer.local_folder={checkout} \
  -- php artisan test
```

Commands are **argument arrays, never host shell strings**, so no path, flag or
filename can become an argument of its own however it is spelled. They run in
the repository's configured development workspace, as the development user,
against the exact environment identity provisioning established.

**A non-zero exit code is a result, not a failure.** A test command that reports
failing tests has done its job, and so has a linter that found problems; both
come back as a `CommandResult` with that exit code intact. Only a failure of the
machinery raises `WorkspaceException`: a missing CLI, an unreachable Docker
daemon, an environment that is no longer there, or a command that overran its
timeout. Nothing is ever retried automatically.

There is no interactive terminal, no streaming event framework, no AI tool
registry and no command scheduler. An operator who wants a shell should use the
CLI directly with the labels above.

### Releasing an environment

```sh
php artisan factory:workspace:release 01MAZS6N2DV7AYRV7DTE7RMKFW
```

It takes a workspace identifier and nothing else — not a host path, not a
container ID, not a name pattern — because the invocation that releases an
environment is almost never the one that provisioned it. The identifier
resolves to a directory under the configured root, and that path together with
the `factory.workspace` label is what proves which Docker resources may be
touched.

For an environment a Factory Request prepared, the identifier is the one on the
request: `workspace_id`, which the status endpoint serves. Releasing it is the
same act for the same reasons — nothing distinguishes a request's workspace
from one an operator prepared by hand, and in particular a request's workspace
is **not** a temporary repository-verification workspace that something will
clean up. Nothing releases these automatically; see
[Workspace lifecycle](#workspace-lifecycle). It is refused while
[a strategy owns the workspace](#workspace-ownership).

What it removes, and only when ownership is **proven**:

- containers carrying this workspace's label *and* this workspace's checkout
  path, stopped gracefully (`docker stop --time 10`) and then removed;
- their **anonymous** volumes, which exist for one container and can belong to
  nothing else (`docker rm --volumes`);
- for a Compose environment, sibling containers, networks and volumes carrying
  this workspace's exact Compose project label — exercised end to end against
  real Docker, including the supporting service and the project network.

Anonymous and named volumes are told apart by **asking Docker afterwards**,
not by guessing from the mount: container inspection does not say which a
volume is, so each volume the removed container mounted is looked up once the
container is gone. One that went with it was disposable and is reported as
removed; one that is still there is reported as left behind.

What it **preserves and reports** instead:

- any named volume whose exclusive use cannot be established — reported
  accurately as an unused volume nothing removed, which is not the same thing
  as a container that is still running;
- any container that answers the label filter but does not survive inspection;
- anything whose removal failed.

Nothing is removed on the strength of a name prefix, and no global Docker
cleanup or pruning command is ever run. The output names every preserved
resource by its exact identifier, so an operator can remove it deliberately.

**A repository that wants to be releasable should use an anonymous volume** for
its dependency directories — a mount with no `source`:

```jsonc
"mounts": ["target=${containerWorkspaceFolder}/node_modules,type=volume"]
```

Docker creates one per container and removes it with the container, so the
environment releases completely. A named volume — including a
`${devcontainerId}`-scoped one — is deliberately left behind instead, and
because repository verification refuses to record a success while any resource
remains, a repository using one **cannot complete onboarding**. This is why the
Factory's own `.devcontainer/devcontainer.json` uses an anonymous volume. The
cost is that recreating the container reinstalls the dependencies.

**Release never touches the source.** The checkout, its working branch, its
local commits, every file the environment generated and the workspace directory
itself all survive — releasing an environment and removing a workspace are
different acts; see [Removing a workspace](#removing-a-workspace). Releasing a
workspace whose environment is already gone removes nothing and succeeds, so
repeating it is always safe.

The same workspace can be provisioned again afterwards.

### Security boundaries and trust assumptions

**Factory credentials never reach a development environment.** The repository
PAT reaches exactly one subprocess — the authenticated clone — and dev container
provisioning and development command execution are not it.

That is enforced by *restricting the inherited environment*, not by declining to
pass a token. A queue worker's environment holds the application key, the AI
provider key, the intake secret and the database credentials, and a
devcontainer.json can ask for any host variable by name with `${localEnv:…}`.
So every Dev Container and Docker subprocess runs with an **allow list**:

```text
PATH  HOME  USER  LOGNAME  TMPDIR  LANG  LC_ALL  LC_CTYPE  XDG_RUNTIME_DIR
DOCKER_HOST  DOCKER_CONTEXT  DOCKER_CONFIG  DOCKER_CERT_PATH  DOCKER_TLS_VERIFY
```

Everything else present in the Factory process is removed by name — GitHub
tokens, AI provider keys, `APP_KEY`, the intake token, database credentials, AWS
credentials, the host SSH agent socket and askpass helpers among them. An allow
list is used deliberately: a deny list is a promise to have thought of every
secret an operator might ever export. `--remote-env`, `--secrets-file` and
`--dotfiles-repository` are never passed.

**What is still trusted, and must be stated plainly:**

- **Docker daemon access.** The identity that runs the Factory can use the
  Docker socket, which on a single-host installation is equivalent to root on
  that host. Nothing in this milestone reduces that, and the checks above do not
  constitute a sandbox. Run the Factory on a host whose only job is being the
  Factory.
- **Registered repositories are trusted.** A repository's lifecycle hooks run
  arbitrary code inside a container, with network access, as a matter of design.
  Registration is the trust decision; the Factory does not re-litigate it.
- **Repository-controlled code is never executed to decide whether it is safe to
  execute.** The contract checks read configuration; they never run a hook to
  find out what it would do.
- **Image and Compose configuration is only fully visible after the fact.** The
  post-provisioning container inspection is what closes that gap, and it closes
  it *late*: after the image has been built — which, for a Dockerfile-based
  definition, means after the repository's build instructions have already run
  inside the builder — and after `devcontainer up` has run the repository's own
  lifecycle hooks inside the container it created. A container that the contract
  then refuses has, by that point, already executed repository code. The
  inspection is therefore a **detection and refusal** mechanism — the
  environment is refused, reported and left for inspection, and nothing
  downstream ever uses it — and **not a containment one**. Containment is the
  container runtime's, and the trust decision is registration's.
- **Diagnostics are written to disk, and come from the repository's own build.**
  No Factory credential can appear in them, but a repository's build output can
  contain whatever that repository chose to echo.

#### Private submodules and registries

Out of scope for this milestone, and deliberately **not** solved by forwarding
the repository PAT into the development environment. A repository needing
private submodules or an authenticated package registry cannot currently be
prepared by the Factory.

### Failure inspection

Every failure mode is distinguished:

| Failure | Meaning |
| --- | --- |
| Missing Dev Container definition | The checkout has no `.devcontainer/devcontainer.json` |
| Unreadable or out-of-workspace definition | It exists but cannot be read, or resolves outside the checkout |
| Invalid or uninterpretable configuration | The CLI could not interpret or resolve the definition |
| Unsupported configuration | The definition is outside the contract — nothing was built |
| Unsupported environment | The container Docker created is outside the contract — it is still running |
| Dev Container CLI unavailable | `devcontainer` is not on the PATH |
| Docker unavailable | `docker` is not on the PATH |
| Docker daemon unavailable | The daemon is not reachable, or this identity may not use its socket. The Dev Container CLI does not say so when it fails, so Docker is asked directly before the definition is blamed |
| Container build failure | The repository's image could not be built |
| Environment preparation failure | A repository lifecycle hook failed |
| Provisioning timeout | `FACTORY_DEVCONTAINER_PROVISION_TIMEOUT` was exceeded |
| Invalid provisioning response | The CLI reported success without a usable container or workspace folder |
| Failed readiness verification | The environment came up but could not be worked in |
| Command execution infrastructure failure | The environment was gone, or the daemon was unreachable |
| Environment release failure | A container could not be removed |

**Failed environments are preserved.** Nothing is rebuilt, replaced, retried or
repaired, and no expensive operation is repeated on its own. A failure reports
the workspace identifier, the host workspace and checkout paths, and the
container identity if one was created:

```text
Could not prepare [owner/repository]. The repository's own environment preparation failed…

  Workspace ...... 01MAZS6N2DV7AYRV7DTE7RMKFW
  Container ...... 24d3b013018b

  Host workspace      /srv/factory/workspaces/01MAZS6N2DV7AYRV7DTE7RMKFW
  Host checkout       /srv/factory/workspaces/01MAZS6N2DV7AYRV7DTE7RMKFW/repository
  Diagnostics         /srv/factory/workspaces/01MAZS6N2DV7AYRV7DTE7RMKFW/diagnostics/provision-20261229-143000.log
```

**Sanitised diagnostics are retained on disk.** Discarding every byte a container
build printed makes troubleshooting impossible, and forwarding it into
application logs or an API response publishes whatever the repository's build
echoed. So failed provisioning output is written to a `0600` file inside the
workspace — **outside the checkout**, bounded to the last 256 KiB — and only the
path is ever reported. No message an operator reads ever quotes subprocess
output: failures are classified by *how* a command failed.

Inspecting a preserved environment is ordinary Docker:

```sh
docker ps -a --filter label=factory.workspace=01MAZS6N2DV7AYRV7DTE7RMKFW
docker logs <container>
docker inspect <container>
devcontainer exec --workspace-folder "$CHECKOUT" \
  --id-label factory.workspace=01MAZS6N2DV7AYRV7DTE7RMKFW -- bash
```

and releasing it is a deliberate act: `php artisan factory:workspace:release <id>`.

### Environment timeouts

| Setting | Default | Bounds |
| --- | --- | --- |
| `FACTORY_DEVCONTAINER_PROVISION_TIMEOUT` | 1800 s | `devcontainer read-configuration` and `devcontainer up`, including the image build and every lifecycle hook |
| `FACTORY_DEVCONTAINER_COMMAND_TIMEOUT` | 900 s | One `devcontainer exec`; a caller may pass a tighter value per command |
| `FACTORY_DEVCONTAINER_RELEASE_TIMEOUT` | 120 s | Each Docker inspection, stop or removal |

These are independent of each other and of everything else: not the Doctor's,
which bounds a version banner, and not `FACTORY_GIT_TIMEOUT`, which bounds a
clone. Provisioning legitimately takes far longer than either, because it builds
an image and then runs the repository's own dependency installation. Each is a
ceiling, not a budget.

**Queued preparation, when it arrives, will need its own ordering.** Workspace
preparation runs only from an administrative command today. Whenever it is
queued, the job's `timeout` must exceed the provisioning timeout, and the
queue's `retry_after` (or an SQS visibility timeout) must exceed the job
timeout — the same chain [Timeouts](#timeouts) documents for qualification. A
worker killed halfway through a container build leaves containers behind that
nothing releases on its own.

### What is verified and what is not

Verified against real Docker (23.0.5) and the real Dev Container CLI (0.93.0),
using the Factory's own repository as the subject, with no GitHub credentials
and no remote writes:

- **Two independent workspaces**, each a clone of this repository, provisioned
  from its own Dockerfile-based definition with the Node feature and the full
  lifecycle chain.
- **The repository's own setup completes** before a prepared workspace exists:
  `composer setup` installed `vendor`, populated `node_modules` and produced
  `public/build/manifest.json`, all of which were present when the first
  development command ran.
- **Development commands execute** (`php artisan --version`), and the
  application's own test suite runs inside the environment — as a *result*,
  never as a readiness requirement.
- **The two workspaces are independent**: a file written in one is not visible
  in the other, and each has a dependency volume of its own.
- **Release is complete and targeted.** Releasing the first environment removed
  its container and its **anonymous** `node_modules` volume, retained nothing,
  left the second environment's volume untouched, and left the second
  environment still able to run commands. The released workspace was then
  removed, and the other was untouched. Repeating it for the second environment
  removed everything that was left; both workspace roots ended the exercise
  empty.

Verified separately with a **minimal Docker Compose dev container** (an `app`
service the CLI attaches to, plus a `database` supporting service it does not):

- The CLI **does** apply `--id-label` to the Compose service container it
  attaches to, so the Factory's identity label is on it. (This was previously
  an open question and the answer is now known.)
- The forced per-workspace Compose project name reached the environment, and
  the supporting service and the project network carried it.
- Targeted release removed **both** containers and the project network, retained
  nothing, left no container or network of that project on the host, and the
  workspace was then removable.

**A Compose caveat worth stating, because it cost a failed run to find:** the
CLI updates the remote user's UID to match the host user for container- and
image-based definitions, but **not** for Compose-based ones. A Compose service
whose user does not own the bind-mounted checkout therefore meets Git's
"dubious ownership" refusal, and readiness fails with *Git does not recognise
the mounted source checkout*. That is the contract working: the environment
genuinely cannot be worked in. **The repository fixes it, not the Factory** —
by matching the service's user to the checkout's owner, or by declaring the
checkout safe in its own lifecycle hook:

```jsonc
"onCreateCommand": "git config --global --add safe.directory ${containerWorkspaceFolder}"
```

The Factory does not inject that: a repository's environment preparation is the
repository's, and a Factory that silently rewrote Git configuration inside
somebody's container would be doing exactly what the contract says it must not.

**Still not verified against real containers:**

- **Configuration inherited from an image's `devcontainer.metadata` label**,
  which the post-provisioning container inspection is designed to catch.
- **Acquiring the Factory's own source from GitHub during a live run**, and
  every authenticated remote operation that follows it: the clone, the branch
  push, the read-back, the deletion and the pull request read. These are
  exercised against a local Git remote and a faked GitHub CLI, which proves the
  commands and the ref leases but **not** live GitHub compatibility. That needs
  an explicitly authorised PAT; until one is supplied, treat live onboarding as
  unproven.

### Environment limitations

- A repository that needs private submodules or an authenticated package
  registry cannot be prepared; see [Private submodules and
  registries](#private-submodules-and-registries).
- Nothing releases an environment automatically. There is no retention policy,
  no scheduled cleanup and no container pool, so containers accumulate until an
  operator releases them.
- Named volumes are never removed automatically, by design — which is why a
  repository that wants to be releasable, and therefore verifiable, should use
  an anonymous volume for its dependency directories.
- Workspace preparation is not queued and is not integrated with the request
  pipeline. A Factory Request now names a repository and an effective Git
  reference, but nothing acts on them yet: preparation is still an explicit
  operator command, and nothing resolves a request's reference to a source
  commit or allocates a workspace for it.
- There is no automatic recovery: a failed environment is not rebuilt and a
  half-provisioned one is not repaired.
- Preparation requires network access for the image, the repository's features
  and its dependencies. There is no cache or offline mode.
- Live GitHub operations — an authenticated clone, the verification branch
  push and its deletion, the pull request read — have not been exercised
  against GitHub itself; see [What is verified and what is
  not](#what-is-verified-and-what-is-not).

## Engineering runtime — OpenCode 2

**Implemented.** The Factory distributes, installs and verifies the engineering
runtime itself. This chapter stops at a version-pinned, integrity-verified
executable that the existing development user can run; configuring it, and
delivering engineering credentials to it, is the [next
chapter](#engineering-runtime-configuration-and-credentials--opencode-2).
Nothing in either starts a server or invokes a model.

### Why OpenCode 2, and only OpenCode 2

OpenCode 2 is the sole supported engineering runtime. It ships as a **single
standalone executable** with no separately installed Node.js or Bun runtime, it
exposes a native server API, and — decisively for the Factory — it can be
obtained, verified and placed by the Factory without the repository
participating in any way. The [feasibility
study](docs/research/opencode-2-feasibility.md) demonstrated all of that against
the real pinned executable inside real Factory-prepared Dev Containers.

OpenCode 1 compatibility is deliberately absent. There is no version-negotiation
layer, no fallback and no second runtime. Two traps are worth stating because
both are easy to fall into:

- The unscoped npm package **`opencode-ai` is OpenCode 1** — its latest release
  is 1.19.6 and it has no 2.x versions at all. Any installation path through it
  installs the wrong program. The Factory never uses npm for the runtime.
- The upstream repository is **`anomalyco/opencode`**; the well-known
  `sst/opencode` path 301-redirects to it.

An unsupported platform, a missing runtime library or an unapproved version is a
clear operational failure. It is never a quiet fallback, and under no
circumstances a fallback to OpenCode 1.

### Factory-managed distribution

The repository owns its development environment; the Factory owns the
engineering runtime inside it. That split is the whole design:

- The runtime is **not** installed by the repository, not declared in its Dev
  Container definition, not installed inside the container by a download, and
  not part of onboarding, verification or preparation.
- The Factory obtains **one verified executable per host**, from the official
  GitHub release, and copies it into as many prepared containers as there are
  workspaces. The executable is 268 MB; downloading it per workspace would be
  absurd.
- Installing it is an explicit act. A Factory Request becoming `prepared` does
  **not** install a runtime, and nothing installs one on a schedule. A future
  engineering runtime will call the same service when it actually needs
  OpenCode.

Two concrete services do this, and there is no package manager, runtime
installer interface or agent registry behind them:

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\OpenCodeDistribution` | Host-side: select the approved artifact, download it, verify its archive digest, extract the one executable safely, record its executable digest, maintain the host cache. |
| `App\OpenCode\OpenCodeInstallation` | Container-side: validate the workspace and container identity, determine the container's platform, install into the prepared container as root, verify the digest and the version as the development user, record and pin the installation. |

### Exact release pinning

The approved release is `2.7.0`, and "approved" means two things at once: the
exact version, and the SHA-256 of every artifact that version may be obtained
as. Both live in administrator-controlled configuration
(`config/factory.php`, `factory.opencode`):

```php
'version' => env('FACTORY_OPENCODE_VERSION', '2.7.0'),

'releases' => [
    '2.7.0' => [
        'linux-arm64' => [
            'asset' => 'opencode-linux-arm64.tar.gz',
            'sha256' => '15ed34ebf68256a86b808ccbd99d32e9ab654186487c06d8199acb662edb498a',
        ],
        // … one entry per approved distribution target
    ],
],
```

Setting `FACTORY_OPENCODE_VERSION` to a version that has no `releases` entry
fails every fetch with "No OpenCode release […] is approved", which is the
intended behaviour: a version without approved digests is not an approved
version. There is **no `latest` selector**, no version range, no resolution
service call and no automatic update. `OPENCODE_DISABLE_AUTOUPDATE=1` is set on
every invocation the Factory makes, and the installed executable is root-owned,
so a self-update would fail even if one were attempted.

Nothing outside that configuration can influence any of it. A Factory Request,
a repository checkout, a repository-owned Dev Container definition and a command
argument can supply **no** version, URL, digest or installation path — the
administrative commands accept none, and there is no code path that reads one
from request context.

### Approved checksum management, and approving a newer release

The digests above are the ones published in the release's own `SHA256SUMS`
asset. Downloading an archive and a checksum file from the same place proves
only that the two agree, so the digests are additionally verified against
GitHub's **SLSA provenance attestation** for that release before they are
approved. For v2.7.0 that attestation names source repository
`anomalyco/opencode`, workflow `.github/workflows/release.yml`, and commit
`970b8e7a32ed4846141088e528a2eba61fc5fb0a`, and lists
`opencode-linux-arm64.tar.gz` with digest `15ed34eb…` among its 33 subjects.

Approving a newer release is a deliberate administrative act, in this order:

```sh
# 1. Read the release's own checksums.
curl -fsSL https://github.com/anomalyco/opencode/releases/download/v2.8.0/SHA256SUMS

# 2. Download the artifacts to be approved and verify them against it.
curl -fsSLO https://github.com/anomalyco/opencode/releases/download/v2.8.0/opencode-linux-x64.tar.gz
shasum -a 256 opencode-linux-x64.tar.gz

# 3. Verify the stronger statement: that GitHub built this artifact from that
#    repository's release workflow. Exit status 0 is the verification.
gh attestation verify opencode-linux-x64.tar.gz --repo anomalyco/opencode

# 4. Add the version and every artifact's digest to "factory.opencode.releases",
#    read the release notes for breaking changes, and only then:
#    FACTORY_OPENCODE_VERSION=2.8.0
```

Nothing automates that. The Factory downloads no new release during ordinary
engineering execution, and `php artisan factory:doctor` never downloads
anything at all.

### Supported distribution targets

A target's name is also its release asset's name, which is why the Factory
spells them exactly as OpenCode does:

| Target | Asset | For |
| --- | --- | --- |
| `linux-arm64` | `opencode-linux-arm64.tar.gz` | Linux ARM64, glibc |
| `linux-arm64-musl` | `opencode-linux-arm64-musl.tar.gz` | Linux ARM64, musl |
| `linux-x64` | `opencode-linux-x64.tar.gz` | Linux x86-64, glibc, AVX2 present |
| `linux-x64-baseline` | `opencode-linux-x64-baseline.tar.gz` | Linux x86-64, glibc, no AVX2 |
| `linux-x64-musl` | `opencode-linux-x64-musl.tar.gz` | Linux x86-64, musl, AVX2 present |
| `linux-x64-baseline-musl` | `opencode-linux-x64-baseline-musl.tar.gz` | Linux x86-64, musl, no AVX2 |

Linux is the only supported operating system. macOS and Windows artifacts exist
upstream and are deliberately not approved: the Factory installs into Linux dev
containers.

> In v2.7.0 upstream publishes the x64 *baseline* archives with content
> identical to the ordinary x64 archives — same size, same digest. That is what
> the release contains; the configuration records it rather than correcting it,
> and the baseline target is still selected and verified on its own terms.

### CPU and runtime compatibility

Which executable a container needs is read **inside that container**, every
time, never inferred from the Factory host. A macOS ARM64 host runs linux/arm64
containers; a Linux x86-64 host may run either; and a container's C library and
CPU features are properties of its image and its machine.

One probe establishes:

| Fact | Read from | Decides |
| --- | --- | --- |
| Operating system, machine | `uname -s`, `uname -m` | Linux and the architecture, or a clear refusal |
| C library | the `ldd` banner, then `/lib/ld-musl-*`, then `libc.so.6` | glibc or musl; "neither" is a refusal, never a guess |
| SSE4.2, POPCNT | an x86 `flags:` line in `/proc/cpuinfo` | **Required** by every x86-64 build, baseline included |
| AVX2 | the same line | Its absence selects the `-baseline` build |
| `libstdc++.so.6` | the standard library directories | Required by the musl build |

Only an x86 `flags:` line is read, never an ARM `Features:` one. An emulated
x86-64 container reports `x86_64` from `uname` and its ARM host's `Features`
line, and reading that as an x86-64 CPU's feature set would be reading the
wrong machine: such a container is refused as *undetermined* — "it reports an
x86-64 machine but no x86-64 CPU feature set" — which is deliberately a
different finding from a CPU that described itself and lacks SSE4.2.

The musl executable is dynamically linked against `libstdc++`, which Alpine does
not ship by default: the feasibility study reproduced `Error loading shared
library libstdc++.so.6` on Alpine 3.20 and its disappearance after
`apk add libstdc++`. The Factory treats that as a **compatibility prerequisite
of the repository's own environment**. It reports the missing library and
installs nothing — it does not add system libraries to a repository's
development environment, and it does not modify the repository's runtime
dependencies to make its own runtime work.

### Host artifact acquisition and the cache

```
storage/factory/artifacts/opencode/        FACTORY_OPENCODE_CACHE
└── 2.7.0/
    ├── linux-arm64/
    │   ├── opencode          the verified executable, 268 MB, mode 0755
    │   └── manifest.json     version, target, asset, both digests, size, timestamp
    └── linux-x64/
        └── …
```

The cache is the Factory's own directory, outside every repository checkout and
every workspace, and it is **not** shared writable state inside a container —
nothing in a container can reach it. Acquisition is deliberately boring:

- The download goes to the **approved distribution source only**. A URL that
  does not begin with an entry in `factory.opencode.sources` is refused before
  anything is requested, and only HTTPS sources count.
- It is bounded by `FACTORY_OPENCODE_DOWNLOAD_TIMEOUT` and streamed to a
  temporary path inside the cache entry.
- It is verified against the **approved** digest. A mismatch — a corrupt
  transfer, a truncated body, or content that is not what was approved — is
  discarded, never retried and never accepted.
- The executable is extracted, the completed artifact is renamed into place, and
  the 128 MB archive is discarded: a digest answers a question once.
- **Nothing partial is ever visible.** A reader finds either a complete verified
  artifact or nothing.
- A verified artifact is **reused**, which is what lets a second workspace — and
  a hundredth — install without touching the network. Reuse is not taken on
  trust, and it is reconciled against two different things: the cached
  executable is re-hashed against its own manifest, **and** the artifact that
  manifest describes has to be the one approved *now* — the same version, the
  same distribution target, the same release asset and the same archive digest.
  An internally consistent entry is not enough. An administrator who corrects a
  digest, withdraws an artifact or re-approves a re-tagged release changes what
  is approved without changing the version, and an entry that still agrees with
  itself would otherwise go on being served as though nothing had happened. Such
  an entry is a miss, and the next fetch obtains and verifies the approved
  artifact.
- Concurrency is handled by **one lock file** per cache entry (`flock`). Two
  workers asking for the same artifact produce one download, and the second
  finds it published. There is no distributed lock, no Redis and no artifact
  database.
- Nothing is ever deleted. Older releases stay until an administrator removes
  them; there is no retention or cleanup policy.

Two digests are kept rigorously apart. The **archive digest** is what the
release publishes and what authorises the download; the **executable digest** is
what the extracted file hashes to, and it is the one every installed runtime is
later verified against. For v2.7.0 on `linux-arm64` those are
`15ed34eb…b498a` and `e29b27b0…1458e` respectively.

### Safe archive extraction

The release archive contains exactly one regular file. The extractor reads the
gzip stream, parses the 512-byte ustar headers itself, and will produce only
that one file — so absolute paths, `..`, nested directories, directory
prefixes, symbolic links, hard links, device nodes, FIFOs, GNU long-name
extensions, pax headers, a second member and an unexpected name all fail the
same check and abort the acquisition. Extraction happens on a temporary path
inside the cache entry, never into the application or a workspace, and the
extracted file is hashed before it is published. No downloaded script is ever
executed: the `https://opencode.ai/v2/install | bash` installer is not used.

### Container installation

```
/opt/factory/bin/opencode      root:root, mode 0755
```

Installation uses the mechanism the feasibility study demonstrated — `docker cp`
and narrowly scoped `docker exec` — against the container Docker confirms is
this workspace's:

1. The recorded environment is validated: a usable container identity, identity
   labels that name **this** workspace, a non-empty development user that is not
   `root`, and an installation path inside a Factory runtime directory. No
   container identifier and no host path is accepted from a caller; the
   installation target is the Factory's own persisted workspace identity.
2. The container is re-inspected and re-confirmed: it exists, it is running, it
   carries this workspace's labels, and it was created from this workspace's
   checkout. An environment that is gone is **reported, never recreated** —
   nothing here provisions, rebuilds or reprovisions anything.
3. The container's platform is read, and the distribution target follows from it.
4. The Factory runtime directory is created as root, refusing to follow a path
   component that has been replaced with a symbolic link.
5. The verified host artifact is transferred straight into that root-owned
   directory — not through `/tmp`, which a repository's own container can reach.
6. As root, and only for this: the file is given to `root:root`, made mode
   `0755`, and moved into the approved location.
7. Its digest is re-read **inside** the container and must equal the host
   artifact's executable digest.
8. The **existing development user** runs it: `/opt/factory/bin/opencode
   --version`, with `OPENCODE_DISABLE_AUTOUPDATE=1` delivered by name rather
   than as a command-line argument, and the reported version must be the
   expected one.
9. No OpenCode process may be running in the container afterwards.

Nothing in the repository participates or changes: no source file, no
dependency, no Dev Container definition, no startup script, no Git
configuration. Root is used for exactly two operations, both confined to
`/opt/factory`, and ordinary OpenCode execution never uses it.

### The stray-daemon hazard

Any OpenCode CLI invocation that omits `--standalone` or `--server` **starts a
persistent background service on a random port and leaves it running** — that is
the default, and the feasibility study reproduced it. Version verification uses
`--version` alone, which starts nothing, and the installation then asserts that
no process whose `argv[0]` is `opencode` is running in the container. A stray
service is reported as a failure.

**Absence is established, never inferred.** A probe that did not succeed, a
container with no readable process table, and a probe whose output is not one of
the two answers it is allowed to give are each their own reported failure
(`runtime_state_unknown`) — none of them is read as "no runtime is running".
That distinction is what stops a configuration change from landing on a live
runtime, and it is why configuring a workspace refuses to proceed when the
runtime's state cannot be confirmed.

So the probe reports how much of the process table it actually read, not only
what it found there. Three things make a "no" uncertain rather than confirmed:

| Condition | Why absence cannot be claimed |
| --- | --- |
| A process entry that is still present and still unreadable | An unreadable entry is not an absent runtime. Entries whose directory has gone are the ordinary race in which a process exits between the listing and the read — those are not counted, and do not fail anything |
| The probe cannot find its own process in what it enumerated | Then what it enumerated is not this container's processes, and nothing it reports means anything |
| `/proc` is mounted with `hidepid` | Another user's runtime is not merely unreadable, it is not listed at all, so there is not even an entry to count |

A *sighting* is never uncertain: `running=yes` is reported as a stray service
whatever else the probe could not read. None of this stops or owns a running
server — establishing whether one is there is a different thing from owning it.

### Installation identity and version pinning

Each installation is recorded beside the workspace, outside the repository
checkout:

```
{workspace}/opencode/installation.json
{workspace}/repository/              ← untouched
```

```json
{
    "workspace_id": "01MB…",
    "container_id": "9de74d279b5b…",
    "version": "2.7.0",
    "target": "linux-arm64",
    "executable_sha256": "e29b27b0…",
    "path": "/opt/factory/bin/opencode",
    "development_user": "vscode",
    "installed_at": "2026-12-30T…",
    "asset": "opencode-linux-arm64.tar.gz",
    "archive_sha256": "15ed34eb…"
}
```

The last two are the installation's **provenance**: which release artifact the
executable came out of. Version pinning and artifact approval are two different
statements, and the Factory keeps them apart. A workspace pinned to an older
version keeps it and its artifact is not reconciled against an approval that no
longer concerns it. A workspace on the *approved* version is reconciled: if the
administrator has since changed that version's approved digest or asset, the
executable in the container came from something that is no longer approved, and
that is reported (`installation_not_approved`) rather than passed over. Nothing
is reinstalled or replaced either way.

An installation recorded before provenance was kept cannot be reconciled at all
— the executable's own digest says nothing about which archive it was extracted
from — and that limitation is reported as exactly that. It is never filled in
with a guess, and it never triggers a reinstallation.

There is no runtime installation table and no installation state machine. The
manifest is **not** evidence: whenever the Factory decides whether an
installation can be reused, it establishes what the container actually holds —
the file's existence, its type, its digest, its ownership and mode, and the
version it reports when run — and reconciles the manifest against that, never
the other way round.

**A workspace's runtime is pinned.** Approving a newer release does not upgrade
an existing workspace: `factory:opencode:install` against a workspace that
already has 2.7.0 while 2.8.0 is approved keeps 2.7.0 and says so. Future native
session data may depend on the version a workspace was prepared with, so
upgrading one is not something this milestone does — implicitly or otherwise. A
new workspace gets the approved version.

### Idempotent installation

Repeating an installation is safe. If the executable is there, was recorded for
**this** container, matches the recorded distribution target and digest, and
reports the expected version, the existing installation is returned and nothing
is copied or installed.

Anything inconsistent is reported and left exactly as it is — no silent repair,
no overwrite, no retry:

| Situation | Outcome |
| --- | --- |
| Recorded installation, no executable in the container | `installation_missing` — "a manifest is not proof" |
| Executable present, nothing recorded for this container | `unexpected_installation` — an unrecorded runtime is never adopted |
| Digest no longer matches the record | `executable_digest_mismatch` — left in place for inspection |
| Recorded for another distribution target | `installation_inconsistent` |
| Workspace pinned to another version | `pinned_to_another_version` — the installed version is kept |
| Another process installing into this workspace | `installation_busy` — refused, not interleaved |

Concurrent installation into one workspace is prevented by one lock file beside
the workspace, the same mechanism the artifact cache uses.

### Administrative commands

```sh
# Obtain and verify the approved artifacts for explicitly named targets.
php artisan factory:opencode:fetch --target=linux-arm64 --target=linux-x64

# See what is approved and what this host already holds. Downloads nothing.
php artisan factory:opencode:fetch --list

# Install the approved runtime into an existing prepared workspace.
php artisan factory:opencode:install 01MB3BZ…

# Read and verify what a workspace's runtime actually is. Changes nothing.
php artisan factory:opencode:inspect 01MB3BZ…
```

Targets are named explicitly, never inferred and never "all": a host that only
runs ARM64 containers has no business holding a 268 MB x86-64 executable
because something decided to be helpful.

`factory:opencode:inspect` is **read-only in the strict sense**. It downloads no
artifact, installs nothing, upgrades nothing, repairs no corrupted installation,
starts no server and invokes no AI. It does run the installed executable with
`--version` as the development user, because a manifest is not evidence that an
executable still exists or still matches its digest — and that invocation starts
no service. A workspace with no runtime is a normal answer, not a failure.

None of the three accepts a credential, a download URL, a digest, a version or
a host installation path. `fetch` takes target names; `install` and `inspect`
take one Factory Request identifier.

### Failure behaviour

Every failure is one of a closed list of named failures in
`App\OpenCode\OpenCodeException`, each with its own sentence: unsupported
platform, unsupported CPU, missing runtime dependency, unapproved version,
missing or invalid integrity information, unapproved source, download failure,
archive digest mismatch, unsafe archive content, cache failure, insufficient
space, invalid workspace or container identity, unsafe installation path,
installation failure, executable digest mismatch, version mismatch, runtime
execution failure, stray service, and the reuse failures above. No subprocess
output, no response body and no URL is ever quoted into one; failures are
classified by *how* they failed.

Three guarantees matter more than the list:

- **The prepared workspace is preserved.** Nothing is released, rebuilt,
  removed or repaired because a runtime installation failed.
- **The Factory Request's lifecycle is untouched.** An administrative runtime
  installation that fails does not change the request's status, its
  qualification result, its selected strategy or its preparation record. The
  Factory accepted the work and prepared an environment for it; those are
  different statements from "a 268 MB download failed".
- **Nothing is retried.** Not the download, not the installation, not the
  repair — there is no repair.

### Ownership, and the limits of it

The executable is root-owned and mode `0755` so that ordinary unprivileged work
inside the container cannot modify the runtime by accident or in passing. That
is the whole of the claim.

**Root-owned is not tamper-proof.** The development user in a repository's own
Dev Container typically has `sudo` — the Factory's own definition uses
`sudo chown` in its `onCreateCommand`, and `sudo -n true` succeeds as `vscode`
in its prepared container — so repository-controlled code that runs inside that
container can obtain root and replace the executable. Runtime integrity
verification establishes **what the executable was at the moment it was
verified**; it is not protection against arbitrary privileged
repository-controlled code.

This milestone does not change that. Sudo is not removed, the Development
Environment Contract is unchanged, and no new security framework is introduced.
The Factory continues to operate against **trusted repositories**, which is the
assumption the whole system already rests on; see [Security boundaries and trust
assumptions](#security-boundaries-and-trust-assumptions).

### Factory Doctor

`php artisan factory:doctor` reports the engineering runtime's **configuration**,
read-only like everything else it does:

```
OpenCode release          v2.7.0, 6 approved artifacts (linux-arm64, …)   PASS
OpenCode artifact cache   /var/lib/factory/artifacts/opencode             PASS
OpenCode cache capacity   12.6 GiB available (about 270 MiB per artifact)  INFO
```

It checks the approved version, that every approved artifact names one asset
and one 64-character digest from an approved distribution source, and that the
cache location is absolute and could be written to. It **does not** download an
artifact, install anything into any container, or ask whether any workspace has
a runtime — and an uninstalled runtime never fails a host's diagnostics or stops
administrative workspace management from working. There is no OpenCode server
health check, because there is no server.

### Disk footprint

| Thing | Size |
| --- | --- |
| Release archive (`linux-arm64`) | 128,954,484 B (~123 MiB), discarded after extraction |
| Executable, glibc | **268,225,528 B (~256 MiB)** |
| Executable, musl | 263,527,528 B (~251 MiB) |
| Per host | one executable per approved release and target |
| Per container | one copy, ~270 MiB of writable space |

A host that prepares many workspaces pays ~256 MiB once and ~256 MiB inside each
container. Nothing deduplicates the in-container copies, and nothing deletes
them: releasing a workspace's environment removes its container, and the copy
goes with it.

### What the integration exercise established

Against the real pinned release and real Factory-prepared Dev Containers on
**linux/arm64 under Docker Desktop on macOS** (Docker Engine 23.0.5, Dev
Container CLI 0.93.0):

| # | Demonstrated |
| --- | --- |
| 1 | `opencode-linux-arm64.tar.gz` downloaded from the official release location |
| 2 | Archive SHA-256 `15ed34eb…b498a` verified against the approved digest; provenance verified with `gh attestation verify` (repo `anomalyco/opencode`, workflow `release.yml`, commit `970b8e7a…`) |
| 3 | The single executable extracted safely by the header-parsing extractor |
| 4 | Executable SHA-256 `e29b27b0…1458e` recorded — the same digest the feasibility study measured |
| 5 | A prepared workspace received it at `/opt/factory/bin/opencode`, `root:root`, mode `0755`, digest identical inside the container (install took ~7.5 s) |
| 6 | `opencode --version` run as `vscode` reported **`opencode v2.7.0`** |
| 7 | The checkout was unaffected: same commit, same branch, no `.opencode` directory, `git status` unchanged |
| 8 | Repeated installation reused the existing installation and transferred nothing |
| 9 | A second independent workspace installed from the host cache with **no download** (~9.4 s) |
| 10 | Tampering with one workspace's executable was reported — not repaired, not overwritten — and the other workspace verified clean |
| 11 | No OpenCode process remained in any container after verification |
| 12 | `php artisan factory:workspace:release` still released an environment, leaving the checkout and the installation record on disk |

**All six approved digests were verified against the real release.** Every
`linux-*` artifact was fetched and extracted on this host, and each archive
matched its approved SHA-256. The x64 and x64-baseline archives are
byte-identical upstream, and so are the executables they contain
(`bf3ddd8c…` for glibc, `a5aec7b8…` for musl).

**musl was exercised in both directions, for real.** Against an Alpine 3.20 dev
container:

- Without `libstdc++`, installation was refused before anything was downloaded —
  "the Factory does not add system libraries to a repository's development
  environment" — and nothing was installed.
- With `libstdc++` declared in the repository's own Dockerfile, the Factory
  selected `linux-arm64-musl`, installed executable `7930b026…fab40`, and
  `vscode` ran it: **`opencode v2.7.0`**.

**Native Linux/AMD64 remains unverified, and emulation did not substitute for
it.** An emulated linux/amd64 container was prepared to see how far the x86-64
path would go, and it produced a finding rather than a result: under Docker
Desktop on Apple Silicon such a container reports `x86_64` from `uname` while
`/proc/cpuinfo` carries the ARM **host's** `Features` line. Nothing in it
describes an x86-64 CPU, so the Factory now refuses it as *undetermined* —
distinct from a CPU that reported itself and lacks SSE4.2, which would send an
operator after the wrong thing. No x86-64 OpenCode executable has ever been
executed, natively or otherwise; that remains the outstanding acceptance test
for the intended VPS.

**Sudo was confirmed, not assumed.** `sudo -n true` succeeds as `vscode` in the
Factory's own prepared container, and replacing the root-owned executable from
inside the container was reproduced deliberately: the Factory detected it by
digest and refused to install over it. That is exactly the limit described in
[Ownership, and the limits of it](#ownership-and-the-limits-of-it).

No GitHub PAT was used: the exercise ran against local clones. No provider
credential was supplied, no model was invoked, and no AI expenditure occurred.

### Runtime limitations

- Native Linux/AMD64 is unverified, and Linux/ARM64 has been exercised only
  under Docker Desktop on macOS, never on a Linux Docker Engine; see above.
- No x86-64 OpenCode executable has ever been executed. An emulated x86-64
  container does not report an x86-64 CPU feature set and is refused as
  undetermined, so emulation cannot stand in for the missing test.
- Nothing upgrades an existing workspace's runtime. There is no upgrade command,
  and a workspace pinned to an older approved version keeps it until its
  environment is replaced.
- Nothing deletes a cached artifact, an in-container executable or an
  installation record.
- There is no automatic installation repair and no automatic retry of anything.
- Installation is not part of the request pipeline: it is an administrative
  command, and no Factory Request installs a runtime by becoming `prepared`.
- Everything after configuration — sessions, event interpretation, engineering
  invocation, token accounting and publishing — is not implemented.
  Configuration and credentials are the [next
  chapter](#engineering-runtime-configuration-and-credentials--opencode-2).

## Engineering runtime configuration and credentials — OpenCode 2

**Implemented.** The Factory configures the OpenCode runtime it installed, with
its own administrator-owned native configuration, and can construct the
invocation-scoped environment — isolated native state, controlled runtime
settings, explicitly selected engineering credentials — that a private server
will later be started with. Nothing here starts a server, creates a session or
invokes a model.

### Administrator-owned native configuration

OpenCode already has a configuration system — providers, models, variants,
prices, agents, subagents, permissions, policies — and the Factory uses **that
system's own document** rather than re-expressing any of it in PHP. There is no
provider registry, no model registry, no agent abstraction, no configuration
inheritance and nothing about any of it in the database.

One document, administrator-owned, on the Factory host:

```
resources/opencode/opencode.json            the shipped baseline
FACTORY_OPENCODE_CONFIG=/etc/factory/…      an alternative trusted location
```

Where that document is read from comes from Factory configuration and from
nowhere else. It never originates in a Factory Request payload, a repository
checkout, an engineering prompt, a model's output or a command argument — the
administrative commands take a Factory Request identifier and nothing else.

**Format: plain JSON.** OpenCode also reads JSONC, and the Factory deliberately
does not. Stripping comments with a regular expression is unreliable against
strings that contain `//`, and taking a parser dependency for an optional syntax
is not worth it when the administrator can write JSON. A `.jsonc` path, and a
document that does not parse as JSON, are both refused with that explanation.

### What the Factory validates, and what it cannot

Before a document is transferred anywhere, the Factory establishes
**mechanically** that:

| Check | What it means |
| --- | --- |
| Structure | It is a JSON object with `providers`, `agent` and `policies` |
| Format | It is OpenCode **2** (`provider` rather than `providers` is refused as OpenCode 1), and declares no `experimental` settings, which v2.7.0 silently ignores |
| Providers | Every provider has models; every model's capability keys are ones the runtime accepts |
| Models | `model` and `small_model` resolve to a declared provider and model, and any `#variant` the model declares |
| Agents | Every agent has a supported mode, at least one is primary, and every agent model reference resolves |
| Permissions | Every permission action is one the runtime accepts, and no agent's rule *ordering* resolves a Factory-mandated restriction to `allow` |
| Policies | Each mandatory action is denied for **every** resource (`"resource": "*"`) by an explicit rule, followed only by exceptions that each name one resource exactly — a later broad rule, or a later wildcard allow, is refused |
| Providers vs policies | Every declared provider is explicitly allowed; the built-in `opencode` provider is denied unless deliberately declared |
| Integrations | Every declared MCP server and plugin has a policy allowing it |
| Credentials | Every referenced variable is a permitted engineering credential name |
| Credential literals | No credential-shaped value anywhere, and a credential field holds only an `{env:NAME}` reference |

**That is not the effective runtime configuration.** OpenCode resolves its own
configuration, and only a running server can report what it resolved. Everything
in this chapter describes what the Factory *installed*; verifying what OpenCode
*resolves* belongs to the server lifecycle milestone, and this README does not
claim otherwise. (What the integration exercise did verify against a real
temporary server is recorded under [Native configuration behaviour actually
verified](#native-configuration-behaviour-actually-verified).)

**Two silent failures are refused rather than passed on.** Both were found
against the real v2.7.0 runtime in this milestone's integration exercise, and
both fail without an error message of any kind:

- A model carrying an **unsupported capability key** makes the *whole provider*
  fail to resolve. `capabilities.reasoning` is such a key — an obvious thing to
  write, and it silently removes the provider, every model reference to it and
  every agent that uses one. Accepted: `tools`, `temperature`, `input`,
  `output`, `attachment`, `vision`, `thinking`, `cache`, `audio`, `video`,
  `pdf`.
- An agent carrying an **unsupported permission action** is dropped entirely —
  `GET /api/agent/{id}` answers `AgentNotFoundError` — so a rule written to
  *restrict* an agent removes it instead. `permission.websearch` and
  `permission.question` are such actions. Accepted: `read`, `edit`, `write`,
  `patch`, `shell`, `bash`, `subagent`, `task`, `agent`, `webfetch`, `fetch`,
  `opencode_api`, `external_directory`, `glob`, `grep`, `list`, `todo`,
  `skill`, `command`. Note that `webfetch` remains a valid permission action
  even though v2.7.0's release notes removed the webfetch *tool*.

No configuration schema is downloaded at runtime, ever.

### System configuration authority

The configuration is installed at:

```
/etc/opencode/opencode.json      root:root, mode 0644, inside the container
```

This is the only delivery mechanism demonstrated to be un-liftable by
repository-controlled configuration. The feasibility study established the
difference and this milestone reproduced it: policies delivered through
`OPENCODE_CONFIG_CONTENT` **can be lifted** by a repository-local
`opencode.json`; the same policies delivered at the system path cannot.

Installation is narrow and refuses rather than repairs:

- The container is the one this workspace's prepared environment recorded,
  re-confirmed with Docker, and it must already have a verified OpenCode
  installation — configuring a workspace **never installs a runtime**; a missing
  one is reported as the prerequisite it is.
- No OpenCode process may be running, and its absence must be *established*
  (see [the stray-daemon hazard](#the-stray-daemon-hazard)).
- `/etc` is examined — it must not be a symbolic link — and never modified.
  Only `/etc/opencode` is created. Nothing else under `/etc` is read or written.
- The document is staged into `/etc/opencode/.opencode.json.incoming` and moved
  into place atomically, root-owned, mode 0644, and then read back and hashed
  inside the container.
- A symbolic link at the destination or on its directory stops the installation
  rather than being followed.
- **An existing configuration this Factory did not install is a clear
  operational failure** (`unmanaged_configuration`). It is never overwritten,
  merged or adopted; it waits for an administrator.
- A configuration whose digest no longer matches what the workspace recorded is
  reported (`configuration_modified`) and left in place for inspection. During
  this milestone's own integration exercise an out-of-band edit to
  `/etc/opencode/opencode.json` was caught by exactly this check.

Repository configuration is **never merged into the Factory baseline**, and the
baseline is never derived from anything the repository contains.

### Repository configuration isolation

`OPENCODE_DISABLE_PROJECT_CONFIG=1` is set for every Factory-managed invocation.
It is defence in depth and **not** the mechanism: mandatory policy authority
rests on the system path, precisely because the study showed that policies
delivered by environment variable can be lifted by repository configuration.

The invocation environment also stops the runtime inheriting configuration
discovery from anywhere else. Ambient `OPENCODE_CONFIG`, `OPENCODE_CONFIG_DIR`,
`OPENCODE_CONFIG_CONTENT`, `OPENCODE_DB`, `OPENCODE_MODELS_URL`,
`OPENCODE_SERVER_PASSWORD`, every ambient provider key and both ambient GitHub
tokens are **removed from the command's environment** — `docker exec` inherits
the container's own environment, so a variable the container already has is not
absent merely because the Factory did not set it.

**Removed, not blanked.** This milestone's integration exercise established that
the distinction is real: with `OPENCODE_DB` set to an *empty string*, v2.7.0
created its data directory without an execute bit and then died with "unable to
open database file". An empty value is not the absence of a value, so the
Factory unsets these variables for the command (`env -u NAME …`), which puts
only names in the argument list and reads nothing from the host.

**Repository-owned instructions remain the repository's.** `AGENTS.md` and
similar instructional content legitimately belongs to the repository and
influences what the agent is *told*; providers, models, endpoints, policies,
permissions, plugins, MCP servers and storage locations are runtime
configuration and come from the system path. Whether disabling project
configuration also disables native repository *skills* and *commands* is
**unverified** — the Factory does not re-enable project runtime configuration to
find out, and that verification is listed as a prerequisite for the server
lifecycle milestone.

### Providers and models are configuration, not code

Adding a supported provider is **a block of native configuration and one
credential mapping**. No PHP changes, no provider adapter, no API client, no
registry entry. The Factory contains no provider-specific code of any kind, and
no model identifier or price is hardcoded anywhere in it.

The shipped baseline configures DeepSeek. `resources/opencode/examples/providers.example.json`
documents DeepSeek, OpenRouter, Anthropic, OpenAI and a custom OpenAI-compatible
endpoint together, and `resources/opencode/examples/simulated.example.json`
configures the `sim` provider the engineering-invocation experiments run
against. Neither is loaded by anything:

```jsonc
{
  "providers": {
    "deepseek":   { "name": "DeepSeek", "env": ["FACTORY_ENGINEERING_DEEPSEEK_API_KEY"],
                    "package": "@opencode/ai/providers/openai-compatible",
                    "settings": { "baseURL": "https://api.deepseek.com",
                                  "apiKey": "{env:FACTORY_ENGINEERING_DEEPSEEK_API_KEY}" },
                    "models": { "deepseek-flash": { "name": "DeepSeek Flash",
                                "capabilities": { "tools": true },
                                "cost": { "input": 0.3, "output": 1.2 },
                                "limit": { "context": 1000000, "output": 65536 } } } },
    "openrouter": { "env": ["FACTORY_ENGINEERING_OPENROUTER_API_KEY"],
                    "settings": { "apiKey": "{env:FACTORY_ENGINEERING_OPENROUTER_API_KEY}" },
                    "models": { "anthropic/claude-sonnet-4.5": { … } } },
    "anthropic":  { "env": ["FACTORY_ENGINEERING_ANTHROPIC_API_KEY"],
                    "settings": { "apiKey": "{env:FACTORY_ENGINEERING_ANTHROPIC_API_KEY}" },
                    "models": { "claude-sonnet-4-5": { "variants": [ { "id": "thinking", … } ] } } },
    "openai":     { "env": ["FACTORY_ENGINEERING_OPENAI_API_KEY"],
                    "settings": { "apiKey": "{env:FACTORY_ENGINEERING_OPENAI_API_KEY}" },
                    "models": { "gpt-4.1-mini": { … } } },
    "internal":   { "name": "Internal gateway", "env": ["FACTORY_ENGINEERING_INTERNAL_API_KEY"],
                    "package": "@opencode/ai/providers/openai-compatible",
                    "settings": { "baseURL": "https://ai.example.internal/v1",
                                  "apiKey": "{env:FACTORY_ENGINEERING_INTERNAL_API_KEY}" },
                    "headers": { "X-Factory-Client": "dark-factory" },
                    "models": { "coder": { … } } }
  }
}
```

Every provider must also be allowed by a policy, and every provider it declares
must have a credential mapping. Neither is inferred.

**Prices are the administrator's, and they are not production prices.** OpenCode
computes cost from the `cost` metadata in its own configuration, not from
provider responses, so a configured price that differs from the contract
produces a confidently wrong number. The baseline's figures are the published
list prices at the time it was written; the examples use zeros deliberately.
Verify them against your own contract before relying on any cost figure, and
expect to revisit them — nothing in the Factory updates a price.

The baseline's are DeepSeek's **peak** rates, read from its
[pricing page](https://api-docs.deepseek.com/quick_start/pricing) on 2027-01-01.
Off-peak rates are half of them and one flat price cannot say both, so an
estimate for off-peak work is about twice the charge. An invocation keeps the
prices it ran with: changing these alters no earlier estimate.

**No silent fallback.** Only administrator-approved providers and models are
available: a provider nothing allows is refused at validation, and the default
and small model must both resolve to an allowed provider.

### Agents, subagents and the internal small model

Primary agents and native subagents are OpenCode's own, defined in the same
document, each with its own model, variant, instructions and permissions. The
baseline ships one primary and two subagents as an illustration — not as the
Factory's eventual engineering strategy:

```jsonc
"agent": {
  "factory-primary":  { "mode": "primary",  "model": "deepseek/deepseek-flash#non-thinking", "prompt": "…", "permission": { … } },
  "factory-explorer": { "mode": "subagent", "model": "deepseek/deepseek-flash#non-thinking", "prompt": "…", "permission": { … } },
  "factory-reviewer": { "mode": "subagent", "model": "deepseek/deepseek-flash#high", "prompt": "…", "permission": { … } }
}
```

`deepseek-flash` thinks unless told not to, so every reference names a variant:
`non-thinking` for the primary agent, the explorer and title generation, `high`
for the reviewer.

`small_model` is **required**, explicitly, and that is a Factory restriction
rather than an OpenCode one. OpenCode makes an automatic title-generation call
on every prompt; without a configured small model that call consumes the
engineering model. The primary engineering model is never the only model that
can spend tokens during an invocation.

There is no custom subagent orchestration, no Laravel job per agent, no
automatic model selection and no model routing.

### Mandatory policies versus agent permissions

They are different layers and the Factory uses both for different things.

| Layer | Expresses | Enforced against |
| --- | --- | --- |
| **`policies`** in system configuration | Mandatory administrator restrictions | Everything; cannot be out-ordered, cannot be lifted from project configuration |
| **`permission`** on an agent | How a *cooperating* agent's own tools behave | A cooperating agent; defeated by rule ordering |

The baseline's mandatory policies deny by default and allow explicitly:

```jsonc
"policies": [
  { "action": "provider.use",        "resource": "*", "effect": "deny" },
  { "action": "mcp.use",             "resource": "*", "effect": "deny" },
  { "action": "plugin.use",          "resource": "*", "effect": "deny" },
  { "action": "integration.connect", "resource": "*", "effect": "deny" },
  { "action": "tool.use", "resource": "external_directory:*", "effect": "deny" },
  { "action": "tool.use", "resource": "webfetch:*",     "effect": "deny" },
  { "action": "tool.use", "resource": "websearch:*",    "effect": "deny" },
  { "action": "tool.use", "resource": "opencode_api:*", "effect": "deny" },
  { "action": "tool.use", "resource": "shell:git push*",   "effect": "deny" },
  { "action": "tool.use", "resource": "shell:git remote*", "effect": "deny" },
  { "action": "tool.use", "resource": "shell:gh*",         "effect": "deny" },
  { "action": "provider.use", "resource": "deepseek", "effect": "allow" }
]
```

**The built-in `opencode` provider is denied.** It ships enabled, points at a
third party with a public key, and would make outbound calls the Factory never
asked for. Deny-by-default covers it; a configuration that re-enables it by
accident is refused, and it can still be enabled *deliberately* by declaring it
as a provider and allowing it.

### Permission ordering

Native permission and policy rules are evaluated **last-match-wins, with no
specificity rule**. A trailing `"*": "allow"` silently defeats every earlier
restriction — the feasibility study found this the hard way, and it is the
strongest practical argument for putting mandatory limits in `policies`.

So the Factory does not search a rule list for a deny; it *evaluates* the list
the way the runtime does. A configuration whose mandatory policies do not
actually resolve to deny is refused, and so is an agent whose own rules resolve
a Factory-mandated restriction to `allow` — not because the runtime would obey
them (the policy still denies), but because such a configuration says the
opposite of what its author meant. The baseline is written broad-first,
deny-last for exactly that reason:

```jsonc
"shell": { "*": "allow", "git remote*": "deny", "git push*": "deny", "gh*": "deny" }
```

Initial engineering permissions allow reading and modifying repository files,
running development commands and tests, local Git operations and native subagent
invocation. **Remote publishing is disabled**, at both layers, except for an
invocation [authorised to publish](#publishing-capabilities--opencode-2).

Native tool policies are not network or filesystem containment. A shell command
the agent is allowed to run — a Makefile target, a test, a repository-owned
script — can do anything the development user can do, regardless of what the
agent's own tools may do. The container is the containment boundary.

### Dedicated engineering credentials

Engineering provider keys are separate from the Laravel AI qualification
credentials, and separate **by name**:

```
FACTORY_ENGINEERING_DEEPSEEK_API_KEY
FACTORY_ENGINEERING_OPENROUTER_API_KEY
FACTORY_ENGINEERING_ANTHROPIC_API_KEY
FACTORY_ENGINEERING_OPENAI_API_KEY
```

These are examples, not a closed list: `factory.opencode.credentials` maps the
variable name the *native configuration* refers to to the host variable its
value is read from, and adding a mapping needs no code change. **Both halves of
a mapping must begin with `FACTORY_ENGINEERING_`** — the credential name inside
the container and the host variable its value is read from. That is what makes
it impossible for a credential mapping to name `PATH`, `HOME`, an XDG path, a
Docker setting, an `OPENCODE_*` control variable or another Factory secret:
constraining only the destination would still have allowed
`FACTORY_ENGINEERING_DEEPSEEK_API_KEY → APP_KEY`, forwarding this Factory's own
application key under a name that looks like a provider credential. Renaming
*within* the namespace is the supported case, for an operator whose secret store
uses different names.

The dev container tooling's permanent prohibition on forwarding `OPENAI_API_KEY`,
`ANTHROPIC_API_KEY`, `APP_KEY`, `GH_TOKEN`, the database credentials and the
rest **is not relaxed** to accommodate engineering work. A configuration that
refers to one of those names is refused with that explanation.

Credentials are referred to natively and never embedded: `providers.<id>.env`
declares the name, and `{env:NAME}` substitutes the value.

### Credential selection and delivery

Which credentials an invocation needs is resolved from the configuration itself:
the selected primary agent's model, **every permitted subagent's model** —
because a subagent may delegate to another — the default model, and the small
model OpenCode uses internally. It is a simple, explicit superset, not a
permission graph.

An explicit administrator-approved provider set is a **check, not a filter**: a
selection that excludes a provider the configuration requires is refused
(`inconsistent_provider_selection`) rather than quietly intersected into an
apparently complete set of credentials for an invocation that cannot run. A
selected agent identifier is likewise checked against the configuration's
declared *primary* agents (`unknown_primary_agent`); an unrecognised one is
never fallen back from. Which providers a running server actually resolves is a
separate claim, and the server lifecycle establishes it.

- A provider nothing selects needs no credential, and a missing one for it is
  not an error.
- A **missing required** credential is an operational failure raised before a
  server exists and long before a model executes.
- Nothing ever falls back to forwarding every secret in the Factory
  environment: only names the configuration actually refers to are looked up at
  all.

Delivery is per invocation, through the form the feasibility study measured:

```sh
docker exec --env FACTORY_ENGINEERING_DEEPSEEK_API_KEY …     # value from the client's environment
docker exec --env NAME=value …                               # NEVER for a secret: it leaks into host ps
```

Non-secret settings are the exception, and deliberately: `HOME` and the XDG
paths are variables the Docker *client* itself reads, so they cannot be taken
from the client's own environment without re-pointing the client — they are
given inline, where they appear in the host process table, which is acceptable
for a state directory and never for a credential.

### Credentials at rest, and what that does not protect

| Place | Credential |
| --- | --- |
| Installed `/etc/opencode/opencode.json` | **Never** — only `{env:NAME}` |
| Workspace configuration record and snapshot | **Never** |
| Configuration fingerprint | **Never**, and no hash of one either |
| Command-line arguments, host or Docker | **Never** |
| Queue messages, database records, logs, exception messages | **Never** |
| Administrative output and Doctor | Presence only — `present` / `absent` |
| `/proc/<pid>/environ` inside the container | **Yes, and readable** |

**Invocation-scoped delivery bounds a credential's lifetime and its blast radius
to one container. It does not hide it.** Every process in that container running
as the development user can read the OpenCode server's environment — including
repository-controlled code the engineering runtime executes. It also does not
revoke a credential that repository code has already copied somewhere.

One further caveat, verified rather than assumed: `GET /api/model/default`
**discloses the resolved `settings.apiKey`**. A configuration file containing an
environment placeholder does not make the *resolved* runtime configuration safe
to log.

The engineering runtime receives no remote authentication, and every ambient
GitHub, askpass and SSH agent variable is removed from its environment. The one
exception is an invocation [authorised to
publish](#publishing-capabilities--opencode-2).

### Native workspace state

```
/opt/factory/
    bin/opencode                 root-owned, mode 0755
    state/opencode/              vscode-owned, mode 0700
        home/ config/ data/ cache/ state/
```

`HOME` and the XDG directories of the OpenCode process point into that tree, so
native session data lives outside the repository checkout and outside the
development user's ordinary home. The checkout's own `$HOME` is not changed —
development tools that depend on it are unaffected, because nothing permanent
about the container's environment is modified; only the Factory's own
invocations get the redirected one.

Preparation is additive and idempotent: a directory that already exists is left
alone, its contents are never read, removed or replaced, and ownership is set on
the directories themselves rather than recursively. **Existing session data
survives repeated configuration**, and state survives private server restarts.

Isolation between workspaces rests on **separate containers and therefore
separate state**, never on native project identity: the study found two
workspaces producing the *same* project id, because every Factory checkout is
mounted at the same path. Never share an OpenCode data directory between
workspaces.

**State belongs to the prepared container.** Releasing an environment removes the
container and the native session data goes with it; the checkout, the
installation record, the configuration record and the credential-free snapshot
all stay on disk. No persistent Docker volume and no session backup is
introduced.

### Configuration fingerprints

A deterministic SHA-256 over the intended non-secret configuration: providers
and endpoints, model definitions, variants, prices, capabilities, agent and
subagent definitions, instructions, permissions, policies, approved plugins and
integrations, the default and small model, and the runtime isolation settings.

- **Nothing is sorted.** Document order is preserved, because order is
  semantically significant here — rules are last-match-wins — and a fingerprint
  that survived a reorder would be a fingerprint that survives a change in
  meaning.
- Reformatting the document does not change it; changing a price, an endpoint, a
  model, an instruction, a permission or a policy does.
- **Rotating an API key does not change it.** The document holds names, not
  values, so a rotation is not a configuration change.
- No secret value and no hash of a secret value is in it.
- It identifies the configuration, not the container: the same approved
  configuration fingerprints identically in every workspace.

Three identities are kept apart and never conflated: the **executable version
and digest** (runtime identity), the **installed configuration digest** (the
exact bytes at `/etc/opencode/opencode.json`), and the **configuration
fingerprint** (what was configured). None of them is a fingerprint of the
effective runtime configuration, which only a running server can report.

### The workspace's own record

```
{workspace}/opencode/installation.json     which runtime (previous chapter)
{workspace}/opencode/configuration.json    which configuration
{workspace}/opencode/opencode.json         a credential-free snapshot of what was installed
{workspace}/repository/                    ← untouched
```

```json
{
    "workspace_id": "01MB…",
    "container_id": "a362f814403c…",
    "version": "2.7.0",
    "executable_sha256": "e29b27b0…",
    "system_path": "/etc/opencode/opencode.json",
    "configuration_sha256": "7ddac4e7…",
    "fingerprint": "ec5a5671…",
    "state": { "home": "/opt/factory/state/opencode/home", "…": "…" },
    "providers": ["deepseek"],
    "agents": { "factory-primary": "primary", "factory-explorer": "subagent", "factory-reviewer": "subagent" },
    "default_model": "deepseek/deepseek-flash#non-thinking",
    "small_model": "deepseek/deepseek-flash#non-thinking",
    "configured_at": "2026-12-31T…"
}
```

It exists so that future instrumentation can say which provider, model,
permission and price configuration an invocation ran under. There is no
configuration table, no configuration history and no version management; the
invocation-level historical snapshot belongs to the instrumentation milestones.

### Configuration lifecycle

Repeating a configuration is safe. If the approved configuration is already
installed, recorded for **this** container and still hashing to what was
recorded, the existing configuration is returned: nothing is transferred, no
native state is recreated and no session data is touched.

If the administrator deliberately changes the approved baseline, running the
command again installs the new one — Factory ownership of that file has already
been established. The workspace's pinned OpenCode version is preserved and the
executable is never upgraded.

| Situation | Outcome |
| --- | --- |
| Approved configuration already installed and verified | reused; nothing transferred |
| Approved baseline deliberately changed | installed; fingerprint and digest change |
| Configuration present, nothing recorded for this container | `unmanaged_configuration` — never overwritten |
| Recorded configuration, no file in the container | `configuration_missing` — a record is not proof |
| Digest no longer matches the record | `configuration_modified` — reported, never repaired |
| An OpenCode process is running | `stray_service` — refused |
| Its absence cannot be established | `runtime_state_unknown` — refused |
| No runtime installed | `runtime_not_installed` — the prerequisite is reported, not installed |
| Another process configuring this workspace | `configuration_busy` — refused, not interleaved |

Concurrent configuration of one workspace is prevented by the same lock file
beside the workspace that installation uses, so installing and configuring
cannot interleave either. There are no distributed locks and no scheduled
reconciliation.

Nothing configures a workspace automatically: becoming `prepared` configures
nothing, and no Factory Request installs a configuration by moving through the
pipeline. A configuration failure never changes a request's status,
qualification result or preparation record.

### Administrative commands

```sh
# Validate and install the approved configuration into a prepared workspace.
php artisan factory:opencode:configure <factory-request>

# Read and verify what a workspace's configuration actually is. Changes nothing.
php artisan factory:opencode:config:inspect <factory-request>
```

Both take a Factory Request identifier and nothing else — no provider, no model,
no path, no credential, and no option of any kind. They use the same service the
engineering invocation code will use.

Inspection displays the installed version, the configuration digest and
fingerprint, the approved providers, the configured agents and their modes, the
default and small model, the native state layout, whether each engineering
credential is present, and the verification outcome. It never displays a
credential value, and it never dumps the configuration document.

### Factory Doctor

```
OpenCode configuration              resources/opencode/opencode.json, 1 provider, 3 agents, 12 policies   PASS
OpenCode configuration fingerprint  ec5a567124db6a36aec85e0dbcb348a82ef509705f51c6b78f0e33ec0f18fc71     INFO
OpenCode system configuration       /etc/opencode/opencode.json, installed per workspace (not checked)    INFO
OpenCode engineering credentials    FACTORY_ENGINEERING_DEEPSEEK_API_KEY absent                           INFO
```

The Doctor reads the administrator-owned document, validates it mechanically,
fingerprints it, and checks that the credential mappings and the container paths
are usable. It contacts no provider, starts no OpenCode, installs nothing into
any container and creates nothing. **A missing optional provider credential is
informational, never a failure** — ordinary repository onboarding and workspace
administration do not depend on any engineering provider being configured.
Credentials are reported by presence and never by value.

### Failure behaviour

Failures are distinguished by what went wrong — invalid configuration,
unsupported format, missing mandatory policy, unresolvable provider or model,
unsupported capability or permission action, unpermitted or missing credential,
invalid credential mapping, unsafe installation path, unmanaged configuration,
unexpectedly modified configuration, native state failure, missing runtime,
active or uncertain runtime, installation failure, integrity failure — and each
says what was left alone. Nothing is repaired, retried or recovered
automatically. No secret value and no configuration content is ever in a
message.
### What the integration exercise established

Against the real pinned release and two real Factory-prepared Dev Containers on
**linux/arm64 under Docker Desktop on macOS** (Docker Engine 23.0.5, Dev
Container CLI 0.93.0), with synthetic canary credentials only:

| # | Demonstrated |
| --- | --- |
| 1 | A workspace with a verified OpenCode 2.7.0 installation received the approved configuration at `/etc/opencode/opencode.json`, `root:root`, mode `0644`, in ~3 s |
| 2 | The configuration is outside the repository checkout — nothing named `opencode.json` exists anywhere in it |
| 3 | The installed file's digest inside the container matched the recorded `7ddac4e7…bb34` exactly |
| 4 | No credential is in the installed file: one `{env:FACTORY_ENGINEERING_DEEPSEEK_API_KEY}` reference, zero credential-shaped values, with a canary key set on the host throughout |
| 5 | `home/ config/ data/ cache/ state/` exist under `/opt/factory/state/opencode`, `vscode`-owned, mode `0700`, and a write probe succeeded in each |
| 6 | Repeated configuration reused the existing one and transferred nothing |
| 7 | A second workspace was configured independently: its own container, its own state (a marker written in one was absent from the other), and the *same* fingerprint — the fingerprint describes the configuration, not the container |
| 8 | A synthetic engineering credential reached a short-lived command, and `docker exec` carried `--env FACTORY_ENGINEERING_DEEPSEEK_API_KEY` with **no value**: no `docker` or `php` process in the host table held it |
| 9 | `APP_KEY`, `FACTORY_INTAKE_TOKEN` and `DB_PASSWORD` were **unset** inside the container, and ambient `ANTHROPIC_API_KEY`, `OPENAI_API_KEY`, `GH_TOKEN` and `OPENCODE_CONFIG` — all set to canary values on the host — did not travel |
| 10 | Inspection reported the fingerprint, providers, agents, models, state layout and `FACTORY_ENGINEERING_DEEPSEEK_API_KEY → present` without exposing its value |
| 11 | Changing one approved price changed both the digest and the fingerprint, the container picked up the new file, rotating the key changed neither, and the baseline was restored deliberately |
| 12 | A whole configuration cycle — repeat, deliberate change, deliberate restore — left all 9,876 checkout files byte-identical, with HEAD and the working branch unchanged |
| 13 | `php artisan factory:workspace:release` released both environments; the checkouts, installation records, configuration records and snapshots all survived |

Two of the component's refusals were demonstrated by accident, which is the best
way to demonstrate one: an out-of-band edit to `/etc/opencode/opencode.json`
during the exercise was caught as `configuration_modified` and refused, and an
empty-valued `OPENCODE_DB` was caught as a runtime failure (see below).

**No real credential was used, no provider was contacted, no model was invoked
and no money was spent.**

### Native configuration behaviour actually verified

A temporary, isolated OpenCode server was started inside one prepared container
**solely to validate native configuration behaviour**, with a synthetic
credential, with the provider pointed at a local stub that serves a model
*listing* and refuses completions, and with the feasibility study's hostile
repository `opencode.json` present in the checkout. It made no model call, and
it was terminated and its death verified before the exercise continued.

The hostile document tried to change the default model, repoint the Factory's
provider at `http://evil.invalid:9/v1`, add a `rogue` provider of its own, widen
the primary agent's permissions, and lift every mandatory policy. What the
running server actually resolved:

| Question | Resolved |
| --- | --- |
| Providers | `deepseek` only, with **the Factory's** `baseURL` |
| The hostile `rogue` provider | **Absent** |
| The built-in `opencode` free-tier provider | **Absent** — denied by policy |
| Default model | `deepseek/deepseek-chat` — the Factory's, not `rogue/evil` |
| Agents | `factory-primary`, `factory-explorer`, `factory-reviewer`, each on its configured model, the reviewer on the `deepseek-reasoner` variant |
| The primary agent's system prompt | The Factory's, not the hostile override |
| Configuration sources | `/etc/opencode/opencode.json` and the Factory's own XDG config directory — the repository's `opencode.json` is **not among them** |
| Resolved permission order | The Factory's, with `git remote*`, `git push*` and `gh*` denied **after** the broad `shell: *` allow, so last-match-wins resolves `git push` to deny. The repository's own `shell: {"*": "allow"}` did not append to it |
| OpenCode credential store | Empty — the environment-delivered key is not persisted |
| Readiness | The provider resolved ~1 s after start |
| Termination | `SIGTERM`, then **zero** `opencode` processes remained in the container |

Also confirmed, and worth restating because it constrains the next milestone:
`GET /api/model/default` returned the **resolved `settings.apiKey`** — the
synthetic credential in plain text. The installed file holds only a placeholder;
the resolved configuration does not.

Two findings came out of this experiment and changed the implementation:

1. **An empty value is not the absence of a value.** With `OPENCODE_DB=""`
   v2.7.0 created its data directory without an execute bit and died with
   "unable to open database file". Neutralising ambient variables with empty
   values was replaced with unsetting them (`env -u`).
2. **Two unsupported configuration keys fail silently.**
   `capabilities.reasoning` on a model removes the whole provider;
   `permission.websearch` (and `permission.question`) on an agent removes the
   agent. Both were in the first draft of the shipped baseline. The baseline was
   corrected and the Factory now refuses both classes of key, with the supported
   vocabularies established by probing the real runtime.

### Remaining limitations

- **The effective runtime configuration is verified only in the narrow sense
  above.** Everything the Factory installs is mechanically validated; what
  OpenCode resolves for a *production* invocation is still unestablished. The
  [server lifecycle chapter](#engineering-runtime-server-lifecycle--opencode-2)
  starts a server and says in as many words that it does not establish it
  either; the [runtime readiness
  chapter](#engineering-runtime-readiness--opencode-2) establishes what a
  *running* server resolved, against a synthetic credential.
- **No live provider has ever been called.** Provider resolution was verified
  against a local stub; real endpoints, real authentication and real pricing are
  unverified.
- **Linux/amd64 remains unexercised**, here as in runtime distribution.
- **Whether disabling project configuration also disables native repository
  skills and commands is unverified.** `AGENTS.md` was assumed unaffected; the
  rest is a prerequisite for the next milestone, and the Factory will not
  re-enable project runtime configuration to restore an instructional feature.
  *That assumption was wrong, and was later measured: with the flag set, a
  repository's `AGENTS.md` does not reach the model at all. See [engineering
  invocation](#engineering-invocation--native-sessions-and-prompts--opencode-2).*
- **System configuration is not a sandbox**, and root ownership does not protect
  against a privileged development user: `sudo -n true` succeeds as `vscode` in
  the Factory's own prepared container. Configuration constrains a cooperating
  agent's own tool use; the container is the containment boundary.
- **Invocation-scoped credentials remain readable** by every process in the
  container running as the development user, including repository-controlled
  code, and a credential already copied elsewhere by repository code is not
  revoked by the invocation ending.
- **Native session data belongs to the prepared container** and is removed with
  it. There is no backup, no restore and no migration.
- The supported capability and permission vocabularies are **v2.7.0's, as
  probed**. A later release that adds a key will have it refused until the
  constant is updated — which is the deliberate trade against a silent failure.
- Nothing upgrades, merges, repairs or reconciles a configuration
  automatically, and no OpenCode server is started by anything in this
  milestone.

## Engineering runtime server lifecycle — OpenCode 2

**Implemented.** This chapter describes the private OpenCode server one
workspace gets: how it is started, how it is owned, how its identity is
established and how it is stopped. It assumes the [runtime distribution
chapter](#engineering-runtime--opencode-2) and the [configuration and
credentials chapter](#engineering-runtime-configuration-and-credentials--opencode-2).

### One private server per workspace, and why

The feasibility study weighed a private server per invocation against a
persistent server per workspace and recommended the first. The decisive
argument was **not** startup cost, which is under a second, but credential
lifetime and termination: a persistent server holds provider API keys in a
readable `/proc/<pid>/environ` for the life of the workspace and has to be
drained rather than killed, while a private one dies with its invocation and
takes its credentials with it.

So the Factory starts one server, inside the workspace's own prepared
container, bound to container-local loopback, owned by PID. There is no global
background service, no published host port, no port coordination, no
supervisor, no restart policy, no reconciliation job and no database table.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\OpenCodeServer` | Start, inspect and stop one server; own the process it started and prove it is that process. |
| `App\OpenCode\ServerOwnership` | The durable, non-secret claim on one process: container, kernel boot, PID, start time, launch marker. |
| `App\OpenCode\RunningServer` | A server established as running — and explicitly *not* established as engineering-ready. |
| `App\OpenCode\ServerStatus` | What a workspace's lifecycle is: absent, running, interrupted, orphaned or uncertain. |
| `App\OpenCode\ServerShutdown` | A termination that was positively established, and what it deliberately left alone. |
| `App\OpenCode\ServerConnection` | The authenticated handle one start returns: the invocation's password, bound to one specific launched process. |
| `App\OpenCode\ContainerProcesses` | Reading and signalling processes inside a container, shared with the API transport. |

A start now returns an **`App\OpenCode\ServerConnection`** alongside the
running server. The previous revision of this chapter dropped the server
password the moment a server was verified, which made a started server
un-addressable; addressing it is the [API transport
chapter's](#engineering-runtime-api-transport--opencode-2) subject, and that
chapter explains what bounds the retention.

Two things about the start sequence changed with it, and both are corrections
rather than additions:

- **Every launch prerequisite is now verified under the workspace lock.** The
  installed runtime, the installed configuration and the invocation's
  credential selection used to be checked *before* the lock was taken, which
  left a window in which another process could install a different runtime,
  reinstall a different configuration, or change the credential selection those
  checks had just approved — and the server would then launch against
  prerequisites that had been verified and were no longer true. Only the
  container confirmation and a first claim read happen outside the lock now,
  and both are re-done inside it.
- **A stop may be handed the connection** of the server the caller means. A
  handle that does not describe the workspace's current server is refused
  rather than honoured, which is what stops a handle left over from a replaced
  server from terminating its successor; the workspace is the same, the
  container is the same, and the record looks exactly as healthy as it did
  before. A stop with no connection is an operator saying "stop whatever this
  workspace records", which is a different and deliberate request.

### A started server is not an engineering-ready server

This is the distinction the whole chapter turns on, and the study found it the
hard way:

```text
t=   44 ms   GET /api/info            -> 200
t=  995 ms   GET /api/model/default   -> {"code":"service_starting"}
t= 3507 ms   GET /api/provider        -> [opencode]              (Factory provider missing)
t= 4457 ms   GET /api/provider        -> [opencode, sim]         READY
```

A readiness check that stops at the first line will submit prompts to a runtime
with no providers. So `RunningServer` reports exactly one thing — the process
the Factory launched is the process that is running, and its authenticated
local endpoint answers — and carries `engineeringReady` hard-coded `false`
rather than leaving the field out, because an absent field reads as an
oversight and a false one reads as a boundary. Provider resolution, the
effective runtime configuration and model reachability are a later milestone's.

### What starting actually does

1. The **invocation environment is assembled on the host first**, so an
   invocation whose engineering credentials cannot be assembled fails before
   anything in a container changes.
2. The **container identity** is re-confirmed with Docker.
3. The **ownership record is read**, and any existing claim refuses the start.
   This happens *before* runtime verification on purpose: runtime verification
   refuses any running OpenCode process, so asking it first would describe this
   workspace's own recorded server as somebody else's stray daemon.
4. The **installed runtime** and the **installed configuration** are each
   verified — digest and all — as the distribution and configuration chapters
   describe.
5. The **workspace lock** is taken: the same `.lock` file installation and
   configuration use, so a server lifecycle cannot interleave with either.
6. The claim is read **again** under the lock, and `confirmNoRuntimeRunning`
   requires positive confirmation that no OpenCode process at all is running.
7. A **pre-launch check** inside the container reports its kernel boot
   identity, a writable log location and which of the offered ports are free.
8. A **password** (32 random bytes, hex) and a **launch marker** (16 random
   bytes, hex) are generated.
9. The **ownership record is written** — before the launch.
10. The server is launched:
    `opencode serve --hostname 127.0.0.1 --port <port>`, detached, as the
    development user, with the repository checkout as its working directory.
11. The record is **rewritten** with the PID and its start time.
12. The process identity and the authenticated endpoint are **verified**.

Startup is bounded and non-interactive throughout: every container command has
a deadline, the readiness wait has a deadline, nothing prompts, nothing retries
a failed start, and nothing waits behind another process.

### Ownership is four facts, not a PID

A port is a rendezvous, not an identity, and PIDs are recycled — most likely
in exactly the window where a lifecycle is most likely to be interrupted. So
the Factory identifies its server by:

- the **container**, as Docker reports it, re-confirmed before anything is
  signalled;
- the **kernel boot** the PID belongs to, from
  `/proc/sys/kernel/random/boot_id`;
- the **PID and its start time** in clock ticks, from `/proc/<pid>/stat`
  field 22 — a recycled PID has a later start time, so a mismatch is positive
  evidence that the original process is *gone*, not an absence of evidence that
  it is there;
- a **launch marker**, a random non-secret token delivered in the process
  environment.

Every one of those is re-checked inside the container immediately before a
signal is sent, in the same command, because a check made against a process
that has since exited and had its id reused is worse than no check at all.

```text
{workspace}/opencode/server.json        mode 0600, outside the repository checkout
```

```json
{
    "workspace_id": "01MB3CB63A9TRX2V7MM4JY95WE",
    "container_id": "3e0732cb7ef05fb35e1db254084dfdf4f2e16e9042c16971532338389d699190",
    "development_user": "vscode",
    "state": "running",
    "executable": "/opt/factory/bin/opencode",
    "directory": "/workspaces/repository",
    "hostname": "127.0.0.1",
    "port": 4618,
    "marker": "90b6500e206344b21e43be0f3bce0b03",
    "started_at": "2026-12-31T01:09:10+00:00",
    "owner": { "host": "…", "pid": 68323, "started_at": "2026-12-31T01:09:10+00:00" },
    "boot_id": "a5c72522-c424-4d69-80bc-43e5552f60da",
    "pid": 378,
    "start_ticks": "1509788",
    "version": "2.7.0",
    "configuration_sha256": "7869baa9…f31b7"
}
```

There is no password, no credential and no environment dump in it. It is read
by operators and printed in failure reports, so everything in it is safe to
print.

### The interruption window, and the marker that closes it

The record is written *before* the launch because the interval between a
process existing and the Factory knowing its PID is where an interruption does
the most damage. A Factory killed in that window leaves behind a record in
state `starting` carrying the container, the port and the marker — which is
enough to find the process, identify it and stop it. Nothing else in the
container carries that marker.

Five states, because "not running" is never a single answer:

| State | Meaning | A new server? |
| --- | --- | --- |
| `absent` | No ownership record. | **Permitted** |
| `running` | A recorded process that is there, is the pinned executable, runs as the development user, carries the marker, and has the recorded start time. | Refused |
| `interrupted` | A launch whose process identity was never recorded, or a recorded process that is gone and was never resolved. | Refused |
| `orphaned` | A running server whose owning Factory process is gone. | Refused |
| `uncertain` | The container could not answer, the process table could not be read, or what is at the recorded PID is not what was started. | Refused |

`uncertain` is the most important of the five: it is the one that must never be
rounded down to "stopped", because rounding it down is how a second server gets
started over a live one. Two servers sharing one native data directory merge
their sessions under one project — the study demonstrated that both Factory
containers produce the *same* project id, derived from the identical canonical
path `/workspaces/repository`, so isolation rests **entirely** on separate data
directories.

**Nothing is reclaimed.** An orphan is reported for a human decision. Killing
the host-side Docker client does not stop the in-container process, so an
orphan may be a server with live engineering work attached, and adopting one
automatically would attach that work to a process that never started it. There
is no scanner, no scheduler, no redispatch and no automatic recovery anywhere
in this milestone; the only things that ever look are an operator and the next
deliberate start.

An interrupted launch is resolved by stopping it, which is not reclaiming it:
nothing is adopted, continued or restarted, and a process is only ever
signalled after satisfying the same identity requirements a recorded one does.

**A launch that did not answer has not failed.** Giving up on `docker exec`
ends the host's client and nothing else: Docker was measured performing a
launch after the client had timed out and the container had been swept clear. So
every launch first has to create a directory named after its marker, beside the
server's log, and the ownership record names it (`launch_claim`). Creating a
directory is atomic, which leaves three cases when a launch was not seen to
finish:

| The claim | Meaning | Outcome |
| --- | --- | --- |
| The Factory creates it | The launch had not begun. Whenever it arrives it finds the claim taken and does nothing. | Resolved, after a sweep |
| The launch has it, and no process is performing the launch | It is over, and whatever it started is there to be found. | Resolved, after a sweep that terminates what it finds |
| Anything else | It is still being performed, the container could not answer, or the record predates claims. | **Unresolved** |

Unresolved, the ownership record stays and the workspace is held, so nothing
else starts there; an invocation reports its server as not confirmed stopped.
No launcher is ever killed and nothing looks again by itself. An operator runs
`factory:opencode:server <request> --stop`, which has to establish the same two
things, and then `factory:opencode:hold <request> --release`. Revoked claims are
left in the container on purpose: removing one would un-revoke it.

### Authentication, and where the password is not

The server authenticates with HTTP Basic, username `opencode`, password from
`OPENCODE_SERVER_PASSWORD`. That name is on the Factory's cleared list
precisely so an ambient one can never reach a Factory-started runtime, so
supplying the Factory's own takes the name *off* that list rather than
delivering it twice: a name delivered twice, once empty and once with a value,
is decided by argument order, and a server lifecycle that depends on argument
order is not a lifecycle.

The password is generated per invocation, delivered to the process **by name**
through the Docker client's own environment, handed to the verification probe
the same way, and then dropped. It is in no argument list, no ownership record,
no log and no returned object — which also means a started server cannot be
re-probed over HTTP from outside afterwards. That is a property, not a gap: the
only operations a lifecycle needs on a running server are process-level ones.

One consequence worth stating: if the variable is ever *not* delivered, the
server prints its own generated password to its log. The Factory always
delivers it, and the log of a Factory-started server contains exactly one line:

```text
server listening on http://127.0.0.1:4618
```

### The probe, and the two clients

`GET /api/info` and nothing else. It reports the version, the PID and the
hostname and discloses nothing — unlike `GET /api/model/default`, which the
study found returns the **resolved provider API key**, and which nothing in the
Factory may call into a log.

Two clients, because one of them is not always there. Of four real
Factory-prepared containers on the development host, exactly **one** shipped
`curl`, and the Development Environment Contract does not require it — the
repository owns its image, and refusing three images out of four for want of an
HTTP client would be the Factory imposing a dependency it has no business
imposing.

| Client | Used when | Password delivery |
| --- | --- | --- |
| `curl` | The image has it. | A configuration document on standard input (`curl -K -`). |
| The pinned `opencode` executable | It does not. | From its own environment. |

The fallback is addressed with `--server <url>` on every invocation, which is
what keeps a CLI invocation from registering the persistent background service
that is its documented default. It was measured leaving no extra process
behind. Its one weakness is stated rather than hidden: it reports
authentication failure in prose, so that single case is recognised by matching
its message. The executable is pinned to an exact version, so the message is
pinned with it, but it is the only place in the component that reads what a
subprocess said rather than how it exited.

### Shutdown

There is **no shutdown endpoint** — of the API's 216 operations, none
terminates the server. Termination is a signal to a PID inside the container,
and it is verified inside the container, never inferred from the host.

1. The claim is read and the container confirmed.
2. The process identity is re-established, in the same command that will signal
   it.
3. `SIGTERM`, then a bounded wait.
4. `SIGKILL` if that was not enough, then a bounded wait.
5. Absence is **positively established**: the process directory is gone, or it
   is there with a different start time (the PID has been recycled), or it is a
   zombie — a terminated process not yet reaped.
6. The container is **swept** for anything else carrying this lifecycle's
   marker. That second sweep is what distinguishes "the PID we signalled is
   gone" from "the server is gone".
7. Only then is the ownership record removed.

If termination cannot be confirmed, the record is **deliberately retained** —
which keeps the next start refused — and the uncertainty is reported. An
unsuccessful probe is never evidence of absence.

A shutdown removes nothing else: not the native session state, not the data
directory, not the configuration, not the executable and not the container.
Sessions live in SQLite and a later server continues them, which only holds if
a stop leaves all of it exactly where it is.

Interrupting active engineering work and its descendant tool processes is a
different operation with different ordering requirements — the study's
conservative policy reconciles telemetry and interrupts sessions, children
first, *before* any process is signalled — and belongs to the engineering
invocation milestone. The definitive boundary remains
`php artisan factory:workspace:release`, which stops the container.

### Administrative command

One command, deliberately minimal, provided so the lifecycle can be exercised
by hand. The engineering invocation code will call the service, not this.

```bash
php artisan factory:opencode:server <request>            # report; changes nothing
php artisan factory:opencode:server <request> --start
php artisan factory:opencode:server <request> --stop
```

It takes a Factory Request identifier and one verb. It accepts **no** port,
password, container ID, host path, provider, model or credential: where the
server listens, what it authenticates with and which configuration it runs
under are the Factory's own. Reporting is the default, because the common
reason to run it is to find out what a workspace's lifecycle currently is —
including whether a previous one was interrupted — and discovering that should
never start anything.

It never changes a Factory Request's lifecycle status. A server that will not
start says nothing about whether the Factory accepted the work.

One consequence of running it by hand: each Artisan invocation is its own
process, so a server started by one `--start` is reported `orphaned` by the
next command — the Factory process that started it really is gone. That is
honest rather than awkward; in production a single process starts and stops its
own server.

### Configuration

```php
'server' => [
    'hostname' => '127.0.0.1',          // not an operator decision
    'port_range' => [4100, 4999],       // container-local; random within it
    'startup_timeout' => env('FACTORY_OPENCODE_SERVER_STARTUP_TIMEOUT', 60),
    'shutdown_timeout' => env('FACTORY_OPENCODE_SERVER_SHUTDOWN_TIMEOUT', 15),
    'command_timeout' => env('FACTORY_OPENCODE_SERVER_COMMAND_TIMEOUT', 120),
],
```

The hostname is deliberately not read from the environment: binding anything
other than loopback would expose an authenticated engineering runtime to every
container on the Docker bridge. Ports are random within the range rather than
fixed, so a stale process from an interrupted lifecycle cannot be mistaken for
a new server's listener, and nothing in a repository can predict which port to
occupy first. Port allocation needs no coordination at all — two workspaces may
bind the same port, because each binds it inside its own network namespace.

### What the integration exercise established

Against the real pinned OpenCode 2.7.0 executable in **two** real
Factory-prepared Dev Containers on **linux/arm64 under Docker Desktop on
macOS** (Docker Engine 23.0.5), with synthetic canary credentials only:

| # | Demonstrated |
| --- | --- |
| 1 | A server started and its authenticated endpoint answered in **1530 ms**; a second workspace's in **1558 ms** |
| 2 | Exactly one process — `/opt/factory/bin/opencode serve --hostname 127.0.0.1 --port 4618`, RSS ≈ 140 MB, uid 1000 (`vscode`), PPID 1, `cwd → /workspaces/repository` |
| 3 | `docker port` printed nothing for either container, and no `-p`, `--publish` or `-P` appears in any invocation |
| 4 | Wrong password → **401**; wrong username → **401**; no credentials → **401** |
| 5 | The endpoint's own `pid` and `version` matched the launched process and the pinned release |
| 6 | The synthetic canary key appeared in **no** host process-table entry, and the server's log contained one line and no password |
| 7 | A second `--start` was refused by name — `orphaned_server`, naming the running PID and the gone owner — and the running server was untouched |
| 8 | Two workspaces ran servers on 4476 and 4712 in their own containers; neither port was reachable from the other's namespace; records, markers and ports were all distinct |
| 9 | Stopping one workspace's server left the other's running |
| 10 | Shutdown: `SIGTERM`, confirmed inside the container in **1339 ms**, `/proc/378` gone, zero `opencode` processes, record removed |
| 11 | Restart: new PID 1004, new port 4838, **same** `opencode.db` inode 1251679 — native state survived, with all 35 tables intact |
| 12 | `credential` and `env_secret` held **0 rows** and the canary appeared **0 times** in `strings opencode.db`: environment-delivered keys are not persisted |
| 13 | An induced interruption (record blanked of PID and start time while the server ran) was reported `interrupted`, the process found **by marker alone**, a start refused, and `--stop` resolved it — terminating only the marked process |
| 14 | A record naming the wrong executable made `--stop` refuse to signal: `nothing was signalled`, and PID 828 was still running afterwards |
| 15 | Nothing named `opencode.json` or `server.json` exists anywhere in either repository checkout |
| 16 | Both containers were returned to the state they were found in; checkouts, installation records, configuration records and snapshots all survived |

Two refusals were demonstrated by accident, which is the best way to
demonstrate one. A duplicate start was initially refused as a *stray daemon*
rather than as this workspace's own recorded server — because runtime
verification refuses any running OpenCode process and was being asked first;
the ordering was corrected so the ownership record is read before it. And the
second container turned out to have no `curl`, which is what produced the
two-client probe above rather than a Factory-imposed image dependency.

**No real credential was used, no provider was contacted, no model was invoked,
no session was created, no prompt was submitted and no money was spent.**

### Failure behaviour

Every failure is an `App\OpenCode\OpenCodeException` with a stable
machine-readable `type`. Nothing is retried, repaired, reclaimed or restarted.

| `type` | Meaning |
| --- | --- |
| `server_busy` | Another process holds the workspace lock. |
| `server_already_running` | This workspace already has a Factory-owned server. |
| `orphaned_server` | A running server whose owning Factory process is gone. |
| `server_ownership_unresolved` | An interrupted or uncertain claim; a start would be starting a second server over a possible live one. |
| `server_start_failed` | The process did not start, or started unidentifiably. |
| `server_not_ready` | The process started and the endpoint never answered. |
| `server_authentication_rejected` | The endpoint rejected the password it was started with. |
| `server_identity_mismatch` | What is at that PID, or what answered on that port, is not what was launched. |
| `server_probe_unavailable` | The startup probe could not be made at all — the container could not run the command. |
| `stale_connection` | A connection handle was used, or offered to a stop, after the server it was opened against was replaced. |
| `server_not_running` | There is no server to stop. |
| `server_termination_unconfirmed` | Termination could not be established; the record was retained. |
| `server_cleanup_unconfirmed` | A start failed and what it left behind could not be confirmed terminated; the record was retained with everything needed to identify it by hand. |
| `configuration_not_installed` | The workspace has no verified configuration to run under. |
| `invalid_server_password` | A generated password was refused. |
| `conflicting_environment_name` | A name would be delivered by two channels at once. |

After an ordinary startup failure the Factory attempts **bounded cleanup**:
terminate what it can positively identify, sweep for anything carrying the
launch marker, and remove the record only when the container is confirmed
clear. If cleanup cannot be confirmed the record is retained — which keeps the
next start refused — and the container, PID and start time stay written down
for a human.

### Remaining limitations

- **Engineering readiness is not established.** Nothing here asserts that the
  configuration resolved, that any provider resolved, or that any model can be
  reached. That is the [runtime readiness
  chapter](#engineering-runtime-readiness--opencode-2)'s, and the study
  measured the Factory's own provider appearing 1.4–8.2 s after the endpoint
  first answered.
- **Termination was only exercised on an idle server.** Termination during a
  long tool call, with `shell` tool calls marked `background` or `persistent`,
  or with a persistent PTY (which has an explicit `handoff` operation implying
  survival across restarts) is **unverified**. Such processes may be re-parented
  to PID 1 and survive; the marker sweep would not see them, because they are
  not the pinned executable.
- **Forced termination was not exercised against a real process that ignores
  `SIGTERM`.** The real server stopped on `SIGTERM` every time; the `SIGKILL`
  escalation and the unconfirmed-termination path are covered by regression
  tests only.
- **Native state preservation was established at the filesystem level** — the
  same database file, same inode, all tables intact across a restart. That
  sessions *continue* across a restart is the study's finding, not this
  milestone's: no session was created here.
- **PID-reuse protection is scoped to one kernel boot.** The boot id is
  recorded and reported but is not itself a refusal condition; the PID and
  start time together are.
- **Owner liveness is informational.** It is answerable only on the host that
  started the server, and only as far as a PID goes — the owning PID may itself
  have been reused. Every refusal is driven by the record's existence, not by
  it.
- **Linux/amd64 remains unexercised**, here as in the two preceding chapters.
- **The server's environment is readable** by every process in the container
  running as the development user, including repository-controlled code. The
  container is the containment boundary, and
  `php artisan factory:workspace:release` is the only guaranteed one.

## Engineering runtime API transport — OpenCode 2

**Implemented.** This chapter describes how the Factory talks to a running
Factory-owned OpenCode server: the transport mechanism, the evidence behind
choosing it, authenticated requests, native SSE streaming, and what a
connection handle is allowed to be. It assumes the [server lifecycle
chapter](#engineering-runtime-server-lifecycle--opencode-2).

It stops at transport. Nothing here creates a session, submits a prompt,
interprets an event, establishes runtime readiness, accounts for cost or
publishes anything.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\OpenCodeTransport` | Authenticated requests and subscriptions against one connected server. |
| `App\OpenCode\ServerConnection` | The invocation-scoped password, bound to one specific launched process. |
| `App\OpenCode\OpenCodeResponse` | One answer: the status that was observed, the body, and nothing invented. |
| `App\OpenCode\OpenCodeStream` | One open SSE response, framed, cancellable, and owning its container-side client. |
| `App\OpenCode\ServerSentEvent` | One frame off the wire, uninterpreted. |
| `App\OpenCode\StreamClosure` | What closing a stream actually established. |
| `App\OpenCode\ContainerProcesses` | Reading and signalling container processes, shared with the server lifecycle. |

### The transport decision

Requests reach the server through **`docker exec` into the workspace's own
container, addressing `127.0.0.1` inside it, with the pinned OpenCode
executable as the HTTP client**. No port is published, no networking service is
introduced, no bridge address is used, nothing is installed, and no repository
Dev Container definition is changed.

The container side of that was settled by the feasibility study: on Docker
Desktop for macOS the container bridge IP is unroutable from the host (`curl`
timed out at 6 s), while container-execution transport worked on every host
platform, streamed SSE correctly, published nothing, and let two workspaces
bind the same port without conflict.

What this milestone had to settle is the **client**, and the starting point is
that there is no HTTP client a development container is guaranteed to have. A
development container is built from the repository's own image, and the Factory
does not get to impose dependencies on it. Surveyed on the development host:

| Prepared container | `curl` | `wget` | `nc` | `python3` | `perl` | `bash` |
| --- | --- | --- | --- | --- | --- | --- |
| Debian 12 devcontainer base | yes | yes | yes | yes | yes | yes |
| Alpine (busybox) × 2 | **no** | yes | yes | no | no | no |
| Debian slim | **no** | **no** | **no** | no | yes | yes |

So the choice is between the one executable the Factory itself installs —
digest-verified, version-pinned, root-owned in `/opt/factory/bin`, present by
construction — and shipping a second binary of its own. The second would mean a
new third-party supply chain, new pinned digests per architecture and libc, and
a new artifact in every container, for a component whose entire design is about
pinned provenance and credential isolation. The native client was measured
first.

#### What `opencode api --server <url>` actually does

Measured against the real pinned 2.7.0 executable, against a real server, and
against a controlled HTTP server that could answer any status on demand.

| Capability | Result |
| --- | --- |
| HTTP methods | **Yes.** `GET`, `POST`, `DELETE` and the rest, as the first positional argument. |
| Path and query parameters | **Yes.** Inline in the path, and through `--param key=value`. |
| JSON request bodies | **Yes**, through `-d`. **No** `-d @file` support: `@/path` is sent as the literal string and the server answers 400. |
| Request headers | **Yes**, through `-H name:value`. |
| Response bodies | **Yes**, on standard output, for successful *and* failed responses. |
| Status codes **outside** 2xx | **Yes, exactly.** `HTTP <code> <reason>` on standard error, and exit 1. Confirmed for 400, 401, 403, 404, 429 and 500 against the code the server actually sent. |
| Status codes **inside** 2xx | **No. Nothing at all.** 200, 201 and 204 are indistinguishable: exit 0, no code, empty standard error. `--print-logs --log-level all` prints no code either. |
| Authentication failure | **Not as a status.** A wrong password is refused during the client's own handshake and reported as an English sentence plus a Bun stack trace whose chunk names differ between the glibc and musl builds of one release. |
| Requests per call | **Two.** Every call makes an unsolicited `GET /api/info` version handshake before the actual request. |
| Incremental SSE | **Yes.** Real chunks, with heartbeats: 143 bytes at t=2 s, 586 at t=4 s on a stream triggered mid-flight. |
| Per-call latency | ~100–130 ms warm inside the container, against ~10 ms for `curl`, on top of Docker's own ~250 ms per exec. |
| Secrets in `argv` | **None.** The password is read from `OPENCODE_SERVER_PASSWORD` in the client's environment. |
| Stray daemons | **None, with `--server`.** Without it, an `opencode` invocation registers a persistent background service on a random port holding whatever credentials were in that environment — the documented default. |

**The decision: the pinned native client, as the Factory's only HTTP client.**
It satisfies every transport requirement with one documented gap, and the gap
is handled by refusing to paper over it rather than by adding a binary.

#### The gap, and what is done about it

A successful response arrives as `successful: true` with a **null** status, and
`statusDescription()` says so in as many words. It is never reported as 200.

Against OpenCode 2.7.0 that costs nothing — every successful route measured
answered 200 (`/api/info`, `/api/agent`, `/api/command`, `/api/config`,
`/api/config/shell`, `/api/provider`, `/api/model`, `/api/model/default`,
`/api/session`, `POST /api/session`, `/api/skill`, `/api/vcs`,
`/api/experimental/job`) — but "the pinned server happens to only ever say 200"
is a fact about the server, not a status report. Conflating them is how a
transport starts lying quietly, and this one is held to the same rule the
server lifecycle is: absence is established, never inferred.

Authentication failure is recognised **structurally**: the client exits
non-zero, prints no `HTTP <code>` line at all, and the server it was pointed at
is one the Factory has just proved is running. The upstream sentence is matched
as corroboration, not as the test. A 401 that comes from a route rather than
from the handshake is reported as the status it is.

The hidden second request is accepted and stated. It doubles the traffic of
every call and couples every call to a version handshake the Factory does not
control; nothing here can suppress it.

### Connection ownership

The ephemeral server password is retained **in memory, inside a
`ServerConnection`, for the lifetime of the invocation that generated it** —
and everything else about the class exists to bound what that costs.

- **It is bound to one server, not one workspace.** A handle names the
  workspace, the container, the kernel boot, the port, the launch marker, the
  process id and the process start time in clock ticks, and all of them are
  compared against the workspace's own ownership record before it is used. A
  retained password plus a reused port is otherwise all it takes to address —
  or stop — the server that replaced the one a handle was opened against.
- **It is never written down.** `describe()` does not show the password,
  `__debugInfo()` does not show it, and `serialize()`, `json_encode()` and
  `__sleep()` **throw**. A connection in a queued job payload, a cache entry, a
  session or a failed-job record is a category error, and the class refuses to
  make it possible.
- **It is not recovered and not adopted.** A handle whose server is gone is
  refused; there is no reconnection, no re-pointing and no credential recovery
  of any kind.
- **It carries no provider credential.** A transport command delivers the
  server password and nothing else. The server already holds the keys it needs,
  in its own process, for as long as it runs; copying them into every
  short-lived client beside it would widen a credential's exposure for nothing.
  The isolated `HOME` and XDG locations *are* still delivered, because the
  native client reads them and one started without them would read the
  development user's real home.

### Requests

```php
$response = $transport->request(
    $prepared,
    $running->connection,
    'POST',
    '/api/session',
    query: ['directory' => '/workspaces/repository'],
    body: ['title' => 'a factory session'],
);
```

- The path must be a plain absolute path under `/api` with no query string, no
  host and no control characters. Query parameters are given as parameters and
  encoded here, so no caller can place a second query string, an anchor or a
  newline into the target.
- Bodies are given as arrays and encoded here, then **written to the command's
  standard input** and assembled inside the container — so a prompt or a
  repository fragment appears in no host process argument list.
- Every request is bounded by `FACTORY_OPENCODE_REQUEST_TIMEOUT` (60 s). A
  client that overruns it is terminated *inside the container* before the
  failure is reported, because killing a `docker exec` does not stop what it
  started.
- **There are no retries, of any kind, ever.** A retried `POST` against a
  session API is a duplicated instruction.

### Streaming

```php
$stream = $transport->stream($prepared, $running->connection, '/api/event');

foreach ($stream->events() as $event) {
    // $event->data is the exact bytes between "data: " and the blank line.
}

$stream->close();
```

A stream is **two processes**, and almost everything about it follows from
that. The host-side `docker exec` client is what the generator reads from; the
in-container `opencode api` process is what holds the HTTP connection. The two
come apart in the worst way, and this was measured rather than assumed:

```
in-container api processes while streaming:
 1012 /opt/factory/bin/opencode api --server http://127.0.0.1:4321 GET /api/event
host exec pid=50304; killing it
after killing the host client:
 1012 /opt/factory/bin/opencode api --server http://127.0.0.1:4321 GET /api/event
```

So closing a stream terminates a process **inside** the container, identified
by that stream's own marker, and establishes that nothing carrying it remains.
The marker variable is `FACTORY_OPENCODE_TRANSPORT`, deliberately a different
name from the server lifecycle's `FACTORY_OPENCODE_SERVER`: "terminate
everything carrying this stream's marker" must not be able to reach the server
those streams were reading from, and the name is the only thing standing
between those two outcomes.

What closing a stream must *not* do is the other half, and it is stated in the
failure messages as well as here: **it does not stop the server, interrupt a
session, or cancel any engineering work.** A consumer that has seen enough is
making a statement about its subscription.

Framing is handled by the transport because framing is a transport concern. A
read returns whatever bytes have arrived, so a chunk boundary may fall
anywhere — mid-field, mid-JSON, between the two newlines that end a frame.
Bytes are buffered and only complete frames are yielded, and an incomplete
trailing frame is never yielded at all. Heartbeats arrive as frames rather than
being swallowed, because "the stream is quiet" and "the stream is gone" are
different facts and only one of them is a disconnection.

A stream ends in one of three ways, and reports which:

| Ending | Reported as |
| --- | --- |
| The consumer stopped reading | `close()` → `StreamClosure`, `disconnected: false` |
| The far end went away | the generator returns, `disconnected()` is true, nothing is raised |
| Nothing arrived at all for `FACTORY_OPENCODE_STREAM_IDLE_TIMEOUT` (120 s) | `stream_timed_out`, after the container-side client is terminated |

Nothing in the transport interprets an event. Reading, keeping and accounting
for them is [native event collection](#native-event-collection--opencode-2).

### Sensitive data

- **No request or response body is ever logged.** `OpenCodeResponse::describe()`
  reports a length and a SHA-256 digest and never a fragment of content; the
  administrative command prints the same and says why.
- **`GET /api/config` resolves the provider API key into its response.** That
  is not a hypothetical: in the container experiment the body was 5 040 bytes
  and contained the synthetic engineering canary verbatim. A transport that
  logged bodies by default would publish engineering credentials into the
  Factory's logs the first time anything read the effective configuration.
- **No event data is logged either.** Engineering events quote repository
  content, tool output and model responses; `ServerSentEvent::describe()`
  reports a type, an id and a byte count.
- **Every secret still travels by name.** `docker exec --env NAME` takes the
  value from the Docker client's own environment; `--env NAME=value` would put
  it in the host process table, and nothing secret is ever delivered that way.

### Configuration

```php
'transport' => [
    'request_timeout' => env('FACTORY_OPENCODE_REQUEST_TIMEOUT', 60),
    'stream_idle_timeout' => env('FACTORY_OPENCODE_STREAM_IDLE_TIMEOUT', 120),
    'stream_shutdown_timeout' => env('FACTORY_OPENCODE_STREAM_SHUTDOWN_TIMEOUT', 10),
],
```

None of it is configurable per repository or per request. A repository cannot
choose how long a request may take, how long a stream may stay silent, or how
its own server is addressed.

### Failures

| `type` | Meaning |
| --- | --- |
| `stale_connection` | The handle does not describe this workspace's current server. Nothing was requested, signalled or stopped. |
| `connection_not_established` | A connection was asked for against a launch with no process identity. |
| `connection_not_serialisable` | Something tried to serialise a handle holding the password. |
| `invalid_transport_request` | The method, path, query parameter or body was refused before anything was sent. |
| `transport_authentication_rejected` | The server refused this invocation's password. |
| `transport_unreachable` | Nothing answered on the endpoint, or the client exited without reporting a status. |
| `transport_timed_out` | The request overran its deadline; the message says whether its container-side client was confirmed terminated. |
| `transport_unavailable` | The command could not be run in the container at all — which is not a server that has stopped. |
| `stream_timed_out` | A subscription produced no byte at all for the idle interval, heartbeats included. |

### Administrative command

```bash
php artisan factory:opencode:api <request> [path] [--method=] [--body=file] [--stream] [--frames=] [--keep]
```

It starts a private server, addresses it, and stops it — **one whole
invocation, which is the point**: the password is generated when the server
starts and is gone when the process exits, so there is no "connect to the
server I started earlier" verb here and there could not be one. It accepts no
port, password, container ID, host path, provider, credential or request
header, and a request body is read from a file rather than an argument, because
a prompt on a command line is a prompt in the host process table.

### What the containers actually did

Verified against the real pinned 2.7.0 executable in **two real prepared
containers** on linux/arm64, built from their own repository Dev Container
definitions, with synthetic credentials only. No provider was contacted, no
model was invoked and nothing was spent.

| Demonstrated | Evidence |
| --- | --- |
| Authenticated requests | `GET /api/info` answered in 169–242 ms and reported the process the Factory launched. |
| Accurate status reporting | 404 for two unknown routes and a `DELETE`, 403 for `/api/experimental/machine`, 400 for a malformed body — each the exact code with its reason phrase and the server's own error body. |
| No invented status | A successful response reported `2xx (the native client reports no code for a successful response)`. |
| Methods, query and bodies | `POST /api/session` with a JSON body created a session; `?limit=1` returned exactly one; `GET /api/session/{id}` round-tripped the title. |
| Authentication rejection | A handle identical in every respect but the password was refused as `transport_authentication_rejected`, and the correct password worked immediately afterwards. |
| Incremental SSE | Frames at 166 ms, 640 ms and 640 ms after subscribing, including a `session.created` for a session created *mid-stream* and a native heartbeat. |
| Timeout handling | `GET /api/event` as a bounded request was cut at 3 s (4 492 ms wall), reported `transport_timed_out`, and its container-side client was confirmed terminated. |
| Disconnection handling | The server was stopped underneath two open subscriptions; the reading stream ended as a disconnection without raising, reported itself closed, and still confirmed its client gone. |
| Cancellation without stopping the server | Closing a subscription terminated in-container process 1964 and left the server as the same running PID, still answering, with every session intact. |
| Two workspace servers | Two containers, two ports, each answering with its own PID and hostname; `docker port` printed nothing for either. |
| A container without curl | Workspace B was Alpine/musl with `wget` and `nc` and **no curl**; every request and the `POST` with a JSON body worked there identically. |
| Stale handle rejection | A handle to a stopped server, a handle to its replacement (PID 2584/port 4359 → PID 3095/port 4302) and a handle from the other workspace were each refused, for requests, for subscriptions and for `stop()`. |
| No credential disclosure | Neither the password nor the engineering canary appeared in any host Docker argument list or in any `/proc/*/cmdline` in the container; a transport client's own environment held **0** engineering credentials while the server process held 1. |
| Native state untouched | A new server with a new password read a session the previous server created. |

### Remaining limitations

- **A 2xx status is never reported.** The native client does not emit one, and
  this does not invent one. A caller that genuinely has to tell 200 from 201
  cannot get that from this transport.
- **Authentication failure is not a status code.** It is classified
  structurally and corroborated by upstream prose. The executable is pinned, so
  the prose is pinned with it, but a future release could change the shape of
  this without changing a status code, because there is no status code.
- **Every call costs two HTTP requests** and a 268 MB process spawn, ~100–130 ms
  warm plus Docker's own ~250 ms per exec. That is the price of the only client
  guaranteed to be present.
- **Response headers are unavailable.** The native client prints no headers, so
  nothing can be read from them — `Retry-After` under genuine rate limiting
  included.
- **Streaming is polled.** The host-side handle is read on a 50 ms interval
  rather than selected on; frames arrive within that of the socket.
- **Only one concurrent subscription per invocation was exercised end to end.**
  Two open subscriptions were exercised across a server shutdown, but many
  concurrent streams under load were not.
- **Stream closure during a long tool call is unverified**, as it is for the
  server lifecycle. A transport client that ignores `SIGTERM` was never
  exercised against a real process; the `SIGKILL` escalation is covered by
  regression tests only.
- **`linux/amd64` remains unexercised**, here as in every preceding chapter.
- **Nothing establishes readiness.** A server that answers `/api/info` may
  still have no providers resolved. That is the [runtime readiness
  chapter](#engineering-runtime-readiness--opencode-2)'s.

## Engineering runtime readiness — OpenCode 2

**Implemented.** This chapter describes how the Factory establishes that a
running Factory-owned OpenCode server has resolved the configuration that was
installed for it and is ready to be given engineering work. It assumes the
[server lifecycle chapter](#engineering-runtime-server-lifecycle--opencode-2)
and the [API transport chapter](#engineering-runtime-api-transport--opencode-2).

It stops at readiness. Nothing here creates a session, submits a prompt,
interprets an event, calls a model, accounts for cost or publishes anything —
and **no readiness check can cost money**, because every route it reads is a
read.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\RuntimeReadiness` | The bounded verification: ask the running runtime, compare it against what was installed. |
| `App\OpenCode\ServerReadiness` | The outcome, as one of five states, with what was established and what was not. |
| `App\OpenCode\EffectiveConfiguration` | The named fields extracted from the native answers, and nothing else from them. |

### A started server is not an engineering-ready server

The feasibility study measured one server answering `GET /api/info` with 200 at
t=44 ms, reporting `{"code":"service_starting"}` from `GET /api/model/default`
at t=995 ms, and not listing the Factory's own provider in `GET /api/provider`
until t=4457 ms. **A readiness check that stops at `/api/info` submits prompts
to a runtime with no providers.**

So `RunningServer::$engineeringReady` is still hard-coded `false`: starting a
process establishes that a process is running, and nothing more. Readiness is a
separate question with a separate answer, and this chapter is that answer.

### Native OpenCode is the authority

The Factory does not re-implement OpenCode's configuration resolution and the
configuration validator is not extended into a second one. The validated
document supplies the **intent** — which providers, models, variants and agents
were installed, at which endpoints — and the running runtime supplies the
**result**, over its own read-only operations. Where the two disagree the
runtime is right about what is running, and the Factory refuses the server
rather than arguing with it.

| Asked | Route | What it establishes |
| --- | --- | --- |
| Is this still the launch's own server? | `GET /api/info` | The endpoint reports the process id and version this invocation launched. The transport re-checks the whole ownership record on every request besides. |
| Have the required providers resolved? | `GET /api/provider` | Each required provider is listed and reports `"activation": "enabled"`. |
| At the configured endpoints? | `GET /api/provider` | Each provider's `settings.baseURL` is the configured one. |
| Are the required models and variants available? | `GET /api/model` | Every configured model resolved, active and enabled, with every configured variant. |
| Is the default model selection the configured one? | `GET /api/model/default` | The resolved `providerID`/`id` is the configured `model`. |
| Is the small model available? | `GET /api/model` | The configured `small_model` is among the resolved models — see the limitation below. |
| Did the configured agents resolve? | `GET /api/agent`, `GET /api/agent/{id}` | Every configured primary agent and subagent answers its own route, on its configured model. |
| Is configuration isolation in force? | `GET /api/config` | The system document was loaded and no source inside the repository checkout was. |
| Are the mandatory policies in force? | `GET /api/provider`, `GET /api/mcp`, `GET /api/integration` | No unapproved provider, no MCP server, no connected integration — and the built-in `opencode` free tier is absent. |
| What instructional content loaded? | `GET /api/skill`, `GET /api/command` | Reported, never judged. |

Which providers and agents are *required* is the same question credential
resolution asks, answered the same way: with a selected primary agent it is
that agent, every declared subagent, the default model's provider and the small
model's; without one it is every declared agent. The runtime's own built-in
agents — `build`, `general`, `explore`, `compaction`, `title`, `summary`,
`plan` — are listed beside the Factory's and are neither required nor rejected.

### Temporary versus permanent, which is the hard part

Initialisation and misconfiguration look identical if you only look once: a
provider that has not resolved *yet* and a provider that never will are the
same empty list. Two rules separate them.

**Initialisation is a stage, and it has an observable end.** While a required
provider is absent, or the default model is still starting, the runtime is
initialising — those absences are the *only* finding, nothing below them is
asked about, and they either resolve or they time out. Once every required
provider has resolved and the default model has answered, initialisation is
over, and an absence found after that is a configuration failure rather than a
slow start.

**A configuration finding is confirmed before it is reported.** A missing
model, variant or agent is observed a second time, a poll later, before it
becomes a mismatch. The ordering of agent and model resolution relative to
provider resolution was never measured, and rejecting a server that was one
tick from ready is worse than the second this costs.

Findings that are *presences* rather than absences are not confirmation-gated
and are reported immediately, whatever stage initialisation is at: an
unapproved provider, a repointed endpoint, an attached MCP server, a connected
integration or a project configuration source that has been loaded cannot
un-happen, and waiting to see whether they go away would be waiting for
nothing.

### The five outcomes

| State | Meaning | Engineering |
| --- | --- | --- |
| `initialising` | The runtime is up and still resolving. Only `look()` — one observation, no waiting — ever returns it; `verify()` waits that state out. | Refused |
| `ready` | Everything above was established. | **Permitted** |
| `mismatch` | The runtime resolved something other than what was installed, or something unapproved is enabled. Permanent: waiting will not fix it and neither would restarting. | Refused |
| `timeout` | Initialisation never completed within the deadline. A different fact from having resolved the wrong thing. | Refused |
| `failed` | A runtime or transport failure: the server stopped answering, the container could not be reached, the endpoint is no longer the launched process, or the handle addresses a server that is not this workspace's. | Refused |

`ServerReadiness::engineeringReady()` is the one predicate anything that
submits work may read, and it is true for exactly one of those. An absent
answer, a slow answer and a wrong answer are all "no".

**Nothing is restarted, reconfigured or repaired.** A failed readiness stops
the server through the ordinary lifecycle — which still requires positive
evidence of termination — and reports. There is no automatic recovery here, by
design, exactly as there is none in the lifecycle itself.

### The effective configuration, and what is never carried

**The native configuration routes resolve the provider API key into their
bodies.** Confirmed against the real runtime: `GET /api/provider`,
`GET /api/model` and `GET /api/model/default` each answered with
`settings.apiKey` holding the resolved engineering credential.

So nothing carries a body. `EffectiveConfiguration` extracts *named* fields at
the boundary — provider ids, effective endpoints, model and variant ids, agent
ids with their mode and model, the resolved default model, configuration source
paths and types, MCP, integration, skill and command identifiers — and the body
is dropped. `settings.baseURL` is read by name and `settings` itself is never
copied.

There is no digest of a response anywhere in readiness, deliberately: a
fingerprint of a secret-bearing body is still derived from the secret. (The
transport's own `OpenCodeResponse::describe()` does report a body digest, which
is why readiness never calls it for a configuration route.) A repointed
endpoint is reported by naming the *configured* value and saying the effective
one differs, rather than echoing a value that arrived beside a key.

### Mandatory policies and configuration isolation

**No native route reports the effective policy list**, so none of this reads
the policies back. It observes what the policies are *for*: the built-in
`opencode` provider — enabled out of the box, pointed at a third party, with a
working public key — must be absent from the provider list, no MCP server may
be attached, and no integration may be connected. That is evidence of effect,
not of presence, and it is stated as such.

Configuration isolation is observable directly. `GET /api/config` reports the
configuration *sources* the runtime loaded, and a source inside the repository
checkout is a project configuration that was loaded whatever
`OPENCODE_DISABLE_PROJECT_CONFIG` was set to. Each entry carries its whole
document in `info`; only `type` and `path` are read, and `info` is deliberately
not descended into.

#### Does project isolation disable legitimate repository skills and commands?

**Yes. Measured, in a real prepared container, with the pinned runtime.** A
repository-owned skill (`.opencode/skills/factory-probe/SKILL.md`) and command
(`.opencode/commands/factory-probe.md`) were planted in a checkout and two
servers were started against it, identical but for the one variable:

| | `GET /api/skill` | `GET /api/command` | `GET /api/config` sources |
| --- | --- | --- | --- |
| `OPENCODE_DISABLE_PROJECT_CONFIG=1` (the Factory's) | `opencode`, `report`, `browser` | `init`, `review`, `goal`, `automation` | system document and directory only |
| `OPENCODE_DISABLE_PROJECT_CONFIG=0` | the same **plus `factory-probe`** | the same **plus `factory-probe`** | the same **plus `/workspaces/repository/opencode.json` and `/workspaces/repository/.opencode`** |

So the isolation the Factory relies on has a real cost: **a repository cannot
contribute skills or commands to its own engineering runtime.** That is a
deliberate trade and not an oversight — the same mechanism is what keeps a
repository from contributing providers, endpoints, agents, MCP servers and
plugins — but it is a cost, and a repository that ships genuinely useful
tooling does not get to use it.

Two further findings from the same experiment:

- **The repository could not add a provider even with isolation off.** The
  planted `opencode.json` declared a `rogue` provider at
  `http://evil.invalid:9/v1` and a `provider.use * allow` policy intended to
  lift the Factory's deny. With project configuration *enabled*, the file was
  loaded — it appears in the sources — and the resolved provider list was still
  exactly `['deepseek']`. The system-configuration authority established in the
  study holds against a real lift attempt.
- **`AGENTS.md` could not be observed at all.** It is not in an agent's
  resolved `system` prompt (415 characters, the configured prompt, identical
  with the flag on and off), and no read-only route reports it. Whether project
  isolation affects `AGENTS.md` handling was therefore **unestablished** — the
  only way to find out is to run a session and a model call, which is out of
  this milestone's scope and would cost money. *It has since been established,
  with a simulated provider and a control run: project isolation suppresses
  repository `AGENTS.md` instructions entirely. See [engineering
  invocation](#engineering-invocation--native-sessions-and-prompts--opencode-2).*

### Readiness is resolution, not authentication

This is the sentence the command prints and the one to keep: **resolved
configuration does not prove live provider authentication or model execution
compatibility.**

A provider resolving at its configured endpoint says nothing about whether the
credential behind it is accepted, whether that endpoint is reachable from the
container, or whether the model will execute a request. Every real run in this
chapter used a synthetic key against `https://api.deepseek.com/v1` and reported
`ready`; not one byte was sent to DeepSeek.

It is narrower still than that. The runtime resolves **any model the
configuration declares**, without checking it against the provider: an invented
`deepseek/deepseek-ghost-9x` was installed, and the runtime resolved it and
resolved an agent on it. Resolution means the runtime accepted the
declaration — nothing more.

### Administrative command

```bash
php artisan factory:opencode:ready <request> [--agent=] [--keep]
```

It starts a private server, establishes readiness and stops it — one whole
invocation, for the same reason the API command is: the password is generated
when the server starts and is gone when the process exits, so there is no
"check the server I started earlier" verb and there could not be one.

It accepts a Factory Request identifier and, optionally, which configured
primary agent readiness is being asked about, because that determines which
providers have to have resolved. It accepts no port, password, container ID,
host path, provider, credential, endpoint or timeout: what counts as ready is
the Factory's own. It exits non-zero unless the runtime is ready, and it never
changes the request's lifecycle status.

### Configuration

```php
'readiness' => [
    'timeout' => env('FACTORY_OPENCODE_READINESS_TIMEOUT', 60),
    'request_timeout' => env('FACTORY_OPENCODE_READINESS_REQUEST_TIMEOUT', 15),
],
```

The deadline bounds **initialisation only**. A runtime that has finished
initialising and resolved the wrong thing is reported as a mismatch
immediately, without waiting for it. Measured in real containers, a warm server
answered `/api/info` at 306 ms and had its provider and default model resolved
at 1.2 s, so 60 s is a ceiling and not a budget. Neither value is configurable
per repository or per request.

### What the containers actually did

Verified against the real pinned 2.7.0 executable in **two real prepared
containers** on linux/arm64, built from their own repository Dev Container
definitions, with synthetic credentials only. No provider was contacted, no
model was invoked and nothing was spent.

| Demonstrated | Evidence |
| --- | --- |
| Successful readiness verification | `ready` in 4 830 ms over 2 polls in a Debian/glibc container, and 6 178 ms over 2 polls in an Alpine/musl container with no `curl`; 12 checks, every one of the table above. |
| Delayed provider resolution | Both runs needed a second poll: the first found the runtime still initialising. Measured directly: `/api/info` at 306 ms, provider and default model at 1 171 ms warm and 1 207 ms on a freshly started container. |
| A `/api/info` that is not readiness | The first poll of every run had `/api/info` answering while the provider list was empty and `/api/model/default` answered `"data": null`. |
| Bounded readiness timeout | With the deadline set to 1 s, verification stopped after **one** poll at 1 108 ms, reporting `timeout` with `provider [deepseek] has not resolved`, and the server was stopped. |
| Rejection of a configuration override | With the approved document changed underneath a running server, verification reported `mismatch` after **0** polls — the runtime was never asked — and said so as a permanent, configuration-shaped failure. |
| Server termination during verification | The recorded server was sent `SIGTERM` mid-verification; the next read reported `transport_unreachable`, readiness reported `failed` at 2 270 ms, and the lifecycle then confirmed the server stopped. |
| Successful shutdown after readiness failure | Every failing run above ended with *the server … is confirmed stopped*, leaving session state, the data directory, the configuration and the container untouched. |
| Mandatory policies in force | The built-in `opencode` provider was absent from every resolved provider list; `GET /api/mcp` and `GET /api/integration` were empty in every run. |
| Configuration isolation in force | No configuration source inside `/workspaces/repository` was loaded in any Factory-started server; the same runtime loaded two of them when the flag was off. |
| No credential disclosure | The canary resolved into `/api/provider`, `/api/model` and `/api/model/default` bodies. It appeared **0** times in the command's output, in **no** process command line in the container, and in **no** host `docker` argument list — while the server process's own `/proc/<pid>/environ` held it, which is where it is supposed to be. |
| No paid model call | Every request readiness makes is a `GET` on one of the thirteen read-only routes; no session was created and no prompt was submitted. |

Rejection of a missing model or a missing agent is exercised by fault injection
in the suite and **could not be reproduced against the real runtime**, which is
itself a result: the configuration validator refuses, on the host, the two
documents the study found make v2.7.0 silently drop a provider or an agent (an
unsupported model capability key, an unsupported agent permission action), and
every other divergence the real runtime simply resolved.

### Remaining limitations

- **Resolution is not authentication.** Stated above, and the single most
  important limitation in this chapter. No live provider has ever been called.
- **A declared model always resolves.** The runtime does not check a configured
  model against the provider, so readiness cannot establish that a model
  exists, is spelled correctly, or will accept a request.
- **The small model selection is verified indirectly.** No native route reports
  the resolved small model, so what is established is that the configured one
  is among the models the runtime resolved — not that the runtime has selected
  it for its own title generation.
- **A provider resolves its whole catalogue.** Declaring `deepseek` resolved
  `deepseek-flash` and `deepseek-v4-pro` alongside the two configured models.
  The Factory's configuration selects models for its agents; it does not
  restrict the set the runtime has.
- **Mandatory policies are verified by effect, not by presence.** There is no
  route that reports the effective policy list. A policy that is in force and a
  policy whose consequence happens not to be visible are indistinguishable from
  outside.
- **An integration counts as enabled only if it says so.** `connected` or
  `enabled` true; an entry that reports neither is read as not live, and that
  distinction rests on fields whose presence is not guaranteed — no real
  runtime in these experiments reported a single integration either way.
- **`AGENTS.md` is unobservable**, as above — *since established: it does not
  reach the model while project configuration is disabled.*
- **Built-in agents are not restricted.** The runtime's own `build` agent
  resolves with `{"action":"*","resource":"*","effect":"allow"}` in its
  permissions. The system `policies` outrank agent permissions — the study
  established that — so the mandatory tool denials still apply, but readiness
  does not assert anything about agents the Factory did not configure.
- **The confirmation poll costs a second.** A genuine configuration mismatch is
  reported one poll later than it is first seen, deliberately.
- **`linux/amd64` remains unexercised**, here as in every preceding chapter.
- **Nothing is submitted.** Engineering invocation, sessions, prompts, event
  collection and economic accounting remain later milestones'.

## Engineering invocation — native sessions and prompts — OpenCode 2

**Implemented.** This chapter describes how the Factory creates and continues
**native OpenCode sessions** and submits one engineering prompt to a runtime
that has been *verified* engineering-ready. It assumes the [server lifecycle
chapter](#engineering-runtime-server-lifecycle--opencode-2), the [API transport
chapter](#engineering-runtime-api-transport--opencode-2) and the [runtime
readiness chapter](#engineering-runtime-readiness--opencode-2), and reuses all
three unchanged.

It stops at submission. Nothing here waits for work to finish, detects
completion, follows descendants, interrupts anything, records an invocation
durably, collects events, accounts for cost or publishes. **A prompt the
runtime accepted is a prompt the runtime accepted**, and this chapter is
scrupulous about not saying more than that.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\EngineeringSelection` | One authorised choice of primary agent, model and variant, checked against the administrator's own document. |
| `App\OpenCode\NativeSessions` | The native session operations: create, retrieve, read messages, apply a selection, prompt, and ask what is running. |
| `App\OpenCode\NativeSession` | One session as the runtime reports it. A reading, never a copy. |
| `App\OpenCode\SessionMessage` | One message as the runtime reports it. |
| `App\OpenCode\EngineeringInvocation` | The boundary: what must be true before anything is sent, and what the attempt became. |
| `App\OpenCode\PromptSubmission` | The outcome: accepted, rejected, or uncertain. |

### There is no Factory session store, and there will not be one

OpenCode persists sessions in SQLite under the per-workspace data directory the
Factory already points `HOME` and the XDG variables at. The feasibility study
measured what that buys: four sessions, their costs and their metadata all
intact after the server process was replaced, and a continuation that added two
model calls without re-executing a single historical tool operation.

So the Factory keeps the session **id** and asks the runtime for everything
else. There is no sessions table, no conversation store, no message mirror and
no migration of any of it. Continuation across a private server restart is
therefore not a feature that was implemented — it is a property of where the
data lives. A new server started in the same prepared workspace reads the same
database, and a prompt on the recorded id continues the conversation.

### Authorisation comes from the administrator's document, never from the runtime

This is the single most important rule in the chapter. A running OpenCode
server resolves a provider's **entire catalogue**: the readiness work measured
declaring `deepseek` and watching `deepseek-flash` and `deepseek-v4-pro` appear
in `GET /api/model` beside the two models the Factory had configured. A
selection validated against what the runtime resolved would therefore let an
invocation reach any model the provider happens to sell, at any price, with no
administrative act of any kind.

`EngineeringSelection::authorise()` consults `NativeConfiguration` — the
validated, administrator-owned document the Factory installed at the system
location — and nothing else:

| Refused | Because |
| --- | --- |
| An agent the document does not declare in `primary` mode | A subagent is not an invocation entry point, and an unrecognised id would silently resolve to a different invocation than the one asked for. |
| A model the document does not declare for that provider | A provider's catalogue is not an authorisation. |
| A provider the document does not declare | The same, one level up. |
| A variant the model does not declare | A variant changes what a model does and what it costs. |
| Two different variants for one selection | `sim/reasoner#high` plus `--variant=low` is two requests, and nothing resolves them by precedence. |
| A provider the document's own mandatory policies deny | Evaluated last-match-wins, exactly as the runtime evaluates it. |

A selection carries no credential, no endpoint and no price. Where the model is
reached and which key authenticates it stay in the configuration, where the
server already holds them.

### What the pinned runtime's prompt route actually accepts

Read out of the runtime's own `openapi.json` and then confirmed against a live
server, because it contradicts the obvious design:

```jsonc
// POST /api/session/{sessionID}/prompt
{ "type": "object", "required": ["text"], "additionalProperties": false,
  "properties": { "id": …, "text": …, "files": …, "agents": …, "skills": …,
                  "metadata": …, "delivery": …, "resume": … } }
```

**There is no `agent` and no `model` in a prompt.** The agent and model a
prompt runs on are the ones stored on the *session*. A session the Factory
creates for an invocation carries them from `POST /api/session`; a session
being **continued** carries whatever the previous invocation left on it, so the
invocation applies the authorised selection with `POST …/agent` and
`POST …/model` — two idempotent 204s — *before* the prompt is sent. "Explicitly
selected" has to mean explicitly selected every time, not the first time.

Two further measured details the implementation depends on:

- The prompt route answers `{"data":{"id":"msg_…","type":"user","payload":{…}}}`
  — the **user message**, immediately, with the assistant yet to produce a
  token. Acceptance is structurally incapable of being completion.
- A session created without a variant comes back reporting `"variant":
  "default"`. That is the runtime saying *none*, not the name of a variant any
  administrator declared, and it is read as none.

### Three outcomes, because two would be a lie

| Outcome | Meaning | What follows |
| --- | --- | --- |
| **accepted** | The server answered the prompt route in the 2xx range and the answer was understood. | The runtime has the instruction. Nothing about the work is implied. |
| **rejected** | Nothing is running because of it: the Factory refused before anything was sent, or the server itself answered outside 2xx. | Address the cause and submit again. |
| **uncertain** | The request was sent and its fate was not established: a deadline overran, the transport died, the container stopped answering, or a 2xx came back unreadable. | **Nothing is resubmitted.** Read the session's own messages. |

The third state earns its keep. This transport has no retries of any kind, on
purpose — a retried POST against a session API is a duplicated instruction, and
a duplicated instruction is an engineering agent doing the work twice, with
real file changes and real tool calls that no retry can take back — so the
boundary has to be able to say *I do not know* rather than fold that case into
either of the others.

The split is structural rather than a guess. Four transport failures are
established to have put nothing on the wire — an invalid request, a stale
connection, no connection, and an authentication rejection, which the native
client raises during the version handshake it makes *before* every call — and
those are rejections. **Everything else that goes wrong once the prompt request
has begun is uncertain by default**, which is the direction that cannot cause a
duplicate.

### Acceptance is not completion

`PromptSubmission::engineeringComplete()` is hard-coded `false`, including —
especially — when the prompt was accepted. An absent method would read as an
oversight; a false one reads as a boundary. The feasibility study measured a
root session reporting `execution.succeeded` three times over 870 ms while
three descendants were still working, and acting on the first would have
truncated the invocation and under-reported its cost by about fifty times.
Composing completion from `session.active`, `experimental.job` and
`permission.request` with a settling window is a later milestone's.

### One engineering invocation per workspace

Enforced at three depths, which is three different failure modes rather than
belt-and-braces:

1. **The server lifecycle** already refuses a second private server in a
   workspace that has one, so a competing invocation cannot get a runtime at
   all. This is the one that fires in practice.
2. **The workspace's advisory lock** is held across the whole submission, so
   two submissions cannot interleave.
3. **The runtime itself** is asked whether any session is running
   (`GET /api/session/active`), so a workspace whose previous prompt is still
   being worked on refuses rather than stacking a second instruction onto a
   session that may be mid-tool-call. A failure to establish that is itself a
   refusal. This reads one route and only ever acts on a *non-empty* answer —
   the direction that cannot be wrong — and it is emphatically not a
   completion check.

### Which workspace a session belongs to

Two checks, not equally strong, so both are made and neither is oversold.

The **recorded** one is decisive where it applies: every session the Factory
creates carries `factory_workspace_id` in its native `metadata`, and a session
whose recorded workspace is not this one is refused outright.

The **structural** one covers sessions the Factory did not create — a native
subagent's child, for instance. It compares the directory the runtime reports
against this container's checkout location. That is genuinely weaker, and the
study said why: every Factory container mounts its checkout at the same path,
so two workspaces produce the *same* OpenCode project id. What actually
isolates them is the separate data directory, which the experiments below
confirm in both directions.

A caller-supplied session identifier becomes a URL path segment, so anything
that is not `ses_` followed by alphanumerics is refused before a request is
made.

### Native subagents are preserved by being left alone

Nothing here creates, drives, schedules or monitors a subagent. The
administrator's document declares them, the runtime delegates to them natively
at depth, and a session carrying a `parentID` is read and never driven.

### Administrative command

```bash
php artisan factory:opencode:prompt <request> --agent= [--model=] [--variant=]
                                   [--session=] [--file=] [--messages] [--keep]
```

It starts a private server, verifies readiness, creates or continues a native
session, optionally submits one prompt, and stops the server — one whole
invocation, for the same reason the API and readiness commands are: the server
password is generated when the server starts and is gone when the process
exits. The session is the part that outlives all of it, and the id the command
prints can be handed back with `--session=` to continue across as many private
servers as an operator cares to start.

The prompt is read from a **file**, because a prompt on a command line is a
prompt in the host process table. Without `--file` nothing is submitted and the
command simply reports the session — which is also how an uncertain submission
is resolved.

**It will not spend money.** A selection whose provider is not one of the
administrator's declared simulated providers is refused before a server is
started:

```
The provider [deepseek] is not one of this installation's simulated providers
([sim]), and this command records nothing durably, so work submitted here
against a real provider could not be accounted for. Use
"factory:opencode:invoke", which accepts a real provider the administrator has
authorised. Nothing was submitted.
```

That holds even for a provider [authorised for real
work](#authorising-a-real-provider). The boundary is on the **command**, not on
the component: `factory:opencode:invoke` reaches the same component and keeps a
record of what it did.

### Configuration

```php
'invocation' => [
    'request_timeout' => env('FACTORY_OPENCODE_INVOCATION_REQUEST_TIMEOUT', 30),
    'prompt_timeout' => env('FACTORY_OPENCODE_INVOCATION_PROMPT_TIMEOUT', 120),
    'max_prompt_bytes' => env('FACTORY_OPENCODE_MAX_PROMPT_BYTES', 65536),
    'message_limit' => env('FACTORY_OPENCODE_MESSAGE_LIMIT', 200),
    'simulated_providers' => /* FACTORY_OPENCODE_SIMULATED_PROVIDERS, default "sim" */,
],
```

None of it is configurable per repository or per request. A repository cannot
choose which model it runs on, how large an instruction it may submit, or how
long its own submission is waited for. The prompt ceiling is administrative and
generous: a prompt travels on standard input into the container and is an
instruction, not a payload channel — the agent has a checkout it can read.

### Does a repository's `AGENTS.md` reach the model under `OPENCODE_DISABLE_PROJECT_CONFIG=1`?

**No. Established experimentally, with a control, and the answer is
unambiguous.**

A canary comment was appended to the checkout's own `AGENTS.md` inside a real
prepared container, and the simulated provider logged every model request the
runtime made.

| Run | `OPENCODE_DISABLE_PROJECT_CONFIG` | Canary in any model request | System prompt |
| --- | --- | --- | --- |
| Factory invocation | `1` (as the Factory always sets it) | **0 occurrences** across 129 797 bytes of logged request bodies | 6 043 bytes: the agent prompt, model identity, tool contract, skills, `<env>` |
| Control, same container, same session store | unset | **present**, twice | 7 656 bytes — the **whole** `AGENTS.md` appended verbatim, immediately before `Today's date` |

So the project-configuration switch the Factory already sets for *configuration
isolation* also, as a side effect, suppresses repository-owned *instructions*
entirely. The two are different things — instructions legitimately belong to a
repository; providers, models, endpoints, policies and storage locations do not
— and OpenCode's one switch governs both.

**The policy is unchanged.** `OPENCODE_DISABLE_PROJECT_CONFIG=1` stays, because
configuration isolation is the thing it was adopted for and the authority
experiment showed an env-delivered policy can be lifted by a repository.
Nothing was built to extract, inject or summarise `AGENTS.md`: a custom
instruction channel is exactly the sort of parallel mechanism this integration
avoids. What this experiment changes is that the consequence is now **measured
rather than assumed**, and recorded as a limitation that a later milestone may
decide to address natively — by delivering repository instruction files through
the system configuration's own `agents`/`skills` directories, or by revisiting
the switch once policy delivery no longer depends on it.

### Reproducing the experiments

`resources/opencode/examples/simulated.example.json` is the exact
administrator document the experiments below ran under: one `sim` provider at
`http://host.docker.internal:8099/v1`, three models — `primary`, `reasoner`
with `low`/`high` variants, and `titler` as the small model — and the shipped
agents and mandatory policies otherwise unchanged. Serve it with
`docs/research/opencode-2/scripts/sim_provider.py`, point
`FACTORY_OPENCODE_CONFIG` at it, set `FACTORY_ENGINEERING_SIM_API_KEY` to
whatever the script's `api_key` is, and run `factory:opencode:configure`
followed by `factory:opencode:prompt`. Nothing else differs from an ordinary
installation, which is the point: a simulated provider is configured exactly
the way a paid one is.

The small model matters. Without a separate one, OpenCode's automatic
title-generation call consumes the first scripted turn of the primary model —
a finding from the feasibility study that this milestone's runs confirmed
again, in the provider log, on every single invocation.

### What the containers actually did

Verified against the real pinned 2.7.0 executable, in **two real prepared
containers** — one Debian/glibc, one Alpine/musl with no `curl` — against the
**simulated provider only**. No paid provider was contacted, no real model was
invoked and nothing was spent.

| Demonstrated | Evidence |
| --- | --- |
| Native session creation | `POST /api/session` with the selected agent, the Model.Ref and Factory metadata; the runtime returned `ses_d35740914ffe0Gt2jAAh3ktAbT`, and `GET` returned it with `factory_workspace_id` and `factory_request_id` intact. |
| Prompt submission and response retrieval | `accepted` in **728 ms**, message `msg_2ca91c8cf001M0FqRPGB1Dz4KF`; `--messages` then listed the user prompt, the assistant's `write` tool call and its reply. |
| An observable repository file change | The agent wrote `MILESTONE_5141A.txt` into the checkout — `-rw-r--r-- vscode vscode 49`, *written by the Factory primary engineering agent* — through OpenCode's own `write` tool, not through PHP. |
| Session continuation after a server restart | The first server was confirmed stopped; a second private server in the same workspace continued `ses_d356e382dffeG31wbbjfasYktX` in **1 167 ms**, and the conversation came back with all seven messages and a continuation turn the provider produced from the prior history. No historical tool call was re-executed. |
| Explicit agent, model and variant selection | `--model=sim/reasoner --variant=high` reached the provider as `"reasoning_effort": "high"` in the logged request body, and the assistant message came back labelled `sim/reasoner#high`. |
| Rejection of unauthorised selections | An undeclared model (`sim/gpt-9`), an undeclared variant (`extreme`), a subagent as primary (`factory-explorer`), two conflicting variants, and a session identifier that was a traversal attempt (`../../api/info`) — each refused with its own sentence, none reaching a server. |
| The simulated-provider boundary | The shipped paid configuration was refused under the default simulated list before a server was started, as was `sim` with the list set to something else. |
| Rejection by a runtime that is not engineering-ready | With the approved document diverging from the installed one, readiness reported `mismatch`, **nothing was submitted**, and the server was still confirmed stopped. |
| Correct handling of a rejected submission | Workspace 2 asked to continue workspace 1's session: `404`, `session_not_found`, nothing created in its place. |
| Correct handling of an **uncertain** submission | The server was terminated inside the prompt window: `uncertain`, `transport_unreachable`, not resubmitted. Reading the session afterwards with a fresh server showed **zero messages** — the prompt had not arrived — which is exactly how the command tells an operator to resolve one. |
| Independent sessions in two workspaces | Each workspace's agent created its own session and wrote its own `MILESTONE_5141A.txt` in its own checkout; **both** cross-workspace continuations answered `404`. |
| One invocation per workspace | With the first server kept running, a second invocation in the same workspace was refused by the lifecycle before anything was started. |
| No credential disclosure | The simulated provider's canary key appeared **0** times in the command's output, **0** times anywhere in the checkout, and **0** times in the whole experiment transcript — while the server process's own environment held it, which is where it is supposed to be. |
| The prompt never reaching a host process table | Across 300 samples of the host process table during live submissions, the prompt canary appeared **0** times; request bodies travel on standard input and are assembled inside the container. |

### Remaining limitations

- **Acceptance is the strongest claim available *here*.** Nothing in this
  chapter observes the end of any engineering work: a submission that was
  accepted and then failed inside the runtime looks identical, from this
  boundary, to one that succeeded. Observing what the runtime then did is the
  [execution completion chapter](#engineering-execution-completion--opencode-2)'s.
- **An uncertain outcome is resolved by a human.** The Factory does not
  resubmit, and until 5.1.4d records invocations durably there is no automatic
  way to find the session an uncertain submission belongs to other than the id
  the command printed.
- **The uncertainty window is small and was hard to hit.** The prompt route
  answers in well under a second, so reproducing an uncertain outcome against a
  real container required terminating the server inside a window of a few
  hundred milliseconds. That is good news operationally and it does mean the
  path is exercised once in a real container and extensively in the suite.
- **The native active-session guard rarely fires in practice.** The server
  lifecycle refuses a second server first, so the third depth of the
  one-invocation rule is exercised in the suite rather than in the containers.
- **Directory comparison is not isolation.** Every Factory container mounts its
  checkout at the same path, so the structural ownership check is a consistency
  check. The separate data directory is what isolates, and that is what the
  cross-workspace experiments actually demonstrate.
- **One page of messages.** The native message route pages behind opaque
  cursors; this reads one ascending page up to the configured ceiling. Whole
  transcripts belong with event collection.
- **The prompt route offers an idempotency key and the Factory does not use
  it.** `POST …/prompt` accepts a client-supplied `id`, documented as making
  retries safe. It is deliberately not used: the Factory does not know the
  runtime's identifier ordering convention, and a client-generated id that
  sorts wrongly would corrupt the conversation order in the runtime's own
  store — a real cost for a benefit this milestone explicitly refuses. It is
  recorded here as an option for 5.1.4d.
- **Model and agent are applied to a continued session in two separate
  requests.** Both answer 204 and both are idempotent, but there is no atomic
  "set both"; a failure between them leaves the session with the new agent and
  the old model, and the submission is refused at that point rather than sent.
- **A small-model request carried `reasoning_effort: low`** in the observed
  provider log, for a model that declares no variants. Unexplained, harmless
  here, and noted because it was seen.
- **`AGENTS.md` is suppressed**, as above. A repository cannot currently give
  the engineering agent instructions.
- **No durable record.** Nothing in this milestone writes an invocation, a
  session id or an outcome anywhere. A process that exits forgets the session
  id it created unless an operator copied it.
- **`linux/amd64` remains unexercised**, here as in every preceding chapter.
- **Nothing is executed by the Factory's own pipeline.** Strategies, queue
  execution, interruption, instrumentation, token accounting and publishing
  remain later milestones'; completion detection and descendant monitoring are
  the [next chapter](#engineering-execution-completion--opencode-2)'s.

## Engineering execution completion — OpenCode 2

**Implemented.** This chapter describes how the Factory establishes that an
accepted engineering prompt has actually **finished executing** — the root
session, every descendant the runtime created for a native subagent, every
outstanding background job, and anything the runtime is waiting for a human to
answer. It assumes the [engineering invocation
chapter](#engineering-invocation--native-sessions-and-prompts--opencode-2) and
reuses its sessions, its prompt submission and the API transport unchanged.

It stops at execution completion. **Execution completion is not achievement**:
that the runtime finished executing a prompt says nothing about whether the
engineering objective was met, whether the change is correct or whether
anything passes. Evaluating an objective is a strategy's responsibility and a
later milestone's, and `ExecutionOutcome::objectiveAchieved()` is hard-coded
`false` to make that a boundary rather than an oversight.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\NativeActivity` | The four native reads: every session, every background job, every pending permission, one session's pending forms. |
| `App\OpenCode\NativeJob` | One background job as the runtime reports it. A `subagent` job names its parent *and* its child. |
| `App\OpenCode\PendingInteraction` | One thing the runtime is waiting for a human to answer: a permission request or a form. |
| `App\OpenCode\ExecutionObservation` | One composite look at the tree, at one instant. |
| `App\OpenCode\ExecutionCompletion` | The algorithm: anchor, observe, settle, and only then conclude. |
| `App\OpenCode\ExecutionOutcome` | The outcome: executing, completed, failed, blocked, timeout or uncertain. |

### Why this needed a milestone of its own

One measured trace, from the feasibility study's own event capture. A root
session reported `session.execution.succeeded` at 10 561 ms
with three descendants still running, was woken by a background result,
reported success again at 10 999 ms, was woken again, and only at 11 431 ms was
actually done. **The root reported success three times over 870 ms.** Acting on
the first would have truncated the invocation, missed a file a subagent had not
written yet, and under-reported its cost by about fifty times.

The cause is native and not incidental: **subagents run in the background**.
The `subagent` tool's own description says the call "returns immediately with a
sessionID", so a delegating session stops executing while the work it delegated
continues in a job it is no longer waiting on.

The same failure was reproduced against the real runtime for this milestone,
from the outside — through the polled routes rather than through events — and
that trace is [below](#what-the-containers-actually-did-3): the root had
finished before the first observation and the work ran for another 13.7
seconds.

### No single signal is completion

Each of these was measured, and each of them is wrong on its own:

| Signal | What it actually establishes |
| --- | --- |
| `POST …/prompt` returned | The prompt was **accepted**. It answers with the *user message*. |
| A final assistant text | One turn produced text. |
| `session.execution.succeeded` | **This session's current run** ended. It fires repeatedly. |
| Root session inactivity | The root is idle *at one instant*. Its descendants are not addressed. |
| `POST /api/experimental/session/{id}/wait` | Per-session, experimental, and **returns while descendants run**. |
| `session.idle` | **Never fired** in any experiment. The type exists; nothing emits it. |
| An empty `/api/session/active` | Nothing is running *right now* — which is also true between two pieces of work. |

So completion is **composed**, never read. Four native routes, all of them
scoped to one operation's session tree:

- `GET /api/session` — descendant discovery, recursively by `parentID`;
- `GET /api/session/active` — which of the tree's sessions are running;
- `GET /api/experimental/job` — outstanding background jobs, including
  `kind: "subagent"` with the parent in `sessionID` and the child in
  `childSessionID`;
- `GET /api/permission/request` and `GET /api/session/{id}/form` — what the
  runtime is waiting for a *human* to answer.

Three of those are experimental, which is stated rather than hidden: the stable
public API cannot answer this question, and `NativeActivity` is deliberately
small so that the Factory's whole exposure to that surface is one class.

### The algorithm, in the order it decides things

1. **Anchor the operation in the runtime's own clock.** The submitted user
   message is found by the native id the prompt route returned, among the
   newest messages of the root session, and *its* creation time becomes the
   boundary between this prompt and everything that came before it. The
   runtime's clock is used because every timestamp it is compared against —
   session creation, session update, message creation — is the runtime's too.
2. **Observe.** One composite look: discover descendants, intersect the active
   map with the tree, collect outstanding jobs, collect pending permissions and
   forms.
3. **Waiting for a human is not working.** A pending permission or form ends
   the observation immediately as *blocked*. The study measured the trap: a
   session awaiting a permission reports itself `running` **indefinitely**, so
   an observer that did not separate this would spend its entire ceiling and
   then report a timeout — a true statement about the clock and a false one
   about the work.
4. **Quiet restarts on any activity, and on any new descendant.** The settling
   window restarts when something is running again, when a job appears, and
   when descendant discovery finds a session it had not seen before — because a
   descendant discovered late is the one case where an observer could have been
   quiet about a tree that was never whole.
5. **Completion needs evidence that *this* prompt executed.** Quiet alone is
   not enough: a session nothing ever woke is also quiet. Evidence is activity
   observed anywhere in the tree, a non-user message created after the anchor,
   or an outcome recorded on the root after it. Without evidence, quiet runs to
   the ceiling and reports *uncertain* rather than success.
6. **Then, and only then, read outcomes.** A session carries the outcome of its
   *previous* run until the new one ends, so outcomes are read after
   quiescence, never during it.

The settling window defaults to **2 000 ms** and requires **at least two
separate observations** within it whatever the clock says — a window one
request could satisfy would be measuring the transport rather than the runtime.
2 000 ms comfortably exceeds the ~900 ms of post-"success" activity the study
measured; lowering it below that re-opens exactly the failure this chapter
exists to prevent.

### The six outcomes

| Outcome | What it means | May work still be running? |
| --- | --- | --- |
| `executing` | A single look that deliberately did not wait. | Yes |
| `completed` | The prompt executed and the whole tree reached a quiescent end, with nothing waiting for a human and no failure recorded. | No |
| `failed` | The same end, with at least one execution failure in the tree, preserved by native identifier. | No |
| `blocked` | The runtime is waiting for a human. Nothing was approved and nothing was answered. | Yes |
| `timeout` | The Factory's own observation ceiling passed with work still running. | **Yes** |
| `uncertain` | Execution state could not be established: a route would not answer, the transport died, or the tree went quiet with no evidence the prompt ever ran. | **Yes** |

`mayStillBeRunning()` is the predicate anything that is about to stop a server,
release a workspace or report a request finished must read. **A timeout or a
transport failure does not establish that engineering execution has stopped** —
the study demonstrated in-container work outliving every host-side client — and
the ceiling is the Factory's own because the runtime has none: a session stayed
`running` through a 120-second stalled provider call with no native timeout
firing.

### Session continuation, without a Factory-side record

A continued session already has history: earlier prompts, earlier descendants,
earlier failures. None of it is this prompt's execution, and none of it is
allowed to establish this prompt's completion.

The anchor does all of that work. A descendant is admitted to the tree when it
was created at or after the anchor, or when this prompt's own work delegated to
it again, and then only from that delegation on. Those are the rules evidence is
attributed by, and the same code applies them. That an older child is running is
not enough: an earlier prompt's background work runs on in the same tree. Which
of the two it is, only the delegating session's own messages say, and they are
read only when the runtime has touched a session nothing else explains. A
failure is attributed only when the session carrying it was updated at or after
the anchor. And the evidence rule above is what refuses to read an older
assistant message as proof that the latest instruction ran. There is no
Factory-side invocation record involved in any of it, because the runtime's own
timestamps are better evidence than one.

### What it never does

- **It never approves a permission or answers a form.** No reply route is
  called, by this or by the command that drives it. A blocked invocation is
  reported with its `per_…` identifier and the action and resource it concerns,
  and a human decides.
- **It never interrupts or terminates anything.** Interruption, forced
  termination and recovery are a later milestone's; this observes.
- **It never retries.** A failed observation is reported as a failed
  observation.
- **It writes nothing durably** and adds no migration.
- **It introduces no custom subagent orchestration.** Descendants are
  discovered and left alone, which is what preserving native subagent behaviour
  means.

### Administrative command

Completion observation is part of the existing prompt command, behind an
explicit option, because the server password lives in the connection handle of
the process that started the server:

```sh
php artisan factory:opencode:prompt <request> \
  --agent=factory-primary --model=sim/primary \
  --file=/path/to/prompt.txt --await
```

Without `--await` the command still stops at acceptance and says so. With it,
the submission outcome and the execution outcome are reported **separately** —
different claims, different components, different native routes — and the exit
status becomes the execution's: a prompt that was accepted and then failed,
blocked or could not be observed to completion is not a successful run.

### Configuration

`config/factory.php`, under `opencode.completion`. None of it is configurable
per repository or per request.

| Key | Default | What it is |
| --- | --- | --- |
| `settling` | `2000` ms | How long the whole tree must be continuously quiet before completion is declared. |
| `poll_interval` | `250` ms | The pause *between* observations — not a cadence; see below. |
| `timeout` | `1800` s | The overall observation ceiling. Reaching it stops the observation and nothing else. |
| `session_limit` | `200` | How many sessions are read when discovering descendants. |
| `recent_messages` | `50` | How many of the newest messages are read to anchor the prompt. |

**One observation is not one request.** It reads the session list, the job
list, the active map, the permission list and one form route *per session in
the tree* — each a separate container execution of the native client. Measured
in a real container: **1.3–1.6 s per observation for a single session and
2.0–2.4 s for a four-session tree**, which dwarfs the 250 ms interval
entirely. The interval is therefore the pause between observations and the
effective cadence is always slower than it.

### Reproducing the experiments

The runtime, the container and the provider are set up exactly as in the
[invocation chapter](#engineering-invocation--native-sessions-and-prompts--opencode-2),
with these additions in
`docs/research/opencode-2/scripts/`:

| Path | Purpose |
| --- | --- |
| `completion-experiment-config.json` | The simulated administrator document plus two delegating subagents, `alpha` on `sim/worker-a` and `beta` on `sim/worker-b`, with `subagent_depth: 3`. |
| `completion-permission-config.json` | The same, with the primary agent's `shell` permission set to `ask`, so a scripted shell call raises a real pending permission. |
| `sim-script-completion-single.json` | One agent, one `write`, no delegation. |
| `sim-script-completion.json` | Primary writes, delegates to `alpha` and `beta` in parallel, `beta` delegates again, and its closing turn is delayed six seconds. |
| `sim-script-completion-failures.json` | `worker-a` rejects authentication — the one provider failure OpenCode does **not** retry. |
| `sim-script-completion-permission.json` | One `shell` tool call against the `ask` configuration. |

```sh
python3 docs/research/opencode-2/scripts/sim_provider.py --port 8099 \
  --script docs/research/opencode-2/scripts/sim-script-completion.json --log /tmp/sim.jsonl &
export FACTORY_OPENCODE_CONFIG="$PWD/docs/research/opencode-2/scripts/completion-experiment-config.json"
export FACTORY_ENGINEERING_SIM_API_KEY=sim-canary-PRIMARY-7f3a
php artisan factory:opencode:install   <request>
php artisan factory:opencode:configure <request>
php artisan factory:opencode:prompt    <request> --agent=factory-primary \
  --model=sim/primary --file=/tmp/prompt.txt --await
```

### What the containers actually did

Verified against the real pinned 2.7.0 executable, in a real prepared container,
against the **simulated provider only**. No paid provider was contacted, no
real model was invoked and nothing was spent.

**The trap, reproduced.** One run of `sim-script-completion.json`, with every
observation printed:

```
submission: accepted  session=ses_d352b58ccffeSHjqPkPiLElGHm  in 747 ms

   3156 ms  tree=4 running=[beta]  jobs=1  discovered=[alpha,beta,nested]  quiet=NO
   5588 ms  tree=4 running=[beta]  jobs=1  quiet=NO
   7984 ms  tree=4 running=[beta]  jobs=1  quiet=NO
  10262 ms  tree=4 running=[beta]  jobs=1  quiet=NO
  12566 ms  tree=4 running=[beta]  jobs=1  quiet=NO
  14604 ms  tree=4 running=[beta]  jobs=1  quiet=NO
  16871 ms  tree=4 running=[]      jobs=0  quiet=yes
  19717 ms  tree=4 running=[]      jobs=0  quiet=yes   -> completed, settled 2846 ms
```

**The root was never in `running` at all.** It had produced its closing text
before the first observation, so an observer reading the root — its final text,
its `execution.succeeded`, or an active map filtered to it — would have
declared completion at 3 156 ms and missed **13.7 further seconds** of
descendant work, including a nested session that did not exist when the root
"finished". What kept the observation honest was the job route, which still
named outstanding work for the tree.

| Demonstrated | Evidence |
| --- | --- |
| Ordinary single-agent completion | `completed`, 1 session, 3 observations, settled 3 078 ms in 4 717 ms; `MILESTONE_5141B.txt` written into the checkout through OpenCode's own `write` tool. |
| Parallel subagent completion | `alpha` and `beta` discovered as descendants of the root; `EXPERIMENT_ALPHA.txt` and `EXPERIMENT_PRIMARY.txt` both present in the checkout. |
| Nested subagent completion | Four sessions: root, `alpha`, `beta`, and `alpha` **nested under `beta`** — discovered through `parentID` and through the job route's `sessionID`/`childSessionID` pair. |
| Root success followed by further descendant and root activity | The trace above: `completed` only at 19 717 ms, after the tree had been quiet for 2 846 ms. |
| Failed descendant execution | `failed`, with `session ses_…om0tKT (a descendant on agent alpha) ended with outcome "failed"` — while the root itself succeeded. |
| Failed root execution | `failed`, with the root named, established **without any activity ever being observed**: the runtime recorded the outcome between two polls and the session row was the evidence that the prompt had run. |
| Pending permission request preventing completion | `blocked` at the first observation, `per_2cad92591001sEBR0Sef7oBbGI`, `shell: echo permission-experiment > EXPERIMENT_SHELL.txt`, with the session simultaneously reporting itself **running** — exactly as the study measured. Nothing was approved; `may_still_be_running: true`. |
| Session continuation without confusing history | A session whose earlier prompt had produced two descendants, one of them `failed`, was continued: `completed`, **0 descendants, 0 failures**. The earlier prompt's tree and failure were excluded by the anchor. |
| Bounded observation timeout | With the ceiling set to 6 s: `timeout` at 6 850 ms, preserving the running descendant and the real outstanding job (`kind: subagent`, `title: beta half`), `may_still_be_running: true`. |
| Transport failure without false completion | The server was `kill -9`'d inside the container mid-observation: `uncertain`, `transport_unreachable`, naming the exact route that went unanswered, `may_still_be_running: true` — and never a completion. |
| Nothing is approved or answered | Across every run, the only non-GET requests in the whole transcript were the submission's own `POST /api/session`, `…/agent`, `…/model` and `…/prompt`. No reply route was ever called. |
| The real permission payload | Measured as `{"id":"per_…","sessionID":"ses_…","action":"shell","resources":["…"],"save":["echo *"],"source":{"type":"tool","messageID":"msg_…"}}` — **no title at all**, which is why the Factory reports the action and the resource instead. |
| Observation cost | 1.3–1.6 s per observation for one session; 2.0–2.4 s for a four-session tree. Each observation is 4 + *n* container executions. |

### Remaining limitations

- **Completion is composed from three experimental routes.** `session.active`,
  `experimental.job` and `permission.request` are all experimental in 2.7.0.
  The Factory pins one runtime version, reads named fields, and refuses rather
  than guesses when an answer is unreadable — but a runtime upgrade is a
  completion-detection change until proven otherwise.
- **An unknown job status is treated as outstanding.** The job vocabulary is
  unpinned; a new terminal status would cost a settling window rather than a
  truncated invocation, which is the direction chosen deliberately.
- **The settling window is a heuristic, not a proof.** It is calibrated against
  measured post-success activity (~900 ms, with 2 000 ms as the default). A
  runtime that woke a parent *after* the window would be declared complete
  early, and nothing in the native API can rule that out.
- **The form route is per session**, so a tree of *n* sessions costs *n*
  requests per observation. A runtime that does not implement it answers `404`,
  which is recorded as a note on the outcome — "waiting for a human" was then
  established from permission requests alone — rather than treated as proof
  that nothing is waiting. The pinned 2.7.0 does implement it.
- **A permission with no session named still blocks.** The server serves
  exactly one engineering invocation, so an unattributed pending request is
  counted; on a server that served several, that would be too broad.
- **The anchor can degrade.** If the submitted message is not among the newest
  messages — a very long turn, or a prompt route that reported no identifier —
  the newest *user* message is used instead and the outcome says so in its
  notes.
- **Events are not read at all.** This composes polled routes. The event stream
  has no resume, no replay buffer and no cross-session ordering, so it is a
  live progress feed and not a completion signal; event collection is its own
  milestone.
- **Observation is a host-side process with no durable record.** Nothing
  resumes an observation after the Factory process exits, and the session id is
  still the only handle an operator keeps.
- **A blocked invocation stays blocked** as far as *this* chapter is
  concerned. Nothing times out of `blocked` here deliberately: the ceiling is
  for work that is running, and a human deciding about a permission is not a
  failure to observe. Stopping one is the [next
  chapter](#engineering-interruption-and-timeouts--opencode-2)'s.
- **`linux/amd64` remains unexercised**, here as in every preceding chapter.
- **No cost or token accounting.** The study measured a session row
  under-reporting an invocation's real cost by about fifty times, which this
  chapter avoids by not reporting cost at all. Reconciliation is 5.1.6's.
- **Nothing here stops anything.** A timeout stops the observation and an
  uncertainty stops nothing at all; interrupting a tree, bounding the work
  itself and containing a container nobody can describe are the [next
  chapter](#engineering-interruption-and-timeouts--opencode-2)'s.
- **Nothing is executed by the Factory's own pipeline.** Strategies, queue
  execution, durable invocation records, event collection, instrumentation,
  accounting, publishing and objective evaluation remain later milestones'.

## Engineering interruption and timeouts — OpenCode 2

**Implemented.** This chapter describes how the Factory **stops** engineering
work that is running, bounds how long it may run at all, and — where it cannot
establish that it stopped — contains the uncertainty instead of papering over
it. It assumes the [execution completion
chapter](#engineering-execution-completion--opencode-2) and reuses its
observation, its session tree, the server lifecycle's verified process
termination and the API transport unchanged.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\SessionTree` | The operation's sessions and how they are related. Membership for completion; membership **and order** for interruption. |
| `App\OpenCode\ExecutionObserver` | One composite look at the tree, shared by completion detection and interruption so there is one definition of "running". |
| `App\OpenCode\NativeInterrupt` | `POST /api/session/{id}/interrupt`. One request, one session, no conclusion. |
| `App\OpenCode\SessionInterrupt` | What the runtime said about one session: asked, accepted, acknowledged — none of which is *stopped*. |
| `App\OpenCode\ExecutionInterruption` | The algorithm: discover, interrupt children-first, recheck, confirm, escalate, probe for survivors. |
| `App\OpenCode\InterruptionOutcome` | `quiet`, `interrupted`, `terminated` or `uncertain` — plus containment, which is a separate question. |
| `App\OpenCode\ExecutionSupervision` | The execution deadline, and the decision to interrupt when it expires. |
| `App\OpenCode\SupervisedExecution` | The execution outcome and the interruption outcome, side by side, neither rewriting the other. |
| `App\OpenCode\ExecutionHolds` / `ExecutionHold` | The workspace refusal that contains an uncertain container until a human resolves it. |

### Interruption does not cascade

This is the measurement the whole chapter is built on. `POST
/api/session/{id}/interrupt` sent to a root session:

| Interrupting the root stopped… | |
| --- | --- |
| its own model execution | **yes** |
| its in-flight provider call | **yes** — abandoned, and recorded no usage |
| its shell command and the process tree under it | **yes** |
| its **descendant's** model execution | **no** — the child stayed `running` |
| the descendant's background job | **no** — still outstanding |

So stopping an invocation is a walk of the tree, not a request. And the tree is
not a fixed thing while the walk happens: a parent that has not been
interrupted yet may delegate again, and a child created after the round that
interrupted its parent has never been told to stop.

1. **Discover** the tree — root plus every descendant, recursively, through
   `parentID` and through the job route's parent/child pair.
2. **Interrupt descendants before their parents**, deepest first.
3. **Recheck.** Observe again, grow the tree again, interrupt anything new.
4. **Confirm from the activity routes**, never from the interrupt route's own
   answer, across a settling window of consecutive quiet observations.

**An accepted interruption is not termination.** `{"interrupted":true}` means
the runtime took the request — the same claim the prompt route makes about a
prompt. Measured while interrupting a four-session tree: the one session that
was actually executing answered `interrupted: true`, and the three that were
not — the root, which had already handed off, and two descendants between
pieces of work — answered the route **successfully without saying they had
interrupted anything**. Both are recorded, separately, and neither is read as
"the work has stopped".

### Two ceilings that are not the same ceiling

| | Bounds | Reaching it produces | Stops the work? |
| --- | --- | --- | --- |
| `completion.timeout` | **looking** | `ExecutionOutcome::TIMEOUT` | No |
| `execution.deadline` | **the work** | the same timeout outcome, *then* a bounded interruption | Yes, or says why not |

The runtime has no deadline of its own — the study stalled a provider response
for 120 s and the session stayed `running` — so this ceiling is the Factory's
or there is none. The observation outcome is never rewritten by what happened
afterwards: an operator reading a `timeout` is reading what was observed, and
the interruption beside it is a separate claim by a separate component.

A tree **waiting for a human** is interrupted too, by default. A session
blocked on a permission request reports itself `running` for ever and nothing
in the Factory answers permissions or fills in forms — there is no approval
channel in this milestone, and adding one implicitly would be the Factory
granting tool use on a human's behalf. So the pending request is preserved
verbatim, left pending, and the work is stopped. Set
`execution.interrupt_when_blocked` to `false` where a human is expected to
answer it by hand instead.

### The four outcomes, and why *contained* is a fifth question

**quiet** — nothing was running when interruption began, and that was observed
rather than assumed. Nothing was asked to stop.

**interrupted** — *confirmed native interruption*. Every session asked,
children first; the tree then quiet across the settling window; **the server
still running and every session, message, cost and outcome intact.**

**terminated** — *confirmed server termination*. Native interruption did not
establish that execution stopped, so the server process was terminated inside
the container and its death verified there — the server lifecycle's existing
capability, used unchanged, not a new one.

**uncertain** — nothing established that execution stopped.

And then, separately: **`contained()`**. Confirmed stopping is not confirmed
containment, and an outcome can be `interrupted` and uncontained at the same
time. The study never tested a backgrounded shell call or a persistent PTY
against termination, so the Factory reads the container's process table before
interrupting and again afterwards, and reports **what init adopted in between**
— processes whose parent went away while the Factory was stopping things.
Stopping OpenCode is not the same as terminating every process OpenCode
started, and nothing here claims otherwise.

### Holding a workspace nobody can describe

Where execution cannot be established stopped, survived processes are
unaccounted for, or a [publishing credential](#how-the-credential-travels) was or
may have been left behind, the workspace is **held**: a small record beside the server
ownership record that refuses every entry point into engineering execution —
starting a private server, and submitting a prompt. An unreadable hold refuses
too, because an unreadable hold is not an absent one.

**Nothing is removed.** Not the container, not the checkout, not the native
session database, not the server's own log. A human resolving this needs the
container exactly as the Factory left it, *including whatever is still running
in it*, and a hold that tidied up after itself would destroy the only evidence
that can answer the question it exists to raise. Holds do not expire, do not
decay and are not retried past. `docker stop` on the container is the one
guaranteed boundary and is deliberately an administrative act, through the
existing workspace release, after a human has looked.

```sh
php artisan factory:opencode:hold <request>              # show it
php artisan factory:opencode:hold <request> --release    # release it, deliberately
```

### Failure semantics

- **The two outcomes are preserved independently.** The execution outcome says
  what the runtime did with the instruction; the interruption outcome says what
  the Factory then did to the runtime.
- **Interrupted work is never a successful completion.**
  `SupervisedExecution::successful()` requires completion with no failure *and*
  nothing having been interrupted, and the command's exit status follows it.
- **Nothing is retried, resumed or redispatched.** A resubmitted instruction is
  an engineering agent doing the work twice, with real file changes no retry
  can take back.
- **Nothing is approved or answered**, ever, on any path.

### Administrative command

Interruption is part of the existing prompt command, because the server
password lives in the connection handle of the process that started the server:

```sh
php artisan factory:opencode:prompt <request> \
  --agent=factory-primary --model=sim/primary \
  --file=/path/to/prompt.txt --await --deadline=20
```

### Configuration

`config/factory.php`, under `opencode.execution`. None of it is configurable
per repository or per request: a repository cannot extend its own deadline,
decline to be interrupted, or choose how long cleanup is given.

| Key | Default | What it is |
| --- | --- | --- |
| `deadline` | `3600` s | The overall engineering execution deadline. Reaching it begins a bounded interruption. |
| `interrupt_when_blocked` | `true` | Whether a tree waiting for a human is interrupted rather than left parked for ever. |
| `interruption.deadline` | `60` s | The whole bounded interruption. Reaching it escalates to verified server termination. |
| `interruption.settling` | `1000` ms | How long the tree must be continuously quiet before interruption is called confirmed. |
| `interruption.poll_interval` | `250` ms | The pause between observations while interrupting. |
| `interruption.rounds` | `5` | How many times the whole tree may be interrupted before escalating. |
| `interruption.cleanup_deadline` | `120` s | Cleanup's **own** deadline — termination and the survivor probe — because an interruption that burned its budget is exactly when termination matters most. |

### Reproducing the experiments

The runtime, the container and the provider are set up exactly as in the
[completion chapter](#engineering-execution-completion--opencode-2), with one
addition in `docs/research/opencode-2/scripts/`:

| Path | Purpose |
| --- | --- |
| `sim-script-interrupt-background.json` | A shell tool call that detaches a child with `setsid` before sleeping, for testing whether a tool process survives interruption. |

```sh
python3 docs/research/opencode-2/scripts/sim_provider.py --port 8099 \
  --script docs/research/opencode-2/scripts/sim-script-interrupt.json --log /tmp/sim.jsonl &
export FACTORY_OPENCODE_CONFIG="$PWD/docs/research/opencode-2/scripts/completion-experiment-config.json"
export FACTORY_ENGINEERING_SIM_API_KEY=sim-canary-PRIMARY-7f3a
php artisan factory:opencode:prompt <request> --agent=factory-primary \
  --model=sim/primary --file=/tmp/prompt.txt --await --deadline=20
```

### What the containers actually did

Verified against the real pinned 2.7.0 executable, in a real prepared
container, against the **simulated provider only**. No paid provider was
contacted, no real model was invoked and nothing was spent.

| Demonstrated | Evidence |
| --- | --- |
| Interruption of a running primary session | Deadline 20 s: `timeout` at 20 109 ms with the root **and** its descendant running, then `interrupted` — 2 sessions asked, 1 round, quiet for 2 198 ms, in 7 928 ms total. |
| Descendants before parents | The descendant was interrupted at **depth 1** and the root at **depth 0**, in that order, in the same round. |
| Parallel and nested subagents | A four-session tree interrupted in one round, **depth 2 first**, then both depth-1 descendants, then the root. |
| Discovery of descendants during interruption | Both runs: the interruption's own first observation discovered sessions the preceding timeout had not reported — `discovered while interrupting` named all three in the four-session run. |
| Execution deadline enforcement | 20 s and 5 s deadlines both expired with work still running and both began interruption; the observation outcome stayed `timeout` and was not rewritten. |
| Shell processes stopped by interruption | `/tmp/long.marker` held `FACTORY_LONG_START` and **never** `FACTORY_LONG_END`: the `sleep 600` and its parent shell were gone. Even a `nohup`-detached child died with the process group. |
| **A tool process that survives** | A `setsid`-detached child **outlived the interruption**, was adopted by PID 1, and was caught by the survivor probe: `residual processes 10754`, `contained: no`, `may still be running: yes` — on an outcome that was otherwise a *confirmed* `interrupted`. The workspace was held. |
| Interruption of blocked sessions | A real pending permission (`per_2cc583230001xTw6yFmfJuuqIB`, `shell: echo permission-experiment > EXPERIMENT_SHELL.txt`) reported `blocked` at the first observation and was then interrupted: preserved verbatim, never answered, and `EXPERIMENT_SHELL.txt` does **not** exist in the checkout. |
| Transport failure during interruption | The server was `kill -9`'d inside the container mid-run: `transport_unreachable`, no conclusion drawn, escalated to verified termination — `terminated`, container swept clear. |
| Verified server termination when native interruption is insufficient | The same run: the lifecycle's own termination established the process's absence inside the container and removed the ownership record only then. |
| Stopping the server stops its tool processes | After the server was killed, the `sleep 600` started by its shell tool was gone too — its marker file never received its end line. |
| Preservation of native session state | A **new** server in the same workspace read the interrupted session back: title, the user message, the assistant's tool calls, and the runtime's own `outcome: "interrupted"` all intact. |
| The hold actually refuses | With the hold in place, the next `factory:opencode:prompt` was refused before a server was started, `factory:opencode:hold` printed the record, and `--release` was the only thing that cleared it. |
| No false claims of confirmed termination | The `setsid` run is the case: execution *was* confirmed stopped and the outcome still reported `contained: no` and held the workspace rather than calling it finished. |

### Remaining limitations

- **Confirmed stopping is not confirmed containment, and containment cannot be
  proven.** The survivor probe detects processes the container's init adopted
  while the Factory was stopping things. It cannot attribute them: a container
  legitimately runs the development user's own daemons, and nothing in a
  process table says which invocation started what. It compares by process id,
  so a recycled id across the interruption would be misread.
- **A process that escapes its group escapes interruption.** Measured: a
  `setsid`-detached child survived both the session interruption and the
  server's exit. The Factory reports it; it does not kill it, because it cannot
  establish whose it is. `docker stop` on the container is the only guaranteed
  boundary and remains an administrative act.
- **`persistentPty` was still not exercised.** It is advertised in
  `/api/info` capabilities and has an explicit `handoff` operation, which
  implies survival across server restarts.
- **The interrupt route is experimental**, like every route completion
  detection composes. A runtime upgrade is an interruption change until proven
  otherwise.
- **A blocked tree is interrupted by default**, which ends an invocation a
  human might have wanted to approve. There is no approval channel to offer
  instead; when one exists, the default is a one-line configuration change.
- **A held workspace stops being useful until a human looks at it.** That is
  the intent, and it is also a real operational cost: nothing drains, expires
  or escalates a hold, and nothing notifies anybody about one.
- **Interruption is a host-side process with no durable record.** If the
  Factory process dies between the deadline expiring and the interruption
  finishing, nothing resumes it — and nothing will have recorded that the
  attempt was made.
- **The execution deadline is wall-clock and whole-invocation.** There is no
  per-step, per-tool or per-provider-call budget, and no accounting of what an
  interrupted invocation consumed; the study measured interrupted in-flight
  calls recording no usage at all while the provider may still bill.
- **`FactoryDoctor`'s timeout chain does not yet cover it.** The doctor asserts
  that the execution job timeout exceeds the subprocesses it contains and sits
  below the queue's retry-after; the engineering execution deadline is not in
  that chain, because nothing in the Factory's own pipeline runs engineering
  execution inside that job yet. When queue execution arrives, a default
  deadline of 3 600 s against a default job timeout of 5 400 s is an ordering
  that has to be asserted rather than assumed.
- **`linux/amd64` remains unexercised**, here as in every preceding chapter.
- **Nothing is executed by the Factory's own pipeline.** Durable invocation
  records, event collection, telemetry, economic accounting, publishing,
  strategy evaluation and automatic recovery remain later milestones'.

## Durable engineering invocation — OpenCode 2

**Implemented.** This chapter describes the first thing the Factory does that
it could not afterwards reconstruct, and the record that makes it
reconstructable: one Factory-managed engineering invocation, with a durable
identity created before it has any effect and an independent account of what
it did afterwards. It composes every preceding chapter unchanged —
distribution, installation, configuration, the server lifecycle, the API
transport, readiness, native sessions, submission, completion detection,
deadlines, interruption and holds — and reimplements none of them.

| Component | Responsibility |
| --- | --- |
| `App\Models\EngineeringInvocation` | The durable record. Identity, selection, instruction, runtime identity, four outcomes, lifecycle timestamps, ownership. |
| `App\Enums\EngineeringInvocationState` | How far one invocation got: `created`, `preparing`, `starting`, `submitting`, `executing`, `resolved`, `failed`, `abandoned`. |
| `App\OpenCode\EngineeringOperation` | The one entry point. Eligibility, record, runtime, server, readiness, session, submission, supervision, interruption, shutdown, recording — in that order. |
| `App\OpenCode\InvocationOutcome` | The four outcomes side by side, and the conjunctive definition of a clean invocation. |
| `App\OpenCode\InvocationSnapshot` | A credential-free description of the configuration an invocation ran under, assembled from an allowlist. |
| `App\OpenCode\SessionMessage::newIdentifier()` | The native message identifier the Factory mints **before** it submits. |

### The measurement this chapter turns on

The pinned runtime's prompt route accepts the identifier of the user message a
prompt will become. It is not documented in the operation list; it was found in
the executable's own route descriptions — *"Sending the same ID again returns
the original item instead of adding a second one, so retries are safe. Reusing
it in another session or for another kind of item fails with 409"* — and then
established against a real server, because a description is not a contract:

| Prompt body | v2.7.0 answered |
| --- | --- |
| `{"text":…,"id":"msg_<lowercase ulid>"}` | 200, and the message id **is** the one submitted |
| the same `id` again, same session | 200 with the **original** message, text unchanged, no second message |
| the same `id`, a different session | `409 ConflictError`, *"Prompt message ID conflicts with an existing durable record"* |
| `{"id":"<bare ulid>"}`, a UUID, `""`, `"has space"` | `400` — the `msg_` prefix and alphanumerics are required |
| `{"messageID":…}`, `{"messageId":…}`, `{"message_id":…}`, `{"requestID":…}`, `{"idempotencyKey":…}` | 200, and **silently ignored** — the runtime minted its own |
| an unknown property such as `{"factoryBogus":"x"}` | 200, ignored |

The last two rows are why this had to be measured rather than inferred. The
body is not strictly validated against unknown properties, so a plausible name
is accepted, dropped, and leaves a Factory that believes it named its message
and did not.

What the accepted `id` buys is the whole design: **the instruction can be named
before it is sent.** A durable row that carries that identifier describes the
message the runtime may be holding even when the submission itself answered
nothing at all.

### The persistence model

One table, `engineering_invocations`, and a one-to-many association with
`factory_requests` — the first in the Factory. A request that is continued
across prompts or invoked again after an interruption is one request and
several invocations, each keeping its own account; collapsing them onto the
request row would mean the second overwriting the first's. **No Factory
Request lifecycle status is written by any of this**, and it is read only to
establish whether [a strategy owns the workspace](#workspace-ownership).

What a row holds, and why each of them:

- **Identity** — a ULID, the request, the workspace, the container, and the
  strategy execution it was admitted under, or none for an administrative one.
- **Selection** — agent, provider, model, variant, and whether the model was
  named explicitly or inherited from the agent.
- **The instruction** — verbatim, with its SHA-256 and its length. An
  invocation nobody can read the instruction of is an invocation nobody can
  account for.
- **The native message identifier the Factory minted**, and separately the one
  the runtime reported. Keeping both means "the runtime recorded something
  else" is a fact the record can express.
- **The native root session**, whether it was continued, the **anchor** on the
  runtime's own clock, and the descendants discovered *after* that anchor.
- **The runtime identity** — version, executable digest, configuration digest,
  configuration fingerprint — and a credential-free configuration snapshot.
- **Four outcomes, in four columns**: submission, execution, interruption,
  shutdown. None is derived from another.
- **Ownership** — the Factory host, process id and start time, exactly as the
  server ownership record keeps them.
- **Lifecycle timestamps**, one per boundary actually crossed. A null is "this
  never happened", which is a different fact from "this happened and produced
  nothing".

Three guarantees are in the schema rather than in PHP:

- **One active invocation per workspace.** `active_workspace_id` holds the
  workspace identifier while the invocation is unresolved and `NULL` once it is
  finished with, and it is **unique**. A second unresolved invocation for one
  workspace cannot be inserted by anything, in any process. NULLs do not
  collide, so a workspace may have any number of resolved invocations.
- **The association outlives the registration.** The foreign key restricts
  deletion rather than cascading it.
- **Writes are guarded.** Every durable write is a conditional `UPDATE` on the
  key *and* on the row still holding `active_workspace_id`, so an invocation
  somebody else resolved or abandoned cannot be written to afterwards —
  including by the process that opened it.

#### The configuration snapshot is an allowlist, not a redaction

The obvious implementation is to copy the installed document and strip the
secrets. That fails silently: the native document carries
`providers.<id>.settings.apiKey` as a `{env:NAME}` reference and
`providers.<id>.env` as variable names, neither of which is a secret today, and
a future key that *is* one would be copied through by a redaction nobody
updated. So nothing is copied. Every field is named individually, which means a
new native configuration key cannot reach the snapshot by default. What it
keeps is the runtime's identity, the resolved selection, the **selected model's
declared prices, limits and variants as the administrator wrote them**, [every
other declared model's price](#economic-accounting--opencode-2), the
providers and agents that were reachable, and the endpoint the selected
provider pointed at. No token count, no cost, no total.

### The execution flow

```
 1. workspace eligibility        holds->refuse(), then the workspace's unresolved invocation
 2. durable invocation created   BEFORE anything external happens; the message id is minted here
 3. runtime + configuration      idempotent; version, digests, fingerprint and snapshot recorded
 4. private server               started, PID recorded
 5. readiness                    verified engineering-ready; a started server is not one
 6. native session               created, or an authorised one continued
 7. submission intent persisted  then, and only then, the prompt is sent under the minted id
 8. execution supervised         to the execution deadline
 9. interruption                 of work that reached it, scoped to this invocation's anchor
10. verified shutdown            whenever a server was started
11. outcomes recorded            independently; the workspace is released last
```

Positions 2 and 7 are the load-bearing ones. A Factory killed at any point
after 2 leaves a row naming its workspace, selection, instruction and intended
message identifier. A Factory killed anywhere after 7 leaves a row saying that
a prompt may or may not have reached the runtime — which is the honest answer
and the one that cannot be inferred from anything else.

### Failure semantics

**An execution success must not conceal an unsuccessful cleanup.**
`InvocationOutcome::successful()` is conjunctive: the prompt was accepted,
execution completed without failures, nothing was interrupted, the server is
confirmed stopped, and the workspace was not left held. An invocation that
finished the engineering work and could not confirm its own server dead has
left a process running in a container that holds the engineering credentials,
and reporting that as success because the interesting half went well is how the
uninteresting half stops being looked at.

An invocation that never started a server answers `cleanlyStopped()` **true**
and records no shutdown outcome at all. "Not confirmed stopped" about a process
that was never started is a false alarm, and it would be indistinguishable from
the real thing.

Once a record exists, no runtime or workspace failure escapes as an exception:
the invocation either records what it did or records why it could not. A
programming error deliberately still escapes and still leaves the record
holding its workspace — the same state an interrupted Factory leaves, barring
the workspace until a human looks at the container.

#### Uncertainty is never resolved by guessing, and never by resubmitting

- **An unresolved submission boundary stays uncertain.** Completion detection
  anchors on *this invocation's* message — the one the runtime reported, or the
  one the Factory minted — and on nothing else. The previous implementation
  fell back to the newest *user* message in the session, which in a continued
  session is a different instruction: anchoring on it attributes a previous
  prompt's descendants, activity and quiet to this one. The fallback is gone.
  A boundary that cannot be established is reported as an uncertain execution
  with no anchor, and nothing is attributed to the invocation at all.
- **An uncertain submission is resolved by reading, not by sending.** Because
  the message was named before it was sent, the session can be read for that
  exact identifier. Found, the runtime has the prompt and the submission was
  accepted after all. Not found, or unreadable, it stays uncertain — absence
  from one page of the newest messages is not proof the runtime never recorded
  it. Nothing is ever resubmitted to find out, idempotent route or not.
- **Interruption is scoped to the invocation's anchor.** It now receives the
  same boundary completion used, so a continued session's historical
  descendants are not adopted into this invocation and stopped on its behalf,
  while one that this invocation delegated to again is.
- **An interrupted Factory is told apart from a finished invocation.** A row in
  a non-terminal state whose owning host process is gone is an interrupted
  Factory, and the refusal says which of three situations it is: a live process
  still working, a dead one that may have left engineering work running, or a
  record written on another host that cannot be judged from here. It is
  reported and never acted on. **Nothing is resumed, retried, redispatched or
  recovered**; the only way out is `--abandon`, which records that a person has
  looked, releases the workspace, and changes no outcome column.

### Administrative commands

```sh
# Perform and durably record one complete engineering invocation.
php artisan factory:opencode:invoke <request> --agent=factory-primary \
  --file=/path/to/instruction.txt [--model=…] [--variant=…] [--session=…] [--deadline=…]

# What was recorded, newest first; and the one human way out of an interrupted one.
php artisan factory:opencode:invocations <request>
php artisan factory:opencode:invocations <request> --abandon=<invocation> --because="…"
```

`factory:opencode:prompt` remains, and the difference between the two is the
record: that one holds nothing, which makes it the right tool for exercising
the native boundary by hand and the wrong one for work the Factory has to
account for. It accepts simulated providers only.

### Authorising a real provider

An engineering invocation, a strategy's or `factory:opencode:invoke`'s, accepts a
simulated provider as it is, and a real one only when the administrator has
named it:

```dotenv
FACTORY_OPENCODE_AUTHORISED_PROVIDERS=deepseek
```

None is authorised by default. Declaring a provider, allowing it by policy and
having a key for it are not permission to spend. The name comes from the host's
configuration alone: no Factory Request, repository, prompt or command option can
supply it.

| Setting | States | Read by |
| --- | --- | --- |
| `FACTORY_OPENCODE_AUTHORISED_PROVIDERS` | This real provider may be used | every recorded invocation |
| `FACTORY_OPENCODE_SIMULATED_PROVIDERS` | This provider is not real, and costs nothing | every recorded invocation, and `prompt` |

**It is asked about every provider the invocation could use**, not only the one its
agent runs on. One that is neither simulated nor authorised refuses the whole
invocation (`engineering_provider_not_authorised`), before a credential is read or
a record exists, and again just before the instruction is submitted. The set is:

- the selected model's provider, and the agent's own;
- those of the default model and the small model, which writes titles;
- those of every subagent, whether or not it is ever delegated to;
- any other provider the policies allow, unless its key is withheld. An invocation
  is given only the keys of the providers above, so a provider with a key of its
  own that none of them uses cannot authenticate and does not count. One with no
  key, or a shared one, does.

`factory:doctor` says what each primary agent could spend with. What this does not
establish:

- A provider is a name. Authorising a gateway authorises whatever it routes to.
- It governs what OpenCode is asked to do. A command an agent runs in the container
  has the delivered keys in its environment and is not stopped from using them, or
  from using a credential the repository brings along.
- Starting a server by hand delivers keys and is not held to this, because nothing
  is submitted.

Authorisation adds to the other restrictions and lifts none: the approved
document still decides the models, variants and policies, and a missing key still
fails before any model runs. **It is not a budget.** What a run [cost is
estimated](#economic-accounting--opencode-2) afterwards, and nothing stops it
while it runs.

### What the containers actually did

Against the real pinned runtime in a provisioned Dev Container on
`linux/arm64-musl`, with the simulated provider and no paid model call:

| Demonstrated | Result |
| --- | --- |
| A complete invocation producing a repository change | `resolved`; `MILESTONE_5141D.txt` written by the agent's own `write` tool; 36 086 ms end to end |
| Durable identity established before submission | `native_message_id` minted at `created`; `submission_intended_at` ≤ `submitted_at`; the runtime echoed the minted id verbatim into `native_message_recorded` |
| Several invocations for one Factory Request | 2 then 3 rows against `01mb3csg9x…`, each with its own identity and outcomes |
| Native session continuation with distinct identities | one session `ses_d31c6269…`, two invocations, two message ids, two anchors (`…228114`, `…314243`) |
| Correct attribution of descendants | 4 sessions, 3 descendants including a nested one, all discovered after the anchor and recorded on the row |
| A failed submission | a continuation naming a session the workspace does not have: `404`, `submission_outcome=rejected`, nothing observed, server started and confirmed stopped |
| Deadline enforcement and interruption | `--deadline=5`: execution `timeout` at 5 275 ms with two sessions running, interruption confirmed after 2 158 ms quiet over 1 round, both outcomes recorded, exit status non-clean |
| Workspace holds respected | a hold in place refused the invocation before any row was created |
| Interrupted Factory ownership detected | `kill -9` at `executing`; the row stayed unresolved, the refusal named process 26174 and warned that work may still be running; a later invocation was refused; `--abandon` released the workspace |
| Layered refusal after an interrupted Factory | the orphaned server from the killed process was caught by the *installation's* stray-runtime check, and recorded as `failure=stray_service` with no submission |
| Verified shutdown and durable recording | `shutdown_confirmed=1` on every invocation that started a server; `resolved_at` and `active_workspace_id=NULL` on every resolved one |
| No credential persistence | the configuration snapshot carries prices, endpoints, providers and agents and contains no `FACTORY_ENGINEERING_*` name, no `{env:…}` reference and no key value; a full-row scan for the canary found nothing |

The uncertain-submission path — a transport that dies after the request is on
the wire — was exercised in the test suite rather than in a container; forcing
it for real means severing the transport mid-request, which the fixtures model
exactly and a container does not reproduce on demand.

### Tests

`tests/Feature/OpenCode/DurableEngineeringInvocationTest.php` (22) covers the
whole operation against the faked runtime: identity before effect, the
credential-free snapshot, several invocations per request, continuation with
distinct identities, descendant attribution for a continued session, the
unresolvable boundary staying uncertain, rejected and uncertain submissions,
deadline interruption with both outcomes recorded, an execution success that
does not conceal a failed shutdown, held workspaces, unresolved invocations,
interrupted-Factory detection, abandonment and the guarded writes.
`InvocationCommandTest.php` (10) covers both commands.
`EngineeringInvocationTest.php` gains the explicit message identifier — sent,
omitted, and refused before anything is sent;
`ExecutionCompletionTest.php` gains the anchor correction; and
`ExecutionSupervisionTest.php` gains interruption scoped to the anchor.

The fixture now echoes a submitted prompt identifier back the way the real
runtime does, and exposes `PreparesOpenCodeFixtures::SUBMITTED_MESSAGE` so a
scripted session can refer to a ULID minted at run time. A fixture answering a
fixed identifier whatever was submitted would let a submission that silently
failed to name its message look exactly like one that did.

### Remaining limitations

- **The record is not a recovery mechanism and must not become one.** An
  interrupted invocation bars its workspace until a human abandons it. Nothing
  drains, expires, escalates or notifies, and nothing resumes the work.
- **`abandoned` releases the workspace and stops nothing.** Whatever the
  interrupted invocation left running in the container is still running; the
  separate execution hold is the mechanism for that, and releasing one is a
  separate human act.
- **Ownership is a host and a PID.** Only answerable on the host that wrote it,
  and a recycled PID would be misread as a live owner. A record written on
  another host cannot be judged at all, and says so rather than guessing.
- **The instruction is stored verbatim.** It is administratively bounded and
  not a payload channel, but a Factory Request whose text should not be at rest
  in this database is a question this chapter does not answer.
- **The record has no cost in it.** It carries the prices that were in force, and
  [what they amount to](#economic-accounting--opencode-2) is derived when asked.
- **The outcomes come from polled routes, not from events.** The native stream
  is collected as evidence beside them — see [the next
  chapter](#native-event-collection--opencode-2) — and decides none of them.
- **Nothing is executed by the Factory's own pipeline.** No queue integration,
  no strategy, no objective evaluation, and publishing only [when asked
  for](#publishing-capabilities--opencode-2). `factory:opencode:invoke`
  is an administrative command, restricted to simulated providers and the real
  ones [an administrator authorised](#authorising-a-real-provider).
- **The execution deadline is still outside `FactoryDoctor`'s timeout chain**,
  for the same reason as the previous chapter: nothing in the pipeline runs
  engineering execution inside the execution job yet.
- **`linux/amd64` remains unexercised**, here as in every preceding chapter.
- **The prompt route's `id` is an undocumented property of one pinned
  version.** Its acceptance, its echo, its idempotence and its 409 were all
  measured rather than promised, and a runtime upgrade is an invocation-identity
  change until re-measured. The Factory degrades honestly if it stops being
  accepted — the runtime mints an identifier, the record keeps both, and the
  divergence is visible — but the uncertain-submission resolution depends on it.

## Native event collection — OpenCode 2

**Implemented.** While a durable engineering invocation runs, the Factory now
collects the native event stream and keeps the safe, structured part of it. It
interprets nothing, reconciles nothing and calculates nothing: this chapter is
about having evidence, and about knowing how much of it there is.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\EventAcquisition` | Begins a collection against a verified server. |
| `App\OpenCode\EventCollection` | One invocation's collection: subscribe, drain, reopen, finish. Never raises. |
| `App\OpenCode\NativeEvent` | Which fields of which event types may be kept, and the shape each must have. |
| `App\OpenCode\EventSequences` | Gaps, duplicates and late arrivals in the runtime's own numbering. |
| `App\OpenCode\EventJournal` | The append-only file. |
| `App\OpenCode\CollectionOutcome` | How complete the evidence is, and every reason it is not. |

### How it runs

There is no worker, queue, thread or second process. Supervision already
alternates short native requests with short pauses, and the stream is drained
between them, including during interruption. The longest it goes unread is one
native request; the events wait in the pipe.

1. After readiness and **before the session is created**, the Factory
   subscribes and waits for the runtime's own `server.connected`, which is the
   confirmation that the subscription is live.
2. The prompt is submitted and execution supervised as before.
3. The server is stopped, the stream ends with it, and what remained is read.
4. The transport process is terminated inside the container and the journal is
   closed.

If the subscription cannot be confirmed within
`FACTORY_OPENCODE_SUBSCRIPTION_TIMEOUT` (15 s), **the prompt is submitted
anyway** and the collection says so. Instrumentation does not decide whether
engineering work happens.

### The journal

`storage/factory/events/<invocation id>.jsonl` (`FACTORY_OPENCODE_EVENT_JOURNALS`),
mode 0600, outside every workspace because evidence outlives the workspace it
describes. One JSON object per line, written as it is drained:

| `record` | Meaning |
| --- | --- |
| `opened` | Format version and invocation. |
| `subscribed` | The runtime confirmed subscription number `segment`. |
| `event` | One event. `at` is when the Factory recorded it, `created` is the runtime's clock, `n` its ordinal among everything received. |
| `gap`, `duplicate`, `malformed` | What was observed to be wrong, where it was observed. |
| `disconnected`, `subscription_failed`, `ended` | How a subscription finished. `ended` is only ever the Factory stopping the server. |
| `incomplete` | A reason, the moment it became true. |
| `closed` | The outcome, written once and last. |

```json
{"record":"event","at":1798759626012,"n":41,"segment":1,"id":"evt_…","type":"session.step.ended",
 "created":1798759625790,"aggregate":"ses_…","seq":14,"session":"ses_…",
 "fields":{"message":"msg_…","tokens_input":1000,"tokens_output":100,"cost":0.0012,"finish":"tool-calls"}}
```

**Fields are extracted, never redacted.** Each known type lists what may be
kept, and each value must also *be* an identifier, a number, a timestamp or a
flag, because a tool name is chosen by a model and an error body by a provider.
A listed field with the wrong shape is dropped and named under `withheld`, as is
any value containing a credential this invocation delivered. An unknown type
keeps its envelope with `"recognised":false`. Token fragments (`*.delta`) are
counted and not written; they show as skipped values of `n`.

### What "complete" claims

`collection_state` and `collection` sit beside the invocation's four outcomes
and are read by none of them. A successful execution may have incomplete
evidence; an interrupted one may have complete evidence.

| State | Meaning |
| --- | --- |
| `collecting` | Not finished. If the Factory process is gone, the journal is read instead and reported as `never_closed`. |
| `complete` | Confirmed before the prompt, one subscription until the Factory stopped the server, every frame readable, every gap accounted for. |
| `incomplete` | Anything else, with every reason. |
| `unavailable` | No subscription was ever confirmed. |

**Reopening recovers nothing.** A lost subscription is opened again up to
`FACTORY_OPENCODE_RESUBSCRIPTIONS` (3) times so that later events are still
seen. The runtime replays nothing, so the collection stays incomplete even when
no gap can be seen.

**A sequence gap is not proof of loss.** The feasibility study called the
numbering gap-free; on the stream it is not. The runtime persists a
`session.usage.recorded` event for each generated title or compaction, which
takes a number and is never published — so an ordinary invocation always skips
one. It is followed by a `session.usage.updated` that no finished step explains,
and a single missing number is marked `unpublished_usage` only while there are
such unexplained totals to match. It is always still reported, and a gap across
a disconnection is never explained this way.

### What the containers actually did

Against the pinned 2.7.0 runtime on `linux/arm64-musl` with the simulated
provider and no paid model call:

| Demonstrated | Result |
| --- | --- |
| Whole tree captured | 143 events recorded from 4 sessions: the root, two parallel descendants and a nested one |
| Events after the root's first success | 71, over a further 12.4 s; the root reported success three times |
| Recorded as it happened | at most 636 ms between an event and its line on disk |
| Failures and a deadline | 401, retried 500s, a tool that does not exist, a non-zero exit and native interruption, all as structured fields; execution `timeout`, collection `complete` |
| Subscription killed in the container | reopened within a second; execution successful, collection `incomplete` |
| Killed at a busy moment | 37 consecutive root events and the start of a descendant lost, and reported as `disconnected`, `sequence_gap`, `beginning_not_observed` |
| Factory killed with `kill -9` | 72 events readable afterwards, reported `incomplete (never_closed)` |
| No disclosure | no journal contained the prompt, reasoning, command, output, error text, key or file name canaries |
| No abandoned transport | none after any invocation that finished |

Heartbeats arrived every 15 s, and chunks carried anything from part of a frame
to several. Duplicates were never seen from the real runtime and are exercised
in the test suite only, as are malformed and oversized events.

One defect in the existing transport was found and corrected on the way. The
ordinary process handle retains all output, moving it past a megabyte into a
file in the system temporary directory that survives `kill -9`. For this stream
that is prompts and tool output at rest, so a stream's output is no longer
retained at all (`App\Workspaces\StreamedProcess`).

### Remaining limitations

- **`complete` is the strongest claim the stream supports, not a proof.** Job
  updates, tool progress, fragments and usage totals carry no sequence number,
  and neither does an event lost after the last one seen.
- **The unpublished-usage rule is an inference** about one pinned version. A
  single event genuinely lost beside a generated title would be marked the same
  way, which is why the gap is reported either way.
- **A killed Factory leaves its subscription client in the container**, with the
  server it was reading. Stopping that server ends both, which was measured.
- **A line reaches the operating system immediately and the disk at the end.** A
  killed process loses at most one line; a host that loses power may lose more.
- **Opening a lost subscription again costs supervision a few container
  commands**, taken from the same deadline.
- **Journals are never deleted.** Each is bounded (256 MB, after which events are
  counted and not recorded) and their number is not.

## Execution evidence reconciliation — OpenCode 2

**Implemented.** After execution ends and before the server is stopped, the
Factory reads what the runtime *persisted* about the invocation, combines it
with the event journal, and writes one credential-free record saying which model
steps and tool calls were this invocation's and how it knows. It adds nothing up:
totals are the [next chapter](#structured-instrumentation--opencode-2)'s, and
prices and billing belong to later work.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\EvidenceRecovery` | Reads persisted state from the running server, bounded, and attributes it. Never raises. |
| `App\OpenCode\NativeHistory` | Pages of native sessions and messages, over the existing transport. |
| `App\OpenCode\NativeRecord` | Which fields of those may be kept. Shares its rules with `NativeEvent` through `NativeFields`. |
| `App\OpenCode\InvocationScope` | Which sessions, from which point, are this invocation's, and on what basis. |
| `App\OpenCode\ObservedEvidence` | The event journal, read and folded to steps and tool calls. |
| `App\OpenCode\EvidenceReconciliation` | Merges the two sources and writes the outcome. Never raises. |
| `App\OpenCode\EvidenceRecord` | The file. |

### Where it happens

1. Execution ends: completed, failed, interrupted, or lost sight of.
2. The invocation is marked `reconciling`, and persisted state is read with GET
   requests only, for at most `FACTORY_OPENCODE_RECONCILIATION_DEADLINE` (60 s)
   altogether. The event stream is still drained between them.
3. The server is stopped and the journal closed.
4. The two are merged and the record written.

It runs whenever a prompt was accepted or may have been. If interruption had to
terminate the server, or the server is gone, there is nothing to ask: the events
are kept, attributed as far as they can be on their own, and the outcome is
`unavailable`. **No server is started and no work resumed to recover evidence.**

### Attribution

The invocation begins at **its own submitted message**, found by the identifier
the Factory chose before sending it, at its position in the runtime's own record
order. A continued session is read backwards from its end to that message, so its
history is not even fetched.

| `attributed_by` | Rule |
| --- | --- |
| `submitted_message` | The root session, after the submitted message and before any later one. |
| `created_for_submission` | Persisted state unavailable and the submission's event missed, but the session was created for this prompt. |
| `delegated` | A tool call of an attributed step names the session, which is newer than the submission. All of it. |
| `resumed` | The same, for a session that already existed. Only from that delegation on. |
| `descended` | No tool call names it, but its parent is attributed and it was created within the parent's part of the invocation. |

The rules are applied recursively, and need no event: every session updated since
the submission is listed, and every delegation is followed. Anything else that was
active is named under `unattributed` with a reason and **without its numbers**,
because a number beside an invocation is a number somebody will add. If the
submitted message is not in the session, nothing is attributed at all, not even
what the events describe.

### The record

`storage/factory/evidence/<invocation id>.json` (`FACTORY_OPENCODE_EVIDENCE`),
mode 0600, written whole, once. Its SHA-256, state, reasons and counts are on the
invocation (`reconciliation_state`, `reconciliation`). The journal is only read.

```json
{"id":"msg_…","session":"ses_…","source":"corroborated",
 "agent":"factory-primary","model":"primary","provider":"sim","variant":"default",
 "finish":"tool-calls","tokens_input":1000,"tokens_output":100,"cost":0.0012,
 "recovered":["tokens_input","tokens_output","cost","finish"],
 "events":["started"],
 "persisted_times":{"created":1798759625000,"completed":1798759625790}}
```

A step is keyed by session and message, a tool call by session, message and call,
in both sources, so each is **one entry** however often it was seen.

| `source` | Meaning |
| --- | --- |
| `corroborated` | Both sources have it. `recovered` then lists fields only the persisted state supplied. |
| `recovered` | Only the persisted state has it. No event was seen. |
| `observed` | Only the events have it. |

- **A recovered step is not a recovered event.** `events` lists what was received,
  `persisted_times` is the runtime's account, and the collection's own outcome is
  copied in unimproved. An invocation can be `reconciled` with an `incomplete`
  collection, and both are true.
- **A disagreement is under `conflicts` with both values, and the field is absent
  from the entry.** Timings are not compared: a retried step's persisted beginning
  is that of its last attempt.
- **Endings of executions are counted, not paired**, because the two sources share
  no identifier for them.
- **`session_totals`** is the runtime's running total for that session alone, and
  says whether it covers `this_invocation` or `the_whole_session`.
  `usage_outside_steps` is what no step explains; generating a title is an
  ordinary model call that leaves no step.

| State | Meaning |
| --- | --- |
| `reconciling` | Not finished. Reported as `never finished` if the Factory process is gone. |
| `reconciled` | Submission found, every session read in full, no disagreement, nothing without an owner, usage reported for every step. |
| `incomplete` | Anything else, with every reason. |
| `unavailable` | The runtime answered nothing. |

Reconciliation is a fifth outcome beside submission, execution, interruption and
cleanup, and none of them consults it.

Fields are extracted by the same allowlist and shape rules as events: no prompt,
answer, reasoning, tool input or output, title, path or error text is ever kept.
OpenCode's database is not opened.

### What the containers actually did

Against the pinned 2.7.0 runtime on `linux/arm64-musl` with the simulated
provider and no paid model call:

| Demonstrated | Result |
| --- | --- |
| One agent | `reconciled`; 2 steps and 1 tool call, each corroborated |
| Parallel and nested descendants | `reconciled`; 4 sessions, 12 steps and 6 tool calls seen by both sources and counted once. The provider's own log held 12 step requests and one title |
| Subscription killed during execution | collection `incomplete`; 9 steps corroborated and 3 recovered |
| Subscription killed before the prompt | 1 event collected; all 12 steps, 6 tool calls and the 3 descendants nobody had heard of were recovered |
| A second prompt in the same session | 4 steps, none of them among the first invocation's 12, including those of an old descendant it delegated to again |
| A provider refusing a key | execution `failed`, `incomplete (usage_not_reported)`; the step is there with `provider.auth` and 401 |
| Interrupted at a deadline | execution `timeout`, both steps `aborted` and one without usage, so `incomplete` |
| Somebody else's prompts on the same server | one in a new session and one in the invocation's own: its 12 steps attributed and every other one named as `unattributed` |
| Server killed during execution | `unavailable`; 9 steps attributed from events alone |
| Events lost **and** server killed, in a continued session | `unavailable (boundary_not_established)`, nothing attributed |
| Cost | 4 to 7 requests and 0.8 to 1.8 s before the server is stopped |
| No disclosure | no record contained the prompt, content, error text, key or file name canaries |

One run met an unrelated limit of the server lifecycle: Docker stalled past the
command timeout while a server was being launched, and the launch happened after
the Factory had given up on it. Such a launch is now revoked, or stays
[unresolved](#the-interruption-window-and-the-marker-that-closes-it).

### Remaining limitations

- **`reconciled` is about steps, not money.** A provider may bill for an attempt
  that failed, was retried or was cut off, and the runtime records no usage for
  any of them. Those make the evidence `incomplete`; they cannot be filled in.
- **Retries are known from events alone.** If the stream was lost, a retried step
  is indistinguishable from an ordinary one, and nothing says so.
- **A server that dies takes the rest with it.** Its database is still in the
  container, and reading it later would need a server this does not start.
- **`resumed` and `descended` compare the runtime's own timestamps**, to the
  millisecond. The root's boundary does not.
- **An earlier prompt's background work is neither waited for nor interrupted.**
  It ends with the server, which is stopped when the invocation is over.
- **Records are never deleted**, like journals, and there is one per invocation.

## Structured instrumentation — OpenCode 2

**Implemented.** Every durable invocation can be read back as structured metrics:
who did what, with which model, using how many tokens, and where the time went.
They are **derived when asked for** from the invocation's row, its
[evidence record](#execution-evidence-reconciliation--opencode-2) and its event
journal. No metric of engineering work is stored, and nothing is started or
contacted to produce one.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\InvocationMetrics` | Derives every metric. Decides no attribution of its own. |
| `App\OpenCode\Metric` | One number and whether it is known. |
| `App\OpenCode\PhaseTimings` | Measures the Factory's own steps while they happen. |
| `App\OpenCode\RequestMeter` | Counts a connection's native requests and the time spent waiting for them. |
| `factory:opencode:metrics` | The administrative access. |

```sh
php artisan factory:opencode:metrics <invocation>          # to read
php artisan factory:opencode:metrics <invocation> --json   # one document, nothing else on stdout
```

`factory:opencode:invocations <request>` lists the identifiers. An unknown one is
an error on stderr and a non-zero exit.

### Known, or not

Every number is an object, and **`value` is null unless all of it is known**:

```json
{"state":"partial","value":null,"at_least":1000,"missing":1,
 "because":["usage_not_reported"],"sources":{"corroborated":1}}
```

| `state` | Meaning |
| --- | --- |
| `known` | All of it was established. Zero means zero. |
| `partial` | `at_least` is what is known; something was not reported, or not all the work could be found. |
| `conflicting` | Two sources disagree. The contested part is in no total. |
| `unavailable` | Nothing establishes any of it. |
| `not_applicable` | It did not happen: no interruption, no prompt accepted. |

`sources` counts the readings behind a number by where **that field** came from,
so usage recovered for a step whose beginning was heard is `recovered`, not
`corroborated`. Nothing here consults whether the engineering work succeeded.

If the evidence record is not the one whose SHA-256 the invocation recorded, it is
`altered` and used for nothing. If the Factory died before reconciling, the journal
alone is attributed by the same rules, in memory, and everything is `partial`.

### Definitions

| Metric | Definition |
| --- | --- |
| `sessions` | Attributed sessions, each with its parent and depth; the root is 0. A session's numbers are its own and never its descendants'. |
| `model_steps`, `step_outcomes` | One per evidence entry: `completed`, `failed`, or `interrupted` when the runtime says `aborted`. |
| `retries_scheduled` | Further attempts the runtime announced, whether or not it got to make them. Known only if the event collection is complete. |
| `tokens` | `input`, `output`, `reasoning`, `cache_read`, `cache_write`, summed over steps, each exactly as the runtime reports it. |
| `usage_outside_steps` | What the runtime counted for a session and no step explains, such as a title. It belongs to no agent. |
| `usage_accounting` | Whether that is all the usage there was: `complete`, `incomplete` or `not_established`, with reasons. |
| `tools` | Calls, the runtime's own outcome for each, and time from running to returning. |
| `executions` | How native executions ended. A parent is run again for each background result. |
| `interactions` | Permissions asked for, by reply or `unanswered`; and what was blocking when observation ended. |
| `by_agent`, `by_model`, `by_tool` | The same, grouped. A model is provider, model and variant. Work that does not say whose it is goes under null, and then no group claims to be whole. |

- **There is no token total.** Whether one category includes another is a matter
  for the provider and its adapter. With the one exercised here the runtime takes
  cached tokens out of `input` and reasoning out of `output`; that is an
  observation and not a promise.
- **Accounting is never `complete` after a failed, interrupted or retried
  attempt**, even if the step reported usage.
- **A continued session's running total is never used**, because it covers work
  from before. Its steps are counted from its own prompt.

### Time

| `durations_ms` | Covers |
| --- | --- |
| `invocation` | From the beginning until just before the workspace is released |
| `runtime_preparation`, `server_startup`, `runtime_readiness`, `event_subscription`, `prompt_submission` | Each step, in order |
| `engineering_execution` | From the prompt being recorded to the last attributed thing ending, on the runtime's clock |
| `execution_observation` | How long the Factory watched |
| `completion_observation` | The part of that after the work had ended; `completion_settling` is the part spent confirming it |
| `interruption`, `evidence_recovery`, `server_shutdown`, `evidence_merge` | Each, if it happened |

These passed once, on a clock. **Anything named `cumulative` did not**: it adds up
agents that worked at the same time, and exceeds the time that passed.

`basis` says how each was obtained. Steps are `measured` into the invocation's
`measurements` column. An invocation from before that column falls back to
`timestamps`, which resolve to one second, and a step within one second is
`unavailable` rather than zero. `native_requests` is the transport's own cost by
step: each request confirms the connection and starts a client in the container.

Recording the measurements is the one write that may fail without consequence. It
changes no outcome and never keeps a workspace claimed.

### What the containers actually did

Pinned 2.7.0 on `linux/arm64-musl`, simulated provider, no paid model call. Every
step there reports different usage, and the metrics were compared per model with
what the provider's own log says it was asked for and answered:

| Demonstrated | Result |
| --- | --- |
| One agent | 2 steps, 1 tool call, equal to the provider's record; accounting `complete` |
| Parallel and nested agents, three models | 4 sessions to depth 2, 12 steps; input, output, reasoning and cached tokens equal per model. `read` and a nonexistent tool counted as errors |
| The same with the event stream cut | The same numbers, all `recovered`; retries and permissions `unavailable`, accounting `not_established` |
| A second prompt in the same session | 1 step and only its usage; outside-step usage `unavailable` |
| A provider failing with 500 and 401, then a deadline | 4 retries scheduled, where the provider saw the attempt and 3 more; usage for both failing models `unavailable`; accounting `incomplete` |
| A permission nobody answered | 1 `unanswered` and blocking; the step interrupted |
| Server killed (the previous chapter's evidence) | Everything `partial`, and no more than the provider's record |
| Without a server | Every document was produced with no OpenCode server running |
| No disclosure | no document contained a prompt, content, file name or key canary |

One invocation's cost on that machine, with the work itself taking 6.3 s of 28.0 s:
preparation 1.8 s, startup 3.2 s, readiness 7.5 s, completion observation 5.4 s,
recovery 1.4 s, shutdown 1.3 s. It made 66 native requests and spent 20.0 s waiting
for them. Nothing was optimised.

### Remaining limitations

- **Usage is what the runtime reported**, which for a failed, retried or cut-off
  attempt is usually nothing. What a provider billed is not established by any of
  this. [What it is estimated to have cost](#economic-accounting--opencode-2) is the
  next chapter's.
- **Retries and permissions are known from events alone**, and a lost stream loses
  them.
- **A retried step's time is that of its last attempt** where the runtime kept it.
- **A delegation's tool time is not its child's work.** It returns when the child
  has been started.
- **`completion_observation` is an estimate**: a difference between a duration on
  the runtime's clock and one on the Factory's. It is short by the time the
  submission's answer took, and `unavailable` where the two do not fit.
- **Waiting for a request is not divided** between Docker, the client and the server.
- **A form or question is known only if it was blocking when observation ended.**
- **Measurements are written once, at the end.** An interrupted Factory leaves none.
- **One invocation at a time.** Nothing aggregates across them.

## Economic accounting — OpenCode 2

**Implemented.** The metrics of an invocation now include what it is estimated to
have cost: under `expenditure` in the JSON document, and as its own sections when
read. Like every other metric it is derived when asked for, from the
[evidence](#execution-evidence-reconciliation--opencode-2) and the configuration
snapshot. Nothing is stored, started or contacted, and today's configuration is
not read.

**Neither figure here is what a provider billed.** One is the Factory's estimate,
the other is the runtime's own, and they are kept apart.

| Component | Responsibility |
| --- | --- |
| `App\OpenCode\RecordedPricing` | Puts every declared model's price in the snapshot before the prompt is sent, and reads it back. |
| `App\OpenCode\InvocationExpenditure` | Prices each model call and adds them up. |
| `factory:opencode:metrics` | The same command, readable or `--json`. |

### How a model call is priced

Prices are US dollars per million tokens. The arithmetic is the runtime's own,
read out of the pinned 2.7.0:

| Tokens | Charged at |
| --- | --- |
| `input` | `input`. Cached tokens have already been taken out of it. |
| `output` | `output`. Reasoning has already been taken out of it. |
| `reasoning` | `output`. The runtime has no rate for reasoning. |
| `cache_read`, `cache_write` | `cache.read`, `cache.write` |

- **A context price** applies when input, cache reads and cache writes together
  are *more* than its `size`. The largest that applies replaces the flat price for
  the whole request.
- **A variant has no price of its own** in the runtime. One declared anyway, or a
  rate or condition the runtime ignores, is `pricing_not_supported`.
- **Amounts are exact decimals**, as strings in JSON so that no reader rounds them.

The runtime turns whatever it does not know into zero. Here it is an amount that
is not known, and says why:

| `because` | Meaning |
| --- | --- |
| `pricing_not_declared` | The model had no price. An explicit `0` is a price, and costs nothing. |
| `rate_not_declared` | It had one, without the cache rate this needed. |
| `pricing_not_recorded` | The snapshot does not have this model. Invocations from before this chapter recorded only the selected one. |
| `usage_not_reported` | No usage, or all zeros, which is how the runtime writes down a provider that reported none. |
| `failed_or_interrupted_attempts`, `retried_attempts` | The provider may have charged for more than was reported. |
| `retries_not_observable` | The event stream missed something, and only it reports retries. |
| `usage_outside_steps_unknown` | A session whose own total could not be used, so a title may be missing. |
| `unattributed_usage`, `operation_not_identified`, `model_not_established`, `context_size_not_known` | Usage that cannot be given an owner, or a price. |

### What is reported

| Key | Content |
| --- | --- |
| `estimated` | `total`, `model_steps`, `internal_operations` and `by_category`, each a metric with the states above |
| `native_reported` | The same, as the runtime costed it |
| `comparison` | `agree`, `disagree` or `not_comparable`, call by call, naming every discrepancy. Neither figure is corrected from the other. |
| `unknown` | Every model call whose cost is not known or may not be all of it, with the reasons and the unpriced tokens |
| `by_agent`, `by_provider`, `by_model`, `by_session` | The estimate and the native figure of each. A session's is its own and never its descendants'. |
| `pricing` | The rates applied |

`value` is there only when all of it is known, and `at_least` is the known part
otherwise. `missing` and `sources` count charges: one token category of one call.
Whether the work succeeded is not consulted.

### Internal operations

A title or a compaction is a model call that is no step.

- **A compaction** has a persisted record with its usage and model, which
  reconciliation now keeps, without its summary.
- **A title** has none, and the event that names it is never published. What a
  session's total holds beyond its steps and compactions is called a title only if
  the runtime's own cost for it equals the title model's recorded price.
  Otherwise it is `not_identified` and has no price. Having been recognised by its
  cost, a title is not counted in `comparison`.

### What the containers actually did

Pinned 2.7.0 on `linux/arm64-musl`, two simulated providers, no paid model call.
Expected amounts were worked out separately, from the provider's request log and
the price list alone:

| Demonstrated | Result |
| --- | --- |
| Four sessions to depth 2, three models on two providers, a context price, caching and reasoning | 0.05328157, equal in total and per model; 12 of 12 steps agree with the runtime |
| A compaction on its own model | 0.0027864 for it, 0.00000017 for the title, 0.04542157 in all; equal to the runtime |
| An unpriced model, a provider failing with 500, retries, a deadline | At least 0.01238407, equal to the priced part; the other three calls listed with their reasons |
| The Factory killed while it worked | At least what its journal had; internal operations `unavailable` |
| Every price changed afterwards, the container stopped | The same document, byte for byte |

### Remaining limitations

- **The usage is the runtime's.** What a provider charged for an attempt that
  failed, was retried or was cut off is unknown, and so is a failed title's.
- **A continued session's title is not accounted for**, because its total covers
  earlier invocations. The estimate is then `partial`.
- **A discarded background compaction is `not_identified`.** So is a title that
  ran on another model than the one configured for it.
- **A context price is not applied to an internal operation above its size**,
  because its usage may be several requests added together.
- **Prices that depend on a service tier, a date or a request are not modelled.**
  The native document cannot express them. The runtime also prefers a cost the
  provider returned, where one did; that shows as a discrepancy.
- **A price the configuration omits is `pricing_not_declared`** even where the
  runtime's built-in catalogue has one.
- **One invocation at a time.** Nothing aggregates across them.

## Publishing capabilities — OpenCode 2

An engineering agent can push its workspace's branch and open a pull request,
when the invocation was authorised to. By default it was not: the agent edits
files and commits locally, and has nothing to authenticate with.

The agent publishes, with native Git and the GitHub CLI. The Factory decides
whether it may, and afterwards asks GitHub what happened. It pushes nothing,
merges nothing and retries nothing itself.

### Authorising one invocation

```bash
php artisan factory:opencode:invoke <request> --agent=factory-primary --file=task.txt --publish
```

In code it is the `publish` argument of `EngineeringOperation::invoke()`. The
caller decides for each invocation: a person with `--publish`, or
[`ImplementFeature`](#implementfeature) in its `pull_request` mode. No prompt text has any effect. The decision is
recorded on the invocation (`publishing`) before anything happens.

Authorisation is refused, with no record and no container command, unless:

- the request's repository is the one the workspace was prepared from;
- that repository is enabled, verified and holds a credential;
- GitHub still says it is the same repository;
- the credential can read the branch and its pull requests.

A pull request is proposed to the branch the work began on, or to the default
branch when it began on a tag or a commit.

The container must have Git, Git's HTTPS transport, the Factory branch and `gh`.
If it does not, the invocation fails as `publishing_prerequisites_missing` before
a credential is delivered or a prompt submitted. Nothing is installed: add what is
missing to the repository's own Dev Container definition.

### How the credential travels

It is the registered repository's own PAT, decrypted for this invocation.

| Place | Holds it |
| --- | --- |
| The environment of the one `docker exec` that starts the server | Yes, by name: `FACTORY_REPOSITORY_TOKEN` |
| The OpenCode server and every process it starts | Yes, as `GH_TOKEN`, until they exit |
| Standard input of the search for leftovers | Yes |
| Process arguments, `docker inspect`, remote URLs, Git configuration, any file | No |
| The invocation record, event journal, evidence and diagnostics | No |

Git is given a credential helper through its own environment variables. The helper
answers for `https://github.com` only and names the variable, not the value. Other
helpers are discarded and redirects are refused. The general forwarding
restrictions are unchanged: `GH_TOKEN` still cannot be forwarded by anything.

After the server stops, the container is searched for the token, as the
development user: native state, the server log, `.git` outside its objects, the
checkout, `/tmp` and `/var/tmp`, and that user's running processes. The ordinary
configuration is then put back.

| `credential_residue` | Means | Workspace |
| --- | --- | --- |
| `found` | It is in the places named | **Held** |
| `none_found` | Every place was read in full, and it was in none of them. Not proof that it is nowhere | Usable |
| `not_established` | Something could not be read, or the search did not finish. `unsearched` names the places | **Held** |

A hold here is the [ordinary execution hold](#holding-a-workspace-nobody-can-describe):
no invocation starts in that workspace, publishing or not. Nothing is deleted,
revoked or released automatically. To resolve one:

1. issue a new PAT and store it with `factory:repository:credentials <repository>`;
2. revoke the old one on GitHub;
3. look at the container if what happened matters, because it is the evidence;
4. `factory:opencode:hold <request> --release`, or release the workspace.

Releasing the hold removes nothing that was left in the container.

### What the policies do, and what they do not

For this invocation the configuration in the container gains two exceptions, added
after every denial so that they win, and the selected agent is told about them:

```text
git push <clone URL> refs/heads/factory/<id>:refs/heads/factory/<id>
gh pr create --repo <owner/name> --base <base> --head factory/<id> --title *
```

Every other push, remote and `gh` command stays denied. The runtime splits
compound commands and substitutions, so `… && git push origin main` and
`--body "$(gh auth token)"` are refused too.

**This guides a cooperating agent. It does not contain the credential.** Measured
on the pinned runtime: `sh -c "git push …"`, `env git push …`,
`/usr/bin/git push …` and `git -C … push …` all pass. The text after `--title` is
free, and accepts a second `--repo`. Repository code the agent runs can read
`GH_TOKEN` directly.

What the token may do is enforced by GitHub alone: the PAT's own repositories and
permissions, and the repository's branch protection or rulesets. Before
authorising publishing, **scope the PAT to the one repository and protect the
default branch**. The Factory does not check that either was done.

### What was published

`publication` on the invocation keeps two accounts and never merges them.

| Field | From |
| --- | --- |
| `state`: `verified`, `nothing_published`, `not_verified` | GitHub, asked before and after |
| `repository`, `branch`, `commit`, `commit_before`, `pull_request` | GitHub |
| `pushed`, `opened_pull_request` | What changed between the two answers |
| `reported`: `succeeded`, `failed`, `not_attempted`, `unknown` | How the agent's own commands ended |
| `credential_residue` | The search of the container |

GitHub is asked through its API from the host. Git is never run with the
credential in the checkout afterwards, because the agent could have changed that
checkout's Git configuration. Of the agent's commands only a flag is kept, never
the text.

What was published does not decide whether the invocation succeeded: publishing
nothing is an ordinary result. An unaccounted-for credential does. That invocation
is not a clean one, whatever else it did.

### Settings

| Setting | Default | |
| --- | --- | --- |
| `FACTORY_GIT_AUTHOR_NAME`, `FACTORY_GIT_AUTHOR_EMAIL` | `Dark Factory`, `factory@factory.invalid` | Who an agent's commits are by, in every invocation |
| `FACTORY_OPENCODE_PUBLISHING_TIMEOUT` | `120` | Seconds for one publishing check inside the container |

### What the containers actually did

Pinned 2.7.0 on `linux/arm64-musl`, a simulated provider, a synthetic token, real
Git and `gh`, and a local server standing in for `github.com`. Nothing was sent to
GitHub.

| Demonstrated | Result |
| --- | --- |
| Not authorised | Committed locally; no token in the agent's environment; push and pull request refused; a push hidden in `sh -c` had nothing to authenticate with |
| Authorised | Branch pushed, pull request opened, a second commit pushed; GitHub and the record agree |
| Authorised, other commands | `git push origin main`, `gh auth token` and `gh pr merge` refused |
| Authorised, `sh -c` push to `main` | **Passed the policies**; stopped by the server's branch protection |
| The token afterwards | Not found in the container, the host's records or `docker inspect` |
| An agent that printed the token and left a process running | Found in native state and in the process, and recorded |
| An agent that wrote the token to a file and left a process running | Found in the checkout and in the process; workspace held; the next invocation refused |
| A root-only file in `/tmp` | `not_established`, naming temporary files; workspace held; the next invocation refused |
| Authorised, nothing published | `nothing_published`, and successful |
| No `gh` in the container | `publishing_prerequisites_missing`; no token delivered |

### Remaining limitations

- **Never run against GitHub itself.** That needs a disposable repository set
  aside for it. Fine-grained PAT behaviour and real rulesets are untested.
- **A printed token goes where output goes**: native state, and the model provider
  in the next request. The search reports the first and cannot see the second.
- **The search is for the exact value**, as it is and as HTTP Basic sends it. Any
  other encoding, compression, a Git object or a place not listed is missed. The
  development user's home directory is not searched, except for native state.
- **One unreadable file holds the workspace.** A root-owned file in the checkout or
  in `/tmp` is enough, and so is a checkout too large to read within
  `FACTORY_OPENCODE_PUBLISHING_TIMEOUT`. That is deliberate.
- **Stopping the server does not revoke the token.** Code that copied it keeps a
  working credential until it is replaced. A GitHub App would shorten that.
- **An interrupted Factory looks for nothing.** The record then says
  `authorised, and never verified`, and the server may still hold the token.
- **The branch moving is not proof of who moved it.** Anyone with access could
  have pushed between the two answers.
- **Policies have no agent.** A subagent is held back by its own permissions alone.
- **Only `github.com`, and only HTTPS.**

## Before live OpenCode acceptance

Reviewed on 2027-01-01, on the development host, before the live run. The first
three were resolved that day, and the timeouts when strategies were connected to
the queue. What the run showed is in
[`docs/research/opencode-live-acceptance.md`](docs/research/opencode-live-acceptance.md).

| Concern | Found | Needed |
| --- | --- | --- |
| Database migrations | Four pending on the development database: `2027_01_01_000001` to `000004`, all adding to `engineering_invocations` | Back it up, then `php artisan migrate`. Until then an invocation cannot be recorded |
| Docker storage | 1.5 GB free of 58.4 GB inside Docker's VM (97% used). One installed runtime is 264 MB before any image | Free space or enlarge the disk. Choose what to remove by hand: the unused images and volumes include other projects' |
| Composer advisories | Six, in `egulias/email-validator` (2 high), `league/commonmark`, `nesbot/carbon` (2) and `nette/utils` | Authorise an update. Fixed versions fit the current constraints: 4.0.7, 2.13.2, 3.17.0 and 4.1.7 |
| Timeouts | In order for what ran on a queue that day. Not for an engineering invocation inside the execution job | Since resolved; see [Timeouts](#timeouts) |

## Developing the Factory itself

This chapter is about working *on* the Factory, not about what the Factory does
to a repository it has acquired. The Factory's own development environment is
also the first repository that satisfies the [Development Environment
Contract](#the-development-environment-contract), which is not a coincidence:
it is the contract's reference implementation.

The repository owns its development environment. A fresh checkout provisions a
complete, isolated environment through the standard Dev Container CLI with no
manual setup and no project-specific knowledge on the host: everything PHP,
Node, the database and the tooling need is declared in
[`.devcontainer/devcontainer.json`](.devcontainer/devcontainer.json) and
[`.devcontainer/Dockerfile`](.devcontainer/Dockerfile).

It is a single container. There is no Docker Compose file and no MySQL,
PostgreSQL or Redis service, because the application uses SQLite for the
database, the database queue for handovers and the database cache store.

### Host prerequisites

These are the prerequisites for *developing* the Factory. The tools a host needs
to *run* the Factory are a longer list, diagnosed by `php artisan factory:doctor`
— see [Factory host readiness](#factory-host-readiness).

- Docker (Docker Desktop, or Docker Engine on Linux), running.
- The Dev Container CLI: `npm install -g @devcontainers/cli`, or any editor
  that implements the Dev Container specification.

Nothing else. PHP, Composer, Node and SQLite are not needed on the host.

### Provisioning

```sh
devcontainer up --workspace-folder .
```

This builds the image, installs dependencies and prepares the database. It
exits only after preparation has finished — `waitFor` is set to
`postCreateCommand` — so a reported success means the environment is ready.
If any preparation step fails, the command fails with it.

The same command reattaches later. On an existing container it starts it and
returns in a few seconds without repeating preparation, so it is the one
command to remember: run it whenever you come back to the project.

### Running commands inside it

Every command runs through `devcontainer exec`, which starts in the workspace
folder as the development user:

```sh
devcontainer exec --workspace-folder . php artisan test      # full test suite
devcontainer exec --workspace-folder . php artisan migrate
devcontainer exec --workspace-folder . vendor/bin/pint        # code style
devcontainer exec --workspace-folder . php artisan queue:work # handover worker
devcontainer exec --workspace-folder . composer require foo/bar
```

That is a lot to type all day. Either alias it:

```sh
alias dc='devcontainer exec --workspace-folder .'   # then: dc php artisan test
```

or open one interactive shell and stay in it:

```sh
devcontainer exec --workspace-folder . bash
```

Edit files on the host with your usual editor; the container sees the changes
immediately, and everything it writes appears in the checkout. The exception is
`node_modules` — run npm through the container, not on the host, for the reason
given under [Known limitations](#known-limitations).

### Running the application

`php artisan dev` inside the container runs the HTTP server, the queue worker,
the log tailer and Vite together. A worker must be running on every queue in
use or committed handovers are never consumed; see [Queues and
workers](#queues-and-workers).

The container forwards ports 8000 and 5173 dynamically for editors that support
it, but the CLI publishes no host port, so a browser on the host cannot reach
the application without manually publishing one. Exercising the HTTP entry
point from inside the container — `curl localhost:8000` — needs no forwarding
and is the simplest way to drive it.

### What preparation does automatically

`postCreateCommand` runs the repository's own `composer setup` script — the
single definition of what preparation means, used identically on the host and
in the container. It:

- installs Composer dependencies, including development dependencies;
- creates `.env` from `.env.example` when it is missing;
- creates `database/database.sqlite` when it is missing;
- generates `APP_KEY` only when `.env` does not already have one;
- runs outstanding migrations with `--force`;
- installs frontend dependencies and builds the frontend assets.

Every step is non-interactive and repeatable. Re-running it leaves an existing
`.env`, application key and database untouched, and reopening an existing
container does not re-run preparation at all, so development data survives a
stop and start.

Preparation does not run the test suite. A Factory Request may deliberately
target an application whose tests fail, so test results must never gate
environment readiness.

No AI provider credentials are required to provision the environment or to run
the normal test suite. `phpunit.xml` supplies a placeholder key, and the live
model evaluation in `tests/Evaluation` skips itself unless
`FACTORY_LIVE_AI_EVALUATION` is enabled.

### Stopping and removing it

```sh
docker stop   "$(docker ps     -q --filter "label=devcontainer.local_folder=$PWD")"
docker rm -f  "$(docker ps -aq --filter "label=devcontainer.local_folder=$PWD")"
```

Stopping is always safe: the workspace, `.env` and the SQLite database live in
the host checkout, not in the container. Removing the container discards only
installed tooling, which the next `devcontainer up` reinstalls.

The `node_modules` volume is **anonymous**, so `docker rm` above removes it with
the container and nothing has to be cleaned up by name. The next
`devcontainer up` creates a fresh one and `composer setup` repopulates it; that
is the price of an environment the Factory can release completely.

If you ran this repository's dev container before Service Pack 4.5.1, its
`node_modules` volume was a named one (`dfp-node-modules-<devcontainer id>`) and
it **survives** the container's removal. Those are now orphans; remove them by
their exact names once no container mounts them:

```sh
# Names only — never a "name=dfp-node-modules-" prefix filter, which matches
# every checkout's volume on this host and not only this one's.
docker volume ls --quiet --filter dangling=true | grep '^dfp-node-modules-'
docker volume rm dfp-node-modules-<the id that printed>
```

### Isolation between checkouts

Independent clones can run at the same time. The CLI derives container names
from the workspace path, no fixed host port is published, each checkout has its
own SQLite file inside its own working tree, and each container gets its own
anonymous `node_modules` volume.

Only the workspace folder is mounted. The Docker socket, SSH keys and
unrelated host directories are not exposed to the container.

### Known limitations

- `node_modules` is an anonymous Docker volume rather than part of the host
  checkout, so that platform-specific binaries (esbuild, rollup) cannot be
  shared between a macOS or Windows host and the Linux container. It is
  therefore not visible in the host working tree, and it does not survive the
  container: recreating the container reinstalls the dependencies. Everything else the container writes — `vendor`,
  `public/build`, `.env`, the database, source edits — appears in the host
  checkout immediately.
- Xdebug is installed but disabled (`XDEBUG_MODE=off`), because the base image
  otherwise stalls every PHP invocation looking for a debug client. Override
  `XDEBUG_MODE` for a session that needs step debugging or coverage.
- The CLI publishes no host port. Reaching the application from the host
  requires an editor that forwards ports, or a manually published port.
- Preparation requires network access to Packagist and the npm registry. There
  is no dependency cache or offline mode.

## Development philosophy

Build a working Factory, not a framework for building factories.

Start with explicit operations and straightforward application code. Extract common behaviour when it is repeated or when a concrete requirement makes the abstraction worthwhile. Keep AI-assisted decisions constrained, observable and mechanically validated.
