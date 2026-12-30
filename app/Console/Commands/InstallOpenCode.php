<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\InstalledRuntime;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeInstallation;
use App\Workspaces\WorkspaceException;
use Illuminate\Console\Command;

/**
 * Install the approved OpenCode runtime into one Factory Request's existing
 * prepared development environment.
 *
 * Administrative, and deliberately separate from preparation: becoming
 * "prepared" does not install a runtime, onboarding does not install one, and
 * nothing installs one behind an operator's back. A future engineering runtime
 * will call the same service when it actually needs OpenCode.
 *
 * It takes a Factory Request identifier and nothing else — no container ID, no
 * host path, no version, no URL, no credential. The environment it installs
 * into is the one that request recorded, re-confirmed with Docker before
 * anything is transferred, and an environment that is gone is reported rather
 * than recreated.
 *
 * It never changes the request's lifecycle status. A runtime that would not
 * install says nothing about whether the Factory accepted the work or prepared
 * an environment for it, and overwriting a qualification result because a
 * 268 MB download failed would be wrong.
 */
class InstallOpenCode extends Command
{
    protected $signature = 'factory:opencode:install {request : The Factory Request identifier}';

    protected $description = 'Install the approved OpenCode runtime into a prepared Factory Request workspace';

    public function handle(OpenCodeInstallation $installation): int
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
            $runtime = $installation->install($prepared);
        } catch (OpenCodeException|WorkspaceException $e) {
            return $this->reportFailure($request, $e);
        }

        $this->components->info($runtime->reused
            ? sprintf('Workspace [%s] already has the approved OpenCode runtime; nothing was installed.', $runtime->workspaceId)
            : sprintf('Installed OpenCode %s into workspace [%s].', $runtime->version, $runtime->workspaceId));

        $this->report($runtime);

        $this->components->info(
            'The repository checkout, its working branch, its dependencies and its Dev Container definition are '
                .'untouched. No OpenCode configuration was written, no server was started, no provider credential was '
                .'supplied and no model was invoked.'
        );

        return self::SUCCESS;
    }

    private function report(InstalledRuntime $runtime): void
    {
        $this->components->twoColumnDetail('Workspace', $runtime->workspaceId);
        $this->components->twoColumnDetail('Container', $runtime->shortContainerId());
        $this->components->twoColumnDetail('OpenCode version', $runtime->version);
        $this->components->twoColumnDetail('Distribution target', $runtime->target->name().' — '.$runtime->target->describe());
        $this->components->twoColumnDetail('Executable SHA-256', $runtime->executableSha256);
        $this->components->twoColumnDetail('Installed at', $runtime->path);
        $this->components->twoColumnDetail('Runs as', $runtime->developmentUser);

        $this->newLine();

        foreach ($runtime->verified as $check) {
            $this->line('  <fg=green>✓</> '.$check);
        }

        $this->newLine();
    }

    /**
     * Explain a failure, and say what was deliberately left alone.
     *
     * The request's status, its qualification result and its prepared
     * environment are all reported as untouched, because that is the part an
     * operator has to be able to rely on: an administrative runtime
     * installation that failed is not a Factory Request that failed.
     */
    private function reportFailure(FactoryRequest $request, OpenCodeException|WorkspaceException $e): int
    {
        $this->components->error(sprintf('Could not install OpenCode for [%s]. %s', $request->getKey(), $e->getMessage()));

        if ($e instanceof OpenCodeException && $e->target !== null) {
            $this->components->twoColumnDetail('Distribution target', $e->target);
        }

        if ($e->containerId !== null) {
            $this->components->twoColumnDetail('Container', substr($e->containerId, 0, 12));
        }

        $this->components->twoColumnDetail('Request status', $request->status->value.' (unchanged)');

        $this->newLine();
        $this->components->warn(
            'Nothing was retried or repaired. The prepared workspace is preserved exactly as it is, and this request\'s '
                .'status, qualification result and preparation record are unchanged.'
        );

        return self::FAILURE;
    }
}
