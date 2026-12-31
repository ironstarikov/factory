<?php

namespace App\OpenCode;

/**
 * One OpenCode session, as the runtime that owns it reports it.
 *
 * **The runtime owns this, not the Factory.** There is no sessions table, no
 * conversation store, no message history of the Factory's own and no mirror of
 * any of it. OpenCode persists sessions in its own SQLite database under the
 * per-workspace data directory the Factory points `HOME` and the XDG variables
 * at, it runs its own 81 schema migrations there, and it addresses sessions by
 * its own `ses_…` identifiers. The feasibility study demonstrated that all four
 * sessions of an invocation — root and descendants — survived a server
 * restart with their costs and metadata intact, and that continuing one did
 * **not** re-execute its historical tool calls. Building a second record of
 * any of that would be building something that can disagree with the runtime.
 *
 * So this is a *reading* of a session and never a copy of one. It carries the
 * identifiers and the few fields the invocation boundary needs — which agent
 * and model the runtime says the session is on, where it lives, what the
 * Factory recorded in its metadata when it created it — and it is discarded
 * when the operation that read it ends. The only thing the Factory is expected
 * to keep on its own side is the session **id**, which 5.1.4d will record
 * durably; everything else is re-read from the runtime whenever it is needed.
 *
 * A session with a `parentID` is a native subagent's, created by the runtime
 * at the parent's own location. Those are read, never created and never
 * driven: preserving native subagent behaviour means leaving it alone.
 */
final readonly class NativeSession
{
    public function __construct(
        /** The native identifier, `ses_…`, and the only name this session has. */
        public string $id,
        /** The parent session, for a session the runtime created for a subagent. */
        public ?string $parentID,
        /** The directory the session belongs to, inside the container, as its own `location` reports it. */
        public ?string $directory,
        /** The agent the runtime says this session is on. */
        public ?string $agent,
        /** The model reference the runtime says this session is on, `provider/model` or with `#variant`. */
        public ?string $model,
        /** The title the runtime generated for it, when it has generated one. */
        public ?string $title,
        /**
         * How its last execution ended, as the runtime records it.
         *
         * `success` or `failed` against the pinned runtime — the study
         * measured a session carrying `outcome: "failed"` with the provider's
         * own message preserved after a 401. It is the **session's latest**
         * outcome and not the invocation's: a continued session carries the
         * outcome of whatever ran last, which is why completion detection
         * reads it alongside the session's update time rather than alone.
         */
        public ?string $outcome = null,
        /** Whatever the Factory recorded on it at creation. @var array<string, mixed> */
        public array $metadata = [],
        /** When the runtime created it, as it reports it. */
        public ?int $createdAt = null,
        /** When the runtime last updated it, as it reports it. */
        public ?int $updatedAt = null,
    ) {}

    /**
     * Read one session out of a native answer.
     *
     * Named fields only, and nothing is required beyond the identifier: the
     * routes are experimental, the Factory pins one runtime version and reads
     * what that version answers, and an absent optional field is reported as
     * absent rather than defaulted into something that looks like a fact.
     *
     * @param  array<mixed>  $payload  One session object, already unwrapped from its envelope.
     *
     * @throws OpenCodeException
     */
    public static function fromPayload(array $payload): self
    {
        $id = $payload['id'] ?? null;

        if (! is_string($id) || ! self::validIdentifier($id)) {
            throw OpenCodeException::sessionNotUnderstood(
                'the runtime\'s answer carried no usable session identifier'
            );
        }

        $metadata = $payload['metadata'] ?? [];

        return new self(
            id: $id,
            parentID: self::string($payload['parentID'] ?? null),
            // Measured against the real 2.7.0 runtime: the session's own
            // location is nested inside the session object, and is not the
            // response envelope several other routes carry.
            directory: self::string($payload['location']['directory'] ?? null),
            agent: self::string($payload['agent'] ?? null),
            model: self::modelReference($payload['model'] ?? null),
            title: self::string($payload['title'] ?? null),
            outcome: self::string($payload['outcome'] ?? null),
            metadata: is_array($metadata) ? $metadata : [],
            createdAt: self::timestamp($payload['time']['created'] ?? null),
            updatedAt: self::timestamp($payload['time']['updated'] ?? null),
        );
    }

    /**
     * Whether a string is shaped like a native session identifier.
     *
     * It is a URL path segment the moment it is used, so this is as much a
     * refusal of traversal and query injection as it is a sanity check: a
     * caller-supplied identifier reaches `GET /api/session/{id}` and anything
     * that is not `ses_` followed by alphanumerics never gets that far.
     */
    public static function validIdentifier(string $id): bool
    {
        return preg_match('/^ses_[A-Za-z0-9]{1,128}$/', $id) === 1;
    }

    /** Whether this session was created by a native subagent delegation. */
    public function isDescendant(): bool
    {
        return $this->parentID !== null;
    }

    /** The workspace the Factory recorded on it when it created it, when it did. */
    public function recordedWorkspaceId(): ?string
    {
        $recorded = $this->metadata[NativeSessions::WORKSPACE_KEY] ?? null;

        return is_string($recorded) && $recorded !== '' ? $recorded : null;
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
            'parent_id' => $this->parentID ?? 'none (this is a root session)',
            'directory' => $this->directory ?? 'not reported',
            'agent' => $this->agent ?? 'not reported',
            'model' => $this->model ?? 'not reported',
            'title' => $this->title ?? 'none generated yet',
            'outcome' => $this->outcome ?? 'none recorded',
            'workspace_id' => $this->recordedWorkspaceId() ?? 'not recorded',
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

    private static function timestamp(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    /**
     * A native model object as the reference an administrator writes.
     *
     * `{"providerID":"sim","id":"primary","variant":"high"}` reads back as
     * `sim/primary#high`, which is the only form the rest of the Factory —
     * configuration, authorisation, reporting — speaks.
     */
    private static function modelReference(mixed $model): ?string
    {
        if (! is_array($model)) {
            return self::string($model);
        }

        $provider = self::string($model['providerID'] ?? null);
        $id = self::string($model['id'] ?? null);

        if ($provider === null || $id === null) {
            return null;
        }

        $variant = self::string($model['variant'] ?? null);

        // Measured: a session created without a variant comes back reporting
        // "default", which is the runtime saying "none" and not the name of a
        // variant any administrator declared.
        return $variant === null || $variant === 'default'
            ? $provider.'/'.$id
            : $provider.'/'.$id.'#'.$variant;
    }
}
