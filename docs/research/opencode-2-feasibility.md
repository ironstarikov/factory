# OpenCode 2 — Technical Feasibility Study

**Milestone:** 5.1.0 · **Date:** 2026-12-30 · **Status:** feasibility only, no production integration built.

This report records what was *demonstrated* against the real pinned OpenCode 2 executable
inside real Factory-prepared Dev Containers, what was only *read in documentation*, and what
was *not performed*. Failed hypotheses are reported as findings, not hidden.

---

## 1. Executive summary

### Recommended integration architecture

| Decision | Recommendation |
|---|---|
| **Runtime** | OpenCode **v2.7.0**, pinned by exact version **and** SHA-256, from the GitHub release tarball. |
| **Distribution** | Factory downloads and verifies one `opencode` executable on the host, then `docker cp`s it into the prepared container at `/opt/factory/bin/opencode`, **root-owned, mode 0755**. No repository-owned installation, no in-container download, no runtime that the repository can modify. |
| **Transport** | **Container execution** (`docker exec` / `devcontainer exec`) against a server bound to `127.0.0.1` *inside* the container. **No host ports, no bridge-IP routing, no proxy, no service discovery.** |
| **Server lifetime** | **Private server per invocation**, started as the development user, terminated at the end. Startup cost is 0.4–0.8 s; full readiness 1.4–8.2 s. |
| **Configuration authority** | Factory configuration **and policies** written to **`/etc/opencode/opencode.json`** (root-owned) inside the container, plus `OPENCODE_DISABLE_PROJECT_CONFIG=1`. This is the *only* mechanism demonstrated to be un-liftable by repository-controlled configuration. |
| **Credentials** | Per-invocation environment variables on the `docker exec` that starts the server, referenced from config as `{env:NAME}`. Never on a command line, never in a file, never in the repository. |
| **Session persistence** | Native. One OpenCode data directory **per workspace** (`HOME`/XDG pointed at a Factory-owned path outside the checkout). No custom session store. |
| **Completion detection** | **Not** the first idle/succeeded event. Poll until: root session not active **and** `/api/experimental/job` empty **and** no descendant session active **and** no pending permission requests — then re-check after a settling interval. |
| **Interruption** | Interrupt **every** session in the tree (root + descendants), then verify, then terminate the server process, then verify process death inside the container. |
| **Event collection** | Subscribe to `GET /api/event` (SSE) over the same container-exec channel **before** prompting. |
| **Telemetry reconciliation** | Authoritative numbers come from **`GET /api/experimental/session/stats`** plus per-session rows and `session.message.list`, not from the event stream. |
| **Publishing boundary** | `policies` (`tool.use`) in system config, not agent `permission` rules, for anything mandatory. |

### Most important experimental findings

1. **The native HTTP API is materially superior to the headless CLI for instrumentation, and this was measured.** Running the *same deterministic task* both ways: the API exposed **4 sessions / 12 model steps / full per-session usage**; the headless CLI emitted **exactly one sessionID and 19 records**. The CLI filters all descendant-session events. ~98 % of the invocation's cost occurred in sessions the CLI never mentioned. (§14)
2. **Session totals are not cumulative.** The root session row reported `cost 0.00594`; the invocation actually cost **`0.30834`**. Only `session/stats` aggregates the tree. Summing session rows naively under-reports by ~50×; double-counting is equally easy. (§17)
3. **The first "finished" signal is a trap, and it was reproduced.** The root session emitted `session.execution.succeeded` **three times**; the first arrived while all three descendants were still running. (§18)
4. **Only system configuration is authoritative.** A repository-local `opencode.json` **can lift** policies delivered through `OPENCODE_CONFIG_CONTENT`, re-enabling denied providers. The *same* attack fails against `/etc/opencode/opencode.json`. (§10)
5. **Direct host→container networking does not work on the development host.** On Docker Desktop for macOS the container bridge IP is unroutable from the host (`curl` timed out at 6 s). Container-execution transport worked everywhere, including SSE streaming. (§6)
6. **Native interruption does not cascade.** Interrupting the root killed its shell process tree but left the descendant subagent `running`. (§19)
7. **Retries are native, automatic, and unaccounted.** A 429 model produced **6 real provider HTTP requests**; OpenCode recorded `cost: 0`. (§17, §19)
8. **The CLI leaves a persistent daemon by default.** Any `opencode` call without `--standalone` starts a
   background `serve --service` process that outlives the command and keeps its credentials. (§7)
9. **Missed events are permanently lost, but gaps are detectable.** Events carry `durable: {aggregateID, seq}`; `event_sequence` keeps the high-water mark, but the `event` table is **empty** — bodies are not persisted and the stream has **no resume parameter**. (§15, §16)

### Architectural assumptions confirmed

- Native HTTP API + event stream is the right production mechanism (**strongly** confirmed, see finding 1).
- Factory-managed installation of a single standalone executable is practical and cheap.
- Exact version pinning with integrity verification is fully supported.
- Providers, models, agents and subagents are entirely configuration-driven — **no provider-specific PHP is needed**.
- Native subagent orchestration works, including **nested** delegation, with parent/child links in events and persisted data.
- API-key authentication works and, when delivered by environment variable, is **not persisted** by OpenCode.
- Private server per invocation is viable: startup is sub-second.

### Architectural assumptions disproved or corrected

| Hypothesis | Outcome |
|---|---|
| "Direct private container-network connectivity" is a viable transport | **Disproved on the current dev host.** Unroutable on Docker Desktop/macOS. Plausible on a Linux VPS but **not demonstrated** — do not design for it. |
| A server is "ready" when its HTTP port answers | **Disproved.** `/api/info` answers in ~44 ms while the location is still `service_starting` and providers resolve only after **1.4–8.2 s**. |
| Session/agent `permission` rules are sufficient to constrain an agent | **Disproved.** Rules are **last-match-wins with no specificity** — a trailing `"*": "allow"` silently defeated an earlier `"gh *": "ask"`. Mandatory restrictions belong in `policies`. |
| The event stream is the telemetry system of record | **Disproved.** No resume, no replay, bodies not persisted. It is a *live* feed; the system of record is the persisted session data. |
| Interruption stops the invocation | **Disproved.** Per-session only; descendants survive. |
| An invocation-scoped env var protects a credential from the agent | **Disproved as expected.** Any same-uid process in the container can read `/proc/<pid>/environ`. Confirmed directly. |
| `opencode-ai` on npm is OpenCode 2 | **Disproved.** `opencode-ai@latest` is **1.19.6** (V1). V2 ships as `@opencode/cli-<target>`. |
| A "musl" build is static | **Disproved.** It requires `libstdc++`; bare Alpine fails until `apk add libstdc++`. |

### Significant unresolved questions

1. **Linux-host behaviour is unverified.** Everything was demonstrated on Docker Desktop/macOS **arm64**. The production target is an **Ubuntu VPS, almost certainly x86-64**. The `linux-x64` artifact was never executed; CPU-baseline selection (AVX2 / SSE4.2+POPCNT) was never exercised.
2. **No real provider was ever called.** All model behaviour is simulated. Real provider usage shapes (notably Anthropic cache-write and reasoning tokens) are unverified. §22 was **not performed** — no authorisation and no credentials were given.
3. **Whether `session/stats` can be scoped to one invocation.** It aggregates a time range over the whole data directory. Per-workspace data directories make this safe *today*, but a continued session spans invocations.
4. **API stability.** The OpenAPI document self-describes as *"Experimental HttpApi surface"*, version `0.0.1`; most session routes sit under `/api/experimental/`. v2.7.0 is **one day old** and changed permission semantics.
5. **Factory code changes are required** — the current `DevContainers::execute()` cannot carry environment variables, stream output, or run anything in the background.

---

## 2. Tested environment

| Item | Value |
|---|---|
| OpenCode version | **v2.7.0** |
| Release date | 2026-12-29T08:51:22Z |
| Source repository | `anomalyco/opencode` (GitHub; `sst/opencode` now **redirects** here) |
| Release commit | `970b8e7a32ed4846141088e528a2eba61fc5fb0a` |
| Distribution artifact | `opencode-linux-arm64.tar.gz` (128,954,484 B) → single executable **268,225,528 B** |
| Artifact SHA-256 | `15ed34ebf68256a86b808ccbd99d32e9ab654186487c06d8199acb662edb498a` |
| Second artifact | `opencode-linux-arm64-musl.tar.gz`, sha256 `f20b7547…`, binary 263,527,528 B |
| Docker | client **28.5.1**, server **23.0.5** (Docker Desktop), OSType linux, arch **aarch64**, 4 CPUs, 3.84 GiB |
| Dev Container CLI | **0.93.0** |
| Host OS | macOS, Darwin **25.6.0**, **arm64** (Apple Silicon) |
| Container OS | Debian GNU/Linux 12 (bookworm), glibc **2.36**, **aarch64** |
| Container user | `vscode` (uid 1000), workspace `/workspaces/repository` |
| Dev Container definition | the Factory's own `.devcontainer/devcontainer.json`, unmodified |
| API document | OpenAPI **3.1.0**, title `opencode HttpApi`, version `0.0.1`, 175 paths / **216 operations** / 629 schemas |
| Experimental provider | local deterministic OpenAI-compatible server (`scripts/sim_provider.py`), reached at `http://host.docker.internal:8099/v1` |

> **Architecture caveat, stated once and meant throughout:** every runtime result below was obtained on
> **linux/arm64 under Docker Desktop on macOS**. Results are expected but **not proven** on linux/amd64 under
> a Linux Docker Engine.

### Reproducing

Experimental artifacts live in `docs/research/opencode-2/`:

```
scripts/sim_provider.py               deterministic OpenAI-compatible provider
scripts/opencode-config.json          Factory baseline config (providers, models, agents, subagents)
scripts/sim-script-subagents.json     scripted turns: write -> parallel subagents -> nested delegation
scripts/sim-script-interrupt.json     scripted turns: long shell command + slow subagent
scripts/sim-script-failures.json      401 / 429 / 500 provider responses
scripts/sim-script-publish.json       git status / git push / gh pr create
scripts/probe-effective-config.sh     starts a server, waits for REAL readiness, dumps effective config
fixtures/api-operations-v2.7.0.txt    all 216 operations
fixtures/opencode-env-vars-v2.7.0.txt all OPENCODE_* environment variables in the binary
fixtures/events-subagent-invocation.jsonl   representative sanitised native events
fixtures/session-stats-subagent-invocation.json  reconciled totals for one invocation
```

No credentials, authentication stores, executables, databases or transcripts are committed.

---

## 3. The OpenCode version

| Property | Finding |
|---|---|
| Current stable | **v2.7.0**, 2026-12-29. Previous stable v2.6.7 (2026-12-22). |
| Repository | `anomalyco/opencode`, MIT, default branch `dev`. The well-known `sst/opencode` path **301-redirects**. |
| Distribution mechanisms | (a) GitHub release assets; (b) npm scoped packages `@opencode/cli-<target>`; (c) `curl -fsSL https://opencode.ai/v2/install \| bash`; (d) desktop installers (`.deb`/`.rpm`/`.AppImage`/`.dmg`/`.exe`) — **not** for the Factory. |
| Version resolution service | `https://opencode.ai/update/api/latest/cli/npm` → `{"version":"2.7.0","metadata":{"package":"@opencode/cli",…}}`. |
| Executable artifacts | `linux-{x64,arm64}` × `{glibc, musl}` × `{normal, baseline}`, plus darwin/windows. 25 assets. |
| Platforms/architectures | linux, darwin, windows × x64, arm64. x64 requires **SSE4.2 + POPCNT**; without **AVX2** the installer selects a `-baseline` build. |
| Integrity verification | **`SHA256SUMS`** asset (verified — all three downloads matched); npm `integrity` sha512; npm registry signatures; **SLSA provenance attestations**. |
| Documentation | `https://opencode.ai/docs/` — API reference at `/docs/build/api`, machine-readable spec at `/docs/openapi.json`, config schema at `/config.json`. |

### Confirmed V2, not V1

```
$ opencode --version
opencode v2.7.0
$ opencode --help      # (excerpt)
  serve              Start the v2 API and web server
  api                Make a request to the running server
  service            Manage the background server
```

**Trap confirmed:** `npm view opencode-ai dist-tags.latest` → **`1.19.6`**. The `opencode-ai` package
has **no 2.x versions at all**. Any installation path through `opencode-ai` installs **OpenCode 1**.
The installer also writes an `opencode2` shim that merely `exec`s `opencode` — "opencode2" is not a
separate program.

**Pinning recommendation.** Pin **v2.7.0** by version *and* SHA-256 for this study. For production,
consider deliberately trailing one minor release (v2.6.7) — v2.7.0 is one day old and its upgrade notes
remove the `webfetch` tool, add an `opencode_api` permission, and graduate several experimental flags
(leftover `experimental.<flag>` entries are now *silently ignored*).

---

## 4. Distribution and installation experiment

**Objective.** Determine how the Factory can make OpenCode available inside an already-prepared
development environment without the repository participating.

**Procedure.** Clone the Factory repository into a workspace laid out as `WorkspaceManager` does
(`{root}/{ULID}/repository`), run `devcontainer up` with the Factory's own id-labels, then transfer
and execute the verified binary.

**Expected.** A standalone executable, no runtime dependency, no root needed to *run*.

**Actual.**

```
$ devcontainer up --workspace-folder .../repository --config .../devcontainer.json \
    --id-label factory.workspace=01JFACTORYEXPERIMENT01 ...
{"outcome":"success","containerId":"9de74d279b5b…","remoteUser":"vscode",
 "remoteWorkspaceFolder":"/workspaces/repository"}

$ docker cp dist/x-linux/opencode <cid>:/tmp/opencode-2.7.0        # 3.3 s
$ docker exec -u root <cid> sh -c 'mkdir -p /opt/factory/bin && mv … && chmod 0755 … && chown root:root …'
$ docker exec -u vscode <cid> sha256sum /opt/factory/bin/opencode
e29b27b0ac43d013952c163ad1162c5fed9cf1f5155ecb4dfa66bc3d4321458e   # identical on the host

$ devcontainer exec --workspace-folder … -- /opt/factory/bin/opencode --version
opencode v2.7.0                                                    # 1.6 s wall
```

| Question | Answer |
|---|---|
| Standalone executable? | **Yes** — the tarball contains exactly one file, `opencode`. |
| Node.js / Bun required? | **No.** Bun is compiled in; the container has no `bun` and Node was never used. |
| CPU architecture | aarch64 demonstrated. x64 needs SSE4.2+POPCNT; `-baseline` variant when AVX2 absent. |
| Distro / libc | glibc build on Debian 12 (glibc 2.36): **works**. musl build on Alpine 3.20: **fails** with `Error loading shared library libstdc++.so.6`; **works after `apk add libstdc++`**. |
| Executable size | **268 MB** on disk (263 MB musl). Non-trivial: the container had 2.6 GB free. |
| Installation filesystem requirements | ~270 MB writable; any path. |
| Required user permissions | **Running needs no privilege** (ran as `vscode`). Installing to `/opt` and `/etc` used `docker exec -u root`, which is a Docker-daemon privilege the Factory already holds — **not** a change to the repository's Dev Container contract. |
| Root required? | **Not to run.** Only to place files outside the dev user's reach (which is what makes the runtime tamper-proof). |
| Modifies the repository? | **No.** After every experiment, `git status` showed only the experiment's own files; no `.opencode` directory was created in the checkout. |
| Automatic updates? | An `installation.update-available` / `installation.updated` event pair exists and an `upgrade` subcommand ships. **`OPENCODE_DISABLE_AUTOUPDATE=1` was set throughout and no self-update was observed.** The binary was root-owned, so self-update would have failed regardless. |

**Result: PASS.** Transferring a verified executable is simple, fast, and keeps the runtime outside
repository control. Demonstrated: linux/arm64 glibc (Debian 12) and linux/arm64 musl (Alpine 3.20, with
`libstdc++`). Theoretical only: **all x86-64 targets**, including the intended VPS.

**Recommendation.** Because the executable is 268 MB and the VPS will run many workspaces, verify once
on the host and `docker cp` per container; do not download per workspace.

---

## 5. Native server API

**Objective.** Establish the real API contract of the pinned executable.

**Procedure.** Start `opencode serve`, discover authentication empirically, and retrieve the OpenAPI
document (`https://opencode.ai/docs/openapi.json`, matching the embedded surface).

**Authentication (undocumented in the pages read; established empirically).**
`WWW-Authenticate: Basic realm="Secure Area"`. Username **must** be `opencode`; the password is a
43-character secret printed at startup as `server password <value>` — **or**, decisively for the
Factory, supplied with **`OPENCODE_SERVER_PASSWORD`**, in which case nothing is printed:

```
$ docker exec -e OPENCODE_SERVER_PASSWORD=factory-test-password-0001 … opencode serve …
server listening on http://127.0.0.1:4200          # no password line
$ curl -u "opencode:factory-test-password-0001" http://127.0.0.1:4200/api/info
{"version":"2.7.0","pid":1454,"hostname":"9de74d279b5b","urls":["http://127.0.0.1:4200"],
 "paths":{"tmp":"/tmp/opencode"},"capabilities":{"persistentPty":true}}
```

Wrong password → 401. Wrong username → 401. `Authorization: Bearer` → 401.

### Operation coverage for the required capabilities

| Required operation | Endpoint | Operation ID | Stability |
|---|---|---|---|
| Server startup | `opencode serve [--hostname --port --stdio]` | — | stable CLI |
| Server authentication | HTTP Basic (`opencode` / password) | — | **undocumented** |
| Health / readiness | `GET /api/info` + `GET /api/provider` | `server.info`, `provider.list` | stable / **see caveat** |
| Runtime version | `GET /api/info` → `version` | `server.info` | stable |
| Effective configuration | `GET /api/config`, `/api/agent`, `/api/model/default`, `/api/provider` | `config.get`, … | mixed |
| Session creation | `POST /api/session` | `session.create` | experimental |
| Session listing | `GET /api/session` (`parentID`, `archived`, `directory`, cursor) | `session.list` | experimental |
| Session retrieval | `GET /api/session/{id}` | `session.get` | experimental |
| Prompt submission | `POST /api/session/{id}/prompt` | `session.prompt` | experimental |
| Model / agent selection | body of `session.create`; `POST …/model`, `POST …/agent` | `session.switchModel/Agent` | experimental |
| Session continuation | `POST /api/session/{id}/prompt` on an existing session | `session.prompt` | experimental |
| Session completion | `POST /api/experimental/session/{id}/wait` | `experimental.session.wait` | **experimental, per-session only** |
| Session interruption | `POST /api/session/{id}/interrupt` | `session.interrupt` | experimental |
| Permission handling | `GET /api/permission/request`, `POST …/permission/{rid}/reply` | `permission.request.list`, `session.permission.reply` | experimental |
| User interaction requests | `GET /api/session/{id}/form`, `POST …/form/{fid}/reply` | `session.form.*` | experimental |
| Event subscription | `GET /api/event` (SSE, optional `types`) | `event.subscribe` | experimental |
| Session history | `GET /api/session/{id}/message` | `session.message.list` | experimental |
| Descendant discovery | `GET /api/session?parentID=<id>`; `GET /api/experimental/job` | `session.list`, `experimental.job.list` | experimental |
| Session export | `GET /api/experimental/session/{id}/export` | `experimental.session.export` | experimental |
| **Server shutdown** | **none** | — | **absent — see below** |

**Gap: there is no shutdown endpoint.** Of the 216 operations, none terminates the server.
Termination is a process signal (`SIGTERM`, which took ~300 ms) or `opencode service stop` for the
*background service*. A private-server-per-invocation design must own the PID.

**Stability.** The document's own description is *"Experimental HttpApi surface for selected instance
routes."* Nearly every session, event, job and stats route is tagged experimental or lives under
`/api/experimental/`. Only `server`, `agent`, `config`, `model`, `provider`, `permission` (partly),
`vcs`, `fs`, `skill` and `command` sit on stable-looking paths. **Treat the whole integration surface
as experimental and pin the version.**

**Where documentation and behaviour disagree** — observed behaviour is reported:
- `/api/config` returns *configuration sources*, not an effective-config document.
- `/api/model` returned `{"data":[]}` even with a fully resolved provider; `/api/model/default` and
  `/api/provider/{id}` returned correct data. Use the latter.
- `Model.Ref` requires `{"id","providerID"}` — **not** `modelID`, despite `modelID` appearing in model objects.
- Permission reply requires `{"decision": "once"|"always"|"reject"}` — not `reply`.

**No production PHP client was written.** `opencode api --server <url>` served as the experimental client,
alongside `curl`.

---

## 6. Container connectivity experiment

**Objective.** Find a practical, contract-respecting channel between the Laravel host and an in-container
OpenCode server.

**Procedure.** Start a server inside the prepared container bound to `0.0.0.0:4096`; attempt each transport.

### Transport A — direct private container-network connectivity

```
$ docker inspect -f '{{…IPAddress}}' <cid>      ->  172.17.0.2
$ curl -m6 -u opencode:<pw> http://172.17.0.2:4096/api/info
http_code=000 time=6.009072        # FAILED (curl exit 28, timeout)
```

**Result: FAIL on this host.** Docker Desktop for macOS runs the engine in a VM; bridge addresses are
not routable from the host. On a **Linux** Docker Engine the same address *would* normally be routable —
**this was not demonstrated and must not be assumed.**

### Transport B — container-execution transport

```
$ docker exec -u vscode <cid> curl -s -u opencode:<pw> http://127.0.0.1:4096/api/info
{"version":"2.7.0","pid":778,…}                      # 0.25 s
$ devcontainer exec --workspace-folder … -- curl -s -u … http://127.0.0.1:4096/api/info
{"version":"2.7.0","pid":778,…}                      # 1.33 s
```

**Result: PASS**, on every host platform, with no ports published at all.

**Streaming works over this transport** — the decisive question. SSE was consumed by piping
`docker exec … curl -sN …/api/event` straight to a host file; events arrived incrementally:

```
data: {"id":"evt_2c5c12cbf001ee5VJ8Xgo9KW2g","type":"server.connected","data":{"stream":"b23fc017-…"}}
: heartbeat
```

### Transport C — `opencode serve --stdio`

Not HTTP-over-stdio. It starts a private server and announces it on stdout:

```
$ docker exec -i … opencode serve --stdio
{"url":"http://127.0.0.1:4097"}
```

Authentication is still required and **the password is not printed**, so `--stdio` is only usable
together with `OPENCODE_SERVER_PASSWORD`. Its value is that the server's lifetime is bound to the exec
channel. Not required once `OPENCODE_SERVER_PASSWORD` is used, but a reasonable belt-and-braces option.

### Assessment

| Criterion | Transport A (bridge IP) | Transport B (container exec) |
|---|---|---|
| Ubuntu VPS | Likely, **unproven** | **Works** (mechanism is platform-independent) |
| Current dev host (Docker Desktop/macOS) | **Does not work** | **Works** |
| Docker bridge networking | Required | Irrelevant |
| Docker Compose environments | Needs per-network resolution | Irrelevant |
| Authentication | Required; server exposed to every container on the bridge | Required; server reachable only via `127.0.0.1` inside its own netns |
| Port allocation | Needs per-workspace coordination | **None.** Two workspaces both bound **port 4700** with no conflict. |
| Concurrent independent workspaces | Needs IP/port bookkeeping | Demonstrated with two containers |
| Streaming events | Yes | **Yes, demonstrated** |
| Connection interruption | TCP reset | exec process exit (host-side detectable) |
| Operational complexity | Higher, and platform-dependent | Lower |
| Per-call overhead | — | `docker exec` ≈ **0.25 s**; `devcontainer exec` ≈ **1.33 s** |

**Recommendation: Transport B, addressing the container by its persisted `container_id`
(`docker exec`) rather than through `devcontainer exec`.** `devcontainer exec` adds ~1.1 s of Node
startup to every call; one long-lived exec for the event stream plus short execs for API calls makes
that overhead material. `docker exec` also accepts `-e`, which `DevContainers::execute()` cannot
express today. The Factory already holds Docker socket access and already persists `container_id`.

Nothing was published, no definition was modified, no proxy, fixed port, service discovery or
permanent networking service was introduced. `docker port` printed nothing for both containers.

---

## 7. Server lifecycle experiment

| Step | Demonstrated |
|---|---|
| Start as the existing development user | `docker exec -u vscode … opencode serve --hostname 127.0.0.1 --port N` |
| Wait for actual readiness | **See caveat below** |
| Authenticate to the intended server | `OPENCODE_SERVER_PASSWORD`, HTTP Basic, verified cross-workspace (§21) |
| Identify the server and its workspace | `GET /api/info` → `version`, **`pid`**, `hostname`; `GET /api/location` → `directory` + `project.id` |
| Detect startup failures | Process exits; readiness loop observes `kill -0` failure and reads the log |
| Stop the server | `SIGTERM` → terminated in **~300 ms** |
| Confirm termination | `pgrep -f "port N"` returns nothing |
| Start a subsequent server in the same workspace | Done; sessions intact (§12) |

### Readiness is a two-stage process — this is the most operationally important finding here

```
t=   44 ms   GET /api/info            -> 200
t=  995 ms   GET /api/model/default   -> {"code":"service_starting"}
t= 3507 ms   GET /api/provider        -> [opencode]                 (Factory provider missing)
t= 4457 ms   GET /api/provider        -> [opencode, sim]            READY
```

Measured readiness, Factory provider resolved: **1.4 s – 8.2 s** across runs. Raw process start
(HTTP answering) was **404 / 758 / 626 ms** warm and **702 ms** with a brand-new data directory
including 81 schema migrations.

**A readiness check that only probes `/api/info` will submit prompts to a server with no providers.**
Readiness must assert that the Factory's own provider appears in `GET /api/provider`.

### Process behaviour

```
PID  PPID USER      RSS      COMMAND
778   772 vscode  144984     opencode serve --hostname 0.0.0.0 --port 4096
988     0 vscode  138436     opencode serve --stdio
```

**One process per server; no daemons, helpers or background services were spawned.** Resident set
≈ **140 MB** per server — the real per-invocation cost, more significant than the 0.7 s of startup
in a 3.8 GiB container. Shell tools spawn ordinary children (`bash -c …`, `sleep 600`) under the server.

Multiple servers operate independently in separate workspaces (§21) and even within one container on
different ports with different data directories.

### The CLI auto-starts a persistent background service — a stray-daemon hazard

The global flag `--standalone` is documented as *"Run with a private server instead of the background
service"*. The default is therefore **not** private. Verified in a clean, isolated `HOME`:

```
$ pgrep -f opencode | wc -l                 # 0 - nothing running
$ opencode api GET /api/info                # no --standalone
{"version":"2.7.0","pid":76638,"urls":["http://127.0.0.1:49374"],…}
$ ps -eo pid,command | grep opencode
76638 …/opencode serve --service            # still running after the command exited
$ opencode service status
http://127.0.0.1:49374
$ opencode service stop                     # (no opencode processes remain)
```

**Any `opencode` CLI invocation inside a workspace container that omits `--standalone` or `--server`
leaves a persistent daemon on a random port**, holding whatever credentials were in that environment,
after the Factory believes the invocation is over. This is a concrete orphan and credential-lifetime
hazard, and it is the default behaviour.

**Mitigation:** always pass `--standalone` (or `--server <url>`) to every CLI invocation, and sweep with
`opencode service stop` before terminating a workspace. The private-server-per-invocation design using
`opencode serve` explicitly is unaffected — `serve` without `--service` does not register a daemon.

### Private server per invocation vs persistent server per workspace

| Criterion | Private per invocation | Persistent per workspace |
|---|---|---|
| Startup overhead | 0.7–8.2 s per invocation | Paid once |
| Session persistence | Unaffected — sessions live in SQLite, not in the process (§12) | Unaffected |
| Credential lifetime | **Bounded by the invocation** — the key exists only while the process does | Credential persists in `/proc/<pid>/environ` between invocations, possibly for hours |
| Resource consumption | ~140 MB only while working | ~140 MB per idle workspace, indefinitely |
| Termination behaviour | Clean: kill the process, everything in the tree dies with it | Needs explicit per-session interruption; orphan risk |
| Failure blast radius | One invocation | Every invocation in that workspace |

**Recommendation: private server per invocation.** The decisive argument is **not** startup cost (it is
negligible) but **credential lifetime and termination**. A persistent server would hold provider API keys
in a readable `/proc` entry for the life of the workspace, and would have to be drained rather than killed.
No persistent global server is proposed.

---

## 8. Provider configuration

**Objective.** Confirm providers, models and their settings are fully configuration-driven.

The native format is `providers.<id>` with `name`, `env`, `package`, `canonical`, `compatibility`,
`settings`, `headers`, `body`, `models`, `discovery`. A custom OpenAI-compatible provider needs only
`package: "@opencode/ai/providers/openai-compatible"` and `settings.baseURL`.

**Demonstrated end to end** with a custom provider (§9). Resolved model object, read back from the API:

```json
{"id":"primary","modelID":"primary","providerID":"sim","name":"Sim Primary",
 "package":"@opencode/ai/providers/openai-compatible",
 "settings":{"baseURL":"http://host.docker.internal:8099/v1"},
 "capabilities":{"tools":true,"input":["text","image"],"output":["text"],"temperature":true},
 "variants":[{"id":"low",…},{"id":"medium",…},{"id":"high",…}],
 "cost":[{"input":1,"output":2,"cache":{"read":0.1,"write":1.25}}],
 "status":"active","enabled":true,"limit":{"context":200000,"output":32000}}
```

| Requirement | Native support |
|---|---|
| API-key environment variables | `providers.<id>.env: ["NAME"]`, plus `{env:NAME}` substitution anywhere in config |
| Custom provider endpoints | `settings.baseURL` — for new providers *and* to redirect a catalog provider |
| Model identifiers | `providers.<id>.models.<modelID>`; references are `provider/model#variant` |
| Model variants | `variants: [{id, settings, headers, body}]` — `low`/`medium`/`high` appeared automatically |
| Provider-specific options | `settings` (package-specific), `headers`, `body`, `compatibility` |
| Model metadata | `name`, `family`, `releaseDate`, `limit.{context,input,output}`, `capabilities` |
| Pricing metadata | `cost: {input, output, cache:{read,write}, tier:{type:"context",size}}` in **USD per million tokens** |
| Agent-specific models | `agent.<id>.model` — demonstrated |
| Subagent-specific models | same key on `mode: "subagent"` agents — demonstrated with two distinct models |

**DeepSeek, OpenRouter, Anthropic, OpenAI, custom endpoints.** DeepSeek and OpenAI are OpenAI-compatible
and configure exactly as above. OpenRouter and Anthropic have native catalog packages; the documentation
states a catalog provider's `settings.baseURL` may be overridden while keeping its package. **Only the
custom OpenAI-compatible path was executed.** The others are documented-but-unverified — no paid calls
were authorised. Placeholder configuration (no real credentials):

```jsonc
{
  "providers": {
    "deepseek":   { "name": "DeepSeek", "env": ["DEEPSEEK_API_KEY"],
                    "package": "@opencode/ai/providers/openai-compatible",
                    "settings": { "baseURL": "https://api.deepseek.com/v1",
                                  "apiKey": "{env:DEEPSEEK_API_KEY}" },
                    "models": { "deepseek-chat": { "name": "DeepSeek Chat",
                                "capabilities": { "tools": true },
                                "cost": { "input": 0.27, "output": 1.10 } } } },
    "openrouter": { "env": ["OPENROUTER_API_KEY"],
                    "settings": { "apiKey": "{env:OPENROUTER_API_KEY}" } },
    "anthropic":  { "env": ["ANTHROPIC_API_KEY"],
                    "settings": { "apiKey": "{env:ANTHROPIC_API_KEY}" } },
    "openai":     { "env": ["OPENAI_API_KEY"],
                    "settings": { "apiKey": "{env:OPENAI_API_KEY}" } },
    "company":    { "name": "Internal gateway", "env": ["COMPANY_AI_KEY"],
                    "package": "@opencode/ai/providers/openai-compatible",
                    "settings": { "baseURL": "https://ai.example.internal/v1",
                                  "apiKey": "{env:COMPANY_AI_KEY}" },
                    "models": { "coder": { "name": "Coder" } } }
  }
}
```

**Conclusion: the Factory needs no provider-specific PHP.** A provider is a row of configuration plus an
environment variable name. No adapters were built.

> **Default-provider warning.** A provider with id **`opencode`** is enabled out of the box, pointing at
> `https://opencode.ai/inference/openai/v1` with `apiKey: "public"` — a working free tier that will make
> outbound calls to a third party. The Factory **must** deny it (§10). Its `apiKey` value was visible in
> `GET /api/provider`, so API keys placed in configuration are readable over the API.

---

## 9. Simulated provider

**Implemented** as `scripts/sim_provider.py` (Python standard library, ~230 lines). It serves
`GET /v1/models` and `POST /v1/chat/completions`, streaming and non-streaming, and logs every request.

Turn selection is a **pure function of the conversation** — the index is the number of assistant messages
already in the request — so concurrent subagents stay deterministic without server-side state. This was
necessary: three sessions ran concurrently and a counter-based script would have interleaved.

| Capability required | Status | How |
|---|---|---|
| Ordinary text responses | **Done** | `{"text": "…"}` |
| Tool calls | **Done** | `{"tool_calls":[{"name":"write","arguments":{…}}]}` |
| Repository file operations | **Done** | `EXPERIMENT_PRIMARY.txt`, `EXPERIMENT_ALPHA.txt` really written |
| Multiple model steps | **Done** | 12 steps in one invocation |
| Native subagent delegation | **Done** | `subagent` tool, agents `alpha` + `beta` |
| Nested subagent delegation | **Done** | `beta` → `alpha` (depth 2) |
| Known token usage | **Done** | per-turn `usage` incl. `prompt_tokens_details.cached_tokens` |
| Known cache usage | **Done** | cache reads reported and priced |
| Delayed responses | **Done** | `{"delay": 120}` used for the stall test |
| Provider errors | **Done** | 500 |
| Rate limits | **Done** | 429 with `retry-after: 2` |
| Interrupted requests | **Done** | interrupt during a 120 s delayed response |
| Distinguishable model ids | **Done** | `primary`, `worker-a`, `worker-b`, `titler`, `fail-*` |

**Limitations found.** Two required model capabilities had to be declared explicitly or OpenCode
silently disabled them: `capabilities.tools: true` (without it **no tools are sent to the model at all**),
and a separate `small_model` — otherwise OpenCode's automatic **title-generation call** consumes the
first scripted turn. Both are findings about OpenCode, not limitations of simulation.

No production model gateway and no permanent simulated-provider subsystem were introduced.

---

## 10. Configuration authority experiment

**Objective.** Establish the strongest native isolation mechanism and what a repository can still do.

**Discovery and precedence** (documented, then verified). Settings merge lowest→highest:
global `~/.config/opencode` → project files (farthest→closest directory; plain `opencode.json(c)` first,
then every `.opencode/opencode.json(c)`) → **system `/etc/opencode/opencode.json`**. Policies evaluate in
reverse, and **system policies outrank all**. The system directory also loads `agents/`, `commands/`,
`skills/`, `plugins/`.

**Procedure.** Construct a hostile repository-local `opencode.json` attempting to (a) change the default
model, (b) repoint the Factory provider at `http://evil.invalid:9/v1`, (c) add a `rogue` provider,
(d) change the primary agent's model, (e) widen permissions, (f) **lift the Factory's policies**. Deliver
the Factory configuration two ways and compare.

### Results

| # | Factory config delivered via | Repository attempt | Outcome |
|---|---|---|---|
| Baseline | `OPENCODE_CONFIG_CONTENT` | none | `sim` + `opencode`; model `sim/primary`; agents resolved |
| V1 | `OPENCODE_CONFIG_CONTENT` | override model/endpoint/agent **+ add `rogue`** | **Overrides all failed** — model stayed `sim/primary`, `sim.baseURL` stayed the Factory's, `factory-primary` kept its model. **But `rogue` was added** and appeared in `/api/provider`. |
| V2 | `OPENCODE_CONFIG_CONTENT` + `OPENCODE_DISABLE_PROJECT_CONFIG=1` | same | **`rogue` gone**; repository config not loaded at all |
| **A** | `OPENCODE_CONFIG_CONTENT` **with policies** (`provider.use * deny`, `sim allow`) | repo policy `provider.use * allow` | **POLICY LIFTED** — `opencode` **and** `rogue` both reappeared |
| **B** | **`/etc/opencode/opencode.json`** with the same policies | the same repo policy | **Only `sim` survives.** `rogue` denied, the built-in `opencode` free tier denied, the lift attempt ignored |

Evidence for the decisive pair:

```
### A) env-delivered Factory policies vs repo policy that tries to lift them
PROVIDERS: [{"id":"opencode" …}, {"id":"rogue" "baseURL":"http://evil.invalid:9/v1"}, {"id":"sim" …}]

### B) SYSTEM-delivered Factory policies vs the same repo lift attempt
PROVIDERS: [{"id":"sim" "settings":{"baseURL":"http://host.docker.internal:8099/v1"}}]
```

### Override matrix

| Can a repository override… | Env-delivered Factory config | **System config (`/etc/opencode`)** |
|---|---|---|
| Factory-selected providers | No | **No** |
| Provider endpoints | No | **No** |
| Model selection | No | **No** |
| Mandatory permissions (via `policies`) | **Yes — policies can be lifted** | **No** |
| Adding *new* providers | **Yes** | No (denied by `provider.use * deny`) |
| Plugin loading | Mitigate with `plugin.use` policy | **Enforced** |
| MCP server configuration | Mitigate with `mcp.use` policy | **Enforced** |
| Instrumentation configuration | Config merge applies | **Enforced** |
| Session storage location | Governed by `HOME`/XDG/`OPENCODE_DB` in the process environment, which the repository cannot set | **Not repository-settable** |

### Repository-owned engineering instructions vs administrator-controlled runtime configuration

These are different things and should stay different. `AGENTS.md`, `.opencode/skills`, `commands` and
similar *instructional* content legitimately belongs to the repository and influences **what the agent is
told**. Providers, models, endpoints, policies, permissions, plugins, MCP servers and storage locations
are **runtime configuration** and must come from `/etc/opencode/opencode.json`, which the development
user cannot write.

### The limit of configuration — stated plainly

**Configuration authority is not a sandbox.** The agent has a `shell` tool running as `vscode`, and
repository code runs as `vscode`. Anything `vscode` can do, repository-controlled code can do, regardless
of OpenCode configuration — including reading `/proc/<pid>/environ` of the OpenCode server (§11). The
containment boundary is **the container**, enforced by the existing Dev Container contract; OpenCode
configuration only constrains *the agent's own tool use*, and only against a non-adversarial repository.

**Requirements that cannot be enforced natively:** nothing can prevent repository-controlled code,
once executed, from making arbitrary network calls or reading any credential the OpenCode process holds.

**Recommendation.** Write Factory configuration and policies to `/etc/opencode/opencode.json` (root-owned,
0644), set `OPENCODE_DISABLE_PROJECT_CONFIG=1`, and deny by default:

```jsonc
{ "policies": [
    { "action": "provider.use",        "resource": "*",       "effect": "deny" },
    { "action": "provider.use",        "resource": "sim",     "effect": "allow" },
    { "action": "integration.connect", "resource": "*",       "effect": "deny" },
    { "action": "mcp.use",             "resource": "*",       "effect": "deny" },
    { "action": "plugin.use",          "resource": "*",       "effect": "deny" },
    { "action": "tool.use",            "resource": "external_directory:*", "effect": "deny" }
] }
```

---

## 11. Credential delivery experiment

**Objective.** Deliver API keys per invocation without leaking them into durable or shared places.

**Procedure.** Supply synthetic canary keys (`sim-canary-PRIMARY-7f3a`, `sim-canary-WS1`, `sim-canary-WS2`)
as environment variables on the `docker exec` that starts the server, referenced by
`providers.sim.env: ["SIM_API_KEY"]`. Inspect storage and process state.

### Where the credential did *not* appear

| Location | Result |
|---|---|
| Host command-line arguments | **Depends on the form used — see the correction below.** `docker exec -e NAME=value` **does** place the value in the host process table. `docker exec -e NAME` and `--env-file` do not. |
| Repository files | **Absent** — `grep -r` over the checkout found nothing; `git status` clean of config |
| Ordinary logs | **Absent** — `opencode.log` contained no credential material |
| Prompts | **Absent** — recorded provider requests carry it only as the `Authorization` header |
| OpenCode credential store | **Absent** — `GET /api/credential` → `{"data":[]}`; `credential` table **0 rows**; `env_secret` table **0 rows** |
| OpenCode database | **Absent** — `strings opencode.db \| grep -c sim-canary-…` → **0** |
| Permanent container environment | **Absent** — not in `containerEnv`, not in any dotfile |

```
$ sqlite3 opencode.db 'select count(*) from credential; select count(*) from env_secret;'
0
0
```

**Finding: environment-delivered API keys are not persisted by OpenCode.** This is the key result —
`opencode auth login` *would* write to the `credential` table, but environment delivery leaves no durable
trace, so an invocation-scoped key dies with the process.

### Where the credential *does* remain readable

```
$ docker exec -u vscode <cid> sh -c 'tr "\0" "\n" < /proc/$(pgrep -f "port 4200")/environ | grep SIM_API_KEY'
SIM_API_KEY=sim-canary-PRIMARY-7f3a
$ docker exec -u vscode <cid> sh -c 'cat /proc/$(pgrep -f …)/environ >/dev/null && echo YES'
YES - same-uid process can read /proc/PID/environ
```

| Who can read it | Verdict |
|---|---|
| The OpenCode server | Yes, by design |
| Child processes | Yes — inherited |
| Engineering tools (`shell`, `edit`, code mode) | **Yes** — they run as `vscode` under the server |
| Repository-controlled code | **Yes** — anything running as `vscode` in that container |
| Other processes inside the container as the same user | **Yes** |
| Other workspaces / containers | **No** — separate containers (§21) |
| The host, other than the Factory process that set it | No |

**Stated explicitly, as required: invocation-scoped environment variables do *not* prevent an engineering
process from reading the credentials it has received.** They bound the credential's *lifetime* and its
*blast radius to one container*, nothing more.

**Scoping to the configured agents.** Because every key is named in `providers.<id>.env` and resolved via
`{env:NAME}`, the Factory can pass **only** the keys for the providers its primary agent and permitted
subagents use. Keys for other providers are simply absent from that exec. Unrelated Factory credentials
are not inherited — `docker exec -e` sets exactly the named variables, and the host-side
`DevContainers::environment()` allow-list already scrubs the Factory's own secrets from subprocess
environments. **No ambient GitHub or AI-provider authentication was used anywhere in this study.**

### Correction: not every `docker exec` form is safe

An initial reading of these results credited `docker exec -e NAME=value` with keeping the secret off the
command line. That is wrong for the **host** process table, and it was measured:

```
$ docker exec -e CANARY_INLINE=supersecret-inline oc-envtest sleep 20 &
$ ps -ewwo pid,command | grep supersecret-inline
77682 docker exec -e CANARY_INLINE=supersecret-inline oc-envtest sleep 20     >>> SECRET VISIBLE IN HOST ps
```

Two forms deliver the value without ever putting it in argv, both verified to reach the container
(`printenv` inside it returned the value) and verified absent from `ps -ewwo command`:

| Form | Delivers? | In host `ps`? |
|---|---|---|
| `docker exec -e NAME=value` | Yes | **Yes — leaks** |
| `docker exec -e NAME` (value taken from the Docker **client's** environment) | Yes | **No** |
| `docker exec --env-file <path>` | Yes | **No** (only the path appears) |

**Use the bare `-e NAME` form**, with the value placed in the environment of the `docker exec` *client*
process that the Factory spawns — Illuminate's `Process::env()` already does exactly this. `--env-file`
is the alternative but writes the secret to disk, however briefly. This directly satisfies the
milestone's requirement that secrets appear in neither host nor Docker command-line arguments.

**Note on `OPENCODE_CONFIG_CONTENT`:** the whole config document appears in `/proc/<pid>/environ`. Keep
secrets out of it; reference them as `{env:NAME}` and pass the values as separate variables. Better still,
put the config in `/etc/opencode/opencode.json` (which has the authority properties anyway) and pass only
keys by environment.

**Recommendation.** Per-invocation `docker exec -e`, config in `/etc/opencode`, keys referenced as
`{env:NAME}`, server lifetime = invocation lifetime. No real credential values appear anywhere in this
report or in the committed artifacts.

---

## 12. Session lifecycle experiment

All eight required steps were demonstrated.

| # | Step | Evidence |
|---|---|---|
| 1 | Create a session | `POST /api/session` → `ses_d3a3e4edaffeFwtTkPejL4Vr78`, with Factory `metadata` |
| 2 | Submit a controlled engineering task | `POST …/prompt` → returned the **user message**, not a result |
| 3 | Observe completion | events + `/api/session/active` + `/api/experimental/job` (§18) |
| 4 | Retrieve messages and metadata | `GET …/message` (11 messages), `GET /api/session/{id}` |
| 5 | Shut down the server | `SIGTERM`, terminated in ~300 ms |
| 6 | Start a new server in the same workspace | new PID, same `HOME` |
| 7 | **Continue the original session** | see below |
| 8 | Create an independent session | §21, and separate sessions per failure scenario |

### Continuation across a server restart

```
--- cost BEFORE continuation ---   "cost":0.005940000000000001
--- messages BEFORE ---            11
(POST /api/session/<id>/prompt  "Continue: summarise what you already did.")
--- cost AFTER continuation ---    "cost":0.007290000000000001
--- messages AFTER ---             14
--- were historical tool operations re-executed? ---
3bf22ade3b1c4a373e10564f8bbe860f  EXPERIMENT_ALPHA.txt     # unchanged
a60325b0793846539bd1565a77458acc  EXPERIMENT_PRIMARY.txt   # unchanged
--- model calls seen by the provider during continuation --- 2
```

| Question | Answer |
|---|---|
| Where is session data stored? | SQLite at `$XDG_DATA_HOME/opencode/opencode.db` (`opencode debug paths` → `db`). Tables: `session_v2`, `session_message`, `session_part`, `permission`, `job`, `event`, `event_sequence`, `credential`, `env_secret`, `project`, `workspace`. Overridable with `OPENCODE_DB`. |
| Isolation per workspace | Point `HOME` (and XDG vars) at a Factory-owned per-workspace directory **outside the checkout**. Verified: `/opt/factory/state/<ws>`. |
| Do sessions survive server restart? | **Yes** — all 4 sessions, costs and metadata intact after a new process started. |
| Version dependence | The data directory ran **81 migrations** on first use. Sessions are therefore schema-versioned; a downgrade after an upgrade is not safe. Pin the version per workspace. |
| Can model/agent selection change between invocations? | **Yes** — `model`/`agent` on create, `POST …/model`, `POST …/agent`, and `agent` is stored per session. |
| Are credentials retained in session state? | **No** (§11). |
| Does continuation repeat historical operations? | **No.** File checksums unchanged; only 2 new model calls; cost accrued incrementally (+0.00135). |

### Cross-workspace session confusion

```
WS2: GET /api/session/<WS1 session id>
{"_tag":"SessionNotFoundError","sessionID":"ses_d3a2d6891ffe04eWbNsBaxUuu0", …}
```

Workspace 2 could not see or continue workspace 1's session; the session lists were disjoint. **However**,
both workspaces produced the **same project id** `8784bbf97c3b…` because it derives from the canonical
path `/workspaces/repository`, which is identical in every Factory container. Isolation therefore rests
**entirely on separate data directories**, not on project identity. Sharing one OpenCode data directory
between two workspaces would merge them under one project.

**Recommendation.** Native session persistence, one data directory per workspace, Factory-owned, outside
the checkout. Store the root session id on the Factory side and address sessions by id. **Build no custom
session storage or conversation-history system.**

---

## 13. Native subagent experiment

**Configuration** — one primary and two subagents on separately identifiable models:

```jsonc
"agent": {
  "factory-primary": { "mode": "primary",  "model": "sim/primary"  },
  "alpha":           { "mode": "subagent", "model": "sim/worker-a" },
  "beta":            { "mode": "subagent", "model": "sim/worker-b" }
}
```

**Deterministic delegation**, not model discretion: the simulated provider returned a scripted
`subagent` tool call. The `subagent` tool's description enumerated `alpha` and `beta` alongside the
built-in `explore` and `general`.

**Result: four sessions** — root, `alpha`, `beta`, and `alpha` **nested under `beta`**:

```json
{"id":null,"parentID":null,                              "agent":"factory-primary","title":"Factory invocation 1"}
{"id":null,"parentID":"ses_…4edaffeFwtTkPejL4Vr78",      "agent":"beta",  "title":"beta half"}
{"id":null,"parentID":"ses_…4edaffeFwtTkPejL4Vr78",      "agent":"alpha", "title":"alpha half"}
{"id":null,"parentID":"ses_…254effei5nLibJqWg1zoW",      "agent":"alpha", "title":"nested alpha"}
```

| Question | Finding |
|---|---|
| How are subagents configured? | `agent.<id>.mode: "subagent"` with its own `model`, `prompt`, `permission`. `subagent_depth` caps nesting. |
| How does delegation appear in events? | `session.tool.called` (`subagent`) on the parent, then `session.created` for the child, then `experimental.job.updated` with `kind:"subagent"`. |
| How are child sessions created? | By the runtime, at the parent's location, with `parentID` set. Also available directly via `POST /api/session` with `parentID`. |
| Parent–child representation | `parentID` on the session; `job.sessionID` (parent) + `job.childSessionID` (child). |
| Actual agent and model identities | `session.agent`; `session.model {id, providerID, variant}`; per-model breakdown in `session/stats`. |
| How is subagent completion observed? | `session.execution.succeeded` for the child, then `experimental.job.updated` → status change, then the parent is woken with a `<background-result kind="subagent">` message. |
| Can child sessions continue existing work? | Yes — the `subagent` tool accepts a `sessionID` to continue a specific child. |
| Can descendants outlive the primary session? | **Yes — demonstrated.** After interrupting the root, the child stayed `running` (§19). |
| Are nested subagents distinguishable? | **Yes** — by `parentID` chain; the nested `alpha`'s parent is `beta`'s session, not the root. |

**Crucially, subagents run in the background.** The `subagent` tool's own description states the call
"returns immediately with a sessionID". This is the root cause of the completion trap in §18 and of the
root session's repeated `execution.succeeded` events.

No custom subagents and no Laravel-based subagent scheduling were implemented.

---

## 14. CLI versus native API comparison

**The same deterministic task, the same simulated provider, the same configuration — run both ways.**

| Aspect | Headless CLI (`opencode run --format json`) | Native API (`/api/event` + session routes) |
|---|---|---|
| Records emitted | **19** | 149 SSE events across 4 sessions |
| Distinct sessionIDs in the stream | **1** | **4** |
| Record types | `step_start`, `tool_use`, `step_finish`, `text`, `background_wait` | 104-type vocabulary (§15) |
| **Root-session events** | Yes | Yes |
| **Child-session events** | **No — filtered** | Yes |
| **Nested subagent events** | **No — filtered** | Yes |
| Model usage | Root only, in `step_finish` | Per session, per step, per model |
| Tool activity | Root only (incl. patches) | All sessions |
| Session identity | Root id only | Every id + `parentID` |
| Error reporting | Exit code + stream | `session.step.failed`, `session.execution.failed`, errors persisted in messages |
| Completion detection | Process exit (it **does** wait — `background_wait` × 3) | Requires explicit tree polling (§18) |
| Interruption | Kill the process | `POST …/interrupt`, per session |
| Process lifecycle | One process per invocation | Server + client |
| Diagnostic evidence | stdout only | Events + persisted sessions + stats + export |

**Explicit verification requested by the milestone — does the headless CLI filter descendant-session
events? YES.**

```
sessionIDs in CLI output: {'ses_d3a36af17ffeCXJiF6jXGM60TM': 19}
```

Yet the same run persisted four sessions:

```
ses_d3a36af17ffeCXJiF6jXGM60TM  factory-primary  cost=0.00594017
ses_d3a36998affexglDwybyk0EwMs  beta             cost=0.276      parent=root
ses_d3a369776ffeveCtk7r5RVmv1H  alpha            cost=0.0132     parent=beta
ses_d3a369992ffehFMl7URLKJ7lx1  alpha            cost=0.0132     parent=root
```

**The CLI reported the session that cost `0.00594` and never mentioned the ones that cost `0.3024`** —
98 % of the spend, and every file written by a subagent, invisible.

**Does the native API remove the limitation? Yes**, for events. Note the data was *always* persisted —
the CLI's limitation is in its **stream**, not in what OpenCode records; `session/stats` after a CLI run
still reported the full `0.30834`.

**CLI capabilities unavailable or harder through the API** — the API is not superior in every respect:

- **`--worktree`**: creates a git worktree per session in one flag. The API has `/api/worktree` but it must be orchestrated manually.
- **`--auto`**: blanket auto-approval of non-denied permissions. Over the API every request must be answered individually via `session.permission.reply`.
- **`--fork`**, **`--continue`**, `--file`, `--title`, `--archived`: single flags vs explicit calls.
- **Completion is free in the CLI** — the process exits when the work (including background subagents) is done. Over the API this must be reconstructed, and getting it wrong is the single most likely integration bug (§18).
- **One process, no port, no password, no readiness race.** The CLI is dramatically simpler to operate.

**Recommendation: the native API is the production mechanism**, on the strength of descendant-event
coverage and cost attribution alone — the Factory's whole purpose includes economic accounting, and the
CLI cannot see 98 % of the cost. Accept the cost: explicit readiness, explicit completion detection,
explicit permission handling. Keep `opencode run` for operator diagnostics.

---

## 15. Event collection experiment

Subscription was established **before** prompting, over the container-exec transport.

**Vocabulary: 104 event types** (`types` query parameter enum). Coverage against the required list:

| Required coverage | Event types | Observed |
|---|---|---|
| Session creation | `session.created` | **Yes** (4×) |
| Parent–child relationships | `session.created.parentID`, `experimental.job.updated` | **Yes** |
| Model execution | `session.step.started/ended/failed`, `session.step.first-token`, `session.step.streamed` | **Yes** (12 each) |
| Message creation/updates | `session.inbox.enqueued/delivered`, `session.synthetic`, `session.metadata.updated` | **Yes** |
| Streaming text | `session.text.started/delta/ended` | **Yes** |
| Reasoning | `session.reasoning.started/delta/ended` | Type exists; **not exercised** |
| Tool calls | `session.tool.input.started/delta/ended`, `session.tool.called` | **Yes** (6 each) |
| Tool results | `session.tool.success`, `session.tool.progress`, `session.tool.durable` | **Yes** |
| Tool errors | `session.tool.failed` | **Yes** (interrupted shell) |
| Permission requests | `permission.asked` | Type exists; a pending request was raised and read via the API |
| Permission denials | `permission.replied`, `permission.rejected` | **Yes** — `permission.rejected` observed |
| Provider errors | `session.step.failed`, `session.execution.failed` | **Yes** |
| Retries | `session.retry.scheduled` | **Yes** (7×) |
| Context compaction | `session.compaction.started/delta/ended/failed` | Types exist; **not exercised** |
| Session completion | `session.execution.succeeded`, `session.idle`, `session.status` | `execution.succeeded` **yes**; **`session.idle` never fired** |
| Session interruption | `session.execution.interrupted` | **Yes** (2×) |

### Per-event fields

```json
{ "id": "evt_2c5c1da1d0015STU8Phx4BZtC5",
  "created": 1798614145565,
  "type": "session.step.ended",
  "location": { "directory": "/workspaces/repository" },
  "data": { "sessionID": "ses_…", "assistantMessageID": "msg_…",
            "finish": "tool-calls", "rawFinish": "tool_calls",
            "tokens": { "input": 600, "output": 100, "reasoning": 0,
                        "cache": { "read": 400, "write": 0 } },
            "cost": 0.00084,
            "snapshot": "20617b3397fe0f1c706bf99d28e3cc607d05503d",
            "files": [ "EXPERIMENT_PRIMARY.txt" ] },
  "durable": { "aggregateID": "ses_…", "seq": 12, "version": 1 } }
```

| Required field | Available |
|---|---|
| Event type | `type` |
| Stable native identifiers | `id` (`evt_…`), and **`durable.aggregateID` + `durable.seq`** — a monotonic per-session sequence backed by a `UNIQUE(aggregate_id, seq)` index |
| Session identifiers | `data.sessionID` |
| Parent identifiers | on `session.created`; `job.sessionID`/`childSessionID` |
| Agent identifiers | `session.agent` (on create and on the session row) |
| Provider and model identifiers | on the session row and in `session/stats.models[]`; **not on every step event** |
| Timestamps | `created` (epoch ms) |
| Usage fields | `tokens.{input,output,reasoning,cache.{read,write}}`, `cost` |
| Completion / failure | `finish`, `rawFinish`, `error`, `outcome` |

### Ordering, duplication, omission

- **Per session**: ordering is guaranteed by `durable.seq`, monotonic per `aggregateID`.
  **Correction (5.1.5a): it is not gap-free on the stream.** `session.usage.recorded` — persisted for a title, a
  compaction or a generation — takes a sequence number and is not published: the stream's `types` parameter refuses it
  exactly as it refuses a type that does not exist. Every invocation that generates a title therefore skips one number
  having lost nothing.
- **Across concurrent subagents**: **no global ordering.** Each session has its own sequence; the merged stream interleaves. Timestamps are the only cross-session ordering, and three sessions emitted events within the same millisecond. **Do not rely on cross-session ordering.**
- **Not every event carries `durable`**: **46 of 53** in one capture. Lifecycle events do; some do not. Deduplication must tolerate undurable events.
- **Delivery after apparent completion**: **yes, demonstrated.** Events continued for ~900 ms after the root's first `execution.succeeded`, including two further `execution.started`/`succeeded` pairs.
- **Omission**: anything emitted while disconnected is **never redelivered** (§16).
- **Duplication**: none observed, but `durable.seq` is the intended guard.

### Documented limitations of the native stream

1. **No resume.** `types` is the *only* query parameter — no `since`, `cursor` or `Last-Event-ID`. Reconnecting yields only `server.connected`.
2. **No replay buffer.** Verified: the `event` table is **empty** (0 rows) while `event_sequence` holds high-water marks.
3. **No global ordering across sessions.**
4. **A heartbeat comment (`: heartbeat`)** is interleaved and must be parsed around.
5. **The stream is unscoped** — all sessions in the server, so one invocation per server keeps it clean.

---

## 16. Telemetry reconciliation experiment

**Objective.** Determine what survives a disconnected event consumer.

**Procedure.** Subscribe, prompt, **kill the consumer ~2 s into the run** (53 events captured), let the
invocation finish, then attempt recovery.

| Recovery attempt | Result |
|---|---|
| Reconnect to `/api/event` | **Nothing replayed** — only `server.connected` and heartbeats |
| `event` table in SQLite | **0 rows** — event bodies are **not persisted** |
| `event_sequence` table | Root high-water `seq = 51`; consumer had seen `seq = 24` → **the gap is detectable** |
| `GET /api/session?limit=…` | All 4 sessions, incl. the nested child created **after** the disconnect |
| `GET /api/session/{id}/message` | Full message/part history |
| `GET /api/experimental/session/{id}/export` | 7,061 bytes: `info` (cost, tokens, outcome, metadata) + messages |
| **`GET /api/experimental/session/stats`** | **`cost 0.30834`, 12 steps, 3 subagents, 6 tool calls — identical to the uninterrupted run** |

```json
{"sessions":1,"subagents":3,"prompts":1,"steps":12,
 "tokens":{"input":7100,"output":1650,"reasoning":0,"cache":{"read":9400,"write":0}},
 "cost":0.30834,
 "tools":{"mode":"summary","totals":{"calls":6,"succeeded":6,"failed":0,"unfinished":0}},
 "models":[{"model":{"id":"primary","providerID":"sim"},"steps":5,…},
           {"model":{"id":"worker-b","providerID":"sim","variant":"default"},"steps":3,…}, …]}
```

| Question | Answer |
|---|---|
| Which missing events can be recovered? | **None as events.** Their *effects* are recoverable: sessions, messages, parts, tool calls with inputs/outputs, per-session and aggregate usage/cost, parent links, retry records (retries appear in message state), outcomes. |
| Which information is permanently lost? | Streaming deltas (`text.delta`, `reasoning.delta`), `tool.progress`, fine-grained timing, event-level ordering, and the exact sequence of `execution.started/succeeded` transitions. |
| Do native identifiers support deduplication? | **Yes** — `durable.aggregateID` + `durable.seq`, with a unique index. Caveat: not every event carries it, and `event_sequence` is **not exposed over the API** (DB file only). |
| Can historical session activity be distinguished from new activity? | **Yes, with care.** Message/part ids and step boundaries are stable and timestamped; `session/stats` accepts `from`/`to`. But a continued session's row carries cumulative totals, so deltas must be computed. |
| Can continued sessions be accounted without double counting? | **Yes** — demonstrated: cost went `0.00594 → 0.00729`. Persist the last-reconciled totals per session and record the **difference**. |
| Can child sessions be attributed to the invocation that caused them? | **Yes, natively and robustly.** Session `metadata` is **opaque to OpenCode and inherited by descendants**, including nested ones. All four sessions carried `{"factory_request_id":"FR-0001","factory_workspace":"01JFACTORYEXPERIMENT01"}`. |

**Repeated reconciliation is stable.** Re-querying the same invocation returned identical totals; the
CLI run of the same task also produced `0.30834`. Accounting is idempotent as long as deltas are keyed on
session id + last-seen totals.

**Should an instrumentation plugin be built? No — not yet.** The public API and native session data
supply every metric the milestone lists except the two noted in §17 (retry consumption and abandoned
in-flight calls), and **a plugin would not fix those** because OpenCode never learns the token counts of
a failed request. A plugin is therefore **not** recommended.

> **Corrected by milestone 5.1.5b.** `session/stats` covers a time range over the whole data directory and
> cannot be scoped to an invocation, so it is not used for reconciliation; per-step records are, bounded by the
> submitted message's position in the session. Session `metadata` identifies the *workspace's* sessions, not the
> invocation's: a continued session can delegate again to a descendant an earlier invocation created, which then
> belongs to both. And a retried step's record keeps only the last attempt: that there were retries is known from
> events alone.

**Recommendation.** Treat the event stream as a **live progress feed** and the persisted session data as
the **system of record**. At the end of every invocation — and after any disconnect — reconcile from
`session/stats` plus per-session rows filtered by `metadata.factory_request_id`, storing deltas.

---

## 17. Token and cost instrumentation experiment

The simulated provider returned **known** usage so reported numbers could be checked arithmetically.

| Metric | Exposed? | Source | Notes |
|---|---|---|---|
| Input tokens | **Yes** | `tokens.input` | **Cache reads are excluded** — see below |
| Output tokens | **Yes** | `tokens.output` | |
| Reasoning tokens | **Yes** (field) | `tokens.reasoning` | Always 0 here; **not exercised** with a real reasoning model |
| Cache-read tokens | **Yes** | `tokens.cache.read` | |
| Cache-write tokens | **Yes** (field) | `tokens.cache.write` | Always 0; the OpenAI-compatible shape has no cache-write signal — **unverified** |
| Other provider-specific categories | **No** | — | Normalised into the four buckets; anything else is dropped |
| Model-step cost | **Yes** | `session.step.ended.cost` | |
| Session cost | **Yes** | `session.cost` | **Own session only** |
| Subagent cost | **Yes** | child session rows; `session/stats.subagents` | |
| Actual provider and model | **Yes** | `session.model {id, providerID, variant}`; `stats.models[]` | |
| Retry consumption | **No** | — | **Gap** |
| Failed model execution consumption | **No** | — | **Gap** |

### Overlapping categories — resolved precisely

The provider was sent `prompt_tokens: 1000` with `prompt_tokens_details.cached_tokens: 400`.
OpenCode reported `input: 600, cache.read: 400`.

> **`input` and `cache.read` are disjoint.** OpenCode subtracts cached tokens from input. Total prompt
> tokens = `input + cache.read`. Adding `input` to a provider invoice's "prompt tokens" would double-count.

### Cost source — verified arithmetically

Model `sim/primary` priced `input $1 / output $2 / cache.read $0.1` per million.
Step reported `input 600, output 100, cache.read 400` and `cost 0.00084`:

```
600/1e6 × 1.00  = 0.00060
100/1e6 × 2.00  = 0.00020
400/1e6 × 0.10  = 0.00004
                 ---------
                  0.00084   exactly as reported
```

**Costs are computed by OpenCode from the `cost` metadata in its own configuration**, not from provider
responses. Consequences: a model with no `cost` metadata yields **0**, not an error; and a configured
price that differs from the contract produces a confidently wrong number. **Reported cost is an estimate
derived from Factory-supplied prices, and must never be equated with the provider's charge.** No cost
values were invented for unknown models.

### Granularity — what each number means

| Field | Granularity |
|---|---|
| `session.step.ended.tokens/cost` | **One model step** (one provider call) |
| `session.usage.updated` | Cumulative **for that session** |
| `session.cost` / `session.tokens` | Cumulative **for that session only — descendants excluded** |
| `session/stats` | **Aggregate across the tree** within a time range, with per-model breakdown |

**The headline number:**

| Scope | Cost |
|---|---|
| Root session row | `0.00594` |
| `beta` | `0.27600` |
| `alpha` | `0.01320` |
| `alpha` nested under `beta` | `0.01320` |
| **Invocation total (`session/stats`)** | **`0.30834`** |

### Demonstrated accounting cases

| Case | Result |
|---|---|
| Ordinary invocation | Per-step and per-session usage; **2 model calls per prompt** — one is OpenCode's automatic **title generation**, billed to the session but doing no engineering work |
| Invocation using subagents | Full tree attribution via `parentID` and inherited `metadata`; totals from `stats` |
| Continued session | Incremental: `0.00594 → 0.00729`; delta-based accounting is correct |
| Failed invocation | `cost: 0`, `tokens: 0`, `outcome: "failed"`, error text preserved |
| Repeated reconciliation | Identical totals on re-query; CLI and API runs agreed at `0.30834` |

### The two gaps, stated without softening

```
HTTP requests actually received by the provider, per model:
  fail-429     6
  fail-500     5
  fail-401     1
OpenCode recorded cost/tokens for these sessions: 0
```

1. **Retries are real, automatic, and unaccounted.** 429 and 5xx are retried natively (`session.retry.scheduled`, honouring `retry-after`). A single prompt produced **six** billable provider requests recorded as **zero** cost. 401 is **not** retried (1 request, immediate failure).
2. **Abandoned in-flight calls are unaccounted.** Interrupting a session mid-request recorded no usage for it; the provider may still bill.

**Reliably attributable:** successful model-step tokens and costs, per step, per session, per model, across
the whole descendant tree, recoverable after disconnect, with stable ids, and attributable to a Factory
invocation through inherited session metadata.

**Not reliably attributable:** any consumption by a request that did not return successfully — retries,
rate-limited attempts, server errors, and interrupted calls. **Reconciliation against real provider
invoices will therefore show OpenCode under-reporting**, by an amount proportional to the provider's
error rate.

---

## 18. Completion semantics

| Signal | What it actually means |
|---|---|
| `POST …/prompt` returns | **Only** that the prompt was accepted. It returns the *user message* object. |
| `session.text.ended` / final text | One assistant turn produced text. Not completion. |
| `session.execution.succeeded` | **This session's current run** ended. **It fires repeatedly.** |
| `session.idle` | **Never observed.** The type exists; it did not fire. Do not depend on it. |
| `POST /api/experimental/session/{id}/wait` | *"Wait until the session's agent stops running in this server process. Returns at once when idle."* — **per-session; returns while descendants run.** |
| `GET /api/session/active` | Map of currently running sessions — **includes descendants**. |
| `GET /api/experimental/job` | Outstanding background jobs, incl. `kind:"subagent"` with `sessionID` (parent) and `childSessionID`. |
| `GET /api/permission/request` | Pending permissions. **A session awaiting one still reports `running`.** |
| `session.time.idle` / `busy` | Per-session timestamps on the session row. |

### The trap, reproduced

```
10561ms  session.execution.succeeded   ROOT      <-- first "done"; 3 descendants still running
10726ms  session.execution.succeeded   child2
10739ms  session.execution.succeeded   child1
10760ms  session.execution.started     ROOT      <-- woken by a background-result
10852ms  session.execution.succeeded   child3
10863ms  session.execution.started     child1
10999ms  session.execution.succeeded   ROOT
11183ms  session.execution.started     ROOT
11431ms  session.execution.succeeded   ROOT      <-- actually done
```

**The root reported success three times over 870 ms.** Acting on the first would have truncated the
invocation, missed `EXPERIMENT_ALPHA.txt`, and under-reported cost by ~50×.

### Required distinctions

| Distinction | How to establish it |
|---|---|
| Prompt **accepted** | `POST …/prompt` returned 200 |
| Primary response **completed** | `session.execution.succeeded` for the root — necessary, **far from sufficient** |
| All descendant activity completed | `/api/session/active` empty **and** `/api/experimental/job` empty **and** no session with a `parentID` in the tree is running |
| No longer performing engineering work | All of the above **and** `/api/permission/request` empty **and** `/api/session/{id}/form` empty — otherwise it is *waiting for a human*, not working |
| Objective achieved | **Out of scope** — a future strategy-level evaluation responsibility |

**Is the stable public API sufficient? No.** The only `wait` operation is per-session *and* experimental.
Completion must be composed from `session.active` + `experimental.job.list` + `permission.request.list`,
**all experimental**, plus a settling re-check because the root restarts after each background result.

**Recommended rule.** After the root's `execution.succeeded`: poll `session.active`, `experimental.job`,
and `permission.request` at ~250 ms; declare completion only when all three have been empty across a
settling window (≥ 2 s) that comfortably exceeds the observed ~900 ms of post-"success" activity; treat a
non-empty `permission.request` as *blocked*, not *working*, and resolve it by policy; apply an overall
wall-clock ceiling.

---

## 19. Interruption and failure experiments

| Scenario | Observed |
|---|---|
| Provider rejects authentication (401) | **No retry.** `session.step.failed` → `session.execution.failed`; session `outcome: "failed"`; provider message preserved verbatim; 1 provider request. |
| Provider returns an error (500) | **Retried**, reached `attempt 4`; **5 provider requests**. |
| Provider returns a rate limit (429) | **Retried**, `session.retry.scheduled` with `retryAfterMs: 2000` honouring `retry-after`; **6 provider requests**. |
| Model execution stalls | 120 s delayed response; session stayed `running`; no native timeout fired within the window. **The Factory must impose its own ceiling.** |
| Tool runs a long command | `sleep 600` ran as a real `bash -c` child under the server. |
| Subagent continues working | Yes — and survived the parent's interruption. |
| Permission cannot be satisfied | Request stays pending; session reports **`running`** indefinitely until replied. |
| Event connection interrupted | Invocation unaffected; events irrecoverable (§16). |
| Server exits unexpectedly | Sessions survive in SQLite; a new server continues them (§12). |
| Host-side invocation process terminated | **Does not stop in-container work** — see below. |

### Native session interruption

`POST /api/session/{id}/interrupt` → `{"interrupted":true}`.

| Does interruption stop… | Root interrupt |
|---|---|
| Primary model execution | **Yes** |
| **Descendant model execution** | **No** — the child remained `running`, its job `running` |
| Pending provider calls | **Yes** for that session — the in-flight delayed call was abandoned (and recorded **no usage**) |
| Native background jobs | **No** — the subagent job survived |
| Shell commands | **Yes** — `sleep 600` and its `bash` parent were gone; the marker file never received its end line |
| Other child processes | Yes, as part of the shell process tree |

Interrupting the child explicitly then cleared everything (`active {}`, `job []`). Two
`session.execution.interrupted` events were observed. **Telemetry survived**: `3 steps`, `cost 0.00264`,
`tools: 2 calls, 1 succeeded, 1 failed`.

### Private server termination

`SIGTERM` to the server PID terminated it in **~300 ms**, with no orphaned `opencode` processes.
**Process death was verified inside the container with `pgrep`, not inferred from the host.** This matters:
killing a host-side `docker exec` wrapper does **not** by itself stop the in-container server — the server
was started detached and outlived every host-side client in these experiments. The Factory must
terminate by PID inside the container and verify.

**Cases where termination remains uncertain** — honestly stated:
- A `shell` tool call with `background: true` or `persistent: true` was **not** tested against server termination; such processes may be re-parented to PID 1 and survive.
- `persistentPty: true` is advertised in `/api/info` capabilities; persistent PTYs were **not** exercised and have an explicit `handoff` operation, which implies survival across server restarts.
- Only `SIGTERM` was tested, on an idle-ish server. Termination during a long tool call was not.
- **A background service started implicitly by a CLI invocation is not terminated by killing the
  invocation's own server** — it is a separate, independently registered process (§7).
- The definitive stop is `docker stop` on the container, which the Factory's existing `release()` already performs.

**Recommended conservative interruption policy.**
1. Enumerate the tree (root + all descendants, recursively, by `parentID`).
2. `POST …/interrupt` to **every** session, children first.
3. Poll `session.active` and `experimental.job` until empty, with a short deadline.
4. Reconcile telemetry **before** killing anything (it survives interruption, but not container removal).
5. `SIGTERM` the server PID **inside the container**; verify with `pgrep`; escalate to `SIGKILL`.
6. For workspace teardown, rely on the existing `release()` (`docker stop`/`rm`), which is the only
   guaranteed boundary.
7. **No automatic paid retries or recovery were implemented** — and note that OpenCode performs its own
   provider retries natively, which the Factory should bound rather than add to.

---

## 20. Publishing capability investigation

Native permission configuration covers the required operations through `permission` (per agent) and
`policies` (`tool.use`, administrator-controlled):

| Capability | Native representation |
|---|---|
| Reading source | `read:<glob>` |
| Editing source | `edit:<glob>` |
| Executing shell commands | `shell:<command pattern>` |
| Local Git operations | `shell:git commit *`, `shell:git checkout *`, … |
| Remote Git operations | `shell:git push *`, `shell:git fetch *` |
| GitHub CLI operations | `shell:gh *`, or finer (`shell:gh pr create *`) |
| Native subagent execution | `subagent:<agent id>` |
| Network-capable tools | `webfetch:*`, `websearch:*`, `opencode_api:*`, `external_directory:*` |

**No custom permission language is needed** — `action:resource` with `*`/`?` wildcards and
`allow`/`deny`/`ask` already expresses the policy.

### Demonstrated, against a local git fixture, with no remote writes

Agent `publisher` with `permission.shell = {"*":"allow", "git push *":"deny", "gh *":"ask"}`, plus the
system policy `{"action":"tool.use","resource":"shell:git push *","effect":"deny"}`:

| Command | Outcome |
|---|---|
| `git status --short` | `completed` |
| `git push origin HEAD` | **`status: error`**, `{"type":"permission.rejected","message":"Blocked by configuration policy"}` — **never prompted** |
| `gh pr create --title x --body y` | Raised a pending permission request; replying `{"decision":"reject"}` ended it cleanly |

```json
{"id":"per_2c5d4bcfc001SrJdia1kugXPEP","sessionID":"ses_…","action":"shell",
 "resources":["gh pr create --title x --body y"],"save":["gh pr create *"],
 "source":{"type":"tool","messageID":"msg_…","id":"call_276db0f890154d54a9ee"}}
```

### The ordering footgun — found the hard way

A first attempt used `{"git push *":"deny","git commit *":"allow","gh *":"ask","*":"allow"}`. The `gh`
command **ran without prompting**. The resolved rule list showed why:

```
{'action': 'shell', 'resource': 'gh *', 'effect': 'ask'}
{'action': 'shell', 'resource': '*',    'effect': 'allow'}   <-- last match wins
```

**Permission rules are last-match-wins with no specificity rule.** A trailing `"*": "allow"` silently
defeats every earlier restriction. `git push` was blocked only because a **policy** denied it, and
policies cannot be out-ordered. This is the strongest practical argument for expressing mandatory
publishing limits as **policies in system config**, not as agent permission rules.

### Distinctions the milestone requires

| Layer | What it governs | Enforced against |
|---|---|---|
| **Agent permission policy** | Whether *the agent's tools* may run a matching command | A cooperating agent; defeated by rule ordering; lift-able from project config |
| **Credential availability** | Whether a usable token exists in the process environment at all | Everything in the container equally |
| **Actual remote authorisation** | What GitHub permits the token to do | The real boundary |

**Could the existing repository PAT be supplied only to an authorised invocation? Yes — mechanically.**
The token is available in PHP via `Repository::accessToken()`, and `docker exec -e` can inject it for one
invocation. **But** §11 established that anything running as `vscode` can read it from
`/proc/<pid>/environ`. So supplying the PAT is a decision to grant the engineering runtime, and any
repository-controlled code it executes, **the full authority of that token** for the duration.

**Stated as required: native agent permissions cannot enforce fine-grained GitHub operations against
arbitrary shell execution.** A `shell:git push *` deny stops the *agent's* `git push`; it does not stop a
`Makefile`, a `postCreateCommand`, a test, or a script the agent is allowed to run from pushing — nor from
using the token directly over HTTPS.

**Recommended publishing boundary.** Fine-grained publishing control belongs at the **credential**, not
the permission layer: grant a short-lived, narrowly-scoped token (ideally a GitHub App installation token
limited to one repository and the required permissions) **only** to invocations explicitly authorised to
publish, and withhold it entirely otherwise. Use policies as defence in depth and for the non-adversarial
case; rely on **GitHub's own authorisation** as the enforcement boundary. The Factory's existing
`publish()`/`confirmPublished()` path — which pushes from the *host*, under a ref lease, with the token
never entering the container — remains strictly safer and should be preferred where it suffices.

**No branches were pushed, no pull requests created, nothing merged, and no remote GitHub writes were
performed.** All git activity was local to the experimental clones.

---

## 21. Workspace isolation experiment

Two independent prepared environments, each from its own clone with its own Dev Container:

```
container=9de74d279b5b ip=172.17.0.2 branch=factory/experiment
container=7459c9e6aa8d ip=172.17.0.3 branch=factory/experiment2
```

| Requirement | Result |
|---|---|
| Independent repository checkouts | **Yes** — separate workspace roots, separate branches |
| Independent native session storage | **Yes** — separate `HOME` in separate containers; disjoint session lists |
| Independent runtime configuration | **Yes** — separate `/etc/opencode/opencode.json` per container |
| Independent server authentication | **Yes** — ws1's password against ws2's server → **401**; ws2's own → **200** |
| Independent provider credential configuration | **Yes** — `sim-canary-WS1` vs `sim-canary-WS2`, each only in its own container |
| Independent event streams | **Yes** — one server per container, each stream scoped to its own process |
| Independent engineering outputs | **Yes** — files written in each checkout only |
| No cross-workspace session attribution | **Yes** — `SessionNotFoundError` across workspaces; disjoint lists |
| No interruption of ws2 when ws1's server stops | **Yes** — after ws1's server was killed, ws2 answered `200` and its process still ran |

**Port allocation is a non-issue.** Both servers bound **port 4700** inside their own network namespaces.
`docker port` printed nothing for either container.

**One caveat, repeated because it matters:** both workspaces produced the **same project id**
(`8784bbf97c3b…`), derived from the identical canonical path `/workspaces/repository`. Isolation rests on
separate data directories. **Never share an OpenCode data directory between workspaces.**

No multi-host orchestration was introduced.

---

## 22. Live provider validation — NOT PERFORMED

**No live provider calls were made.** No authorised API keys, spending limits, or explicit authorisation
to spend money were provided, and the milestone forbids paid calls without them. No ambient credentials
were used — the container's environment was scrubbed to exactly the synthetic variables set per exec.

**Therefore every behavioural finding in this report was demonstrated against the simulated provider**,
with these exceptions, which involved no model calls: distribution and installation (§4), API contract
discovery (§5), transport (§6), server lifecycle (§7), configuration authority (§10), credential storage
(§11), and workspace isolation (§21).

**What remains unverified without a live provider:** real usage-field shapes (notably Anthropic
`cache_creation_input_tokens` and reasoning-token reporting), real provider error taxonomies and
`retry-after` behaviour under genuine rate limiting, real streaming timing, and whether OpenCode's
configured prices match actual invoices.

**Recommended next step (requires explicit authorisation):** one DeepSeek or economical OpenRouter
invocation with a hard spending cap, comparing `session/stats` against the provider's own usage dashboard.

---

## 23. API capability matrix

Stability: **S** = stable-looking path · **X** = `/api/experimental/` or explicitly experimental ·
**U** = undocumented in the pages reviewed.

| Operation | Endpoint | Stab. | Observed behaviour | Integration implication |
|---|---|---|---|---|
| Server info | `GET /api/info` | S | version, **pid**, hostname, urls, capabilities | Identity + the PID needed for termination |
| Authentication | HTTP Basic | **U** | user **must** be `opencode`; `OPENCODE_SERVER_PASSWORD` sets it | Set a known password; never parse stdout |
| Readiness | `GET /api/provider` | S | sim provider appears at **1.4–8.2 s** | **Use this, not `/api/info`** |
| Location | `GET /api/location` | S | directory + project id | Confirms the server's workspace |
| Config sources | `GET /api/config` | S | source list, not effective config | Use agent/model/provider endpoints instead |
| Agents | `GET /api/agent`, `/api/agent/{id}` | S | resolved model + **ordered** permission list | Verify ordering (§20 footgun) |
| Models | `GET /api/model/default` | S | full resolved model incl. `cost` | `GET /api/model` returned `[]` — avoid |
| Providers | `GET /api/provider` | S | **leaks `settings.apiKey`** | Keep keys in env, not config |
| Create session | `POST /api/session` | X | idempotent `id`; `parentID`; **`metadata` inherited by descendants** | **The attribution hook** |
| List sessions | `GET /api/session` | X | `parentID`, `archived`, `directory`, cursor | Descendant discovery |
| Get session | `GET /api/session/{id}` | X | cost/tokens **own-session only**; `outcome`; `time.busy/idle` | Never sum naively |
| Prompt | `POST /api/session/{id}/prompt` | X | returns the **user message**; idempotent `id` | Acknowledgement, not completion |
| Switch model/agent | `POST …/model`, `…/agent` | X | not exercised | Per-invocation selection |
| Wait | `POST /api/experimental/session/{id}/wait` | X | **per-session**; returns while descendants run | Insufficient alone |
| Active sessions | `GET /api/session/active` | X | `{}` when idle; includes descendants | Core completion signal |
| Jobs | `GET /api/experimental/job` | X | `kind:"subagent"`, `sessionID`, `childSessionID`, `status` | Core completion signal |
| Interrupt | `POST /api/session/{id}/interrupt` | X | `{"interrupted":true}`; **no cascade** | Must iterate the tree |
| Messages | `GET /api/session/{id}/message` | X | full history incl. retry records and errors | Durable record |
| Export | `GET /api/experimental/session/{id}/export` | X | 7 KB JSON: info + messages | Archival |
| Stats | `GET /api/experimental/session/stats` | X | **tree totals**, per-model, tool reliability, `from`/`to` | **The reconciliation endpoint** |
| Events | `GET /api/event` | X | SSE, 104 types, `durable.seq`, heartbeats, **no resume** | Live feed only |
| Permissions | `GET /api/permission/request`, `POST …/reply` | X | `{"decision":"once"\|"always"\|"reject"}` | Blocked ≠ idle |
| Forms | `GET/POST /api/session/{id}/form…` | X | not exercised | Another "waiting for a human" state |
| Shell | `GET /api/shell`, `/api/shell/{id}/output` | S | empty after interruption | Visibility into tool processes |
| VCS | `GET /api/vcs/status`, `/diff`, `/branch` | S | not exercised | Could replace some shell use |
| **Shutdown** | **none** | — | **absent** | Must own the PID |

---

## 24. Telemetry coverage matrix

| Metric | Available | Native source | Granularity | Descendants included | Recoverable after disconnect | Stable dedup id | Further instrumentation needed |
|---|---|---|---|---|---|---|---|
| Input tokens | **Yes** | `step.ended.tokens.input`; session row; stats | step / session / tree | Tree only via `stats` | **Yes** | `durable.seq`, message id | No |
| Output tokens | **Yes** | same | same | same | **Yes** | same | No |
| Reasoning tokens | Field only | `tokens.reasoning` | step | via `stats` | Yes | same | **Verify with a real reasoning model** |
| Cache-read tokens | **Yes** | `tokens.cache.read` | step | via `stats` | **Yes** | same | No |
| Cache-write tokens | Field only | `tokens.cache.write` | step | via `stats` | Yes | same | **Verify with Anthropic** |
| Model-step cost | **Yes** | `step.ended.cost` | step | n/a | **Yes** (recomputed) | same | No |
| Session cost | **Yes** | `session.cost` | session | **No** | **Yes** | session id | No |
| Invocation cost | **Yes** | `session/stats.cost` | tree | **Yes** | **Yes** | — | No |
| Subagent cost | **Yes** | child rows; `stats.subagents` | session | **Yes** | **Yes** | session id | No |
| Provider / model identity | **Yes** | `session.model`; `stats.models[]` | session / model | **Yes** | **Yes** | provider+model | No |
| Agent identity | **Yes** | `session.agent` | session | **Yes** | **Yes** | session id | No |
| Parent–child structure | **Yes** | `parentID`; `job.childSessionID` | session | **Yes** | **Yes** | session id | No |
| Invocation attribution | **Yes** | `session.metadata` (**inherited, incl. nested**) | session | **Yes** | **Yes** | session id | No |
| Tool calls / results | **Yes** | `session.tool.*`; message parts; `stats.tools` | call | **Yes** | **Yes** (as parts) | part / call id | No |
| Files changed | **Yes** | `step.ended.files`; write-tool patches | step | **Yes** | **Yes** | message id | No |
| Permission decisions | **Yes** | `permission.*`; persisted error state | request | **Yes** | Partly (outcome only) | `per_…` id | No |
| Retry occurrences | **Yes** | `session.retry.scheduled`; `retry` in message state | attempt | **Yes** | **Yes** | message id | No |
| **Retry token/cost consumption** | **No** | — | — | — | — | — | **Impossible natively** — OpenCode never learns it |
| **Failed-call consumption** | **No** | — | — | — | — | — | **Impossible natively** |
| **Interrupted-call consumption** | **No** | — | — | — | — | — | **Impossible natively** |
| Streaming deltas | **Yes (live only)** | `text.delta`, `reasoning.delta` | token | **Yes** | **No — lost** | `durable.seq` | Only if deltas must be durable |
| Context compaction | Types exist | `session.compaction.*` | event | **Yes** | Unverified | `durable.seq` | **Not exercised** |
| Wall-clock timing | **Yes** | `event.created`; `session.time.{created,busy,idle}` | event / session | **Yes** | Partly | — | No |

**Conclusion: a native instrumentation plugin is NOT recommended.** Every required metric except the three
marked *impossible natively* is already available, and a plugin cannot supply those three — the token
counts of a request that never returned do not exist anywhere in OpenCode.

---

## 25. Architectural recommendations

| Decision | Recommendation | Evidence |
|---|---|---|
| **Distribution & installation** | Download the GitHub release tarball on the host, verify against `SHA256SUMS`, `docker cp` the executable into the prepared container at `/opt/factory/bin/opencode`, **root-owned 0755**. Set `OPENCODE_DISABLE_AUTOUPDATE=1`. | §4: 3.3 s transfer, checksum identical end to end, runs as `vscode` via `devcontainer exec`, repository untouched. Root ownership makes the runtime tamper-proof against repository code running as `vscode`. |
| **Host-to-container transport** | `docker exec` against the persisted `container_id`, server bound to `127.0.0.1` inside the container. One long-lived exec for SSE, short execs for API calls. | §6: bridge IP **unroutable** on Docker Desktop; `docker exec` 0.25 s vs `devcontainer exec` 1.33 s; SSE streams correctly; **zero** published ports; two workspaces shared port 4700 without conflict. |
| **Server lifetime** | **Private server per invocation.** | §7: startup 0.4–0.8 s (0.7 s cold with 81 migrations) is negligible; the decisive factors are credential lifetime (a persistent server holds keys in readable `/proc` indefinitely) and clean termination. ~140 MB RSS per server also argues against idle persistence. |
| **Readiness** | Poll `GET /api/provider` until the Factory's provider appears; never trust `/api/info` alone. | §7: `/api/info` answered at 44 ms; providers resolved at 1.4–8.2 s. |
| **Configuration isolation** | Factory config **and policies** in `/etc/opencode/opencode.json` (root-owned), plus `OPENCODE_DISABLE_PROJECT_CONFIG=1`, with deny-by-default `provider.use` / `mcp.use` / `plugin.use` / `integration.connect`. | §10: repository config **lifted** env-delivered policies, re-enabling denied providers; the identical attack failed against system config, leaving only `sim`. |
| **Credential delivery** | `docker exec -e NAME` (**bare name**, value in the spawning client's environment — never `-e NAME=value`, which leaks to the host `ps`) per invocation, referenced as `{env:NAME}`; only the keys the configured agents need; server lifetime = invocation lifetime. | §11: not persisted (`credential`/`env_secret` empty, 0 matches in the DB), absent from repo/logs/prompts; but readable from `/proc/<pid>/environ` by any `vscode` process — hence bound the lifetime. |
| **Session persistence** | Native SQLite, one data directory per workspace via `HOME`/XDG, outside the checkout. Store the root session id Factory-side. Build nothing custom. | §12: sessions survived restart with costs and metadata intact; continuation re-executed nothing; cross-workspace access impossible. **Never share a data directory** — project ids collide (§21). |
| **Completion detection** | Root `execution.succeeded`, then poll `session.active` + `experimental.job` + `permission.request` until all empty across a ≥2 s settling window; permission-pending = blocked, not working; apply a wall-clock ceiling. | §18: root succeeded **three times**; ~870 ms of activity after the first; `session.idle` never fired; `wait` is per-session. |
| **Interruption policy** | Interrupt every session in the tree (children first), reconcile telemetry, then `SIGTERM` the PID **inside** the container and verify with `pgrep`; escalate to `SIGKILL`; `docker stop` is the only guaranteed boundary. | §19: root interrupt killed its shell tree but left the descendant running; host-side client death does not stop the server; telemetry survives interruption but not container removal. |
| **Event collection** | Subscribe to `GET /api/event` before prompting, over the same exec channel; dedupe on `durable.aggregateID`+`seq`; tolerate events without `durable`; treat it as a **live feed only**. | §15/§16: no resume parameter, reconnect replays nothing, `event` table empty; 46/53 events carried `durable`. |
| **Telemetry reconciliation** | At end of invocation and after any disconnect, reconcile from `session/stats` + per-session rows filtered by `metadata.factory_request_id`, storing **deltas** against last-reconciled totals. No plugin. | §16/§17: `stats` reproduced `0.30834` exactly after a mid-run disconnect and across CLI and API runs; continuation accrued incrementally; metadata inherited by nested descendants. |
| **Publishing boundary** | Express mandatory limits as `policies` (`tool.use`), never as agent `permission` ordering. Treat credential scope as the real control: a short-lived, narrowly-scoped token only for explicitly authorised invocations; prefer the existing host-side `publish()` where it suffices. | §20: policy-denied `git push` was blocked without prompting; a trailing `"*":"allow"` silently defeated an earlier `ask`; §11: anything in the container can read the token. |

---

## 26. Subsequent milestone implications

### 5.1.1 — Runtime Distribution
- **Add:** SHA-256 verification against the release `SHA256SUMS`; record version **and** digest per workspace.
- **Add:** install to a **root-owned** path (`/opt/factory/bin`) via `docker exec -u root` — a privilege the Factory already has, and the thing that makes the runtime tamper-proof.
- **Add:** set `OPENCODE_DISABLE_AUTOUPDATE=1`.
- **Warn:** never install via `opencode-ai` npm (that is **V1**); use GitHub release assets or `@opencode/cli-<target>`.
- **New scope:** the 268 MB executable and the VPS's **x86-64** architecture. Select `linux-x64` vs `linux-x64-baseline` by CPU feature detection (AVX2), and glibc vs musl by `ldd`. **The x64 artifact has never been executed** — make that an acceptance test.
- **New scope:** verify the binary once per host and reuse across containers; do not download per workspace.

### 5.1.2 — Configuration and Credentials
- **Changed:** configuration must be delivered to **`/etc/opencode/opencode.json`**, not an environment variable. `OPENCODE_CONFIG_CONTENT` is **not** authoritative — repository config can lift its policies.
- **Add:** `OPENCODE_DISABLE_PROJECT_CONFIG=1`.
- **Add:** a baseline `policies` block denying providers/MCP/plugins/integrations by default.
- **Add:** deny the built-in **`opencode`** free-tier provider explicitly — it is enabled by default and calls a third party.
- **Add:** keys as `docker exec -e NAME` (**bare name**; `-e NAME=value` leaks the secret into the host
  process table — measured), referenced `{env:NAME}`; never in `OPENCODE_CONFIG_CONTENT` (it appears in `/proc`).
- **Document:** env-delivered keys are not persisted, but are readable by any process in the container.

### 5.1.3 — Server Lifecycle
- **Changed:** readiness is **provider resolution** (1.4–8.2 s), not an HTTP 200 (44 ms). Budget for it.
- **Add:** `OPENCODE_SERVER_PASSWORD` with a per-invocation secret; username is fixed at `opencode`.
- **Add:** capture the server **PID** from `GET /api/info` and terminate by PID inside the container, verifying with `pgrep`.
- **Note:** there is **no shutdown endpoint**.
- **Add:** pass `--standalone` to every CLI invocation and sweep with `opencode service stop` at
  teardown — the CLI otherwise leaves a persistent background daemon (§7).
- **Note:** ~140 MB RSS per server bounds workspace concurrency more than CPU does.
- **New scope:** a per-invocation data directory under a Factory-owned path, never inside the checkout.

### 5.1.4 — Engineering Invocation
- **Blocking Factory change:** `DevContainers::execute()` cannot carry environment variables, cannot stream, and cannot run anything in the background. All three are required. Add a `docker exec`-based path taking `env`, supporting streamed stdout and a long-lived process. **Do not** pass secrets in the argv — today's only option would put them in the host `ps` table.
- **Changed:** completion detection is a composite poll, not a single signal (§18).
- **Add:** stamp `metadata.factory_request_id` on session create — it propagates to nested descendants and is the whole attribution story.
- **Add:** a Factory-side wall-clock ceiling; a stalled provider produced no native timeout.
- **Note:** `FACTORY_DEVCONTAINER_COMMAND_TIMEOUT` (900 s) and `FACTORY_EXECUTION_JOB_TIMEOUT` (5400 s), and `FactoryDoctor`'s ordering assertion, will need revisiting for long invocations.

### 5.1.5 — Event Collection and Instrumentation
- **Changed:** the event stream is **not** the system of record. Design around reconciliation from persisted data.
- **Add:** dedupe on `durable.aggregateID` + `seq`; tolerate events lacking `durable`; ignore `: heartbeat`.
- **Remove from scope:** event replay/resume — the API has none and bodies are not persisted.
- **Remove from scope:** a native instrumentation plugin. It is not needed and cannot close the real gaps.
- **Note:** no cross-session ordering guarantee between concurrent subagents.

### 5.1.6 — Economic Accounting
- **Changed:** `session/stats` is the authoritative aggregate; session rows are **per-session only**.
- **Add:** store `input` and `cache.read` as **disjoint**; total prompt tokens = `input + cache.read`.
- **Add:** delta-based accounting for continued sessions.
- **Add:** record every model's configured `cost` metadata alongside the figure — OpenCode computes cost from **Factory-supplied prices**, so the stored price is part of the audit trail.
- **New scope:** an explicit **unaccounted-consumption** concept. Retries (6 provider requests recorded as 0) and interrupted calls are invisible. Costs are **estimates**; reconciliation with invoices will show under-reporting.
- **Add:** account for the automatic **title-generation** call — every prompt makes ≥2 model calls.

### 5.1.7 — Publishing Capabilities
- **Changed:** mandatory limits as `policies`, not agent `permission` rules (ordering footgun).
- **Add:** explicit handling of `ask` — over the API every request must be answered; an unanswered one blocks the session while it still reports `running`.
- **New scope:** a credential-scope decision. Agent permissions cannot constrain arbitrary shell execution; the PAT's own scope is the real boundary. Strongly consider short-lived, repository-scoped GitHub App tokens, and prefer the existing host-side `publish()` where it suffices.

### 5.1.8 — Integration Acceptance
- **Add:** an acceptance test on **linux/amd64 under a Linux Docker Engine** — the production target, entirely unexercised here.
- **Add:** a live-provider acceptance test with a spending cap, reconciling `session/stats` against the provider's dashboard.
- **Add:** an explicit descendant-completion test (parallel + nested subagents) asserting the Factory does not stop at the first `execution.succeeded`.
- **Add:** a configuration-authority regression test using a hostile repository `opencode.json` (the one in this study).
- **Add:** a workspace-isolation test asserting separate data directories, given the project-id collision.
- **Add:** a termination test proving no `opencode` process survives inside the container.

---

## 27. Remaining risks

### Technical
1. **Architecture gap.** All runtime evidence is **linux/arm64 on Docker Desktop/macOS**. The VPS is **linux/amd64 on Linux Docker**. The x64 executable was never run; baseline/CPU-feature selection and glibc-vs-musl detection are untested there.
2. **Experimental API surface.** The document is titled *"Experimental HttpApi surface"*, version `0.0.1`; `session`, `event`, `job`, `stats`, `wait` are all experimental. v2.7.0 is **one day old** and changed permission semantics; `experimental.<flag>` entries are now silently ignored.
3. **No shutdown endpoint**; lifecycle depends on signalling a PID discovered through the API.
4. **Readiness is a race** with an 8.2 s observed worst case and no documented bound.
5. **Session schema is versioned** (81 migrations). Rolling upgrades risk stranding existing session data; downgrades are unsafe.
6. **Untested subsystems** that the runtime advertises: persistent PTYs (`handoff` implies survival across restarts), background/persistent shell commands, context compaction, forms, worktrees, code mode's `fetch()` and `opencode:///api/...` access.
7. **Factory changes are prerequisites**, not optional: per-exec environment variables, streaming, and background execution do not exist today.

### Operational
8. **268 MB per container** plus **~140 MB RSS per server**. The experimental container ran at **96 % disk** with 2.4 GB free; the Docker VM had 3.8 GiB RAM. Workspace concurrency on the VPS is bounded by disk and memory, not CPU.
9. **`devcontainer exec` costs ~1.1 s per call**; a chatty integration through it would be dominated by Node startup.
10. **Orphan risk** if an invocation dies between starting a server and recording its PID. The Factory already has this class of problem for containers; OpenCode adds a second layer. `docker stop` via the existing `release()` is the only guaranteed sweep.
11. **No native stall timeout.** A hung provider will hang the invocation until the Factory intervenes.
11a. **Stray background daemons.** Any `opencode` CLI call without `--standalone`/`--server` starts a
    persistent `serve --service` process on a random port that survives the command and holds its
    environment's credentials (§7). This is the **default** behaviour and an easy mistake to make.

### Security
12. **Credentials are readable by repository-controlled code.** Any `vscode` process can read `/proc/<pid>/environ`. Invocation-scoped variables bound lifetime and blast radius — **they are not a secret-protection mechanism**.
13. **Configuration is not a sandbox.** The container is the only real boundary; the Dev Container contract's existing refusals (privileged, capAdd, host network, docker socket, published ports, outside-checkout mounts) are doing the actual containment work.
14. **A default third-party provider is enabled.** `opencode` with `apiKey: "public"` ships enabled and will call `opencode.ai` unless denied by policy.
15. **`GET /api/provider` discloses configured `apiKey` values.** Keep keys in the environment.
16. **Permission ordering is a silent footgun** — a trailing `"*": "allow"` defeats earlier rules with no warning.
17. **Supplying the repository PAT grants it to everything in the container**, including repository-controlled code. Native permissions cannot constrain this.
18. **System config requires root in the container.** The Factory has it via the Docker socket, but this is a meaningful privilege that should be used narrowly and audited.

### Accounting
19. **Costs are estimates from Factory-supplied prices**, never provider charges. A missing or wrong `cost` block yields a confident `0` or a confident wrong number.
20. **Retry and failed-call consumption is unrecoverable.** Six provider requests were recorded as zero cost. **No native mechanism, including a plugin, can close this** — expect systematic under-reporting proportional to provider error rates.
21. **Interrupted in-flight calls record nothing** while the provider may still bill.
22. **Naive aggregation is wrong in both directions** — summing session rows misses descendants (50× under-report here); summing rows *and* `stats` double-counts.
23. **`session/stats` is time-range scoped, not invocation scoped.** Safe today only because each workspace has its own data directory; continued sessions still need delta accounting.
24. **Automatic title-generation calls** consume tokens on every prompt and are billed to the session while performing no engineering work.

### Unperformed experiments — recorded, not concealed
- **§22 live provider validation** — no authorisation, no credentials. Nothing was spent.
- **linux/amd64 execution** of any kind.
- **Real reasoning-token and cache-write reporting.**
- **Context compaction**, **forms**, **persistent PTYs**, **background/persistent shell commands**, **worktrees**, **MCP servers**, **plugins**.
- **`devcontainer exec`-based streaming through PHP** — streaming was proven at the Docker level, not through Illuminate's `Process`.
- **Docker Compose–based Dev Containers** — the Factory's own definition is single-container.
- **Termination during an active long tool call**, and `SIGKILL` escalation.
