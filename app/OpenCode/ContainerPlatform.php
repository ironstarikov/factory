<?php

namespace App\OpenCode;

/**
 * What one prepared container actually is, as the container itself reports it.
 *
 * The Factory host says nothing useful about this. A macOS ARM64 host runs
 * linux/arm64 containers; a Linux x86-64 host may run either; and the
 * container's C library and CPU features are properties of the image and the
 * machine it is on, not of the Factory's own process. So every field here is
 * read inside the container, and the distribution target is derived from
 * these facts rather than assumed.
 *
 * It records a little more than the target needs — the libc version banner,
 * the CPU features found, whether libstdc++ is present — because those are
 * exactly the facts an operator needs when the answer is "this environment
 * cannot run OpenCode".
 */
final readonly class ContainerPlatform
{
    public function __construct(
        /** The kernel's own name, lowercased: "linux" for every supported environment. */
        public string $os,
        /** The machine name as uname reports it: "aarch64", "x86_64", "arm64". */
        public string $machine,
        /** "glibc", "musl", or "unknown" when neither could be established. */
        public string $libc,
        /** A version number from the libc banner, when one could be read; never the raw banner. */
        public ?string $libcVersion,
        /**
         * Whether an x86-64 feature line was found at all.
         *
         * An emulated x86-64 container is the reason this is not simply
         * implied by the three flags below: under Docker Desktop on Apple
         * Silicon, such a container reports "x86_64" from uname and the ARM
         * *host's* "Features" line in /proc/cpuinfo, so the three are all
         * false because nothing described an x86-64 CPU — not because the CPU
         * lacks them. Those are different findings and an operator acts on
         * them differently.
         */
        public bool $cpuFeaturesKnown,
        /** Whether the CPU reports SSE4.2; meaningless outside x86-64. */
        public bool $sse42,
        /** Whether the CPU reports POPCNT; meaningless outside x86-64. */
        public bool $popcnt,
        /** Whether the CPU reports AVX2; its absence is what selects the baseline build. */
        public bool $avx2,
        /** Whether libstdc++.so.6 is present, which the musl executable needs in order to load. */
        public bool $libstdcxx,
    ) {}

    /**
     * The architecture this machine name means, or null when it is not one the
     * Factory distributes an executable for.
     */
    public function architecture(): ?string
    {
        return match ($this->machine) {
            'aarch64', 'arm64' => 'arm64',
            'x86_64', 'amd64' => 'x64',
            default => null,
        };
    }

    /**
     * The distribution target this container needs.
     *
     * Every refusal here is a clear operational failure rather than a fallback:
     * an unsupported platform does not quietly get a different executable, and
     * it never gets OpenCode 1.
     *
     * @throws OpenCodeException
     */
    public function target(): DistributionTarget
    {
        $architecture = $this->architecture();

        if ($this->os !== 'linux' || $architecture === null) {
            throw OpenCodeException::unsupportedPlatform($this->os, $this->machine);
        }

        if (! in_array($this->libc, DistributionTarget::LIBCS, true)) {
            throw OpenCodeException::platformNotDetermined(
                'neither glibc nor musl could be identified inside it'
            );
        }

        // Every x86-64 build of OpenCode 2 requires SSE4.2 and POPCNT; the
        // baseline build exists for CPUs that have those but not AVX2. A CPU
        // that did not describe itself is refused as undetermined rather than
        // as incapable: telling an operator their VPS lacks SSE4.2 when the
        // truth is that nothing said so would send them after the wrong thing.
        if ($architecture === 'x64' && ! $this->cpuFeaturesKnown) {
            throw OpenCodeException::platformNotDetermined(
                'it reports an x86-64 machine but no x86-64 CPU feature set, so the executable it needs cannot be '
                    .'established. An emulated x86-64 container reports its host\'s CPU this way'
            );
        }

        if ($architecture === 'x64' && ! ($this->sse42 && $this->popcnt)) {
            throw OpenCodeException::unsupportedCpu();
        }

        // The musl executable is dynamically linked against libstdc++, which
        // Alpine does not ship by default. That is a prerequisite of the
        // repository's own environment, not something the Factory installs.
        if ($this->libc === 'musl' && ! $this->libstdcxx) {
            throw OpenCodeException::missingRuntimeDependency('libstdc++.so.6');
        }

        return new DistributionTarget(
            os: 'linux',
            architecture: $architecture,
            libc: $this->libc,
            baseline: $architecture === 'x64' && ! $this->avx2,
        );
    }

    /** How an operator reads this platform. */
    public function describe(): string
    {
        return sprintf(
            '%s %s, %s%s',
            $this->os,
            $this->machine,
            $this->libc,
            $this->libcVersion === null ? '' : ' '.$this->libcVersion,
        );
    }

    /** The non-sensitive facts worth recording about this platform. */
    public function toArray(): array
    {
        return [
            'os' => $this->os,
            'machine' => $this->machine,
            'libc' => $this->libc,
            'libc_version' => $this->libcVersion,
            'cpu_features_known' => $this->cpuFeaturesKnown,
            'sse42' => $this->sse42,
            'popcnt' => $this->popcnt,
            'avx2' => $this->avx2,
            'libstdcxx' => $this->libstdcxx,
        ];
    }
}
