<?php

namespace App\OpenCode;

/**
 * One OpenCode distribution target: the thing that decides which of a
 * release's executables a given container can run.
 *
 * Four facts, and only the four that change the answer: operating system, CPU
 * architecture, C library, and whether the baseline x86-64 build is required.
 * Spelled exactly as OpenCode spells its own release assets, because the
 * target name *is* the asset name — "linux-x64-baseline-musl" is both — and
 * inventing a second vocabulary would mean maintaining a translation table.
 *
 * This is not an operating system compatibility database. It is a closed list
 * of the targets the Factory approves artifacts for; anything else is refused
 * by name.
 */
final readonly class DistributionTarget
{
    /** The architectures OpenCode publishes Linux executables for. */
    public const ARCHITECTURES = ['arm64', 'x64'];

    /** The C libraries it publishes against. */
    public const LIBCS = ['glibc', 'musl'];

    public function __construct(
        /** Always "linux" for now; kept explicit so an unsupported OS is a value, not an omission. */
        public string $os,
        /** "arm64" or "x64". */
        public string $architecture,
        /** "glibc" or "musl". */
        public string $libc,
        /** Whether the baseline x86-64 build is required, because AVX2 is absent. */
        public bool $baseline,
    ) {}

    /**
     * The canonical name of this target, which is also its asset's name.
     *
     * "linux-arm64", "linux-x64", "linux-x64-baseline", and each of those with
     * "-musl" appended — the order OpenCode's own release assets use.
     */
    public function name(): string
    {
        return implode('-', array_filter([
            $this->os,
            $this->architecture,
            $this->baseline ? 'baseline' : null,
            $this->libc === 'musl' ? 'musl' : null,
        ]));
    }

    /** Every target the Factory recognises, by name. */
    public static function supported(): array
    {
        $targets = [];

        foreach (self::ARCHITECTURES as $architecture) {
            foreach (self::LIBCS as $libc) {
                foreach ($architecture === 'x64' ? [false, true] : [false] as $baseline) {
                    $targets[] = (new self('linux', $architecture, $libc, $baseline))->name();
                }
            }
        }

        return $targets;
    }

    /**
     * The target one name refers to.
     *
     * Names arrive from administrative commands and from manifests written by
     * earlier runs, so this parses strictly and refuses anything that is not
     * one of the closed list above.
     *
     * @throws OpenCodeException
     */
    public static function parse(string $name): self
    {
        if (! in_array($name, self::supported(), true)) {
            throw OpenCodeException::unsupportedTarget($name);
        }

        [, $architecture] = explode('-', $name);

        return new self(
            os: 'linux',
            architecture: $architecture,
            libc: str_ends_with($name, '-musl') ? 'musl' : 'glibc',
            baseline: str_contains($name, '-baseline'),
        );
    }

    public function is(self $other): bool
    {
        return $this->name() === $other->name();
    }

    /** How an operator reads this target. */
    public function describe(): string
    {
        return sprintf(
            '%s %s, %s%s',
            ucfirst($this->os),
            $this->architecture === 'x64' ? 'x86-64' : 'ARM64',
            $this->libc,
            $this->baseline ? ', baseline build' : '',
        );
    }
}
