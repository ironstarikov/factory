<?php

namespace Tests\Unit\Workspaces;

use App\Workspaces\Workspace;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Workspace object: a description of a checkout, and nothing more.
 */
class WorkspaceTest extends TestCase
{
    public function test_the_working_branch_is_named_after_the_workspace(): void
    {
        $this->assertSame('factory/01JF8Z4K3M7Q0X9V2T6B5N1C4D', Workspace::branchName('01JF8Z4K3M7Q0X9V2T6B5N1C4D'));
    }

    public function test_the_object_describes_a_checkout_and_holds_no_credential(): void
    {
        $workspace = $this->workspace();

        $this->assertSame('/srv/factory/workspaces/01JF8Z4K3M7Q0X9V2T6B5N1C4D', $workspace->path);
        $this->assertSame($workspace->path.'/repository', $workspace->repositoryPath);

        // Whatever a Workspace is serialised into — a log line, a queue
        // payload, a JSON response — can only contain these seven values.
        $this->assertSame(
            ['id', 'repositoryId', 'path', 'repositoryPath', 'reference', 'commit', 'branch'],
            array_keys(get_object_vars($workspace)),
        );
    }

    #[DataProvider('secretShapes')]
    public function test_nothing_token_shaped_survives_into_a_serialised_workspace(string $needle): void
    {
        $this->assertStringNotContainsString($needle, serialize($this->workspace()));
    }

    public static function secretShapes(): array
    {
        return [
            'a classic PAT' => ['ghp_'],
            'a fine-grained PAT' => ['github_pat_'],
            'an access token field' => ['access_token'],
            'a credential in a URL' => ['@github.com'],
        ];
    }

    private function workspace(): Workspace
    {
        return new Workspace(
            id: '01JF8Z4K3M7Q0X9V2T6B5N1C4D',
            repositoryId: '01JF8Z4K3M7Q0X9V2T6B5N1C4E',
            path: '/srv/factory/workspaces/01JF8Z4K3M7Q0X9V2T6B5N1C4D',
            repositoryPath: '/srv/factory/workspaces/01JF8Z4K3M7Q0X9V2T6B5N1C4D/repository',
            reference: 'main',
            commit: '1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b',
            branch: 'factory/01JF8Z4K3M7Q0X9V2T6B5N1C4D',
        );
    }
}
