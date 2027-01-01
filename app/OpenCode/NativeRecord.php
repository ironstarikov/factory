<?php

namespace App\OpenCode;

/**
 * The safe part of one record the runtime persisted.
 *
 * The persisted counterpart of {@see NativeEvent}, under the same rule: named
 * fields of a required shape, and nothing else is ever looked at. A persisted
 * message holds the whole prompt, the reasoning, each tool's arguments and
 * output, and — measured — the key a provider rejected, twice.
 *
 * What the kinds are, measured against the pinned runtime:
 *
 * - An `assistant` message **is one model step**. It has the step's own usage,
 *   cost, model and outcome, and its identifier is the one every event about
 *   that step carries. That shared identifier is what makes the two sources
 *   comparable at all.
 * - An `idle` message is the end of one execution of the session, with how it
 *   ended. It shares no identifier with the event that announced the same thing.
 * - A `compaction` message is the runtime summarising a session, with what that
 *   used and on which model. Its summary is never looked at.
 * - A `user` message is a submission: the Factory's in a root session, and a
 *   parent's delegation in a descendant.
 */
final readonly class NativeRecord
{
    public const SESSION = 'session';

    public const STEP = 'step';

    public const SUBMISSION = 'submission';

    public const EXECUTION = 'execution';

    /** A model call that is no step, with the usage of every attempt it took. */
    public const COMPACTION = 'compaction';

    /** Kept as a type and a time: background results and whatever is added next. */
    public const OTHER = 'other';

    private const TIMES = ['created' => ['time.created', 'count']];

    private const FIELDS = [
        self::SESSION => NativeFields::SELECTION + NativeFields::USAGE + [
            'parent_session' => ['parentID', 'session'],
            'outcome' => ['outcome', 'name'],
            'updated' => ['time.updated', 'count'],
        ],
        self::STEP => NativeFields::SELECTION + NativeFields::USAGE + NativeFields::ERROR + [
            'finish' => ['finish', 'name'],
            'raw_finish' => ['rawFinish', 'name'],
            'first_token' => ['time.firstToken', 'count'],
            'streamed' => ['time.streamed', 'count'],
            'completed' => ['time.completed', 'count'],
        ],
        self::EXECUTION => NativeFields::ERROR + ['outcome' => ['outcome', 'name']],
        self::COMPACTION => NativeFields::USAGE + NativeFields::ERROR + [
            'status' => ['status', 'name'],
            'model' => ['model.id', 'name'],
            'provider' => ['model.providerID', 'name'],
            'variant' => ['model.variant', 'name'],
        ],
        self::SUBMISSION => [],
        self::OTHER => [],
    ];

    private const TOOL = [
        'call' => ['id', 'id'],
        'tool' => ['name', 'name'],
        'executed' => ['executed', 'flag'],
        'status' => ['state.status', 'name'],
        'exit' => ['state.metadata.exit', 'integer'],
        'truncated' => ['state.metadata.truncated', 'flag'],
        // A delegation is a tool call, and this is the session it created or resumed.
        'child_session' => ['state.metadata.sessionID', 'session'],
        'shell' => ['state.metadata.shellID', 'id'],
        'error' => ['state.error.type', 'name'],
        'created' => ['time.created', 'count'],
        'ran' => ['time.ran', 'count'],
        'completed' => ['time.completed', 'count'],
    ];

    /**
     * @param  array<string, bool|float|int|string>  $fields
     * @param  array<int, array<string, mixed>>  $tools
     * @param  array<int, string>  $withheld
     */
    private function __construct(
        public string $kind,
        public string $id,
        /** The runtime's clock, in epoch milliseconds. */
        public ?int $createdAt,
        public array $fields,
        /** Every tool call of a step, in the order it made them. */
        public array $tools,
        /** Kept fields that were present and were not what they had to be. */
        public array $withheld,
    ) {}

    /**
     * @param  array<mixed>  $payload  One session, already out of its envelope.
     * @param  array<int, string>  $secrets
     */
    public static function session(array $payload, array $secrets = []): ?self
    {
        return self::read(self::SESSION, 'session', $payload, $secrets);
    }

    /**
     * @param  array<mixed>  $payload  One message, already out of its envelope.
     * @param  array<int, string>  $secrets
     */
    public static function message(array $payload, array $secrets = []): ?self
    {
        return self::read(match ($payload['type'] ?? null) {
            'assistant' => self::STEP,
            'user' => self::SUBMISSION,
            'idle' => self::EXECUTION,
            'compaction' => self::COMPACTION,
            default => self::OTHER,
        }, 'id', $payload, $secrets);
    }

    /** What it recorded, without its tools. @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter(
            ['id' => $this->id, 'created' => $this->createdAt] + $this->fields + ['withheld' => $this->withheld],
            fn (mixed $value) => $value !== null && $value !== [],
        );
    }

    /**
     * Whether a shell call was an attempt to publish, and of which kind.
     *
     * The one place an argument is looked at, and nothing of it is kept: what
     * comes out is a flag. It says what the agent tried, never what happened.
     *
     * @param  array<mixed>  $part
     * @return array<string, true>
     */
    private static function publishing(array $part): array
    {
        $command = ($part['name'] ?? null) === 'shell' ? data_get($part, 'state.input.command') : null;

        return ! is_string($command) ? [] : array_filter([
            'publishing_push' => preg_match('/\bgit(?:\s+-\S+(?:\s+[^-\s]\S*)?)*\s+push\b/', $command) === 1,
            'publishing_pull_request' => preg_match('/\bgh\s+pr\s+create\b/', $command) === 1,
        ]);
    }

    /**
     * A record nobody can name is one nobody can deduplicate, so it is null
     * rather than half a record, and the caller says that it was there.
     *
     * @param  array<mixed>  $payload
     * @param  array<int, string>  $secrets
     */
    private static function read(string $kind, string $identifier, array $payload, array $secrets): ?self
    {
        $withheld = [];
        $id = NativeFields::keep($payload, ['id' => ['id', $identifier]], $secrets, $withheld)['id'] ?? null;

        if ($id === null) {
            return null;
        }

        $created = NativeFields::keep($payload, self::TIMES, $secrets, $withheld)['created'] ?? null;
        $fields = NativeFields::keep($payload, self::FIELDS[$kind], $secrets, $withheld);
        $tools = [];

        foreach ($kind === self::STEP && is_array($payload['content'] ?? null) ? $payload['content'] : [] as $part) {
            if (! is_array($part) || ($part['type'] ?? null) !== 'tool') {
                continue;
            }

            $refused = [];
            $tool = NativeFields::keep($part, self::TOOL, $secrets, $refused);
            $tools[] = $tool + self::publishing($part) + ($refused === [] ? [] : ['withheld' => $refused]);
        }

        return new self($kind, (string) $id, $created, $fields, $tools, $withheld);
    }
}
