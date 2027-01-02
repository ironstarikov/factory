<?php

namespace App\OpenCode;

use Closure;

/**
 * How long each step of one invocation took, measured around the step.
 *
 * It calls what it is given, once, and returns or raises exactly what that
 * did. A step that raised is kept with how long it took to, and is marked as
 * not having finished.
 */
final class PhaseTimings
{
    public const PREPARATION = 'runtime_preparation';

    public const STARTUP = 'server_startup';

    public const READINESS = 'runtime_readiness';

    public const SUBSCRIPTION = 'event_subscription';

    public const SUBMISSION = 'prompt_submission';

    public const SUPERVISION = 'supervision';

    public const RECOVERY = 'evidence_recovery';

    public const CONCLUSION = 'conclusion_retrieval';

    public const SHUTDOWN = 'server_shutdown';

    public const MERGE = 'evidence_merge';

    public const PUBLICATION = 'publication_check';

    /** @var array<string, array{ms: int, finished: bool, requests: int, requests_ms: int}> */
    private array $phases = [];

    private ?RequestMeter $meter = null;

    private int $requests = 0;

    private int $requestsMs = 0;

    /** @param  int  $startedAt  An hrtime() reading from when the invocation began. */
    public function __construct(private readonly int $startedAt) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $step
     * @return T
     */
    public function measure(string $phase, Closure $step): mixed
    {
        $startedAt = hrtime(true);
        $finished = false;

        try {
            $result = $step();
            $finished = true;

            if ($result instanceof RunningServer) {
                // The requests that established the server were made over the
                // connection it came back with, so they are this step's.
                $this->meter = $result->connection->requests;
            }

            return $result;
        } finally {
            $requests = $this->meter->requests ?? 0;
            $waited = $this->meter->waitedMs ?? 0;

            $this->phases[$phase] = [
                'ms' => self::since($startedAt),
                'finished' => $finished,
                'requests' => $requests - $this->requests,
                'requests_ms' => $waited - $this->requestsMs,
            ];

            $this->requests = $requests;
            $this->requestsMs = $waited;
        }
    }

    /** @return array{total_ms: int, phases: array<string, array{ms: int, finished: bool, requests: int, requests_ms: int}>} */
    public function toArray(): array
    {
        return ['total_ms' => self::since($this->startedAt), 'phases' => $this->phases];
    }

    private static function since(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
