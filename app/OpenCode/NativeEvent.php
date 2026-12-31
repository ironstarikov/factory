<?php

namespace App\OpenCode;

/**
 * The safe part of one native OpenCode event.
 *
 * Native events quote prompts, reasoning, tool arguments, tool output, file
 * patches and whatever a provider put in an error body — including, measured,
 * a rejected API key. So nothing is copied and then redacted. Each event type
 * names the fields that may be kept and the shape each must have, and
 * everything else in the payload is never looked at.
 *
 * The shape matters as much as the name. A tool name is chosen by a model and
 * a finish reason by a provider, so an allowlisted field still has to *be* an
 * identifier, a count, an amount, a timestamp or a flag. One that is not is
 * withheld, and its name is recorded so that its absence is not mistaken for
 * the runtime having said nothing.
 *
 * A type that is not listed here is kept, as its envelope: identifier, type,
 * time, aggregate, sequence and session. The runtime declares over a hundred
 * types and will add more, and an unknown one is still evidence that something
 * happened. Nothing here says what any event means.
 */
final readonly class NativeEvent
{
    /** The runtime's own confirmation that a subscription is live. */
    public const CONNECTED = 'server.connected';

    private const STEP = ['message' => ['assistantMessageID', 'id']];

    private const TOOL = self::STEP + [
        'call' => ['id', 'id'],
        'tool' => ['name', 'name'],
        'executed' => ['executed', 'flag'],
        'status' => ['metadata.status', 'name'],
        'exit' => ['metadata.exit', 'integer'],
        'truncated' => ['metadata.truncated', 'flag'],
        // A delegation is a tool call, and this is the session it created.
        'child_session' => ['metadata.sessionID', 'session'],
        'shell' => ['metadata.shellID', 'id'],
    ];

    /** Never the message or the response body: providers quote credentials in both. */
    private const ERROR = [
        'error' => ['error.type', 'name'],
        'error_status' => ['error.status', 'integer'],
    ];

    private const USAGE = [
        'tokens_input' => ['tokens.input', 'integer'],
        'tokens_output' => ['tokens.output', 'integer'],
        'tokens_reasoning' => ['tokens.reasoning', 'integer'],
        'tokens_cache_read' => ['tokens.cache.read', 'integer'],
        'tokens_cache_write' => ['tokens.cache.write', 'integer'],
        'cost' => ['cost', 'amount'],
    ];

    private const SELECTION = [
        'agent' => ['agent', 'name'],
        'model' => ['model.id', 'name'],
        'provider' => ['model.providerID', 'name'],
        'variant' => ['model.variant', 'name'],
    ];

    private const PART = self::STEP + ['ordinal' => ['ordinal', 'integer']];

    private const INBOX = ['message' => ['inboxID', 'id']];

    /**
     * Event type => kept field => [path within the payload, required shape].
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    private const FIELDS = [
        'session.created' => self::SELECTION + [
            'parent_session' => ['parentID', 'session'],
            'runtime' => ['version', 'name'],
        ],
        'session.forked' => ['parent_session' => ['parentID', 'session']],
        'session.agent.selected' => self::SELECTION,
        'session.model.selected' => self::SELECTION,
        'session.renamed' => [],
        'session.deleted' => [],
        'session.idle' => [],
        'session.instructions.updated' => [],
        'session.metadata.updated' => [],
        'session.synthetic' => [],

        'session.inbox.enqueued' => self::INBOX + [
            'kind' => ['item.type', 'name'],
            'delivery' => ['item.delivery', 'name'],
        ],
        'session.inbox.delivered' => self::INBOX,
        'session.inbox.cancelled' => self::INBOX,

        'session.execution.started' => [],
        'session.execution.succeeded' => [],
        'session.execution.failed' => self::ERROR,
        'session.execution.interrupted' => ['reason' => ['reason', 'name']],

        'session.step.started' => self::STEP + self::SELECTION + ['started' => ['started', 'integer']],
        'session.step.first-token' => self::STEP,
        'session.step.streamed' => self::STEP,
        'session.step.ended' => self::STEP + self::USAGE + [
            'finish' => ['finish', 'name'],
            'raw_finish' => ['rawFinish', 'name'],
        ],
        'session.step.failed' => self::STEP + self::ERROR + self::USAGE,
        'session.retry.scheduled' => self::STEP + self::ERROR + [
            'attempt' => ['attempt', 'integer'],
            'retry_at' => ['at', 'integer'],
        ],
        'session.usage.updated' => self::USAGE,

        'session.text.started' => self::PART,
        'session.text.ended' => self::PART,
        'session.reasoning.started' => self::PART,
        'session.reasoning.ended' => self::PART,

        'session.tool.input.started' => self::TOOL,
        'session.tool.input.ended' => self::TOOL,
        'session.tool.called' => self::TOOL,
        'session.tool.progress' => self::TOOL,
        'session.tool.success' => self::TOOL,
        'session.tool.failed' => self::TOOL + self::ERROR,

        'session.compaction.started' => ['reason' => ['reason', 'name']],
        'session.compaction.ended' => ['reason' => ['reason', 'name']],
        'session.compaction.failed' => self::ERROR,

        'experimental.job.updated' => [
            'job' => ['info.id', 'id'],
            'kind' => ['info.kind', 'name'],
            'status' => ['info.status', 'name'],
            'child_session' => ['info.childSessionID', 'session'],
            'agent' => ['info.agent', 'name'],
            'started' => ['info.time.started', 'integer'],
            'completed' => ['info.time.completed', 'integer'],
        ],
        'shell.created' => [
            'shell' => ['info.id', 'id'],
            'call' => ['info.metadata.callID', 'id'],
            'status' => ['info.status', 'name'],
            'started' => ['info.time.started', 'integer'],
        ],
        'shell.exited' => [
            'shell' => ['id', 'id'],
            'status' => ['status', 'name'],
            'exit' => ['exit', 'integer'],
        ],
        // The action is which tool is waiting; the resources beside it are
        // the model's own command and are not kept.
        'permission.asked' => ['permission' => ['id', 'id'], 'action' => ['action', 'name']],
        'permission.replied' => ['permission' => ['id', 'id'], 'reply' => ['reply', 'name']],
        'permission.rejected' => ['permission' => ['id', 'id']],
        self::CONNECTED => ['stream' => ['stream', 'id']],
    ];

    /** Where a session may be named, in the order they are believed. */
    private const SESSION_PATHS = ['sessionID', 'info.sessionID', 'info.metadata.sessionID'];

    /**
     * @param  array<string, bool|float|int|string>  $fields
     * @param  array<int, string>  $withheld
     */
    private function __construct(
        /** The native `evt_…` identifier, when it had a usable one. */
        public ?string $id,
        public string $type,
        /** The runtime's clock, in epoch milliseconds. */
        public ?int $createdAt,
        /** What the sequence below is a sequence *of*. */
        public ?string $aggregateId,
        /** Position within that aggregate and nothing wider: there is no order across sessions. */
        public ?int $sequence,
        public ?string $sessionId,
        /** Whether the Factory knows this type, and so read any of its payload. */
        public bool $recognised,
        public array $fields,
        /** Kept fields that were present and were not what they had to be. */
        public array $withheld,
    ) {}

    /**
     * Read one event, or say in one word why it is not one.
     *
     * @param  array<int, string>  $secrets  Values that may never be recorded, whatever field they turn up in.
     */
    public static function read(string $data, array $secrets = []): self|string
    {
        $event = json_decode($data, true);

        if (! is_array($event)) {
            return 'invalid_json';
        }

        $type = $event['type'] ?? null;

        if (! is_string($type) || preg_match('/^[a-z][a-z0-9._-]{0,99}$/D', $type) !== 1) {
            return 'no_event_type';
        }

        $payload = is_array($event['data'] ?? null) ? $event['data'] : [];
        $withheld = [];

        $keep = function (string $name, array $from, string $path, string $shape) use ($secrets, &$withheld) {
            $value = data_get($from, $path);

            if ($value === null) {
                return null;
            }

            if (self::hasShape($value, $shape) && ! self::carriesSecret($value, $secrets)) {
                return $value;
            }

            $withheld[] = $name;

            return null;
        };

        $session = null;

        foreach (self::SESSION_PATHS as $path) {
            $session ??= $keep('session', $payload, $path, 'session');
        }

        $fields = [];

        foreach (self::FIELDS[$type] ?? [] as $name => [$path, $shape]) {
            $value = $keep($name, $payload, $path, $shape);

            if ($value !== null) {
                $fields[$name] = $value;
            }
        }

        $aggregate = $keep('aggregate', $event, 'durable.aggregateID', 'id');
        $sequence = $keep('sequence', $event, 'durable.seq', 'count');

        return new self(
            id: $keep('id', $event, 'id', 'id'),
            type: $type,
            createdAt: $keep('created', $event, 'created', 'count'),
            // Half a durable position is not one.
            aggregateId: $sequence === null ? null : $aggregate,
            sequence: $aggregate === null ? null : $sequence,
            sessionId: $session,
            recognised: array_key_exists($type, self::FIELDS),
            fields: $fields,
            withheld: array_values(array_unique($withheld)),
        );
    }

    /**
     * Whether this is one fragment of streamed content.
     *
     * A fragment is content and nothing else, there may be one per token, and
     * the boundaries around it are durable events of their own.
     */
    public function isFragment(): bool
    {
        return str_ends_with($this->type, '.delta');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'type' => $this->type,
            'created' => $this->createdAt,
            'aggregate' => $this->aggregateId,
            'seq' => $this->sequence,
            'session' => $this->sessionId,
            'recognised' => $this->recognised ? null : false,
            'fields' => $this->fields === [] ? null : $this->fields,
            'withheld' => $this->withheld === [] ? null : $this->withheld,
        ], fn (mixed $value) => $value !== null);
    }

    private static function hasShape(mixed $value, string $shape): bool
    {
        return match ($shape) {
            'session' => is_string($value) && preg_match('/^ses_[A-Za-z0-9]{1,96}$/D', $value) === 1,
            'id' => is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:|-]{0,127}$/D', $value) === 1,
            'name' => is_string($value) && preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,127}$#D', $value) === 1,
            'integer' => is_int($value),
            'count' => is_int($value) && $value >= 0,
            'amount' => is_int($value) || (is_float($value) && is_finite($value)),
            'flag' => is_bool($value),
            default => false,
        };
    }

    /** @param  array<int, string>  $secrets */
    private static function carriesSecret(mixed $value, array $secrets): bool
    {
        if (is_string($value)) {
            foreach ($secrets as $secret) {
                if ($secret !== '' && str_contains($value, $secret)) {
                    return true;
                }
            }
        }

        return false;
    }
}
