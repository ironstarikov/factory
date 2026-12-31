<?php

namespace App\OpenCode;

/**
 * One background job the runtime is carrying, as it reports it.
 *
 * The feasibility study established why this route matters more than any
 * session-level signal: **subagents run in the background**. The `subagent`
 * tool's own description says the call "returns immediately with a sessionID",
 * which is the root cause of the completion trap — the parent's execution
 * ends, the parent reports success, and the work it delegated is still
 * running inside a job the parent is no longer waiting on.
 *
 * Measured shape, from `GET /api/experimental/job` and from the
 * `experimental.job.updated` events captured during the subagent experiment:
 *
 * ```json
 * {"kind":"subagent","id":"ses_…child","sessionID":"ses_…parent",
 *  "status":"running","title":"beta half","time":{"started":1798614145734}}
 * ```
 *
 * Two things about that are load-bearing. The job's `sessionID` is the
 * **parent**, not the child, so a job is also a statement about the session
 * tree: it names a descendant the session list may not have caught up with
 * yet. And the child is named by `childSessionID` where the runtime reports
 * one and by the job's own `id` where it does not — both are read, because
 * discovering one descendant late is the difference between completion and
 * truncation.
 *
 * ## Unknown means outstanding
 *
 * A status this does not recognise is treated as *still running*. That is the
 * only safe direction: the job vocabulary is experimental and unpinned, a new
 * status read as terminal would end an observation while work continued, and
 * a new status read as outstanding merely costs a settling window. The
 * terminal set is therefore enumerated explicitly and everything else is work
 * in progress.
 */
final readonly class NativeJob
{
    /** Statuses that are the end of a job, and the only ones treated as such. */
    private const TERMINAL = ['completed', 'complete', 'succeeded', 'success', 'done',
        'failed', 'error', 'cancelled', 'canceled', 'aborted', 'interrupted'];

    /** Terminal statuses that are the end of a job and also a failure of one. */
    private const UNSUCCESSFUL = ['failed', 'error', 'cancelled', 'canceled', 'aborted', 'interrupted'];

    public function __construct(
        /** The job's own native identifier. For a subagent job this is the child session. */
        public string $id,
        /** What kind of job it is: `subagent` is the one that matters here. */
        public ?string $kind,
        /** The status the runtime reports, verbatim and uninterpreted. */
        public ?string $status,
        /** The session the job belongs to — the **parent**, for a subagent job. */
        public ?string $sessionId,
        /** The session the job is running, when the runtime names one separately. */
        public ?string $childSessionId,
        /** The job's title, which is the delegation's own description. */
        public ?string $title = null,
        /** When the runtime started it. */
        public ?int $startedAt = null,
        /** When the runtime finished it, when it has. */
        public ?int $completedAt = null,
    ) {}

    /**
     * Read one job out of a native answer.
     *
     * Both shapes the runtime was measured using are read: the job object
     * itself, and the `{"info":{…}}` wrapper the `experimental.job.updated`
     * event carries.
     *
     * @param  array<mixed>  $payload
     */
    public static function fromPayload(array $payload): ?self
    {
        if (is_array($payload['info'] ?? null)) {
            $payload = $payload['info'];
        }

        $id = $payload['id'] ?? null;

        if (! is_string($id) || $id === '') {
            return null;
        }

        $time = is_array($payload['time'] ?? null) ? $payload['time'] : [];

        return new self(
            id: $id,
            kind: self::string($payload['kind'] ?? null),
            status: self::string($payload['status'] ?? null),
            sessionId: self::sessionId($payload['sessionID'] ?? null),
            childSessionId: self::sessionId($payload['childSessionID'] ?? null)
                ?? self::sessionId($payload['childSessionId'] ?? null),
            title: self::string($payload['title'] ?? null),
            startedAt: self::timestamp($time['started'] ?? null),
            completedAt: self::timestamp($time['completed'] ?? null),
        );
    }

    /** Whether this job is still work the runtime has to finish. */
    public function outstanding(): bool
    {
        return $this->status === null
            || ! in_array(strtolower($this->status), self::TERMINAL, true);
    }

    /** Whether this job ended in something other than success. */
    public function unsuccessful(): bool
    {
        return $this->status !== null && in_array(strtolower($this->status), self::UNSUCCESSFUL, true);
    }

    /**
     * Every session this job names: its own, its parent's, and its child's.
     *
     * @return array<int, string>
     */
    public function sessions(): array
    {
        return array_values(array_unique(array_filter([
            self::sessionId($this->id),
            $this->sessionId,
            $this->childSessionId,
        ], fn (?string $id) => $id !== null)));
    }

    /** The session this job is actually running, as best the runtime names it. */
    public function worksOn(): ?string
    {
        return $this->childSessionId ?? self::sessionId($this->id);
    }

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind ?? 'not reported',
            'status' => $this->status ?? 'not reported',
            'session_id' => $this->sessionId ?? 'not reported',
            'child_session_id' => $this->childSessionId ?? 'not reported separately',
            'title' => $this->title ?? 'none',
            'outstanding' => $this->outstanding(),
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function sessionId(mixed $value): ?string
    {
        return is_string($value) && NativeSession::validIdentifier($value) ? $value : null;
    }

    private static function timestamp(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }
}
