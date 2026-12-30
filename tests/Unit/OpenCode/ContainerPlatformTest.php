<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\ContainerPlatform;
use App\OpenCode\OpenCodeException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Choosing an executable from what a container actually is.
 *
 * Every refusal here matters more than every selection: an unsupported
 * platform must produce an operational failure an administrator can act on,
 * and never a quiet fallback to a different executable — and never, under any
 * circumstances, to OpenCode 1.
 */
class ContainerPlatformTest extends TestCase
{
    #[DataProvider('platforms')]
    public function test_it_selects_the_executable_the_container_can_run(
        string $machine,
        string $libc,
        string $flags,
        bool $libstdcxx,
        string $expected,
    ): void {
        $platform = $this->platform(machine: $machine, libc: $libc, flags: $flags, libstdcxx: $libstdcxx);

        $this->assertSame($expected, $platform->target()->name());
    }

    public static function platforms(): array
    {
        $modern = 'flags : fpu vme de pse tsc msr pae sse4_1 sse4_2 popcnt avx avx2 bmi2';
        $old = 'flags : fpu vme de pse tsc msr pae sse4_1 sse4_2 popcnt';

        return [
            'aarch64 on glibc' => ['aarch64', 'glibc', 'Features : fp asimd evtstrm', true, 'linux-arm64'],
            'arm64 spelled the other way' => ['arm64', 'glibc', 'Features : fp asimd', true, 'linux-arm64'],
            'aarch64 on musl with libstdc++' => ['aarch64', 'musl', 'Features : fp asimd', true, 'linux-arm64-musl'],
            'x86_64 with AVX2' => ['x86_64', 'glibc', $modern, true, 'linux-x64'],
            'amd64 spelled the other way' => ['amd64', 'glibc', $modern, true, 'linux-x64'],
            'x86_64 without AVX2 takes the baseline build' => ['x86_64', 'glibc', $old, true, 'linux-x64-baseline'],
            'x86_64 on musl' => ['x86_64', 'musl', $modern, true, 'linux-x64-musl'],
            'x86_64 on musl without AVX2' => ['x86_64', 'musl', $old, true, 'linux-x64-baseline-musl'],
        ];
    }

    public function test_an_arm_container_never_takes_a_baseline_build(): void
    {
        $platform = $this->platform(machine: 'aarch64', flags: 'Features : fp asimd');

        $this->assertFalse($platform->target()->baseline);
    }

    /*
    |--------------------------------------------------------------------------
    | Refusals
    |--------------------------------------------------------------------------
    */

    public function test_a_non_linux_container_is_refused(): void
    {
        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('for which no OpenCode 2 executable is approved');

        $this->platform(os: 'darwin', machine: 'arm64')->target();
    }

    public function test_an_architecture_with_no_executable_is_refused(): void
    {
        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('Linux on x86-64 or ARM64 is required');

        $this->platform(machine: 'riscv64')->target();
    }

    public function test_an_x86_64_cpu_without_sse4_2_and_popcnt_is_refused_including_the_baseline_build(): void
    {
        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('including the baseline build');

        $this->platform(machine: 'x86_64', flags: 'flags : fpu vme de pse tsc')->target();
    }

    public function test_an_x86_64_cpu_with_popcnt_but_not_sse4_2_is_refused(): void
    {
        $this->expectException(OpenCodeException::class);

        $this->platform(machine: 'x86_64', flags: 'flags : fpu popcnt')->target();
    }

    /**
     * An emulated x86-64 container, reproduced from a real one.
     *
     * Under Docker Desktop on Apple Silicon, such a container reports
     * "x86_64" from uname and its ARM *host's* "Features" line in
     * /proc/cpuinfo. Nothing there describes an x86-64 CPU, so the executable
     * it needs is undetermined — which is a different finding from a CPU that
     * reported itself and lacks SSE4.2, and must not be reported as one.
     */
    public function test_an_x86_64_container_that_reports_no_x86_feature_set_is_undetermined_not_incapable(): void
    {
        try {
            $this->platform(machine: 'x86_64', flags: 'Features : fp asimd evtstrm aes')->target();
            $this->fail('An x86-64 machine with no x86-64 feature set must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('platform_not_determined', $e->type);
            $this->assertStringContainsString('no x86-64 CPU feature set', $e->getMessage());
            $this->assertStringNotContainsString('SSE4.2', $e->getMessage());
        }
    }

    public function test_a_musl_container_without_libstdcxx_is_refused_rather_than_having_it_installed(): void
    {
        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('the Factory does not add system libraries');

        $this->platform(machine: 'aarch64', libc: 'musl', flags: 'Features : fp asimd', libstdcxx: false)->target();
    }

    public function test_a_glibc_container_does_not_need_libstdcxx(): void
    {
        $platform = $this->platform(machine: 'aarch64', libc: 'glibc', flags: 'Features : fp asimd', libstdcxx: false);

        $this->assertSame('linux-arm64', $platform->target()->name());
    }

    public function test_an_unidentifiable_c_library_is_refused_rather_than_guessed(): void
    {
        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('neither glibc nor musl could be identified');

        $this->platform(machine: 'aarch64', libc: 'unknown', flags: 'Features : fp asimd')->target();
    }

    private function platform(
        string $os = 'linux',
        string $machine = 'aarch64',
        string $libc = 'glibc',
        string $flags = 'flags : fpu sse4_2 popcnt avx2',
        bool $libstdcxx = true,
    ): ContainerPlatform {
        // Only an x86 "flags" line ever reaches the three booleans; an ARM
        // container reports "Features" and the probe does not read it.
        $reported = str_starts_with($flags, 'flags') ? $flags : '';
        $flags = ' '.strtolower($reported).' ';

        return new ContainerPlatform(
            os: $os,
            machine: $machine,
            libc: $libc,
            libcVersion: '2.36',
            cpuFeaturesKnown: $reported !== '',
            sse42: str_contains($flags, ' sse4_2 '),
            popcnt: str_contains($flags, ' popcnt '),
            avx2: str_contains($flags, ' avx2 '),
            libstdcxx: $libstdcxx,
        );
    }
}
