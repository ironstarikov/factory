<?php

namespace App\OpenCode;

/**
 * One event off a native OpenCode SSE response, as it arrived.
 *
 * Deliberately not interpreted. This milestone carries engineering events; it
 * does not read them, classify them, reconcile them or persist them. So there
 * is no event-type enumeration here, no payload schema, no durable sequence
 * handling and no session correlation — the `data` field is the exact bytes
 * between the "data: " prefix and the blank line that ended the event, and
 * what those bytes mean is the next milestone's question.
 *
 * The one piece of structure is the SSE framing itself, because framing is a
 * transport concern: a chunk boundary may fall anywhere, including inside a
 * field name, and a consumer that split on arbitrary reads would see
 * corrupted events rather than fewer of them.
 *
 * A heartbeat is an event too. The native stream emits bare ":" comment lines
 * to keep the connection alive, and they arrive here as comments rather than
 * being swallowed, because "the stream is quiet" and "the stream is gone" are
 * different facts and only one of them is a disconnection.
 */
final readonly class ServerSentEvent
{
    public function __construct(
        /** The "event:" field, when the frame carried one. */
        public ?string $type,
        /** The "id:" field, when the frame carried one. */
        public ?string $id,
        /** The concatenated "data:" lines, newline-joined as the format requires. */
        public string $data,
        /** The ":" comment lines in the frame, which is how a heartbeat arrives. */
        public ?string $comment,
        /** The frame exactly as it came off the wire, without its terminating blank line. */
        public string $raw,
    ) {}

    /** Whether this frame is only a keep-alive and carries no event at all. */
    public function isHeartbeat(): bool
    {
        return $this->data === '' && $this->comment !== null;
    }

    /**
     * What an operator may be shown.
     *
     * The data is not included. Engineering events quote repository content,
     * tool output and model responses, and none of that belongs in a Factory
     * log by default.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'type' => $this->type,
            'id' => $this->id,
            'heartbeat' => $this->isHeartbeat(),
            'data_bytes' => strlen($this->data),
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
