<?php

namespace App\Console\Commands;

use App\OpenCode\CachedArtifact;
use App\OpenCode\DistributionTarget;
use App\OpenCode\OpenCodeDistribution;
use App\OpenCode\OpenCodeException;
use Illuminate\Console\Command;

/**
 * Obtain and verify the approved OpenCode artifacts for named targets.
 *
 * An administrative command, and the only thing in the Factory that downloads
 * an OpenCode release at all: ordinary engineering execution never reaches the
 * network for a runtime, and nothing downloads a release automatically.
 *
 * Targets are named explicitly, never inferred and never "all". A host that
 * only ever runs ARM64 containers has no business holding a 268 MB x86-64
 * executable because something decided to be helpful, and which artifacts a
 * host should hold is an operational decision.
 *
 * It accepts no URL, no digest, no version and no credential. Everything it
 * needs comes from administrator-controlled configuration.
 */
class FetchOpenCode extends Command
{
    protected $signature = 'factory:opencode:fetch
        {--target=* : A distribution target to obtain, e.g. "linux-arm64"; repeatable}
        {--list : List the supported distribution targets and what is already cached}';

    protected $description = 'Download and verify the approved OpenCode release artifacts for named distribution targets';

    public function handle(OpenCodeDistribution $distribution): int
    {
        try {
            $release = $distribution->release();
        } catch (OpenCodeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf('Approved OpenCode release: %s.', $release->version));

        if ($this->option('list')) {
            return $this->listTargets($distribution, $release->targets());
        }

        $requested = array_values(array_unique(array_map(strval(...), (array) $this->option('target'))));

        if ($requested === []) {
            $this->components->error(sprintf(
                'Name at least one distribution target with --target. This release has approved artifacts for: %s. '
                    .'Run it with --list to see which are already cached.',
                implode(', ', $release->targets()),
            ));

            return self::FAILURE;
        }

        $failed = false;

        foreach ($requested as $name) {
            $failed = ! $this->fetch($distribution, $name) || $failed;
        }

        $this->newLine();
        $this->components->info(
            'Artifacts are verified once per host and copied into containers from there. Nothing is downloaded during '
                .'engineering execution, nothing older is deleted, and no installation happened here.'
        );

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Obtain one target's artifact, reporting what it is. */
    private function fetch(OpenCodeDistribution $distribution, string $name): bool
    {
        try {
            $target = DistributionTarget::parse($name);
            $cached = $distribution->cached($target);
            $artifact = $distribution->fetch($target);
        } catch (OpenCodeException $e) {
            $this->newLine();
            $this->components->error(sprintf('[%s] was not obtained. %s', $name, $e->getMessage()));

            return false;
        }

        $this->newLine();
        $this->components->twoColumnDetail(
            '<options=bold>'.$target->name().'</>',
            $cached === null ? 'obtained and verified' : 'already cached and verified',
        );

        $this->report($artifact);

        return true;
    }

    private function listTargets(OpenCodeDistribution $distribution, array $approved): int
    {
        $this->newLine();

        foreach (DistributionTarget::supported() as $name) {
            if (! in_array($name, $approved, true)) {
                $this->components->twoColumnDetail($name, '<fg=gray>no approved artifact</>');

                continue;
            }

            try {
                $cached = $distribution->cached(DistributionTarget::parse($name));
            } catch (OpenCodeException $e) {
                $this->components->twoColumnDetail($name, '<fg=red>'.class_basename($e).'</>');

                continue;
            }

            $this->components->twoColumnDetail(
                $name,
                $cached === null
                    ? 'approved, not cached'
                    : 'cached '.substr($cached->executableSha256, 0, 12).' <fg=green;options=bold>READY</>',
            );
        }

        $this->newLine();
        $this->line('  <fg=gray>Cache</> '.$distribution->root());
        $this->newLine();

        return self::SUCCESS;
    }

    private function report(CachedArtifact $artifact): void
    {
        $this->components->twoColumnDetail('Platform', $artifact->target->describe());
        $this->components->twoColumnDetail('Release asset', $artifact->asset);
        $this->components->twoColumnDetail('Archive SHA-256', $artifact->archiveSha256);
        $this->components->twoColumnDetail('Executable SHA-256', $artifact->executableSha256);
        $this->components->twoColumnDetail('Executable size', sprintf('%.0f MiB', $artifact->bytes / 1048576));
        $this->components->twoColumnDetail('Acquired', $artifact->acquiredAt);

        $this->newLine();
        $this->line('  <fg=gray>Cached at</> '.$artifact->path);
        $this->newLine();
    }
}
