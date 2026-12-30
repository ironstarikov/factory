<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\Workspaces\WorkspaceException;
use Illuminate\Console\Command;

/**
 * Report which OpenCode configuration one Factory Request's prepared
 * environment has.
 *
 * Strictly read-only, and the list of things it does not do is the point: it
 * installs nothing, transfers nothing, creates no native state directory,
 * repairs no unexpected configuration, starts no OpenCode server, contacts no
 * provider and invokes no model. It looks, and it says what it found.
 *
 * It displays identifiers, digests, models and whether each engineering
 * credential is present — never a credential value, never a fragment of one,
 * and never the configuration document itself. An environment with no
 * configuration is a normal answer, not a failure.
 */
class InspectOpenCodeConfiguration extends Command
{
    protected $signature = 'factory:opencode:config:inspect {request : The Factory Request identifier}';

    protected $description = 'Read and verify the OpenCode configuration installed in a prepared Factory Request workspace';

    public function handle(OpenCodeConfiguration $configuration): int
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
            $approved = $configuration->approved();
            $credentials = $configuration->credentialsFor(configuration: $approved)->describe();
            $installed = $configuration->inspect($prepared);
        } catch (OpenCodeException|WorkspaceException $e) {
            $this->components->error(sprintf('Could not establish the configuration of [%s]. %s', $id, $e->getMessage()));

            $this->newLine();
            $this->components->warn(
                'Nothing was installed, replaced or repaired. Inspection only ever reports what it found.'
            );

            return self::FAILURE;
        }

        if ($installed === null) {
            $this->components->info(sprintf(
                'Workspace [%s] has no OpenCode configuration installed. Install the approved configuration with '
                    .'"php artisan factory:opencode:configure %s" when it is needed.',
                $prepared->workspaceId(),
                $id,
            ));

            $this->components->twoColumnDetail('Approved configuration', $configuration->configurationPath());
            $this->components->twoColumnDetail('Approved fingerprint', $configuration->fingerprintOf($approved));

            return self::SUCCESS;
        }

        $current = $installed->configurationDigest === $approved->installedDigest();

        $this->components->info(sprintf(
            'Workspace [%s] has an installed OpenCode configuration, and it %s.',
            $installed->workspaceId,
            $current ? 'is the approved baseline' : 'is not the approved baseline',
        ));

        $this->components->twoColumnDetail('Container', $installed->shortContainerId());
        $this->components->twoColumnDetail('OpenCode version', $installed->version);
        $this->components->twoColumnDetail('Executable SHA-256', $installed->executableSha256);
        $this->components->twoColumnDetail('Installed configuration', $installed->systemPath);
        $this->components->twoColumnDetail('Configuration SHA-256', $installed->configurationDigest);
        $this->components->twoColumnDetail('Configuration fingerprint', $installed->fingerprint);
        $this->components->twoColumnDetail('Approved providers', implode(', ', $installed->providers));
        $this->components->twoColumnDetail('Default model', $installed->defaultModel);
        $this->components->twoColumnDetail('Small model', $installed->smallModel);

        foreach ($installed->agents as $agent => $mode) {
            $this->components->twoColumnDetail('Agent', sprintf('%s (%s)', $agent, $mode));
        }

        foreach ($installed->state as $name => $path) {
            $this->components->twoColumnDetail('Native state ('.$name.')', $path);
        }

        foreach ($credentials as $name => $presence) {
            $this->components->twoColumnDetail('Credential', sprintf('%s — %s', $name, $presence));
        }

        $this->newLine();

        foreach ($installed->verified as $check) {
            $this->line('  <fg=green>✓</> '.$check);
        }

        $this->newLine();

        if (! $current) {
            $this->components->warn(sprintf(
                'The approved baseline at [%s] now fingerprints as %s. Installing it into this workspace is a '
                    .'deliberate act: run "php artisan factory:opencode:configure" while no engineering runtime is '
                    .'active.',
                $configuration->configurationPath(),
                $configuration->fingerprintOf($approved),
            ));
        }

        $this->components->warn(
            'This reports the configuration that is installed, not the configuration OpenCode resolves when it runs. '
                .'Verifying the effective runtime configuration requires starting a server, which this command does '
                .'not do.'
        );

        return self::SUCCESS;
    }
}
