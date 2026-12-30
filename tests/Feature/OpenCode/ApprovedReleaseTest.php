<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\DistributionTarget;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeRelease;
use Tests\TestCase;

/**
 * The approved release, and the fact that nothing else can influence it.
 *
 * Version pinning is the whole of this milestone's trust model: a digest the
 * Factory did not get from administrator-controlled configuration is not a
 * digest, and a version resolved at runtime is not a pin.
 */
class ApprovedReleaseTest extends TestCase
{
    public function test_the_shipped_configuration_approves_version_2_7_0(): void
    {
        $release = OpenCodeRelease::approved();

        $this->assertSame('2.7.0', $release->version);
    }

    public function test_the_shipped_configuration_approves_every_supported_linux_target(): void
    {
        $this->assertSame(DistributionTarget::supported(), OpenCodeRelease::approved()->targets());
    }

    public function test_every_approved_artifact_names_the_official_asset_and_its_published_digest(): void
    {
        $release = OpenCodeRelease::approved();

        // The digests published in the v2.7.0 SHA256SUMS asset, verified
        // against that release's SLSA provenance attestation.
        $published = [
            'linux-arm64' => '15ed34ebf68256a86b808ccbd99d32e9ab654186487c06d8199acb662edb498a',
            'linux-arm64-musl' => 'f20b75477ccf5240b260adece64540e8b597f7999ee1ff7c0eee8fa029814202',
            'linux-x64' => 'da3079ad0a80fa2c4c751ac5a14e1d6f7877f2529cbc417a039fe563e7171c60',
            'linux-x64-musl' => '36e0e3b5ab6675c37cbbb5311b46c295526e64d3bff998725e2dffe44f352383',
            'linux-x64-baseline' => 'da3079ad0a80fa2c4c751ac5a14e1d6f7877f2529cbc417a039fe563e7171c60',
            'linux-x64-baseline-musl' => '36e0e3b5ab6675c37cbbb5311b46c295526e64d3bff998725e2dffe44f352383',
        ];

        foreach ($published as $name => $digest) {
            $artifact = $release->artifactFor(DistributionTarget::parse($name));

            $this->assertSame('opencode-'.$name.'.tar.gz', $artifact->asset);
            $this->assertSame($digest, $artifact->sha256);
            $this->assertSame(
                'https://github.com/anomalyco/opencode/releases/download/v2.7.0/opencode-'.$name.'.tar.gz',
                $artifact->url,
            );
        }
    }

    public function test_the_unscoped_opencode_ai_package_is_nowhere_in_the_configuration(): void
    {
        // That package has no 2.x releases at all: any installation path
        // through it installs OpenCode 1.
        $this->assertStringNotContainsString(
            'opencode-ai',
            (string) json_encode(config('factory.opencode')),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | What is refused
    |--------------------------------------------------------------------------
    */

    public function test_a_version_with_no_approved_artifacts_is_refused(): void
    {
        config()->set('factory.opencode.version', '2.8.0');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('No OpenCode release [2.8.0] is approved');

        OpenCodeRelease::approved();
    }

    public function test_there_is_no_latest_selector(): void
    {
        config()->set('factory.opencode.version', 'latest');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('An exact version is required');

        OpenCodeRelease::approved();
    }

    public function test_a_version_range_is_refused(): void
    {
        config()->set('factory.opencode.version', '^2.7');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('An exact version is required');

        OpenCodeRelease::approved();
    }

    public function test_a_target_with_no_approved_digest_is_refused_rather_than_downloaded(): void
    {
        config()->set('factory.opencode.releases', ['2.7.0' => [
            'linux-arm64' => ['asset' => 'opencode-linux-arm64.tar.gz'],
        ]]);

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('never downloaded without the digest it must match');

        OpenCodeRelease::approved()->artifactFor(DistributionTarget::parse('linux-arm64'));
    }

    public function test_an_approved_release_without_the_target_a_container_needs_is_refused(): void
    {
        config()->set('factory.opencode.releases', ['2.7.0' => [
            'linux-arm64' => ['asset' => 'a.tar.gz', 'sha256' => str_repeat('a', 64)],
        ]]);

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('[linux-x64]');

        OpenCodeRelease::approved()->artifactFor(DistributionTarget::parse('linux-x64'));
    }

    public function test_a_digest_that_is_not_a_sha_256_is_refused(): void
    {
        config()->set('factory.opencode.releases', ['2.7.0' => [
            'linux-arm64' => ['asset' => 'a.tar.gz', 'sha256' => 'not-a-digest'],
        ]]);

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('one 64-character SHA-256 digest');

        OpenCodeRelease::approved()->artifactFor(DistributionTarget::parse('linux-arm64'));
    }

    public function test_an_asset_name_that_is_a_path_is_refused(): void
    {
        config()->set('factory.opencode.releases', ['2.7.0' => [
            'linux-arm64' => ['asset' => '../../../etc/passwd', 'sha256' => str_repeat('a', 64)],
        ]]);

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('must name one archive file');

        OpenCodeRelease::approved()->artifactFor(DistributionTarget::parse('linux-arm64'));
    }

    public function test_a_download_location_outside_the_approved_sources_is_refused(): void
    {
        config()->set('factory.opencode.url', 'https://cdn.example.test/{version}/{asset}');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('not one of the approved distribution sources');

        OpenCodeRelease::approved()->artifactFor(DistributionTarget::parse('linux-arm64'));
    }

    public function test_a_plain_http_source_is_not_an_approved_source(): void
    {
        config()->set('factory.opencode.sources', ['http://github.com/anomalyco/opencode/releases/download/']);
        config()->set('factory.opencode.url', 'http://github.com/anomalyco/opencode/releases/download/v{version}/{asset}');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('not one of the approved distribution sources');

        OpenCodeRelease::approved()->artifactFor(DistributionTarget::parse('linux-arm64'));
    }

    public function test_a_location_that_walks_out_of_an_approved_source_is_refused(): void
    {
        config()->set('factory.opencode.url', 'https://github.com/anomalyco/opencode/releases/download/../../../{asset}');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('not one of the approved distribution sources');

        OpenCodeRelease::approved()->artifactFor(DistributionTarget::parse('linux-arm64'));
    }
}
