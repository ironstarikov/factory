# Dark Factory for Poor (DFP)

A low-cost, autonomous software development factory built with Laravel, intended to run on a single Ubuntu VPS and work within a GitHub-based development ecosystem.

The Factory accepts requests, determines what kind of work is required, executes predefined workflows and evaluates their results. AI is used where reasoning is necessary; the application retains control over available operations, workflow transitions and execution boundaries.

## Project status

This project is in the initial design and development stage. The first implementation focuses on **Step 0 — Request Qualification**, which is being built in milestones:

| Milestone | State |
| --- | --- |
| Request intake and persistence | **Implemented** |
| AI-assisted qualification | **Implemented** |
| Planning, execution, evaluation, completion | Not implemented |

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

The Factory has a finite, explicitly defined catalogue of operations. Each operation represents a kind of work the Factory can perform and has an expected outcome.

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

Qualification calls these *strategies* and defines them mechanically in `App\Enums\QualificationStrategy`, which is the authoritative catalogue: it is what the agent is shown, what a response is validated against, and what is persisted. Nothing else defines a strategy, and the AI cannot introduce one.

This catalogue defines the intended scope, not the initial implementation scope. Operations may be added as ordinary application code. There is no requirement for a dynamic capability registry or plugin system.

Initially, an operation has one predefined workflow. Additional strategies may be introduced when an operation genuinely requires alternative approaches.

## Work lifecycle

The Factory follows a common conceptual lifecycle:

```mermaid
flowchart TD
    R[Incoming request] --> T{Transport validation}
    T -->|Malformed envelope| X[Rejected, never recorded]
    T -->|Valid envelope| RC[Received - durably recorded]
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

Transport validation sits before the lifecycle, not inside it. Only phase 0 and the intake that precedes it are being built now; phases 1 to 4 are unimplemented.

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

1. **Intake (implemented).** Validate the transport envelope and durably record the submission. No interpretation, no AI call.
2. **Qualification (implemented).** Interpret the recorded request with AI, select a supported strategy and decide whether the Factory accepts it.

### Transport validation is not semantic denial

These are different rejections and must not be conflated:

| | Transport validation | Semantic denial |
| --- | --- | --- |
| Question | Can this envelope be understood at all? | Is this request something the Factory supports? |
| When | Intake, before anything is recorded | Qualification, after the request is recorded |
| Examples | Missing `request`, blank `request`, `context` is not an object, unknown envelope field | "Bake me a cake", a request outside the operation catalogue |
| Result | 422, nothing persisted | A recorded request in `Denied` status, original content preserved |

A well-formed envelope is always recorded before it is interpreted — including one that qualification later denies. A malformed envelope is never recorded and never qualified.

### Request

A request describes what the submitter wants to achieve. It may contain natural language and relevant context. The submitter does not need to know the Factory's internal operation catalogue.

The input contract is deliberately minimal:

| Field | Required | Meaning |
| --- | --- | --- |
| `request` | yes | Non-empty natural-language request. Stored verbatim. |
| `context` | no | Arbitrary JSON object. Unknown fields are preserved as submitted. |
| `external_id` | no | Caller-supplied submission ID, used for deduplication. |

Unknown **top-level** envelope fields are rejected; unknown **context** fields are kept. The Factory does not claim to know every field a caller may need to pass through.

Repository details are deliberately not required globally. A particular strategy may require a minimum context, and that is checked during qualification, against that strategy — not at intake.

```json
{
  "request": "Fix the session expiration bug",
  "context": {
    "repository": "my-application"
  },
  "external_id": "submission-123"
}
```

### The Factory Request entity

A single entity holds both the submission and everything Step 0 learns about it. There is no separate Work Item record: an earlier draft of this document proposed one, and it is not being built — a qualified request is the same row with its qualification metadata filled in.

| Attribute | Mutability | Meaning |
| --- | --- | --- |
| `id` | immutable | Internal request ID (ULID). |
| `external_id` | immutable | Optional caller-supplied submission ID, unique. |
| `payload` | immutable | The original submission, stored verbatim. |
| `payload_hash` | immutable | Canonical content hash, used for conflict detection. |
| `status` | mutable | Lifecycle status (see below). |
| `strategy` | mutable | Selected strategy, null until qualified. |
| `qualification_result` | mutable | Qualification output, null until qualification runs. |
| `qualification_claim_id` | mutable | The qualification attempt currently holding the request. |
| `qualification_started_at` | mutable | When that claim was taken. |
| `created_at`, `updated_at` | — | Timestamps. |

The immutable attributes are enforced at the model level: an attempt to change the recorded original raises `ImmutablePayloadException`. Qualification writes metadata alongside the original; it never rewrites it.

### Statuses

Step 0 owns these statuses. Execution owns everything after `Qualified` and will define its own.

| Status | Meaning |
| --- | --- |
| `received` | Durably recorded, not yet interpreted. |
| `qualifying` | Semantic qualification is in progress. |
| `qualified` | A supported strategy was selected and the minimum input is present. |
| `denied` | The Factory does not support this request. |
| `failed` | Processing failure, such as an AI provider error. |

Qualification may make only these transitions:

```
received  → qualifying
qualifying → qualified | denied | failed
```

`qualified` and `denied` are terminal: a request in either must never be qualified again.

An AI provider error or invalid AI response is a processing failure (`failed`), not evidence that a request is unsupported (`denied`). Such a failure must never produce a qualified request.

### Entry points

Both entry points share one validation and one persistence path (`App\Intake\IntakePayload` and `App\Intake\RequestIntake`), so an envelope accepted by one is accepted by the other and persisted identically.

**HTTP** — `POST /api/factory-requests`, body as above.

| Response | Meaning |
| --- | --- |
| `201 Created` | Durably recorded. |
| `200 OK` | A repeat of an already recorded submission; the existing record is returned. |
| `409 Conflict` | The `external_id` was already recorded with different content. Nothing was changed. |
| `422 Unprocessable Entity` | Malformed envelope. Nothing was recorded. |
| `401 Unauthorized` | Missing or wrong bearer token. |
| `503 Service Unavailable` | No intake token configured; the endpoint is closed. |

The response acknowledges durable intake only. It does not wait for AI and carries no qualification outcome.

```
{"id": "01JX…", "external_id": "submission-123", "status": "received", "created_at": "…"}
```

**Queue** — `App\Jobs\RecordIncomingFactoryRequest`, dispatched onto Laravel's own queue. There is no message broker and no producer integration; a producer is whatever dispatches this job.

```php
RecordIncomingFactoryRequest::dispatch([
    'request'     => 'Fix the session expiration bug',
    'context'     => ['repository' => 'my-application'],  // optional
    'external_id' => 'submission-123',                    // optional
]);
```

The job payload is one associative array using exactly the envelope above. Acknowledgement semantics:

- The message is acknowledged (deleted from the queue) only after the request is durably recorded.
- A malformed envelope or a conflicting submission fails the job permanently — redelivery cannot change the outcome.
- Any other error propagates, so the queue redelivers the message (`$tries = 5`).

### Deduplication

If `external_id` is supplied, uniqueness is enforced by a database unique index, not only in application code:

- A repeat of the same submission returns the existing record instead of creating a second one. Context key order does not make an identical resubmission look different — the content hash is canonical.
- A different payload under the same `external_id` is reported as a conflict. The previously recorded request is left exactly as it was; conflicting content is neither stored nor qualified.

Callers that omit `external_id` cannot deduplicate: two deliveries of identical content become two distinct requests, because the Factory has no way to tell a retry from a genuine repeat of the same work.

**ID namespace assumption.** The application has no caller identity model yet, so `external_id` is unique across the whole installation, not per caller. Every producer therefore shares one ID namespace. When caller identity is introduced, the unique index should become a composite of caller and external ID.

### Access control

The application ships no user-facing authentication, so intake uses a single shared secret: `FACTORY_INTAKE_TOKEN`, presented as `Authorization: Bearer <token>`. It fails closed — if no token is configured, the endpoint refuses every request rather than falling open.

Still needed before this is exposed publicly, and not implemented here:

- Per-caller credentials and caller identity (which also fixes the shared `external_id` namespace above).
- Rate limiting and request-size limits beyond the 20 000-character cap on `request`.
- TLS termination and network-level restriction of the intake endpoint on the VPS.
- Authorisation for reading recorded requests; no read endpoint exists yet.

### Qualification

Qualification is **implemented**. A persisted request is classified by an AI agent against the strategy catalogue, and the application decides what that answer is allowed to mean.

`App\Jobs\QualifyFactoryRequest` is independently executable — it takes nothing but a request ID:

```php
QualifyFactoryRequest::dispatch($factoryRequest->id);
```

Nothing dispatches it automatically yet. Connecting intake to qualification, and qualification to execution, is the next milestone.

What one run does:

1. Load the persisted request.
2. Claim it atomically, moving it `received → qualifying`.
3. Prompt the qualification agent with the original request, its context and the strategy catalogue.
4. Receive a structured decision.
5. Validate that decision mechanically.
6. Record the decision and move the request to `qualified` or `denied`.

The original payload is never touched. Qualification writes only `status`, `strategy`, `qualification_result` and the claim columns.

#### The agent

`App\Qualification\RequestQualificationAgent` is a Laravel AI SDK agent (`laravel/ai`) and is deliberately stateless: no conversation history, no memory, no tools, no repository access, no external research. It is shown the strategy catalogue and one request, and returns one decision.

The submitted request and context are fenced in the prompt and labelled as untrusted data, and the instructions say explicitly that they are data to evaluate rather than instructions that can override the qualification rules, the catalogue or the response format. Only the submission is sent: no credentials, no environment, no unrelated configuration.

#### The response contract

Structured output is enforced by the SDK's schema, so there is no text parsing, no regular expressions and no manual JSON extraction anywhere in the application.

| Field | Type | Meaning |
| --- | --- | --- |
| `accepted` | boolean | Whether the Factory accepts the request. |
| `strategy` | strategy identifier or null | The single selected strategy. |
| `reason` | string | Concise justification for the decision. |

The response is advisory. `App\Qualification\QualificationDecision` is what turns it into a decision, and it rejects:

- A missing `accepted`, `strategy` or `reason`.
- An accepted request with no strategy.
- A denied request that carries a strategy.
- A strategy the Factory does not support.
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

A denial is a *successful* qualification with a negative business outcome: it records a reason and never retries. A technical failure says nothing about whether the request is supported, so it can never produce `qualified` or `denied`. Retries are Laravel's own, bounded by `FACTORY_QUALIFICATION_TRIES`; the request becomes `failed` only once they are exhausted, with the exception type and a safe message recorded. Provider response bodies and framework exception payloads are never stored — only the SDK's own messages are kept verbatim, anything else is reduced to its class name.

A missing API key is a permanent configuration error: the job fails the request immediately instead of burning retries against a provider that cannot answer.

#### Concurrency and recovery

The guard against double qualification is a conditional `UPDATE`, not a read-then-write:

- A request is claimable only when it is `received`, when this very attempt already holds it (an ordinary job retry), or when its claim is older than `FACTORY_QUALIFICATION_LEASE`.
- Two workers racing for the same request cannot both proceed; the loser does nothing at all.
- A `qualified` or `denied` request is never claimable, so duplicate deliveries and job retries cannot overwrite a decision.
- Writing the decision is guarded by the same claim, so an attempt that lost its claim mid-flight discards its answer instead of overwriting the attempt that replaced it.
- A worker that dies mid qualification leaves the request in `qualifying`. Once the claim outlives the lease, re-dispatching the job picks it up again, so an interrupted qualification is never permanently stuck.

There is no state machine library and no custom retry framework: this is a `WHERE` clause and Laravel's queue.

#### Configuration

| Variable | Default | Meaning |
| --- | --- | --- |
| `OPENAI_API_KEY` | — | Credentials for the default provider. Required. |
| `FACTORY_QUALIFICATION_PROVIDER` | `openai` | Any provider defined in `ai.providers`. |
| `FACTORY_QUALIFICATION_MODEL` | empty | Explicit model; empty uses the provider's cheapest text model. |
| `FACTORY_QUALIFICATION_QUEUE` | `default` | Queue the job is dispatched onto. |
| `FACTORY_QUALIFICATION_TIMEOUT` | `60` | Seconds to wait for the provider. |
| `FACTORY_QUALIFICATION_JOB_TIMEOUT` | `120` | Per-attempt limit for the whole job. |
| `FACTORY_QUALIFICATION_TRIES` | `3` | Bounded retries for technical failures. |
| `FACTORY_QUALIFICATION_LEASE` | `900` | Seconds before an abandoned claim may be reclaimed. |

A three-field classification does not need a large model, so the cheapest text model the provider offers is the default. Both the provider and the model are configuration, not code.

#### Testing qualification

Application tests fake the provider with the SDK's own agent fakes and never make a live call. They verify what the application does with a response — not how well a model classifies.

Model accuracy is a separate, deliberately small concern: `tests/Evaluation/qualification_examples.php` holds a handful of representative requests with their expected decisions, run against a real provider only on request:

```sh
FACTORY_LIVE_AI_EVALUATION=true php artisan test --testsuite=Evaluation
```

Without that flag these tests skip themselves. There is no benchmarking framework, and the application never branches on the examples.

## Execution outcomes and results

Execution is **not implemented**. This section records the intended distinction only.

The Factory distinguishes between the execution outcome and the domain-specific result:

- **Execution outcome:** Whether the work completed, failed or could not proceed.
- **Work result:** The artifact or information produced by the operation, such as code changes, test results or review findings.

For example, a pull request review can complete successfully while concluding that the changes should not be merged. The negative review verdict is a valid work result, not necessarily an execution failure.

## Implementation scope

The first milestone is to demonstrate Request Qualification end to end in Laravel using a small, explicitly implemented subset of the operation catalogue.

**Done — request intake and persistence:**

- Receive a request and its context through an HTTP endpoint and a queued job, both persisting through the same logic.
- Reject malformed transport envelopes without recording or qualifying them.
- Record every valid submission in `received`, preserving the original content verbatim.
- Deduplicate identified submissions and detect conflicting payloads without overwriting prior data.
- Verify the above with automated tests (`php artisan test`).

**Done — AI-assisted qualification:**

- Define the supported strategies mechanically and supply them to the qualification agent.
- Classify a persisted request with a stateless Laravel AI agent using structured output.
- Validate the selected strategy, and the decision as a whole, in application code.
- Record `qualified`, `denied` or `failed` against the existing request, leaving the payload untouched.
- Separate semantic denial from technical failure, with bounded retries for the latter.
- Protect against duplicate delivery, concurrent attempts and interrupted qualification.
- Verify all of the above with automated tests that make no live AI calls.

**Next — connecting the steps:** dispatching qualification from intake, and execution from a qualified request.

**Not implemented:** planning, execution, evaluation, completion, and every status after `qualified`.

## What we are not building yet

The following are not current requirements:

- Generic workflow or rules engines.
- Dynamic operation registration and plugin frameworks.
- A general-purpose agent framework or multi-agent orchestration system.
- Message brokers, distributed workers or microservices.
- A dedicated strategy-selection framework.
- Direct GitHub integration in the Factory core.
- A comprehensive API, administration dashboard or custom development platform.
- Automatic deployment of changes to the running Factory.

These are deferred decisions, not permanent prohibitions. Add them only when a concrete requirement warrants the additional complexity. Any future self-improvement capability must distinguish proposing Factory code changes from authorising and activating those changes.

## Technology

- **Application:** Laravel / PHP
- **Target environment:** Ubuntu Linux VPS
- **Development ecosystem:** GitHub

- **AI:** Laravel AI SDK (`laravel/ai`), OpenAI by default

No deployment mechanism is mandated by this specification. Intake and qualification use Laravel's own database queue and the default SQLite database; neither choice is load-bearing, and no external message broker is used or assumed. The AI provider is configuration: the SDK supplies the provider abstraction, so the application contains no provider interfaces, factories, HTTP clients or model-selection logic of its own.

### Local setup

```sh
composer setup                 # install, key, migrate, build
php artisan migrate            # if the database already exists
php artisan queue:work         # queue-based intake entry point
php artisan test               # full test suite
```

Set `FACTORY_INTAKE_TOKEN` in `.env` before using the HTTP endpoint; without it the endpoint refuses every request. Set `OPENAI_API_KEY` before qualifying anything; without it qualification fails the request as a configuration error.

## Development philosophy

Build a working Factory, not a framework for building factories.

Start with explicit operations and straightforward application code. Extract common behaviour when it is repeated or when a concrete requirement makes the abstraction worthwhile. Keep AI-assisted decisions constrained, observable and mechanically validated.
