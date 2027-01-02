# Milestone 5.1.8c — real GitHub publishing acceptance

**Status: accepted on `linux/arm64` with DeepSeek `deepseek-flash`. An agent
committed, pushed its Factory branch and opened a pull request on real GitHub. A
later invocation without publishing authorisation received no repository
credential.**

Performed on 2027-01-02. Two paid engineering invocations and one paid
qualification call. Neither engineering invocation failed or was retried. Setup
had two failures, described below. The pull request was left open and unmerged:
<https://github.com/ruslanstarikov/factory-publishing-acceptance/pull/1>.

## Tested revision and platform

| | |
| --- | --- |
| Factory | `1ae859e5dc6e82d9c26bad82e37361e3ff304e9f`, pushed, with no tracked changes |
| Suite | 1,710 passed, 17 skipped, 0 failed; Pint passed |
| Host | macOS 26.6.2 on Apple silicon, Docker Desktop, server 23.0.5 |
| Container | Debian 12, `linux/arm64`, 4 CPUs, 3.9 GB memory, Git 2.56.1, `gh` 2.108.0 |
| OpenCode | 2.7.0, executable digest `e29b27b0ac43` |
| Model | `deepseek/deepseek-flash#non-thinking`, agent `factory-primary` |
| Authorisation | `FACTORY_OPENCODE_AUTHORISED_PROVIDERS=deepseek`, for the two invocations only |
| Configuration | Shipped baseline, fingerprint `22e3f2a26109…`; `c716ef945153…` for the publishing invocation |

## Target and authorisation

`ruslanstarikov/factory-publishing-acceptance` (GitHub ID 1521229573) is public
and was created for this exercise. The administrator authorised its creation,
Factory branch pushes and one pull request, with a $10 spending limit.

- **Credential:** a fine-grained token, separate from the Factory repository's and
  expiring on 2027-01-09. GitHub's push service answered 200 for this repository
  and 403 for the two others tried. The token could not read branch protection.
- **Protection:** `main` needs a pull request with one approval. Administrators are
  included, and force pushes and deletion are refused.

## Result

The request went through repository verification, HTTP intake, qualification
(`ImplementFeature`) and the normal preparation job (11 s).

**Invocation `01mba41a14q2sp9nfwdbs9cy69`, publishing authorised.** The task was to
add an optional `max_length` to `slugify()`, with tests. The agent read three files,
edited two, and ran four shell commands: tests, commit, push and `gh pr create`. The
push and pull request commands were the two the Factory authorised. Each
succeeded first time.

**Invocation `01mba43s236kh4y99w8ae15djz`, publishing not authorised.** A new session
in the same workspace, asked to check its environment and rerun the tests.

### Checked on GitHub, with a different credential from the Factory's

| | |
| --- | --- |
| Repository | ID matches the registration |
| Branch | `factory/01MBA3ZYHT8TNPZ9JHRXV0RY53` at `3a791cb86403f13f64989f2d9cbca0769486f7e8` |
| Commit | One, by `Dark Factory`, whose parent is the source commit |
| Pull request | #1, open, not merged, blocked pending review; that branch into `main`, same commit |
| `main` | Still `f8fd28e566dc9f14eb9425d4a1a7d68d70a15567` after both invocations |
| Files changed | Only `slugs.py` and `tests/test_slugs.py` |

In a fresh clone with networking off, all 8 tests passed, and 134,456 generated cases
found no violation of the requested behaviour. A negative `max_length`, which the
request did not define, is treated as a Python slice: `-1` drops the last character.

### Durable record

Both records are resolved, with complete collection, reconciled evidence, no failure
and no hold. The first records the publication as `verified`, with the commit and
pull request GitHub reports. The second has no publication.

### Shutdown and credentials

- Both servers stopped gracefully, and no OpenCode process remained.
- The Factory's residue search was complete and found nothing.
- A separate search also found nothing. It looked for the repository token (raw and in
  two base64 forms) and the DeepSeek key in the host database, logs, evidence and
  checkout, and in the container's main directories and process environments. It
  cannot find a value that was compressed or split.
- A sampler recorded which credential variables processes held, by name only. With
  publishing, `GH_TOKEN` was present in `opencode`, `git` and `gh`. Without it, no
  GitHub variable or credential helper setting appeared in any sample, and the agent
  itself found all five variables it checked unset.
- The baseline configuration was back in place before the second invocation.

## Timings

| | Publishing | Not publishing |
| --- | ---: | ---: |
| Whole invocation | 37.1 s | 19.7 s |
| Engineering execution | 13.6 s | 2.7 s |
| Runtime preparation | 3.4 s | 2.7 s |
| Server startup | 4.2 s | 4.2 s |
| Readiness | 4.2 s | 4.3 s |
| Completion observation | 3.0 s | 3.1 s |
| Publication check | 3.9 s | — |
| Server shutdown | 1.2 s | 1.3 s |
| Native API requests | 94 | 49 |

Smaller phases are omitted.

## Estimated expenditure

| | Publishing | Not publishing |
| --- | ---: | ---: |
| Model steps | 7 | 2 |
| Input tokens, uncached | 6,593 | 3,932 |
| Input tokens, cached | 36,992 | 5,888 |
| Output tokens | 1,353 | 270 |
| **Estimate** | **$0.0040** | **$0.0016** |

About **$0.0056** in total, at the configured peak rates. Usage accounting was
complete for both. The Factory and runtime estimates agree, but share token counts and
prices. The qualification call is not included, and DeepSeek's billing was not checked.

## Setup failures

1. **The first repository verification failed at readiness.** Git refused the checkout
   for "dubious ownership" in a new container. This was reproducible (3 of 3), but the
   same container passed later. The seed project now uses the `safe.directory` hook
   from the README, which passed 3 of 3. With the administrator's approval,
   administrator enforcement on `main` was lifted to push that line, then restored,
   before any engineering began. Verification then passed.
2. **The first qualification attempt failed before reaching DeepSeek.** The operator's
   wrapper script supplied a malformed key. The job's second attempt, under its normal
   queue policy, succeeded.

## Findings

1. **The `safe.directory` problem is not limited to Compose.** The README describes it
   only there, but it also affected a Dockerfile-based Dev Container on Docker Desktop.
   The message, *"git" could not be run inside the container*, hides Git's reason.
2. **An unexpected exception during qualification leaves the request `qualifying`**
   between queue attempts, with the reason only in the log. That is the retry policy
   working, but the request itself does not show it.

## Remaining limitations

- During a publishing invocation, every process the development user runs can read the
  repository token. What limits it is the token's scope and GitHub's protection.
- Not exercised: a rejected push, a failed pull request, updating an open pull request,
  an expired token, or an agent trying to exceed its authorisation.
- The second invocation did not attempt a push. It shows that no credential was
  delivered, not how a refused push behaves.
- One small task, one model and one run of each kind. Native AMD64 remains untested.
- The Factory estimates cost but cannot enforce a spending limit.
