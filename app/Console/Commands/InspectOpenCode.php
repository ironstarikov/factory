<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeDistribution;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeInstallation;
use App\Workspaces\WorkspaceException;
use Illuminate\Console\Command;

/**
 * Report which OpenCode runtime one Factory Request's prepared environment has.
 *
 * Strictly read-only, and the list of things it does not do is the point: it
 * downloads no artifact, installs nothing, upgrades nothing, repairs no
 * corrupted installation, starts no OpenCode server and invokes no AI. It
 * looks, and it says what it found.
 *
 * It does execute the installed executable with "--version", as the existing
 * development user, because a manifest is not evidence that an executable
 * still exists or still matches its digest. That invocation starts no service,
 * and the absence of one afterwards is asserted.
 *
 * An environment with no runtime is a normal answer, not a failure.
 */
class InspectOpenCode extends Command
{
    protected $signature = 'factory:opencode:inspect {request : The Factory Request identifier}';

    protected $description = 'Read and verify the OpenCode runtime installed in a prepared Factory Request workspace';

    public function handle(OpenCodeInstallation $installation, OpenCodeDistribution $distribution): int
    {
        $id = (string) $this->argument('request');

        $request = FactoryRequest::query()->whereKey($id)->first();

        if ($request === null) {
            $this->components->error(sprintf('No Factory Request [%s] exists.', $id));

            return self::FAILURE;
        }

        $prepared = $request->preparedWorkspace();

        if ($prepared === null) {
            $this->components->error(OpenCodeException::noPreparedEnvironment($id)->getMessage());

            return self::FAILURE;
        }

        try {
            $approved = $distribution->release()->version;
            $runtime = $installation->inspect($prepared);
        } catch (OpenCodeException|WorkspaceException $e) {
            $this->components->error(sprintf('Could not establish the runtime of [%s]. %s', $id, $e->getMessage()));

            $this->newLine();
            $this->components->warn(
                'Nothing was downloaded, installed, replaced or repaired. Inspection only ever reports what it found.'
            );

            return self::FAILURE;
        }

        if ($runtime === null) {
            $this->components->info(sprintf(
                'Workspace [%s] has no OpenCode runtime installed. Install one with '
                    .'"php artisan factory:opencode:install %s" when it is needed.',
                $prepared->workspaceId(),
                $id,
            ));

            return self::SUCCESS;
        }

        $this->components->info(sprintf('Workspace [%s] has OpenCode %s.', $runtime->workspaceId, $runtime->version));

        $this->components->twoColumnDetail('Container', $runtime->shortContainerId());
        $this->components->twoColumnDetail('OpenCode version', $runtime->version.($runtime->version === $approved
            ? ' (the approved release)'
            : sprintf(' (pinned; the approved release is now %s)', $approved)));
        $this->components->twoColumnDetail('Distribution target', $runtime->target->name().' — '.$runtime->target->describe());
        $this->components->twoColumnDetail('Executable SHA-256', $runtime->executableSha256);
        $this->components->twoColumnDetail('Installed at', $runtime->path);
        $this->components->twoColumnDetail('Installed', $runtime->installedAt);
        $this->components->twoColumnDetail('Runs as', $runtime->developmentUser);

        $this->newLine();

        foreach ($runtime->verified as $check) {
            $this->line('  <fg=green>✓</> '.$check);
        }

        $this->newLine();

        if ($runtime->version !== $approved) {
            $this->components->warn(sprintf(
                'This workspace is pinned to OpenCode %s and keeps it. Approving a newer release does not upgrade an '
                    .'existing workspace, because its native session data may depend on the version it was prepared '
                    .'with; a new workspace gets %s.',
                $runtime->version,
                $approved,
            ));
        }

        return self::SUCCESS;
    }
}
