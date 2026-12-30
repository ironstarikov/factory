<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\OpenCode\RuntimeConfiguration;
use App\Workspaces\WorkspaceException;
use Illuminate\Console\Command;

/**
 * Validate the approved OpenCode configuration and install it into one
 * Factory Request's already bootstrapped prepared environment.
 *
 * Administrative, and deliberately separate from preparation and from runtime
 * installation: becoming "prepared" configures nothing, installing a runtime
 * configures nothing, and nothing configures a workspace behind an operator's
 * back. The engineering invocation code will call the same service.
 *
 * It takes a Factory Request identifier and nothing else — no container ID, no
 * host path, no provider, no model, no credential. The configuration it
 * installs is the administrator-owned document named in Factory
 * configuration; a request, a repository and a command argument have no say in
 * which document that is.
 *
 * It starts no OpenCode server, invokes no model, contacts no provider and
 * never changes the request's lifecycle status. A configuration that will not
 * install says nothing about whether the Factory accepted the work.
 */
class ConfigureOpenCode extends Command
{
    protected $signature = 'factory:opencode:configure {request : The Factory Request identifier}';

    protected $description = 'Validate and install the approved OpenCode configuration into a prepared Factory Request workspace';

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
            $configured = $configuration->configure($prepared);
            $credentials = $configuration->credentialsFor()->describe();
        } catch (OpenCodeException|WorkspaceException $e) {
            return $this->reportFailure($request, $e);
        }

        $this->components->info($configured->reused
            ? sprintf('Workspace [%s] already has the approved OpenCode configuration; nothing was transferred.', $configured->workspaceId)
            : sprintf('Installed the approved OpenCode configuration into workspace [%s].', $configured->workspaceId));

        $this->report($configured, $credentials);

        $this->components->info(
            'The repository checkout, its working branch and any existing native session data are untouched. No '
                .'credential value is in the installed configuration, no OpenCode server was started and no model was '
                .'invoked.'
        );

        return self::SUCCESS;
    }

    /** @param  array<string, string>  $credentials */
    private function report(RuntimeConfiguration $configured, array $credentials): void
    {
        $this->components->twoColumnDetail('Workspace', $configured->workspaceId);
        $this->components->twoColumnDetail('Container', $configured->shortContainerId());
        $this->components->twoColumnDetail('OpenCode version', $configured->version);
        $this->components->twoColumnDetail('Installed configuration', $configured->systemPath);
        $this->components->twoColumnDetail('Configuration SHA-256', $configured->configurationDigest);
        $this->components->twoColumnDetail('Configuration fingerprint', $configured->fingerprint);
        $this->components->twoColumnDetail('Approved providers', implode(', ', $configured->providers));
        $this->components->twoColumnDetail('Default model', $configured->defaultModel);
        $this->components->twoColumnDetail('Small model', $configured->smallModel);

        foreach ($configured->agents as $agent => $mode) {
            $this->components->twoColumnDetail('Agent', sprintf('%s (%s)', $agent, $mode));
        }

        $this->components->twoColumnDetail('Native state', $configured->state['data']);

        foreach ($credentials as $name => $presence) {
            $this->components->twoColumnDetail('Credential', sprintf('%s — %s', $name, $presence));
        }

        $this->newLine();

        foreach ($configured->verified as $check) {
            $this->line('  <fg=green>✓</> '.$check);
        }

        $this->newLine();

        if (in_array('absent', $credentials, true)) {
            $this->components->warn(
                'Some engineering credentials are not configured on this host. The configuration is credential-free at '
                    .'rest and installs without them; an invocation that needs a missing one fails before any model '
                    .'executes.'
            );
        }

        $this->components->warn(
            'The installed configuration constrains the engineering runtime\'s own tool use. It is not a sandbox: the '
                .'development user may have sudo, repository-owned scripts run outside the agent\'s native tool '
                .'permissions, and the container is the containment boundary. What OpenCode actually resolves at '
                .'runtime is verified when a server is started, which this command does not do.'
        );
    }

    private function reportFailure(FactoryRequest $request, OpenCodeException|WorkspaceException $e): int
    {
        $this->components->error(sprintf('Could not configure OpenCode for [%s]. %s', $request->getKey(), $e->getMessage()));

        if ($e->containerId !== null) {
            $this->components->twoColumnDetail('Container', substr($e->containerId, 0, 12));
        }

        $this->components->twoColumnDetail('Request status', $request->status->value.' (unchanged)');

        $this->newLine();
        $this->components->warn(
            'Nothing was retried or repaired. The prepared workspace, its installed runtime and any existing native '
                .'session data are preserved exactly as they are, and this request\'s status, qualification result and '
                .'preparation record are unchanged.'
        );

        return self::FAILURE;
    }
}
