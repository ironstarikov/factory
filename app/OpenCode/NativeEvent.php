<?php

namespace App\OpenCode;

/**
 * The safe part of one native OpenCode event.
 *
 * Native events quote prompts, reasoning, tool arguments, tool output, file
 * patches and whatever a provider put in an error body — including, measured,
 * a rejected API key. So nothing is copied and then redacted. Each event type
 * names the fields that may be kept and the shape each must have, everything
 * else in the payload is never looked at, and {@see NativeFields} enforces it.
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

    private const PART = self::STEP + ['ordinal' => ['ordinal', 'integer']];

    private const INBOX = ['message' => ['inboxID', 'id']];

    /**
     * Event type => kept field => [path within the payload, required shape].
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    private const FIELDS = [
        'session.created' => NativeFields::SELECTION + [
            'parent_session' => ['parentID', 'session'],
            'runtime' => ['version', 'name'],
        ],
        'session.forked' => ['parent_session' => ['parentID', 'session']],
        'session.agent.selected' => NativeFields::SELECTION,
        'session.model.selected' => NativeFields::SELECTION,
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
        'session.execution.failed' => NativeFields::ERROR,
        'session.execution.interrupted' => ['reason' => ['reason', 'name']],

        'session.step.started' => self::STEP + NativeFields::SELECTION + ['started' => ['started', 'integer']],
        'session.step.first-token' => self::STEP,
        'session.step.streamed' => self::STEP,
        'session.step.ended' => self::STEP + NativeFields::USAGE + [
            'finish' => ['finish', 'name'],
            'raw_finish' => ['rawFinish', 'name'],
        ],
        'session.step.failed' => self::STEP + NativeFields::ERROR + NativeFields::USAGE,
        'session.retry.scheduled' => self::STEP + NativeFields::ERROR + [
            'attempt' => ['attempt', 'integer'],
            'retry_at' => ['at', 'integer'],
        ],
        'session.usage.updated' => NativeFields::USAGE,

        'session.text.started' => self::PART,
        'session.text.ended' => self::PART,
        'session.reasoning.started' => self::PART,
        'session.reasoning.ended' => self::PART,

        'session.tool.input.started' => self::TOOL,
        'session.tool.input.ended' => self::TOOL,
        'session.tool.called' => self::TOOL,
        'session.tool.progress' => self::TOOL,
        'session.tool.success' => self::TOOL,
        'session.tool.failed' => self::TOOL + NativeFields::ERROR,

        'session.compaction.started' => ['reason' => ['reason', 'name']],
        'session.compaction.ended' => ['reason' => ['reason', 'name']],
        'session.compaction.failed' => NativeFields::ERROR,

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

        $keep = function (array $from, array $fields) use ($secrets, &$withheld): array {
            return NativeFields::keep($from, $fields, $secrets, $withheld);
        };

        $session = null;

        foreach (self::SESSION_PATHS as $path) {
            $session ??= $keep($payload, ['session' => [$path, 'session']])['session'] ?? null;
        }

        $fields = $keep($payload, self::FIELDS[$type] ?? []);
        $envelope = $keep($event, [
            'aggregate' => ['durable.aggregateID', 'id'],
            'sequence' => ['durable.seq', 'count'],
            'id' => ['id', 'id'],
            'created' => ['created', 'count'],
        ]);

        $aggregate = $envelope['aggregate'] ?? null;
        $sequence = $envelope['sequence'] ?? null;

        return new self(
            id: $envelope['id'] ?? null,
            type: $type,
            createdAt: $envelope['created'] ?? null,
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
}
