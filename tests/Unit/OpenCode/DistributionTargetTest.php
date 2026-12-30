<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\DistributionTarget;
use App\OpenCode\OpenCodeException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The closed list of executables the Factory distributes.
 *
 * A target's name is also its release asset's name, so these assertions are
 * about agreeing with OpenCode's own release naming — getting it wrong means
 * downloading something that does not exist, or worse, something that does.
 */
class DistributionTargetTest extends TestCase
{
    #[DataProvider('targets')]
    public function test_a_target_is_named_the_way_the_release_names_its_assets(
        string $architecture,
        string $libc,
        bool $baseline,
        string $expected,
    ): void {
        $target = new DistributionTarget('linux', $architecture, $libc, $baseline);

        $this->assertSame($expected, $target->name());
    }

    public static function targets(): array
    {
        return [
            'arm64 glibc' => ['arm64', 'glibc', false, 'linux-arm64'],
            'arm64 musl' => ['arm64', 'musl', false, 'linux-arm64-musl'],
            'x64 glibc' => ['x64', 'glibc', false, 'linux-x64'],
            'x64 musl' => ['x64', 'musl', false, 'linux-x64-musl'],
            'x64 glibc baseline' => ['x64', 'glibc', true, 'linux-x64-baseline'],
            'x64 musl baseline' => ['x64', 'musl', true, 'linux-x64-baseline-musl'],
        ];
    }

    public function test_every_supported_target_round_trips_through_its_name(): void
    {
        foreach (DistributionTarget::supported() as $name) {
            $this->assertSame($name, DistributionTarget::parse($name)->name());
        }
    }

    public function test_the_supported_targets_are_the_six_linux_executables(): void
    {
        $this->assertSame([
            'linux-arm64',
            'linux-arm64-musl',
            'linux-x64',
            'linux-x64-baseline',
            'linux-x64-musl',
            'linux-x64-baseline-musl',
        ], DistributionTarget::supported());
    }

    #[DataProvider('unsupported')]
    public function test_an_unknown_target_name_is_refused(string $name): void
    {
        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('There is no OpenCode distribution target');

        DistributionTarget::parse($name);
    }

    public static function unsupported(): array
    {
        return [
            'another operating system' => ['darwin-arm64'],
            'windows' => ['windows-x64'],
            'an architecture with no executable' => ['linux-riscv64'],
            'a target spelled another way' => ['linux-amd64'],
            'a path' => ['../../etc/passwd'],
            'nothing' => [''],
        ];
    }
}
