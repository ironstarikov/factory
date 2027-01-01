<?php

namespace App\OpenCode;

/**
 * One invocation's reconciled evidence, on the Factory host.
 *
 * One JSON document per invocation, beside its event journal and separate from
 * it: the journal is what was heard, this is what was concluded from it. It is
 * written whole or not at all, once, and readable by the Factory's own user.
 */
final class EvidenceRecord
{
    public const VERSION = 1;

    public static function pathFor(string $invocationId): string
    {
        return rtrim((string) config('factory.opencode.reconciliation.path'), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.$invocationId.'.json';
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array{path: string, sha256: string}
     *
     * @throws OpenCodeException
     */
    public static function write(string $invocationId, array $evidence): array
    {
        if (preg_match('/^[0-9A-Za-z]{26}$/D', $invocationId) !== 1) {
            throw OpenCodeException::evidenceRecordUnusable('the invocation identifier is not one');
        }

        $path = self::pathFor($invocationId);
        $directory = dirname($path);
        $contents = json_encode(
            ['version' => self::VERSION, 'invocation' => $invocationId] + $evidence,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT,
        );

        if ($contents === false) {
            throw OpenCodeException::evidenceRecordUnusable('it could not be encoded');
        }

        if (! is_dir($directory) && ! @mkdir($directory, 0o700, true) && ! is_dir($directory)) {
            throw OpenCodeException::evidenceRecordUnusable('its directory could not be created');
        }

        if (file_exists($path)) {
            throw OpenCodeException::evidenceRecordUnusable('one already exists');
        }

        $partial = $path.'.partial';
        @unlink($partial);
        $handle = @fopen($partial, 'x');

        if ($handle === false) {
            throw OpenCodeException::evidenceRecordUnusable('it could not be created');
        }

        @chmod($partial, 0o600);
        $written = @fwrite($handle, $contents) === strlen($contents);
        @fsync($handle);
        fclose($handle);

        if (! $written || ! @rename($partial, $path)) {
            @unlink($partial);

            throw OpenCodeException::evidenceRecordUnusable('it could not be written in full');
        }

        return ['path' => $path, 'sha256' => hash('sha256', $contents)];
    }

    /** @return array<string, mixed>|null */
    public static function read(string $invocationId): ?array
    {
        $path = self::pathFor($invocationId);
        $evidence = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($evidence) ? $evidence : null;
    }
}
