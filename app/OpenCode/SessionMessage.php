<?php

namespace App\OpenCode;

/**
 * One message in a native session, as the runtime reports it.
 *
 * Read-only, and a reading rather than a record: the runtime stores the
 * conversation, the Factory does not, and nothing here is persisted. It exists
 * so that "the prompt was accepted and here is what the session now contains"
 * is something an operator and a test can establish without a conversation
 * store of the Factory's own.
 *
 * Shaped the way the pinned runtime actually answers
 * `GET /api/session/{id}/message`, which was read out of its own OpenAPI
 * document and then confirmed against a live server:
 *
 * - a message is **flat**, with a `type` and no `role`: `user`, `assistant`,
 *   `idle`, `system`, `synthetic`, `shell`, `skill`, `compaction`,
 *   `agent-switched`, `model-switched` and `location-switched` all appear in
 *   one list;
 * - a **user** message carries its `text` directly, and the `metadata` the
 *   Factory submitted with it, verbatim;
 * - an **assistant** message carries `agent`, a `model` reference object, and
 *   a `content` array of `{"type":"text"|"reasoning"|"tool"}` entries;
 * - the runtime answers **newest first** by default, which is why the
 *   operation that reads them asks for ascending order explicitly.
 *
 * **No accounting is read here.** Assistant messages carry `cost` and
 * `tokens`, and reading them into this object would be the beginning of a
 * second, unreconciled set of books; economic accounting is 5.1.6's, against
 * the runtime's own stats routes, and this deliberately leaves those fields
 * where they are.
 */
final readonly class SessionMessage
{
    public function __construct(
        /** The native message identifier. */
        public string $id,
        /** The native message type: `user`, `assistant`, `idle` and the rest. */
        public string $type,
        /** The agent that produced it, when the runtime says. */
        public ?string $agent,
        /** The model that produced it, as `provider/model`, when the runtime says. */
        public ?string $model,
        /** Its text content: a user message's own, or every text part of an assistant's. */
        public string $text = '',
        /** The kinds of content it carries, in order of first appearance. @var array<int, string> */
        public array $parts = [],
        /** The names of the tools it called, in order. @var array<int, string> */
        public array $tools = [],
        /** Whatever the Factory recorded on it when it submitted it. @var array<string, mixed> */
        public array $metadata = [],
        /** When the runtime created it. */
        public ?int $createdAt = null,
    ) {}

    /**
     * Read one message out of a native answer.
     *
     * @param  array<mixed>  $payload
     */
    public static function fromPayload(array $payload): ?self
    {
        $id = $payload['id'] ?? null;

        if (! is_string($id) || $id === '') {
            return null;
        }

        $text = [];
        $kinds = [];
        $tools = [];

        if (is_string($payload['text'] ?? null)) {
            $text[] = $payload['text'];
            $kinds[] = 'text';
        }

        foreach (is_array($payload['content'] ?? null) ? $payload['content'] : [] as $part) {
            if (! is_array($part)) {
                continue;
            }

            $kind = is_string($part['type'] ?? null) ? $part['type'] : 'unknown';

            if (! in_array($kind, $kinds, true)) {
                $kinds[] = $kind;
            }

            if ($kind === 'text' && is_string($part['text'] ?? null)) {
                $text[] = $part['text'];
            }

            if ($kind === 'tool' && is_string($part['name'] ?? null)) {
                $tools[] = $part['name'];
            }
        }

        $metadata = $payload['metadata'] ?? [];

        return new self(
            id: $id,
            type: is_string($payload['type'] ?? null) ? $payload['type'] : 'unknown',
            agent: is_string($payload['agent'] ?? null) ? $payload['agent'] : null,
            model: self::modelReference($payload['model'] ?? null),
            text: implode("\n", $text),
            parts: $kinds,
            tools: $tools,
            metadata: is_array($metadata) ? $metadata : [],
            createdAt: is_int($payload['time']['created'] ?? null) ? $payload['time']['created'] : null,
        );
    }

    /** The message's text, shortened for a single line of output. */
    public function summary(int $length = 160): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $this->text) ?? '');

        if ($text === '') {
            return $this->tools !== []
                ? 'tool call: '.implode(', ', $this->tools)
                : ($this->parts === [] ? '(no content)' : '('.implode(', ', $this->parts).')');
        }

        return mb_strlen($text) <= $length ? $text : mb_substr($text, 0, $length - 1).'…';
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
            'type' => $this->type,
            'agent' => $this->agent ?? 'not reported',
            'model' => $this->model ?? 'not reported',
            'parts' => $this->parts,
            'tools' => $this->tools,
            'text_bytes' => strlen($this->text),
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }

    /** A native model object as the reference an administrator writes. */
    private static function modelReference(mixed $model): ?string
    {
        if (! is_array($model)) {
            return is_string($model) && $model !== '' ? $model : null;
        }

        $provider = $model['providerID'] ?? null;
        $id = $model['id'] ?? null;

        if (! is_string($provider) || ! is_string($id) || $provider === '' || $id === '') {
            return null;
        }

        $variant = $model['variant'] ?? null;

        return is_string($variant) && $variant !== '' && $variant !== 'default'
            ? $provider.'/'.$id.'#'.$variant
            : $provider.'/'.$id;
    }
}
