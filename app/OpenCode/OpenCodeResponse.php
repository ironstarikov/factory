<?php

namespace App\OpenCode;

/**
 * One answer from an OpenCode server.
 *
 * The distinction this object exists to preserve is between a status the
 * transport **observed** and a status it merely inferred. The pinned native
 * client reports an exact code and reason for every response outside the 2xx
 * range and reports *nothing at all* for a response inside it — so a
 * successful request arrives here as `successful: true` with a `status` of
 * null, and never as a fabricated 200. The experiment that established this
 * is in the README; the shape of this class is the consequence.
 *
 * That is deliberately inconvenient. A caller that genuinely needs to tell 200
 * from 201 cannot get that from this transport and has to say so, which is
 * better than reading a number that was never on the wire. Against OpenCode
 * 2.7.0 the question does not arise — every successful route measured answered
 * 200 — but "the server we pinned happens to only ever say 200" is a fact
 * about the server, not a status report, and it is recorded as the first and
 * not the second.
 *
 * The body is carried and never logged. OpenCode's own configuration routes
 * resolve provider API keys into their responses, so a transport that logged
 * bodies by default would publish engineering credentials into the Factory's
 * logs the first time anything read the effective configuration. describe()
 * therefore reports a length and a digest and never a fragment of content.
 */
final readonly class OpenCodeResponse
{
    public function __construct(
        public string $method,
        public string $path,
        /** Whether the server answered in the 2xx range, from the client's exit status. */
        public bool $successful,
        /**
         * The exact status code, when the transport observed one.
         *
         * Present for every response outside 2xx. Null for a successful one,
         * because the native client prints no code for those and this will not
         * invent one.
         */
        public ?int $status,
        /** The reason phrase the client reported alongside the code, when there was one. */
        public ?string $reason,
        /** The response body, verbatim and unparsed. */
        public string $body,
        /** How long the request took end to end, in milliseconds. */
        public int $elapsedMs,
    ) {}

    /** Whether the server rejected the request's authentication. */
    public function unauthorised(): bool
    {
        return $this->status === 401 || $this->status === 403;
    }

    /**
     * The body decoded as a JSON object or array, or null when it is neither.
     *
     * @return array<mixed>|null
     */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * How the status is best described in a sentence, observed or not.
     */
    public function statusDescription(): string
    {
        if ($this->status !== null) {
            return $this->reason === null
                ? (string) $this->status
                : sprintf('%d %s', $this->status, $this->reason);
        }

        return '2xx (the native client reports no code for a successful response)';
    }

    /**
     * What an operator may be shown: never the body, because OpenCode's own
     * configuration routes resolve provider API keys into theirs.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'method' => $this->method,
            'path' => $this->path,
            'successful' => $this->successful,
            'status' => $this->statusDescription(),
            'body_bytes' => strlen($this->body),
            'body_sha256' => $this->body === '' ? 'none' : hash('sha256', $this->body),
            'elapsed_ms' => $this->elapsedMs,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
