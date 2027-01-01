# Milestone 5.1.8b — live runtime acceptance

**Status: not accepted. No live engineering run has been performed.**

This records the preparation completed on 2027-01-01 and what remains. No model
call was made, no provider was contacted by the runtime, and expenditure is $0.

## Agreed scope

- Provider and model: DeepSeek, `deepseek-flash`, for the primary agent,
  subagents and the runtime's internal operations.
- Allowance: USD 5, confirmed by the administrator. Nothing enforces it; native
  estimates are not a spending cap.
- Platform: `linux/arm64` only. No AMD64 host is provisioned.
- Publishing stays disabled, and a failed experiment is not retried
  automatically.

## Preconditions

| Precondition | State |
| --- | --- |
| Migrations | Applied |
| Docker storage | 16.5 GB free after cleanup |
| Composer and npm advisories | None reported, after updating four Composer packages in the working tree |
| Pint | Passes |
| Test suite | Passes with no engineering key in the environment; see below |
| Provider credential | Present; not yet tested against DeepSeek |
| Experiment repository | `ironstarikov/factory` proposed; not registered or verified |

Five tests fail when a real `FACTORY_ENGINEERING_DEEPSEEK_API_KEY` is in `.env`,
because they assume it is absent or that the fixture's key is the one in use.
Each passes with the key blanked. This is a test isolation defect; no disclosure
of the real key was observed.

## Demonstrated

The configuration in `resources/opencode/examples/deepseek-flash.example.json`
was loaded by the pinned OpenCode 2.7.0 (`linux/arm64-musl`) in a disposable
container with no network and a synthetic key:

- The server answered within about 3 seconds, and the models resolved about 2
  seconds later.
- An unauthenticated request was answered 401.
- `deepseek-flash` resolved with the configured endpoint, prices and limits.
- The primary agent, explorer and title generation resolved to the
  `non-thinking` variant, and the reviewer to `high`.

The Factory's own validation accepts the document, with fingerprint
`22e3f2a2610963a670feb893bd9c571063a12580b323715bde0cc60a73fc3aa4`. The server
was started directly for this check, not through the Factory's lifecycle.

## Using the configuration

Select it with `FACTORY_OPENCODE_CONFIG`, giving the document's absolute path.
The shipped baseline is unchanged. It still names `deepseek-chat` and
`deepseek-reasoner`, which DeepSeek announced would be discontinued on
2026-07-24; whether they still answer was not tested.

Its prices are DeepSeek's published peak rates on 2027-01-01. Off-peak rates are
half of those, and one flat price cannot express both, so estimates for off-peak
work should read about twice the real charge.

## Not demonstrated

- Native AMD64, in any respect.
- Real provider authentication, sessions, prompts, tool use, subagents or
  continuation.
- Provider-reported usage, and how it compares with the Factory's estimate.
- Execution timings or Factory overhead under a real workload.

## Before the live run

1. Register and verify the experiment repository. Verification pushes a
   temporary branch to GitHub and deletes it.
2. Decide how a paid run is invoked: `factory:opencode:invoke` deliberately
   refuses any provider not declared simulated.
3. Qualify the request with DeepSeek rather than the default OpenAI provider.
