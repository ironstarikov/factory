<?php

namespace App\OpenCode;

/**
 * One thing the runtime is waiting for a human to answer.
 *
 * Two kinds, read from two native routes — `GET /api/permission/request` and
 * `GET /api/session/{id}/form` — and carried as one type because they mean the
 * same thing to completion detection: **the session is not working, it is
 * waiting**, and the difference between those two is the difference between
 * an invocation that will finish on its own and one that never will.
 *
 * The study measured the trap directly: a session with an unsatisfied
 * permission request reports `running` indefinitely. An observer that only
 * watched activity would wait out its whole ceiling and then report a timeout,
 * which is a true statement about the clock and a false one about the work.
 *
 * **Nothing here answers anything.** No permission is approved, no form is
 * filled in and no reply route is called, by this class or by anything that
 * reads it. A pending interaction is reported, with its native identifiers, so
 * that a human or a later strategy can decide — and until one does, the
 * invocation is *blocked*, which is its own outcome and not a failure.
 */
final readonly class PendingInteraction
{
    /** A tool permission the runtime is waiting to have granted or refused. */
    public const PERMISSION = 'permission';

    /** A structured form the runtime is waiting to have answered. */
    public const FORM = 'form';

    public function __construct(
        /** Which native route this came from: a permission request or a session form. */
        public string $kind,
        /** Its own native identifier, `per_…` for a permission. */
        public string $id,
        /** The session that is waiting. */
        public ?string $sessionId,
        /** What it is asking about, as the runtime titles it. */
        public ?string $title = null,
        /** The tool or pattern it concerns, when the runtime names one. */
        public ?string $concerns = null,
        /** When it was raised. */
        public ?int $createdAt = null,
    ) {}

    /**
     * Read one pending interaction out of a native answer.
     *
     * Measured against the real pinned runtime, a pending permission is
     *
     * ```json
     * {"id":"per_2cad7b629001BGhigHNPvl1PvV","sessionID":"ses_…",
     *  "action":"shell","resources":["echo … > EXPERIMENT_SHELL.txt"],
     *  "save":["echo *"],"source":{"type":"tool","messageID":"msg_…"}}
     * ```
     *
     * — so it carries no `title` at all, and what a human actually needs to
     * see is the **action and the resource**: which tool, and what it wants to
     * do with it. That pair becomes `concerns`, truncated, because it is the
     * model's own text and a blocked invocation's report is not a transcript.
     * A form carries `id`, `sessionID` and its own `title`.
     *
     * Nothing here is required to be complete: an entry with no session is
     * still an entry, and is still something waiting.
     *
     * @param  array<mixed>  $payload
     */
    public static function fromPayload(string $kind, array $payload): ?self
    {
        $id = $payload['id'] ?? null;

        if (! is_string($id) || $id === '') {
            return null;
        }

        $time = is_array($payload['time'] ?? null) ? $payload['time'] : [];

        return new self(
            kind: $kind,
            id: $id,
            sessionId: self::sessionId($payload['sessionID'] ?? null)
                ?? self::sessionId($payload['sessionId'] ?? null),
            title: self::string($payload['title'] ?? null),
            concerns: self::concerns($payload),
            createdAt: self::timestamp($time['created'] ?? null) ?? self::timestamp($payload['created'] ?? null),
        );
    }

    /**
     * What this is asking about, in one short phrase.
     *
     * @param  array<mixed>  $payload
     */
    private static function concerns(array $payload): ?string
    {
        $action = self::string($payload['action'] ?? null)
            ?? self::string($payload['type'] ?? null)
            ?? self::string($payload['tool'] ?? null);

        $resources = $payload['resources'] ?? $payload['pattern'] ?? null;
        $resources = is_array($resources)
            ? implode(', ', array_filter($resources, 'is_string'))
            : (is_string($resources) ? $resources : '');

        $resources = trim(preg_replace('/\s+/', ' ', $resources) ?? '');

        if ($resources !== '' && mb_strlen($resources) > 120) {
            $resources = mb_substr($resources, 0, 119).'…';
        }

        return match (true) {
            $action !== null && $resources !== '' => $action.': '.$resources,
            $action !== null => $action,
            $resources !== '' => $resources,
            default => null,
        };
    }

    /** One sentence naming what is being waited for. */
    public function summary(): string
    {
        return sprintf(
            'a %s (%s) raised by session %s%s',
            $this->kind,
            $this->id,
            $this->sessionId ?? 'not reported',
            $this->title === null && $this->concerns === null
                ? ''
                : sprintf(' concerning %s', $this->concerns ?? (string) $this->title),
        );
    }

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'kind' => $this->kind,
            'id' => $this->id,
            'session_id' => $this->sessionId ?? 'not reported',
            'title' => $this->title ?? 'none',
            'concerns' => $this->concerns ?? 'not reported',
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
