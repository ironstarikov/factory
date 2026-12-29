<?php

namespace Tests\Feature\Workspaces;

use App\Models\Repository;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\TestCase;

/**
 * What a development environment is allowed to see of the Factory.
 *
 * A dev container is built and run from instructions the repository wrote, so
 * everything the Factory knows is a secret has to be gone before the first
 * subprocess starts. That is not a matter of simply not passing a token: the
 * inherited environment of a queue worker holds the application key, the AI
 * provider key, the intake secret and the database credentials, and a
 * devcontainer.json can ask for any host variable by name with
 * "${localEnv:…}".
 *
 * So the environment is reduced to an allow list, and this suite reads back
 * the environment of every faked invocation to prove it.
 */
class DevContainerCredentialIsolationTest extends TestCase
{
    use PreparesDevContainerFixtures, RefreshDatabase;

    private const TOKEN = 'github_pat_11ABCDEFG0aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789';

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Nothing secret reaches the tooling
    |--------------------------------------------------------------------------
    */

    #[DataProvider('secrets')]
    public function test_a_host_secret_is_removed_from_every_invocation(string $variable): void
    {
        putenv($variable.'='.self::TOKEN);
        $_ENV[$variable] = self::TOKEN;

        try {
            $this->provision();

            $this->assertNotEmpty($this->invocations);

            foreach ($this->invocations as $invocation) {
                $this->assertArrayHasKey($variable, $invocation['environment']);
                $this->assertFalse(
                    $invocation['environment'][$variable],
                    sprintf('[%s] was not removed from [%s].', $variable, $invocation['command']),
                );
            }
        } finally {
            putenv($variable);
            unset($_ENV[$variable]);
        }
    }

    public static function secrets(): array
    {
        return array_map(fn (string $variable) => [$variable], [
            'GH_TOKEN',
            'GITHUB_TOKEN',
            'APP_KEY',
            'FACTORY_INTAKE_TOKEN',
            'OPENAI_API_KEY',
            'ANTHROPIC_API_KEY',
            'DB_PASSWORD',
            'DATABASE_URL',
            'AWS_ACCESS_KEY_ID',
            'AWS_SECRET_ACCESS_KEY',
            'SSH_AUTH_SOCK',
            'GIT_ASKPASS',
        ]);
    }

    public function test_a_repository_credential_never_reaches_dev_container_tooling(): void
    {
        // A registered repository with a credential, in the same process: the
        // token exists and is retrievable, and still goes nowhere near here.
        $repository = Repository::factory()->create(['access_token' => self::TOKEN]);

        $this->assertSame(self::TOKEN, $repository->accessToken());

        $this->provision();

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString(self::TOKEN, $invocation['command']);
            $this->assertStringNotContainsString('github_pat_', $invocation['command']);
            $this->assertNotContains(self::TOKEN, array_map(strval(...), array_filter(
                $invocation['environment'],
                fn ($value) => $value !== false,
            )));
        }
    }

    public function test_the_environment_is_an_allow_list_rather_than_a_handful_of_removals(): void
    {
        putenv('FACTORY_SOMETHING_UNFORESEEN=secret');
        $_ENV['FACTORY_SOMETHING_UNFORESEEN'] = 'secret';

        try {
            $this->provision();

            $environment = $this->invocations[0]['environment'];

            // A variable nobody thought to deny is still gone, because the
            // question asked is what to keep.
            $this->assertFalse($environment['FACTORY_SOMETHING_UNFORESEEN']);

            // What is kept is what Docker and Node need, and it is kept by
            // being absent from the removals.
            foreach (['PATH', 'HOME', 'DOCKER_HOST'] as $needed) {
                $this->assertArrayNotHasKey($needed, array_filter(
                    $environment,
                    fn ($value) => $value === false,
                ));
            }
        } finally {
            putenv('FACTORY_SOMETHING_UNFORESEEN');
            unset($_ENV['FACTORY_SOMETHING_UNFORESEEN']);
        }
    }

    public function test_no_host_environment_is_forwarded_into_the_container(): void
    {
        $this->provision();

        foreach ($this->invocations as $invocation) {
            // "--remote-env" and "--secrets-file" are how the CLI is told to
            // put host values inside the container. Neither is ever used.
            $this->assertNotContains('--remote-env', $invocation['arguments']);
            $this->assertNotContains('--secrets-file', $invocation['arguments']);
            $this->assertNotContains('--dotfiles-repository', $invocation['arguments']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | What the caller is handed back
    |--------------------------------------------------------------------------
    */

    public function test_a_prepared_workspace_carries_no_credential(): void
    {
        Repository::factory()->create(['access_token' => self::TOKEN]);

        $prepared = $this->provision();

        $this->assertStringNotContainsString(self::TOKEN, serialize($prepared));
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($prepared));
        $this->assertStringNotContainsString('github_pat_', (string) json_encode($prepared));
    }

    /*
    |--------------------------------------------------------------------------
    | Non-interactive by construction
    |--------------------------------------------------------------------------
    */

    public function test_nothing_can_stop_to_ask_a_human(): void
    {
        $this->provision();

        foreach ($this->invocations as $invocation) {
            $this->assertSame('noninteractive', $invocation['environment']['DEBIAN_FRONTEND']);
            $this->assertFalse($invocation['environment']['GIT_ASKPASS']);
            $this->assertFalse($invocation['environment']['SSH_ASKPASS']);
        }
    }

    private function provision()
    {
        $this->fakeDevContainerTooling($this->workspace);

        return $this->app->make(WorkspaceManager::class)->provision($this->workspace);
    }
}
