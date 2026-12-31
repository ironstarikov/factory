<?php

namespace App\OpenCode;

use Closure;
use Generator;
use Illuminate\Contracts\Process\InvokedProcess;

/**
 * One open native SSE response, consumed incrementally.
 *
 * A stream is two processes, not one, and almost everything here follows from
 * that. The host-side "docker exec" client is what this object reads from; the
 * in-container OpenCode client is what actually holds the HTTP connection. The
 * two come apart in the worst way: **killing the host-side client does not
 * stop the in-container process.** That was measured against a real container,
 * not assumed — the client was signalled, the host handle went away, and the
 * in-container "opencode api … GET /api/event" was still there holding its
 * connection open afterwards. So closing a stream means terminating a process
 * inside the container, by its own marker, and establishing that it is gone.
 *
 * What closing a stream must *not* do is the other half. It must not stop the
 * server, and it must not be read as cancelling engineering work: a consumer
 * that has seen enough events, or whose own invocation is ending, is making a
 * statement about its subscription and about nothing else. The marker variable
 * a stream carries is therefore a different name from the one the server
 * lifecycle marks its process with, which is what makes "terminate everything
 * carrying this stream's marker" an operation that cannot reach the server
 * even in principle.
 *
 * Framing is handled here because framing is a transport concern. A read
 * returns whatever bytes happen to have arrived, so a chunk boundary may fall
 * anywhere — mid-field, mid-JSON, between the two newlines that end a frame.
 * Bytes are therefore buffered and only complete frames are ever yielded, and
 * a frame is complete when a blank line has arrived after it and not before.
 *
 * Nothing here interprets an event. The data is passed through exactly as it
 * came off the wire, nothing is persisted, and nothing is logged: engineering
 * events quote repository content, tool output and model responses.
 */
final class OpenCodeStream
{
    /** Bytes received and not yet framed. */
    private string $buffer = '';

    /** Whether this stream has been closed, by its consumer or by its end. */
    private bool $closed = false;

    /** Whether the subprocess ended on its own rather than being closed. */
    private bool $disconnected = false;

    /** How many complete frames have been yielded. */
    private int $frames = 0;

    /** How many raw bytes have arrived. */
    private int $bytes = 0;

    /** How many frames were discarded for exceeding the frame ceiling. */
    private int $oversized = 0;

    /** Whether the frame currently arriving is already past the ceiling. */
    private bool $discarding = false;

    /** When a byte last arrived, or reading began, on the monotonic clock. */
    private ?int $lastByteAt = null;

    /** Why this stream is no longer open, once it is not. */
    private ?string $because = null;

    public function __construct(
        private readonly InvokedProcess $process,
        /** The route this stream is subscribed to. */
        public readonly string $path,
        /** This stream's own marker, which is how its transport process is identified. */
        public readonly string $marker,
        /** Seconds without a single byte before the stream is declared timed out. */
        private readonly int $idleTimeout,
        /**
         * Terminate this stream's transport process inside the container.
         *
         * A closure rather than a dependency, because a stream must be
         * closable from wherever it ended up being consumed without that place
         * needing a container, a workspace or a connection of its own.
         *
         * @var Closure(): array{state: string, because: string}
         */
        private readonly Closure $terminator,
        /** How long to wait between reads when nothing has arrived, in microseconds. */
        private readonly int $pollMicroseconds = 50_000,
        /** The largest single frame that will be buffered, in bytes, or null for no ceiling. */
        private readonly ?int $maxFrameBytes = null,
    ) {}

    /**
     * Every complete frame, as it arrives.
     *
     * The generator ends when the subprocess does, which is a disconnection
     * rather than a failure: a server that stops, a connection that is reset
     * and a stream the far end closed all arrive the same way, and the caller
     * is told which by closed()/disconnected() rather than by an exception
     * that cannot tell them apart either.
     *
     * A consumer that has seen enough breaks out of the loop and calls
     * close(). It is safe to abandon the generator without closing — the
     * caller's invocation will not outlive its own transport subprocess
     * forever — but it is not *correct*, because the in-container client would
     * keep reading until the server went away.
     *
     * @return Generator<int, ServerSentEvent>
     *
     * @throws OpenCodeException
     */
    public function events(): Generator
    {
        foreach ($this->chunks() as $chunk) {
            foreach ($this->framesIn($chunk) as $event) {
                yield $event;
            }
        }
    }

    /**
     * Every complete frame that has already arrived, without waiting.
     *
     * The same stream, read by a consumer that has something else to do: the
     * Factory supervises an execution and drains its events in between, in
     * one process. An empty answer means nothing has arrived, and closed()
     * says whether anything ever will.
     *
     * @return array<int, ServerSentEvent>
     *
     * @throws OpenCodeException When the stream has been silent past its idle timeout, having closed it.
     */
    public function poll(): array
    {
        $chunk = $this->closed ? null : $this->read();

        return $chunk === null ? [] : iterator_to_array($this->framesIn($chunk), false);
    }

    /**
     * Raw bytes, as they arrive, with no framing applied.
     *
     * @return Generator<int, string>
     *
     * @throws OpenCodeException
     */
    public function chunks(): Generator
    {
        while (! $this->closed) {
            $chunk = $this->read();

            if ($chunk !== null) {
                yield $chunk;
            } elseif (! $this->closed) {
                usleep($this->pollMicroseconds);
            }
        }
    }

    /**
     * One read that never waits: bytes, or null when none had arrived.
     *
     * @throws OpenCodeException
     */
    private function read(): ?string
    {
        $this->lastByteAt ??= hrtime(true);

        $chunk = $this->process->latestOutput();

        if ($chunk === '' && ! $this->process->running()) {
            // The subprocess ended. Anything already buffered by the handle is
            // still owed to the consumer: the last frames of a stream are not
            // less real for arriving as it closed.
            $chunk = $this->process->latestOutput();

            $this->disconnected = true;
            $this->closed = true;
            $this->because = 'the transport subprocess ended, so the server closed the response or became '
                .'unreachable';
        }

        if ($chunk !== '') {
            $this->bytes += strlen($chunk);
            $this->lastByteAt = hrtime(true);

            return $chunk;
        }

        if (! $this->closed && (int) ((hrtime(true) - $this->lastByteAt) / 1_000_000_000) >= $this->idleTimeout) {
            // A timeout is a failure and a close at the same time: the
            // transport process is terminated before the failure is raised,
            // because leaving one reading inside the container is exactly the
            // leak this class exists to prevent.
            $outcome = $this->close();

            throw OpenCodeException::streamTimedOut($this->path, $this->idleTimeout, $outcome->terminated);
        }

        return null;
    }

    /**
     * Every frame one read completed.
     *
     * A frame past the ceiling is dropped as it arrives rather than buffered
     * to its end, and counted: a consumer has to be able to say that an event
     * was there and could not be read.
     *
     * @return Generator<int, ServerSentEvent>
     */
    private function framesIn(string $chunk): Generator
    {
        $this->buffer .= $chunk;

        while (($frame = $this->takeFrame()) !== null) {
            if ($this->discarding || ($this->maxFrameBytes !== null && strlen($frame) > $this->maxFrameBytes)) {
                $this->discarding = false;
                $this->oversized++;

                continue;
            }

            if (trim($frame) === '') {
                continue;
            }

            $this->frames++;

            yield self::parseFrame($frame);
        }

        if ($this->maxFrameBytes !== null && strlen($this->buffer) > $this->maxFrameBytes) {
            // Enough is kept to recognise a terminator split across reads.
            $this->discarding = true;
            $this->buffer = substr($this->buffer, -3);
        }
    }

    /**
     * One complete frame off the front of the buffer, or null if there is not
     * one yet.
     *
     * A frame ends at a blank line. The native stream uses "\n\n"; "\r\n\r\n"
     * is accepted because the format permits it and a transport has no
     * business being the thing that breaks on it.
     */
    private function takeFrame(): ?string
    {
        $at = null;
        $length = 0;

        foreach (["\r\n\r\n" => 4, "\n\n" => 2] as $terminator => $size) {
            $found = strpos($this->buffer, (string) $terminator);

            if ($found !== false && ($at === null || $found < $at)) {
                $at = $found;
                $length = $size;
            }
        }

        if ($at === null) {
            return null;
        }

        $frame = substr($this->buffer, 0, $at);
        $this->buffer = substr($this->buffer, $at + $length);

        return $frame;
    }

    /** @param  string  $frame  One complete frame, without its terminating blank line. */
    private static function parseFrame(string $frame): ServerSentEvent
    {
        $type = null;
        $id = null;
        $data = [];
        $comments = [];

        foreach (preg_split('/\r\n|\n/', $frame) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, ':')) {
                $comments[] = ltrim(substr($line, 1), ' ');

                continue;
            }

            [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
            $value = str_starts_with((string) $value, ' ') ? substr((string) $value, 1) : (string) $value;

            match ($field) {
                'event' => $type = $value,
                'id' => $id = $value,
                'data' => $data[] = $value,
                default => null,
            };
        }

        return new ServerSentEvent(
            type: $type,
            id: $id,
            data: implode("\n", $data),
            comment: $comments === [] ? null : implode("\n", $comments),
            raw: $frame,
        );
    }

    /**
     * Close this stream: stop reading, and terminate its transport process
     * inside the container.
     *
     * Idempotent, and safe on a stream that has already ended. It signals the
     * host-side client first, because a client that has gone away stops
     * producing output immediately, and then does the part that actually
     * matters: terminating the in-container process by this stream's own
     * marker and establishing that nothing carrying it remains.
     *
     * It never signals the server, never interrupts a session and never
     * cancels engineering work. A closed subscription is a statement about a
     * subscription.
     */
    public function close(): StreamClosure
    {
        $alreadyClosed = $this->closed;
        $this->closed = true;

        // Whether the host-side client was still there is worth reporting:
        // "the consumer stopped reading" and "the stream had already ended"
        // are different events with the same method call.
        $wasRunning = $this->process->running();

        if ($wasRunning) {
            $this->process->signal(SIGTERM);
            $this->process->stop(timeout: 5, signal: SIGKILL);
        }

        $outcome = ($this->terminator)();

        $this->because ??= $alreadyClosed
            ? 'it had already been closed'
            : 'its consumer closed it';

        return new StreamClosure(
            path: $this->path,
            hostClientWasRunning: $wasRunning,
            terminated: $outcome['state'] === 'terminated',
            because: $outcome['because'],
            frames: $this->frames,
            bytes: $this->bytes,
            disconnected: $this->disconnected,
        );
    }

    public function closed(): bool
    {
        return $this->closed;
    }

    /** Whether the subprocess ended on its own rather than being closed here. */
    public function disconnected(): bool
    {
        return $this->disconnected;
    }

    public function frames(): int
    {
        return $this->frames;
    }

    /** How many frames were too large to be read, and were discarded. */
    public function oversized(): int
    {
        return $this->oversized;
    }

    /** Whether part of a frame has arrived that was never completed. */
    public function hasIncompleteFrame(): bool
    {
        return $this->discarding || trim($this->buffer) !== '';
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * What an operator may be shown: never a byte of event data.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'path' => $this->path,
            'open' => ! $this->closed,
            'frames' => $this->frames,
            'bytes' => $this->bytes,
            'disconnected' => $this->disconnected,
            'because' => $this->because,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
