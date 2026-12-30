<?php

namespace App\OpenCode;

/**
 * Extraction of exactly one expected file from one release archive.
 *
 * This is not a tar implementation and must never grow into one. The OpenCode
 * release archive contains a single regular file — the executable — and this
 * reads the gzip stream, parses the 512-byte ustar headers itself, refuses
 * anything that is not that one file, and writes it to a path the caller
 * already owns.
 *
 * Everything the milestone requires refusing is refused by construction rather
 * than by sanitising a name afterwards: the only name accepted is the expected
 * one, so absolute paths, "..", nested directories, symbolic links, hard
 * links, devices, FIFOs, GNU long-name extensions and pax headers all fail the
 * same check. Nothing is executed, and no general-purpose extraction into an
 * application or workspace directory happens anywhere.
 */
final class SafeArchive
{
    /** One tar block. */
    private const BLOCK = 512;

    /** Nobody's release executable is bigger than this; a header claiming more is refused. */
    private const MAXIMUM_BYTES = 2147483648;

    /**
     * Extract the one expected file from a gzipped tar archive.
     *
     * @param  string  $archive  Path of the downloaded archive on the host.
     * @param  string  $expected  The one file name the archive may contain.
     * @param  string  $destination  Where to write it; it is overwritten.
     * @param  string  $asset  The asset name, for failure messages only.
     * @return array{bytes: int, sha256: string} The extracted file's size and digest.
     *
     * @throws OpenCodeException
     */
    public static function extract(string $archive, string $expected, string $destination, string $asset): array
    {
        $stream = @gzopen($archive, 'rb');

        if ($stream === false) {
            throw OpenCodeException::extractionFailed($asset, 'the archive could not be opened');
        }

        $out = @fopen($destination, 'wb');

        if ($out === false) {
            gzclose($stream);

            throw OpenCodeException::extractionFailed($asset, 'the destination could not be opened for writing');
        }

        try {
            $bytes = self::copyMember($stream, $out, $expected, $asset);
        } catch (OpenCodeException $e) {
            fclose($out);
            gzclose($stream);
            @unlink($destination);

            throw $e;
        }

        fclose($out);
        gzclose($stream);

        $digest = @hash_file('sha256', $destination);

        if ($digest === false) {
            @unlink($destination);

            throw OpenCodeException::extractionFailed($asset, 'the extracted executable could not be read back');
        }

        return ['bytes' => $bytes, 'sha256' => $digest];
    }

    /**
     * Read headers until the expected member is found, copy it, and require
     * that the archive holds nothing else.
     *
     * @param  resource  $stream
     * @param  resource  $out
     *
     * @throws OpenCodeException
     */
    private static function copyMember($stream, $out, string $expected, string $asset): int
    {
        $extracted = null;

        while (true) {
            $header = self::readBlock($stream, $asset);

            // Two consecutive zero blocks end the archive; one is enough to
            // stop reading, because nothing legitimate follows it.
            if (trim($header, "\0") === '') {
                break;
            }

            self::verifyChecksum($header, $asset);

            $name = self::field($header, 0, 100);
            $prefix = self::field($header, 345, 155);
            $type = substr($header, 156, 1);
            $size = self::octal(self::field($header, 124, 12), $asset);

            if ($prefix !== '') {
                throw OpenCodeException::unsafeArchive($asset, 'it names a file inside a directory prefix');
            }

            if ($type !== '0' && $type !== "\0") {
                throw OpenCodeException::unsafeArchive($asset, match ($type) {
                    '1' => 'it contains a hard link',
                    '2' => 'it contains a symbolic link',
                    '3', '4' => 'it contains a device node',
                    '6' => 'it contains a FIFO',
                    '5' => 'it contains a directory',
                    'L', 'K' => 'it uses a GNU long-name extension',
                    'x', 'g' => 'it carries extended (pax) headers',
                    default => 'it contains an entry that is not a regular file',
                });
            }

            if ($name !== $expected) {
                throw OpenCodeException::unsafeArchive($asset, sprintf(
                    'it contains an entry other than the expected [%s]',
                    $expected,
                ));
            }

            if ($extracted !== null) {
                throw OpenCodeException::unsafeArchive($asset, 'it contains more than one entry');
            }

            if ($size <= 0 || $size > self::MAXIMUM_BYTES) {
                throw OpenCodeException::unsafeArchive($asset, 'the executable it names has an implausible size');
            }

            $extracted = self::copyBytes($stream, $out, $size, $asset);
        }

        if ($extracted === null) {
            throw OpenCodeException::unsafeArchive($asset, sprintf('it contains no [%s]', $expected));
        }

        return $extracted;
    }

    /**
     * Copy exactly this many bytes, then the padding that follows them.
     *
     * @param  resource  $stream
     * @param  resource  $out
     *
     * @throws OpenCodeException
     */
    private static function copyBytes($stream, $out, int $size, string $asset): int
    {
        $remaining = $size;

        while ($remaining > 0) {
            $chunk = gzread($stream, (int) min($remaining, 1048576));

            if ($chunk === false || $chunk === '') {
                throw OpenCodeException::extractionFailed($asset, 'the archive ended before the executable did');
            }

            if (fwrite($out, $chunk) !== strlen($chunk)) {
                throw OpenCodeException::extractionFailed($asset, 'the extracted executable could not be written in full');
            }

            $remaining -= strlen($chunk);
        }

        $padding = (self::BLOCK - ($size % self::BLOCK)) % self::BLOCK;

        if ($padding > 0) {
            gzread($stream, $padding);
        }

        return $size;
    }

    /**
     * @param  resource  $stream
     *
     * @throws OpenCodeException
     */
    private static function readBlock($stream, string $asset): string
    {
        $block = gzread($stream, self::BLOCK);

        if ($block === false || strlen((string) $block) !== self::BLOCK) {
            throw OpenCodeException::extractionFailed($asset, 'it is truncated or is not a tar archive');
        }

        return (string) $block;
    }

    /**
     * Require the header's own checksum to agree with the header.
     *
     * A header that does not check out is not a header: this is what stops a
     * file that merely gunzips from being walked as though it were a tar.
     *
     * @throws OpenCodeException
     */
    private static function verifyChecksum(string $header, string $asset): void
    {
        $stated = self::octal(self::field($header, 148, 8), $asset);

        // The checksum field is treated as spaces while the sum is computed.
        $blanked = substr_replace($header, str_repeat(' ', 8), 148, 8);

        $unsigned = 0;
        $signed = 0;

        for ($i = 0; $i < self::BLOCK; $i++) {
            $byte = ord($blanked[$i]);
            $unsigned += $byte;
            $signed += $byte > 127 ? $byte - 256 : $byte;
        }

        if ($stated !== $unsigned && $stated !== $signed) {
            throw OpenCodeException::unsafeArchive($asset, 'one of its headers does not check out as a tar header');
        }
    }

    /** One NUL-or-space-terminated header field. */
    private static function field(string $header, int $offset, int $length): string
    {
        return trim(substr($header, $offset, $length), " \0");
    }

    /**
     * One octal header field as an integer.
     *
     * @throws OpenCodeException
     */
    private static function octal(string $value, string $asset): int
    {
        if ($value === '' || preg_match('/^[0-7]+$/', $value) !== 1) {
            throw OpenCodeException::unsafeArchive($asset, 'one of its headers is not readable as a tar header');
        }

        return (int) octdec($value);
    }
}
