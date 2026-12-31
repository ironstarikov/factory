<?php

namespace App\OpenCode;

/**
 * Whether one running OpenCode server is ready to be given engineering work.
 *
 * The distinction this object exists to carry is the one the feasibility study
 * measured: `GET /api/info` answered 200 at t=44 ms, the default model still
 * reported `service_starting` at t=995 ms, and the Factory's own provider did
 * not appear in `GET /api/provider` until t=4457 ms. A started server is not
 * an engineering-ready one, and **a successful `/api/info` is not readiness**.
 *
 * Five states, and the differences between them are the whole point. Four of
 * them refuse engineering work, and they refuse it for reasons an operator has
 * to act on differently:
 *
 * - **initialising** — the runtime is up and still resolving. Ask again. This
 *   is the ordinary state for the first few seconds of every server, and it is
 *   never reported as an outcome of a completed verification; it exists so a
 *   caller that wants to look without waiting can.
 * - **ready** — every required provider resolved at the configured endpoint,
 *   every required model, variant and agent resolved, the default and small
 *   model selections are the configured ones, configuration isolation held,
 *   and nothing outside the approved set is enabled. The only state that
 *   permits engineering work.
 * - **mismatch** — the runtime resolved something other than what the Factory
 *   installed, or something the Factory did not approve is enabled. A
 *   permanent, configuration-shaped failure: waiting longer will not fix it,
 *   and neither would restarting.
 * - **timeout** — initialisation never completed within the deadline. The
 *   runtime was still resolving when the clock ran out, which is a different
 *   fact from having resolved the wrong thing.
 * - **failed** — a runtime or transport failure. The server stopped answering,
 *   the container could not be reached, the endpoint is no longer the process
 *   the Factory launched, or the handle addresses a server that is not this
 *   workspace's.
 *
 * Nothing here is a secret and nothing here is derived from one. The effective
 * configuration is an extract of named fields (see EffectiveConfiguration);
 * no response body, body fragment or body digest reaches this object, because
 * the native configuration routes resolve provider API keys into their
 * responses and a digest of such a body is still derived from the key.
 *
 * It establishes **resolution, not authentication**: that a provider resolved
 * at the endpoint it was configured with says nothing about whether the
 * credential behind it is accepted, whether that endpoint is reachable from
 * the container, or whether the model will execute a request. Readiness
 * verification makes no model call of any kind and therefore cannot know any
 * of that.
 */
final readonly class ServerReadiness
{
    public const INITIALISING = 'initialising';

    public const READY = 'ready';

    public const MISMATCH = 'mismatch';

    public const TIMEOUT = 'timeout';

    public const FAILED = 'failed';

    public function __construct(
        public string $workspaceId,
        public string $state,
        /** What the running runtime resolved, as far as readiness reads it. */
        public EffectiveConfiguration $effective,
        /** What was established, in the order it was established. @var array<int, string> */
        public array $checks = [],
        /** Why the runtime is not ready, as plain sentences. @var array<int, string> */
        public array $findings = [],
        /** How many times the runtime was asked. */
        public int $attempts = 0,
        /** How long verification took end to end, in milliseconds. */
        public int $elapsedMs = 0,
        /** The failure type, for a state of "failed". */
        public ?string $failure = null,
    ) {}

    /**
     * Whether engineering work may be submitted to this server.
     *
     * The one predicate anything that submits work is allowed to read, and it
     * is true for exactly one state. An absent answer, a slow answer and a
     * wrong answer are all "no".
     */
    public function engineeringReady(): bool
    {
        return $this->state === self::READY;
    }

    /** Whether asking again could change the answer. */
    public function transient(): bool
    {
        return $this->state === self::INITIALISING;
    }

    /** Whether this failure is one no amount of waiting will resolve. */
    public function permanent(): bool
    {
        return $this->state === self::MISMATCH;
    }

    /**
     * Why engineering work is being refused, as one sentence, or null when it
     * is not.
     */
    public function refusal(): ?string
    {
        return match ($this->state) {
            self::READY => null,
            self::INITIALISING => 'the runtime is still resolving its configuration and has not been waited for',
            self::MISMATCH => sprintf(
                'the running runtime resolved a configuration the Factory did not install: %s',
                implode('; ', $this->findings),
            ),
            self::TIMEOUT => sprintf(
                'the runtime did not finish initialising within the readiness deadline: %s',
                $this->findings === [] ? 'nothing further was reported' : implode('; ', $this->findings),
            ),
            default => sprintf(
                'the runtime or the transport failed during readiness verification: %s',
                implode('; ', $this->findings),
            ),
        };
    }

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'state' => $this->state,
            'engineering_ready' => $this->engineeringReady(),
            'attempts' => $this->attempts,
            'elapsed_ms' => $this->elapsedMs,
            'failure' => $this->failure,
            'findings' => $this->findings,
            'effective' => $this->effective->describe(),
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
