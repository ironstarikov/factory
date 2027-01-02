<?php

namespace Tests\Feature\Execution;

use App\Execution\Candidate;
use App\Execution\CandidateInspection;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use Closure;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InspectsCandidates;
use Tests\TestCase;

/** What Git is asked about a checkout, by the real script and the real Git. */
class CandidateInspectionTest extends TestCase
{
    use InspectsCandidates;

    private string $path;

    private PreparedWorkspace $prepared;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/factory-candidate-'.bin2hex(random_bytes(6));
        mkdir($this->path, 0o700);
        $this->prepared = new PreparedWorkspace(
            workspace: new Workspace(
                '01JF8Z4K3M7Q0X9V2T6B5N1C4D', 'repository', dirname($this->path), $this->path, 'main',
                $this->createCheckout($this->path, 'factory/work'), 'factory/work',
            ),
            containerId: str_repeat('ab', 32), containerWorkspaceFolder: '/workspaces/repository', remoteUser: 'vscode',
            configPath: '', idLabels: [], composeProject: '', readiness: [],
        );

        Process::preventStrayProcesses();
        Process::fake(["'docker' *" => fn ($process) => $this->inspectOnHost($process->command, $this->path)]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->path));

        parent::tearDown();
    }

    public function test_an_untouched_checkout_is_its_source(): void
    {
        $baseline = $this->inspect();

        $this->assertTrue($baseline->isSource());
        $this->assertSame(0, $baseline->uncommitted);
        $this->assertSame(['nothing_committed'], $baseline->problems($baseline));
    }

    public function test_committed_work_is_described_by_what_git_says_about_it(): void
    {
        $baseline = $this->inspect();
        $this->commitChange($this->path);
        $commit = $this->commitChange($this->path, 'new', 'b.txt');
        mkdir($this->path.'/ignored');
        touch($this->path.'/ignored/output');

        $candidate = $this->inspect();

        $this->assertSame([], $candidate->problems($baseline));
        $this->assertSame([$commit, 2, 2, 0, true], [
            $candidate->commit, $candidate->commits, $candidate->filesChanged, $candidate->uncommitted, $candidate->descendsFromSource,
        ]);
        $this->assertTrue($candidate->matches($this->inspect()));
    }

    /** @param  Closure(self): void  $work */
    #[DataProvider('invalidCandidates')]
    public function test_what_is_not_a_candidate_says_why(Closure $work, string $problem): void
    {
        $baseline = $this->inspect();
        $work->call($this);

        $this->assertContains($problem, $this->inspect()->problems($baseline));
    }

    public static function invalidCandidates(): array
    {
        return [
            'nothing was committed' => [function () {
                file_put_contents($this->path.'/app.txt', 'changed');
            }, 'nothing_committed'],
            'an empty commit' => [fn () => $this->inGit($this->path, 'commit', '-q', '--allow-empty', '-m', 'nothing'), 'nothing_changed'],
            'another branch' => [function () {
                $this->inGit($this->path, 'checkout', '-q', '-b', 'mine');
                $this->commitChange($this->path);
            }, 'not_on_the_working_branch'],
            'no branch' => [function () {
                $this->inGit($this->path, 'checkout', '-q', '--detach');
                $this->commitChange($this->path);
            }, 'not_on_the_working_branch'],
            'unrelated history' => [function () {
                $this->inGit($this->path, 'checkout', '-q', '--orphan', 'other');
                $this->commitChange($this->path);
                $this->inGit($this->path, 'branch', '-M', 'other', 'factory/work');
            }, 'not_descended_from_the_source'],
            'unrelated history grafted onto the source' => [function () {
                $source = $this->inGit($this->path, 'rev-parse', 'HEAD');
                $this->inGit($this->path, 'checkout', '-q', '--orphan', 'other');
                $commit = $this->commitChange($this->path);
                $this->inGit($this->path, 'branch', '-M', 'other', 'factory/work');
                $this->inGit($this->path, 'replace', '--graft', $commit, $source);
            }, 'not_descended_from_the_source'],
            'a file left behind' => [function () {
                $this->commitChange($this->path);
                touch($this->path.'/left.txt');
            }, 'uncommitted_changes'],
            'a file left behind that Git was configured not to mention' => [function () {
                $this->commitChange($this->path);
                touch($this->path.'/left.txt');
                $this->inGit($this->path, 'config', 'status.showUntrackedFiles', 'no');
            }, 'uncommitted_changes'],
            'a change Git was told not to look at' => [function () {
                $this->commitChange($this->path);
                $this->inGit($this->path, 'update-index', '--assume-unchanged', 'app.txt');
                file_put_contents($this->path.'/app.txt', 'something else');
            }, 'concealed_changes'],
        ];
    }

    public function test_what_preparation_left_behind_is_not_held_against_the_work(): void
    {
        touch($this->path.'/from-preparation.txt');
        $baseline = $this->inspect();
        $this->commitChange($this->path);

        $this->assertSame([], $this->inspect()->problems($baseline));

        touch($this->path.'/from-the-work.txt');
        $this->assertSame(['uncommitted_changes'], $this->inspect()->problems($baseline));
    }

    public function test_a_command_named_in_the_checkouts_configuration_is_not_run(): void
    {
        $this->inGit($this->path, 'config', 'core.fsmonitor', 'touch '.$this->path.'/ignored-by-nobody; false');

        $this->inspect();

        $this->assertFileDoesNotExist($this->path.'/ignored-by-nobody');
    }

    public function test_a_checkout_git_cannot_answer_for_is_an_error_and_not_a_candidate(): void
    {
        exec('rm -rf '.escapeshellarg($this->path.'/.git'));

        $this->expectException(WorkspaceException::class);

        $this->inspect();
    }

    public function test_an_answer_that_is_cut_short_is_an_error(): void
    {
        Process::fake(["'docker' *" => Process::result("candidate_branch=factory/work\ncandidate_commit=".str_repeat('a', 40)."\n")]);

        $this->expectException(WorkspaceException::class);

        $this->inspect();
    }

    private function inspect(): Candidate
    {
        return app(CandidateInspection::class)->inspect($this->prepared);
    }
}
