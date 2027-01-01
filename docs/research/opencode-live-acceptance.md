# Milestone 5.1.8b — live runtime acceptance

**Status: accepted on `linux/arm64` with DeepSeek `deepseek-flash`. Native AMD64
acceptance (section 2 of the milestone) is not done: no such host was available.**

Performed on 2027-01-01. Two paid engineering invocations, one continuing the
other, plus one paid qualification call. Publishing was disabled throughout, no
attempt failed, and none was retried.

## Platform

| | |
| --- | --- |
| Host | macOS on Apple silicon, Docker Desktop, server 23.0.5 |
| Container | Debian 12, `linux/arm64`, glibc, 4 CPUs, 3.9 GB memory |
| OpenCode | 2.7.0, `linux-arm64`, executable SHA-256 `e29b27b0ac43d013952c163ad1162c5fed9cf1f5155ecb4dfa66bc3d4321458e` |
| Configuration | `resources/opencode/examples/deepseek-flash.example.json` in commit `0398f18`, fingerprint `22e3f2a2610963a670feb893bd9c571063a12580b323715bde0cc60a73fc3aa4` |
| Target | `ironstarikov/factory` at `0d72910b2045280e726adafbbfaba58b205b0bd0` |
| Factory code | Commit `0398f18` plus uncommitted publishing changes and a `composer.lock` update, so no single revision names it |

The primary agent, explorer and title generation ran `deepseek-flash` with
thinking off; the reviewer ran it at high effort.

## Engineering result

The request went through repository verification, HTTP intake, DeepSeek
qualification (`ImproveFactory`, 2 s) and the normal preparation job (72 s).

1. **Invocation `01mb8hc51vtxgaj04dd0rr5x93`** — add
   `FactoryRequestStatus::isTerminal()` and a unit test. The primary agent
   delegated a lookup to `factory-explorer`, edited one file, wrote another, and
   ran the test and Pint.
2. **Invocation `01mb8hdw5m7tqxy1ncc17z38dw`** — continue the same native session
   and delegate a review to `factory-reviewer`, which reported no defects. The
   primary agent ran the test again.

Checked independently of the agents: the method is correct for all seven cases,
the test passes (7 tests, 7 assertions) and Pint passes. The agents changed only
the two files asked for. `package-lock.json` also differs, but that came from
environment preparation, before the first invocation. The full suite was
deliberately not run in the workspace.

After both runs no OpenCode process remained, no branch for this workspace was
on GitHub, and the workspace was not held. The provider key was not found in the
database, logs, journals, evidence, checkout, or the container's OpenCode state,
configuration and home directories.

## Timings

| | Invocation 1 | Invocation 2 |
| --- | ---: | ---: |
| Whole invocation | 38.9 s | 60.0 s |
| Engineering execution | 16.7 s (43%) | 37.3 s (62%) |
| Factory coordination (the remainder) | 22.2 s | 22.7 s |
| — runtime preparation | 3.6 s | 3.0 s |
| — server startup | 5.4 s | 4.8 s |
| — readiness | 4.8 s | 4.0 s |
| — event subscription | 0.3 s | 0.2 s |
| — prompt submission | 1.4 s | 1.4 s |
| — observing completion | 3.4 s | 5.8 s |
| — evidence recovery | 1.6 s | 1.8 s |
| — server shutdown | 1.5 s | 1.4 s |
| Native API requests | 86 | 152 |

Coordination was about 22 s in both, so it weighs most on short tasks. The
largest part is getting a server ready (preparation, startup and readiness: 12 to
14 s), which a continued session pays again. Two runs are a baseline, not a
distribution.

## Instrumentation

| | Invocation 1 | Invocation 2 |
| --- | ---: | ---: |
| Events recorded | 131 | 268 |
| Model steps | 10 | 13 |
| Tool calls | 12 | 22 |
| Input tokens, uncached | 16,910 | 17,328 |
| Input tokens, cached | 50,304 | 126,976 |
| Output tokens | 2,304 | 3,201 |
| Reasoning tokens | 0 | 2,230 |
| Collection and reconciliation | complete, reconciled | complete, reconciled |

Every step was attributed to the expected agent and model variant. No step had
to be recovered from persisted state.

## Estimated expenditure

| | Estimate at peak rates |
| --- | ---: |
| Invocation 1 | $0.0083 |
| Invocation 2 | at least $0.0125 |
| **Both** | **at least $0.0208** |

- Both ran off-peak, when DeepSeek charges half the configured rates, so the
  actual charge should be nearer $0.0104.
- The Factory and runtime estimates agree exactly. They share the same token
  counts and prices, so that is a consistency check and not evidence of billing.
- The qualification call is outside invocation accounting and is not included.
- No comparison with DeepSeek's own usage or billing was made.

## Findings

1. **A continued session's cost is only a lower bound.** Usage outside model steps
   was `usage_outside_steps_unknown` for invocation 2, so its total is reported as
   partial.
2. **One flat price cannot express peak and off-peak rates.** The example uses
   peak rates and so overstates off-peak work.
3. **The paid-provider guard has no supported way through.** `deepseek` was listed
   in `FACTORY_OPENCODE_SIMULATED_PROVIDERS` for these processes only, with the
   administrator's approval. That mislabels a paid provider.
4. **The shipped baseline names models DeepSeek said it would discontinue** on
   2026-07-24 (`deepseek-chat`, `deepseek-reasoner`). Not tested.
5. **Five tests fail when a real DeepSeek key is in `.env`**, because they assume
   it is absent or that the fixture's key is in use. Each passes with it blanked.
6. **An unreachable Docker daemon was reported as an invalid Dev Container
   definition** by repository verification.

### Corrected afterwards (5.1.8b.1)

- **3:** `FACTORY_OPENCODE_AUTHORISED_PROVIDERS` authorises a real provider for
  `factory:opencode:invoke`, without calling it simulated.
- **4:** the exercised configuration is now the shipped baseline,
  `resources/opencode/opencode.json`, with the same fingerprint. The separate
  example is gone.
- **5:** the suite no longer sees a developer's engineering keys.
- **6:** Docker is asked directly before a definition is blamed.

Findings 1 and 2 remain. No model was called to make these corrections, so the new
authorisation setting has not been exercised with a real provider.

## Not demonstrated

- Native AMD64, or the intended Ubuntu VPS, in any respect.
- Any provider or model other than `deepseek-flash`.
- Long or large tasks, context compaction, nested or concurrent subagents.
- Interruption, provider errors, rate limits or recovery with a real provider.
- Publishing, by design.

## Reproducing

With Docker running, the repository registered, and the key in
`FACTORY_ENGINEERING_DEEPSEEK_API_KEY`:

1. `php artisan factory:repository:verify <repository> --enable`. This pushes and
   deletes a temporary branch.
2. Submit the request to `POST /api/factory-requests`.
3. Run `queue:work --once` for the qualification queue with
   `FACTORY_QUALIFICATION_PROVIDER=deepseek`,
   `FACTORY_QUALIFICATION_MODEL=deepseek-flash` and `DEEPSEEK_API_KEY` set, then
   for the execution queue.
4. Run `factory:opencode:install`, `configure` and `ready` for the request.
5. With `FACTORY_OPENCODE_AUTHORISED_PROVIDERS=deepseek` set, run `factory:opencode:invoke <request> --agent=factory-primary --file=<file>
   --deadline=600`, adding `--session=<id>` to continue.
6. Run `factory:opencode:metrics <invocation>`.

First instruction, in substance: delegate a lookup to `factory-explorer`, add
`isTerminal()` (true for Prepared, Denied and Failed), cover all seven cases in
`tests/Unit/Intake/FactoryRequestStatusTest.php`, and run only that test and
`pint --dirty`. Second: delegate a review to `factory-reviewer`, fix only genuine
defects, and run the test again.
