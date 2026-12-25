# Dark Factory for Poor (DFP)

A low-cost, autonomous software development factory built with Laravel, intended to run on a single Ubuntu VPS and work within a GitHub-based development ecosystem.

The Factory accepts requests, determines what kind of work is required, executes predefined workflows and evaluates their results. AI is used where reasoning is necessary; the application retains control over available operations, workflow transitions and execution boundaries.

## Project status

This project is in the initial design and development stage. This README describes the intended behaviour, not implemented functionality. The first implementation focuses on **Step 0 — Request Qualification**.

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
| Decompose a requirement | New units of work |
| Improve the Factory itself | Factory code changes |

This catalogue defines the intended scope, not the initial implementation scope. Operations may be added as ordinary application code. There is no requirement for a dynamic capability registry or plugin system.

Initially, an operation has one predefined workflow. Additional strategies may be introduced when an operation genuinely requires alternative approaches.

## Work lifecycle

The Factory follows a common conceptual lifecycle:

```mermaid
flowchart TD
    R[Incoming request] --> Q[0. Qualify]
    Q -->|Accepted| P[1. Plan]
    Q -->|Insufficient information| I[Incomplete]
    Q -->|Unsupported| U[Rejected]
    P --> E[2. Execute]
    E --> V{3. Evaluate}
    V -->|Accepted| C[4. Complete]
    V -->|Correction required| E
    V -->|Replanning required| P
    V -->|Cannot proceed| F[Failed or human intervention]
```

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

Request Qualification converts an incoming request into work that the Factory recognises and can accept. It does not plan or execute that work.

### Request

A request describes what the submitter wants to achieve. It may contain natural language and relevant context. The submitter does not need to know the Factory's internal operation catalogue.

Illustrative input:

```json
{
  "request": "Fix the session expiration bug",
  "context": {
    "repository": "my-application"
  }
}
```

### Qualification

The Factory must:

1. Interpret the request and preserve its original intent.
2. Identify the appropriate operation from the supported catalogue.
3. Extract relevant information and context.
4. Determine whether sufficient information exists to proceed to planning.
5. Mechanically validate the selected operation and its required input.
6. Return an accepted Work Item, a request for missing information, or a rejection.

AI may be used to interpret the request, select an operation and extract information. AI decisions are advisory until validated by the application. AI cannot introduce new operations or override execution permissions.

Qualification should not demand every detail needed for execution. Information that can reasonably be discovered during planning does not need to be supplied upfront.

### Qualification outcomes

| Outcome | Meaning |
| --- | --- |
| Accepted | A supported operation has been selected and the minimum input is present. |
| Incomplete | The Factory needs additional information before accepting the request. |
| Rejected | The request cannot be handled by the supported operations. |

An AI provider error or invalid AI response is a processing failure, not evidence that a request is unsupported. Such failures must not produce an accepted Work Item.

### Work Item

A Work Item represents a qualified request that the Factory has agreed to perform.

Illustrative accepted output:

```json
{
  "operation": "FixBug",
  "objective": "Fix the session expiration bug",
  "context": {
    "repository": "my-application"
  },
  "original_request": "Fix the session expiration bug"
}
```

These examples describe the conceptual contract. They do not prescribe an API, database schema, serialization format or PHP class structure.

A proposed initial constraint is that one accepted request produces exactly one initial Work Item. Complex requests can be routed to `DecomposeRequirement`, which can produce further Work Items. This constraint remains subject to confirmation.

## Execution outcomes and results

The Factory distinguishes between the execution outcome and the domain-specific result:

- **Execution outcome:** Whether the work completed, failed or could not proceed.
- **Work result:** The artifact or information produced by the operation, such as code changes, test results or review findings.

For example, a pull request review can complete successfully while concluding that the changes should not be merged. The negative review verdict is a valid work result, not necessarily an execution failure.

## Initial implementation scope

The first milestone is to demonstrate Request Qualification end to end in Laravel using a small, explicitly implemented subset of the operation catalogue.

The milestone is complete when the application can:

- Receive a request and its context through a minimal entry point.
- Provide the supported operation definitions to the AI-assisted qualification step.
- Validate the resulting operation and required inputs in application code.
- Return an accepted Work Item, an incomplete result or a rejection.
- Preserve the original request and avoid accepting unsupported or invalid work.
- Verify the above behaviour with automated tests, including malformed AI responses and unavailable AI providers.

The entry point, first supported operations and AI integration are intentionally not selected here. Choose them when implementing the first use case.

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

No database, queue backend, AI provider, communication protocol or deployment mechanism is mandated by this specification. Local installation and configuration instructions should be added once the repository's actual Laravel version, dependencies and environment requirements are established.

## Development philosophy

Build a working Factory, not a framework for building factories.

Start with explicit operations and straightforward application code. Extract common behaviour when it is repeated or when a concrete requirement makes the abstraction worthwhile. Keep AI-assisted decisions constrained, observable and mechanically validated.
