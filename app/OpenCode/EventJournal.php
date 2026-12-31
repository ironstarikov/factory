<?php

namespace App\OpenCode;

use Generator;

/**
 * One invocation's event evidence, on the Factory host.
 *
 * An append-only file of one JSON object per line, named by the invocation's
 * own identifier. Each line is handed to the operating system as it is
 * written and nothing is buffered in between, so a Factory process that is
 * killed leaves behind everything up to that moment and at most one torn line.
 *
 * Every journal ends with a `closed` record, written once and last. That is
 * what makes an interrupted collection recognisable: a journal without one was
 * not finished, whatever it contains.
 *
 * It is created exclusively, so a second collection for the same invocation is
 * refused rather than mixed into the first, and it is readable by the Factory's
 * own user only.
 */
final class EventJournal
{
    public const VERSION = 1;

    /** @var resource|null */
    private $handle;

    private int $bytes = 0;

    /** @param  resource  $handle */
    private function __construct(public readonly string $path, $handle)
    {
        $this->handle = $handle;
    }

    /** Where one invocation's journal is, whether or not it exists. */
    public static function pathFor(string $invocationId): string
    {
        return rtrim((string) config('factory.opencode.collection.path'), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.$invocationId.'.jsonl';
    }

    /** @throws OpenCodeException */
    public static function create(string $invocationId): self
    {
        if (preg_match('/^[0-9A-Za-z]{26}$/D', $invocationId) !== 1) {
            throw OpenCodeException::eventJournalUnusable('the invocation identifier is not one');
        }

        $path = self::pathFor($invocationId);
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0o700, true) && ! is_dir($directory)) {
            throw OpenCodeException::eventJournalUnusable('its directory could not be created');
        }

        $handle = @fopen($path, 'x');

        if ($handle === false) {
            throw OpenCodeException::eventJournalUnusable('it could not be created, or one already exists');
        }

        @chmod($path, 0o600);

        return new self($path, $handle);
    }

    /**
     * Append one record.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws OpenCodeException
     */
    public function append(string $record, array $fields = []): void
    {
        $line = json_encode(
            ['record' => $record, 'at' => (int) floor(microtime(true) * 1000)] + $fields,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );

        if ($line === false || $this->handle === null) {
            throw OpenCodeException::eventJournalUnusable('a record could not be written to it');
        }

        $line .= "\n";

        if (@fwrite($this->handle, $line) !== strlen($line)) {
            throw OpenCodeException::eventJournalUnusable('a record could not be written to it in full');
        }

        $this->bytes += strlen($line);
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    /** Finish with it, having asked that it reach the disk. Safe to repeat. */
    public function close(): void
    {
        if ($this->handle !== null) {
            @fsync($this->handle);
            fclose($this->handle);

            $this->handle = null;
        }
    }

    /**
     * Every record a journal holds, in the order they were written.
     *
     * A line that is not a record — the torn last one of an interrupted
     * collection — is yielded as null rather than skipped, because a reader
     * has to know that something was there.
     *
     * @return Generator<int, array<string, mixed>|null>
     */
    public static function read(string $path): Generator
    {
        $handle = is_file($path) ? @fopen($path, 'r') : false;

        if ($handle === false) {
            return;
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $record = json_decode($line, true);

                yield is_array($record) && is_string($record['record'] ?? null) ? $record : null;
            }
        } finally {
            fclose($handle);
        }
    }
}
