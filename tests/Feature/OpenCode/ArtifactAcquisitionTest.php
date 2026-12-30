<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\DistributionTarget;
use App\OpenCode\OpenCodeDistribution;
use App\OpenCode\OpenCodeException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Obtaining one verified OpenCode executable onto the Factory host.
 *
 * The cache is real — a temporary directory, real files, real digests, real
 * tar parsing — and only the network is faked, because the suite must pass
 * with no network, no Docker and no paid services. The archives are a few
 * bytes built header by header rather than a committed binary.
 */
class ArtifactAcquisitionTest extends TestCase
{
    use PreparesOpenCodeFixtures;

    private DistributionTarget $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->target = DistributionTarget::parse('linux-arm64');
    }

    protected function tearDown(): void
    {
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | A successful acquisition
    |--------------------------------------------------------------------------
    */

    public function test_it_downloads_verifies_extracts_and_caches_the_approved_artifact(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $artifact = $this->distribution()->fetch($this->target);

        $this->assertSame('2.7.0', $artifact->version);
        $this->assertSame('linux-arm64', $artifact->target->name());
        $this->assertSame(hash('sha256', $archive), $artifact->archiveSha256);
        $this->assertSame(hash('sha256', 'the-executable'), $artifact->executableSha256);
        $this->assertSame(14, $artifact->bytes);
        $this->assertFileExists($artifact->path);
        $this->assertSame('the-executable', file_get_contents($artifact->path));
    }

    public function test_the_archive_digest_and_the_executable_digest_are_kept_apart(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $artifact = $this->distribution()->fetch($this->target);

        $this->assertNotSame($artifact->archiveSha256, $artifact->executableSha256);
        $this->assertSame(hash_file('sha256', $artifact->path), $artifact->executableSha256);
    }

    public function test_it_asks_the_official_release_location_for_the_approved_asset(): void
    {
        $archive = $this->releaseArchive();
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $this->distribution()->fetch($this->target);

        Http::assertSent(fn ($request) => $request->url()
            === 'https://github.com/anomalyco/opencode/releases/download/v2.7.0/opencode-linux-arm64.tar.gz');
    }

    public function test_the_cache_is_laid_out_by_release_and_distribution_target(): void
    {
        $archive = $this->releaseArchive();
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $artifact = $this->distribution()->fetch($this->target);

        $this->assertSame(
            config('factory.opencode.cache').'/2.7.0/linux-arm64/opencode',
            $artifact->path,
        );
        $this->assertFileExists(dirname($artifact->path).'/manifest.json');
    }

    public function test_the_manifest_records_what_the_artifact_is(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $artifact = $this->distribution()->fetch($this->target);
        $manifest = json_decode((string) file_get_contents(dirname($artifact->path).'/manifest.json'), true);

        $this->assertSame([
            'version' => '2.7.0',
            'target' => 'linux-arm64',
            'asset' => 'opencode-linux-arm64.tar.gz',
            'archive_sha256' => hash('sha256', $archive),
            'executable_sha256' => hash('sha256', 'the-executable'),
            'bytes' => 14,
        ], collect($manifest)->except('acquired_at')->all());
    }

    public function test_the_downloaded_archive_is_not_kept(): void
    {
        $archive = $this->releaseArchive();
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $artifact = $this->distribution()->fetch($this->target);

        $this->assertSame(
            ['manifest.json', 'opencode'],
            collect(scandir(dirname($artifact->path)))
                ->reject(fn (string $f) => str_starts_with($f, '.'))
                ->values()
                ->all(),
        );
    }

    public function test_the_cache_lives_outside_every_repository_checkout_and_workspace(): void
    {
        $this->assertStringContainsString(
            'factory/artifacts/opencode',
            (string) config('factory.opencode.cache'),
        );
        $this->assertStringNotContainsString(
            (string) config('factory.workspace.root'),
            (string) config('factory.opencode.cache'),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Reuse
    |--------------------------------------------------------------------------
    */

    public function test_an_already_verified_artifact_is_reused_without_downloading_again(): void
    {
        $archive = $this->releaseArchive();
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $first = $this->distribution()->fetch($this->target);

        Http::fake(['github.com/*' => fn () => throw new ConnectionException('nothing may be downloaded again')]);

        $second = $this->distribution()->fetch($this->target);

        $this->assertSame($first->path, $second->path);
        $this->assertSame($first->executableSha256, $second->executableSha256);
    }

    public function test_two_workspaces_on_one_host_share_the_same_verified_artifact(): void
    {
        $archive = $this->releaseArchive();
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $this->distribution()->fetch($this->target);
        $this->distribution()->fetch($this->target);

        Http::assertSentCount(1);
    }

    public function test_an_empty_cache_reports_no_artifact_rather_than_obtaining_one(): void
    {
        $this->approveRelease(['linux-arm64' => $this->releaseArchive()]);
        Http::fake(['github.com/*' => fn () => throw new ConnectionException('nothing may be downloaded')]);

        $this->assertNull($this->distribution()->cached($this->target));
    }

    public function test_a_cached_executable_that_no_longer_matches_its_manifest_is_not_served(): void
    {
        $archive = $this->releaseArchive();
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $artifact = $this->distribution()->fetch($this->target);
        file_put_contents($artifact->path, 'something else entirely');

        $this->assertNull($this->distribution()->cached($this->target));
    }

    public function test_a_modified_cache_entry_is_replaced_on_the_next_fetch(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $artifact = $this->distribution()->fetch($this->target);
        file_put_contents($artifact->path, 'tampered');

        $refetched = $this->distribution()->fetch($this->target);

        $this->assertSame(hash('sha256', 'the-executable'), $refetched->executableSha256);
        $this->assertSame('the-executable', file_get_contents($refetched->path));
    }

    /*
    |--------------------------------------------------------------------------
    | Approval, not merely internal consistency
    |--------------------------------------------------------------------------
    |
    | A cache entry has to agree with itself *and* with what is approved now.
    | Version pinning is not the same statement as continued approval of a
    | particular artifact: an administrator who corrects a digest, withdraws an
    | artifact or re-approves a re-tagged release changes what is approved
    | without changing the version.
    |
    */

    public function test_a_cache_entry_whose_approved_checksum_has_changed_is_not_served(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $this->distribution()->fetch($this->target);

        // The same version, a different approved artifact — and the cache
        // entry is still perfectly consistent with its own manifest.
        $replacement = $this->releaseArchive('a-corrected-executable');
        $this->approveRelease(['linux-arm64' => $replacement]);

        $this->assertNull($this->distribution()->cached($this->target));
    }

    public function test_an_entry_whose_approval_changed_is_replaced_on_the_next_fetch(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $this->distribution()->fetch($this->target);

        $replacement = $this->releaseArchive('a-corrected-executable');
        $this->approveRelease(['linux-arm64' => $replacement]);
        $this->fakeDownload($replacement);

        $refetched = $this->distribution()->fetch($this->target);

        $this->assertSame(hash('sha256', 'a-corrected-executable'), $refetched->executableSha256);
        $this->assertSame(hash('sha256', $replacement), $refetched->archiveSha256);
        $this->assertSame('a-corrected-executable', file_get_contents($refetched->path));
    }

    public function test_a_cache_entry_recorded_against_another_release_asset_is_not_served(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $artifact = $this->distribution()->fetch($this->target);

        // The administrator approves the same bytes under a different asset
        // name, which is a different approved artifact.
        $releases = config('factory.opencode.releases');
        $releases['2.7.0']['linux-arm64']['asset'] = 'opencode-linux-arm64-renamed.tar.gz';
        config()->set('factory.opencode.releases', $releases);

        $this->assertNull($this->distribution()->cached($this->target));
        $this->assertFileExists($artifact->path);
    }

    public function test_a_cache_entry_from_another_version_is_not_served_for_this_one(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        $artifact = $this->distribution()->fetch($this->target);

        // Its manifest, moved into the directory a newer version would use.
        $newer = dirname(dirname($artifact->path)).'/2.8.0/linux-arm64';
        mkdir($newer, 0o700, true);
        copy($artifact->path, $newer.'/opencode');
        copy(dirname($artifact->path).'/manifest.json', $newer.'/manifest.json');

        $this->approveRelease(['linux-arm64' => $archive], version: '2.8.0');

        $this->assertNull($this->distribution()->cached($this->target));
    }

    /*
    |--------------------------------------------------------------------------
    | Integrity
    |--------------------------------------------------------------------------
    */

    public function test_an_artifact_that_does_not_match_the_approved_digest_is_discarded(): void
    {
        $this->approveRelease(['linux-arm64' => $this->releaseArchive('the-executable')]);
        $this->fakeDownload($this->releaseArchive('something-else'));

        try {
            $this->distribution()->fetch($this->target);
            $this->fail('A digest mismatch must not be accepted.');
        } catch (OpenCodeException $e) {
            $this->assertSame('archive_digest_mismatch', $e->type);
            $this->assertStringContainsString('never retried and never accepted', $e->getMessage());
        }

        $this->assertFileDoesNotExist(
            $this->distribution()->directory('2.7.0', $this->target).'/opencode'
        );
    }

    public function test_a_truncated_download_is_a_digest_mismatch_and_nothing_is_published(): void
    {
        $archive = $this->releaseArchive();
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload(substr($archive, 0, (int) (strlen($archive) / 2)));

        try {
            $this->distribution()->fetch($this->target);
            $this->fail('A truncated download must not be accepted.');
        } catch (OpenCodeException $e) {
            $this->assertSame('archive_digest_mismatch', $e->type);
        }

        $this->assertDirectoryDoesNotExist(
            $this->distribution()->directory('2.7.0', $this->target).'/opencode'
        );
    }

    public function test_an_interrupted_transfer_leaves_nothing_in_the_cache(): void
    {
        $this->approveRelease(['linux-arm64' => $this->releaseArchive()]);
        Http::fake(['github.com/*' => fn () => throw new ConnectionException('connection reset')]);

        try {
            $this->distribution()->fetch($this->target);
            $this->fail('An interrupted download must fail.');
        } catch (OpenCodeException $e) {
            $this->assertSame('download_failed', $e->type);
        }

        $directory = $this->distribution()->directory('2.7.0', $this->target);

        $this->assertSame([], collect(scandir($directory))
            ->reject(fn (string $f) => in_array($f, ['.', '..', '.lock'], true))
            ->values()
            ->all());
    }

    public function test_an_http_error_is_reported_without_quoting_the_response(): void
    {
        $this->approveRelease(['linux-arm64' => $this->releaseArchive()]);
        $this->fakeDownload('<html>404 not found, token=hunter2</html>', 404);

        try {
            $this->distribution()->fetch($this->target);
            $this->fail('A failed download must fail.');
        } catch (OpenCodeException $e) {
            $this->assertSame('download_failed', $e->type);
            $this->assertStringContainsString('HTTP 404', $e->getMessage());
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }

    public function test_nothing_incomplete_is_ever_visible_under_the_published_name(): void
    {
        $archive = $this->releaseArchive();
        $this->approveRelease(['linux-arm64' => $archive]);

        // The response body is written to the sink, and the digest check then
        // rejects it: the published path must never have existed.
        $this->fakeDownload('not an archive at all');

        $published = $this->distribution()->directory('2.7.0', $this->target).'/opencode';

        try {
            $this->distribution()->fetch($this->target);
        } catch (OpenCodeException) {
            // expected
        }

        $this->assertFileDoesNotExist($published);
    }

    /*
    |--------------------------------------------------------------------------
    | Archive safety
    |--------------------------------------------------------------------------
    */

    #[DataProvider('unsafeArchives')]
    public function test_an_unsafe_archive_is_refused(string $because, array $entries): void
    {
        $archive = $this->archive($entries);
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        try {
            $this->distribution()->fetch($this->target);
            $this->fail('An unsafe archive must be refused: '.$because);
        } catch (OpenCodeException $e) {
            $this->assertSame('unsafe_archive', $e->type, $because);
            $this->assertStringContainsString('exactly one regular file', $e->getMessage());
        }

        $this->assertFileDoesNotExist(
            $this->distribution()->directory('2.7.0', $this->target).'/opencode'
        );
    }

    public static function unsafeArchives(): array
    {
        return [
            'an absolute path' => ['absolute path', [
                ['name' => '/etc/cron.d/backdoor', 'content' => 'x'],
            ]],
            'directory traversal' => ['traversal', [
                ['name' => '../../../../etc/passwd', 'content' => 'x'],
            ]],
            'a symbolic link' => ['symlink', [
                ['name' => 'opencode', 'type' => '2', 'linkname' => '/etc/shadow'],
            ]],
            'a hard link' => ['hard link', [
                ['name' => 'opencode', 'type' => '1', 'linkname' => '/etc/shadow'],
            ]],
            'a character device' => ['device', [
                ['name' => 'opencode', 'type' => '3'],
            ]],
            'a FIFO' => ['fifo', [
                ['name' => 'opencode', 'type' => '6'],
            ]],
            'a directory entry' => ['directory', [
                ['name' => 'opencode', 'type' => '5'],
            ]],
            'a GNU long name' => ['long name', [
                ['name' => '././@LongLink', 'type' => 'L', 'content' => "opencode\0"],
            ]],
            'pax headers' => ['pax', [
                ['name' => 'PaxHeaders/opencode', 'type' => 'x', 'content' => "30 path=opencode\n"],
            ]],
            'a directory prefix' => ['prefix', [
                ['name' => 'opencode', 'prefix' => 'opt/factory', 'content' => 'x'],
            ]],
            'a second file beside the executable' => ['second file', [
                ['name' => 'opencode', 'content' => 'x'],
                ['name' => 'install.sh', 'content' => 'rm -rf /'],
            ]],
            'an unexpected name' => ['wrong name', [
                ['name' => 'opencode2', 'content' => 'x'],
            ]],
            'no executable at all' => ['empty', []],
        ];
    }

    public function test_an_archive_that_is_not_a_tar_is_refused(): void
    {
        $archive = (string) gzencode(str_repeat('not a tar header at all', 100));
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        try {
            $this->distribution()->fetch($this->target);
            $this->fail('A non-tar archive must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('unsafe_archive', $e->type);
        }
    }

    public function test_a_truncated_member_is_refused_and_nothing_partial_is_published(): void
    {
        // A header claiming more content than the archive holds.
        $archive = $this->archive([['name' => 'opencode', 'content' => str_repeat('x', 512)]], terminate: false);
        $archive = (string) gzencode(substr((string) gzdecode($archive), 0, 700));

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        try {
            $this->distribution()->fetch($this->target);
            $this->fail('A truncated member must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('extraction_failed', $e->type);
        }

        $this->assertFileDoesNotExist(
            $this->distribution()->directory('2.7.0', $this->target).'/opencode'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Concurrency
    |--------------------------------------------------------------------------
    */

    public function test_a_concurrent_population_of_the_same_entry_never_exposes_a_partial_artifact(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);

        $directory = $this->distribution()->directory('2.7.0', $this->target);
        mkdir($directory, 0o700, true);

        // Another process holds the entry's lock while this one asks for it.
        $other = fopen($directory.'/.lock', 'c');
        flock($other, LOCK_EX);

        config()->set('factory.opencode.download_timeout', 1);
        $this->fakeDownload($archive);

        try {
            $this->distribution()->fetch($this->target);
            $this->fail('A locked cache entry must not be populated by a second process.');
        } catch (OpenCodeException $e) {
            $this->assertSame('cache_busy', $e->type);
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }

        $this->assertFileDoesNotExist($directory.'/opencode');
        Http::assertNothingSent();
    }

    public function test_an_artifact_published_while_waiting_is_used_instead_of_downloaded_again(): void
    {
        $archive = $this->releaseArchive('the-executable');
        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);

        // One fetch populates the entry; the second takes the lock, finds the
        // artifact already published, and must not request anything.
        $this->distribution()->fetch($this->target);
        Http::fake(['github.com/*' => fn () => throw new ConnectionException('nothing may be downloaded again')]);

        $this->assertSame(
            hash('sha256', 'the-executable'),
            $this->distribution()->fetch($this->target)->executableSha256,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The cache directory itself
    |--------------------------------------------------------------------------
    */

    public function test_a_relative_cache_location_is_refused(): void
    {
        $this->approveRelease(['linux-arm64' => $this->releaseArchive()]);
        config()->set('factory.opencode.cache', 'storage/opencode');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('is not an absolute path');

        $this->distribution()->fetch($this->target);
    }

    public function test_a_cache_this_identity_cannot_write_to_is_refused(): void
    {
        $this->approveRelease(['linux-arm64' => $this->releaseArchive()]);

        $directory = $this->distribution()->directory('2.7.0', $this->target);
        mkdir($directory, 0o700, true);
        chmod($directory, 0o500);

        try {
            $this->distribution()->fetch($this->target);
            $this->fail('An unwritable cache must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('cache_not_usable', $e->type);
            $this->assertTrue($e->namesHostPath);
        } finally {
            chmod($directory, 0o700);
        }
    }

    private function distribution(): OpenCodeDistribution
    {
        return new OpenCodeDistribution;
    }
}
