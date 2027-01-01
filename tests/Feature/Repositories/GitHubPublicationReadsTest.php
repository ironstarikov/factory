<?php

namespace Tests\Feature\Repositories;

use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Reading what GitHub holds for one branch, without mistaking a neighbour for it. */
class GitHubPublicationReadsTest extends TestCase
{
    private const COMMIT = 'b1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    private const OTHER = 'c1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    public function test_a_branch_whose_name_merely_begins_the_same_is_another_branch(): void
    {
        $this->answer([
            ['ref' => 'refs/heads/factory/A-2', 'object' => ['sha' => self::OTHER]],
            ['ref' => 'refs/heads/factory/A', 'object' => ['sha' => self::COMMIT]],
        ]);

        $this->assertSame(self::COMMIT, app(GitHub::class)->branchCommit('acme/widgets', 'factory/A', 'a-token'));
        $this->assertNull(app(GitHub::class)->branchCommit('acme/widgets', 'factory/A-', 'a-token'));
    }

    public function test_an_open_pull_request_is_preferred_and_one_from_a_fork_is_ignored(): void
    {
        $this->answer([
            $this->pullRequest(4, repository: 'somebody/widgets'),
            $this->pullRequest(3, state: 'closed', mergedAt: '2026-12-01T00:00:00Z'),
            $this->pullRequest(2),
        ]);

        $this->assertSame([
            'number' => 2, 'state' => 'open', 'base' => 'main', 'commit' => self::COMMIT,
            'url' => 'https://github.com/acme/widgets/pull/2',
        ], app(GitHub::class)->pullRequestFrom('acme/widgets', 'factory/A', 'a-token')?->toArray());
    }

    public function test_a_merged_pull_request_is_said_to_be_merged(): void
    {
        $this->answer([$this->pullRequest(3, state: 'closed', mergedAt: '2026-12-01T00:00:00Z')]);

        $this->assertSame('merged', app(GitHub::class)->pullRequestFrom('acme/widgets', 'factory/A', 'a-token')?->state);
    }

    #[DataProvider('unreadableAnswers')]
    public function test_an_answer_that_cannot_be_read_is_never_an_absent_branch(string $output, int $exitCode): void
    {
        Process::fake(["'gh' *" => Process::result(output: $output, exitCode: $exitCode)]);

        $this->expectException(GitHubException::class);

        app(GitHub::class)->branchCommit('acme/widgets', 'factory/A', 'a-token');
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function unreadableAnswers(): array
    {
        return [
            'a refusal' => ['gh: HTTP 404', 1],
            'not JSON' => ['<html>', 0],
            'not a list' => ['{"message":"Moved"}', 0],
            'no commit' => ['[{"ref":"refs/heads/factory/A","object":{}}]', 0],
        ];
    }

    private function answer(array $body): void
    {
        Process::fake(["'gh' *" => Process::result((string) json_encode($body))]);
    }

    /** @return array<string, mixed> */
    private function pullRequest(
        int $number,
        string $state = 'open',
        ?string $mergedAt = null,
        string $repository = 'acme/widgets',
    ): array {
        return [
            'number' => $number, 'state' => $state, 'merged_at' => $mergedAt, 'base' => ['ref' => 'main'],
            'head' => ['ref' => 'factory/A', 'sha' => self::COMMIT, 'repo' => ['full_name' => $repository]],
        ];
    }
}
