<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\Publishing;
use App\OpenCode\PublishingGrant;
use App\OpenCode\RemoteWork;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process as Subprocess;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * The search for a leftover credential, run for real by a real shell.
 *
 * What is claimed is about exit statuses inside a shell pipeline, and a faked
 * answer would assert nothing about those. The script is the one the container
 * is sent. Only the directories it looks in are moved: every one is a fixture,
 * the process table included.
 */
class CredentialResidueSearchTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures;

    private const TOKEN = 'github_pat_SYNTHETICcanary0123456789abcdef';

    private PreparedWorkspace $prepared;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($workspace);
        $this->fakeContainer(['credentialSearch' => $this->searchForReal(...)]);
        $this->fakeDevContainerTooling($workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);
        $this->prepared = (new DevContainers)->provision($workspace);

        $this->root = sys_get_temp_dir().'/factory-residue-'.bin2hex(random_bytes(6));

        foreach ([
            'state/session.db' => "a session\0and more\0",
            'state/server.log' => 'listening',
            'checkout/src/index.php' => '<?php',
            'checkout/.git/config' => '[core]',
            'tmp/scratch' => 'scratch',
            'var-tmp/scratch' => 'scratch',
        ] as $path => $contents) {
            $this->write($path, $contents);
        }
    }

    protected function tearDown(): void
    {
        // What a case made unreadable has to be readable to be removed.
        (new Subprocess(['chmod', '-R', 'u+rwX', $this->root]))->run();
        File::deleteDirectory($this->root);
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    public function test_everything_read_and_nothing_found_is_the_only_way_to_none_found(): void
    {
        $this->assertSame(
            ['state' => 'none_found', 'found' => [], 'unsearched' => [], 'because' => null],
            $this->search(),
        );
    }

    #[DataProvider('places')]
    public function test_the_credential_is_found_wherever_it_was_left(string $path, string $place): void
    {
        $this->write($path, "before\0".self::TOKEN."\0after");

        $residue = $this->search();

        $this->assertSame('found', $residue['state']);
        $this->assertContains($place, $residue['found']);
        $this->assertSame([], $residue['unsearched']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function places(): array
    {
        return [
            'native state' => ['state/session.db', 'native_state'],
            'the server log' => ['state/server.log', 'server_log'],
            'Git metadata' => ['checkout/.git/config', 'git_metadata'],
            'the checkout' => ['checkout/.env', 'checkout'],
            'temporary files' => ['var-tmp/askpass', 'temporary_files'],
            'a running process' => ['proc/4242/environ', 'running_process'],
        ];
    }

    public function test_the_form_an_http_client_sends_is_found_too(): void
    {
        $this->write('checkout/.git/config', 'extraheader = basic '.base64_encode('x-access-token:'.self::TOKEN));

        $this->assertSame(['git_metadata'], $this->search()['found']);
    }

    /** @param  Closure(self): void  $arrange */
    #[DataProvider('unreadable')]
    public function test_a_place_that_was_not_read_in_full_is_not_clear(Closure $arrange, string $place): void
    {
        $arrange($this);

        $residue = $this->search();

        $this->assertSame('not_established', $residue['state']);
        $this->assertSame([$place], $residue['unsearched']);
        $this->assertStringContainsString(str_replace('_', ' ', $place), (string) $residue['because']);
    }

    /** @return array<string, array{0: Closure(self): void, 1: string}> */
    public static function unreadable(): array
    {
        return [
            'a file it may not read' => [fn (self $test) => $test->deny('checkout/src/index.php'), 'checkout'],
            'a directory it may not enter' => [fn (self $test) => $test->deny('checkout/src'), 'checkout'],
            'a temporary file it may not read' => [fn (self $test) => $test->deny('tmp/scratch'), 'temporary_files'],
            'a log it may not read' => [function (self $test): void {
                $test->write('elsewhere/server.log', '');
                $test->deny('elsewhere/server.log');
                $test->log = 'elsewhere/server.log';
            }, 'server_log'],
            'a process it may not read' => [fn (self $test) => $test->deny('proc/4242/environ'), 'running_process'],
            'Git metadata that is not there' => [
                fn (self $test) => File::deleteDirectory($test->root.'/checkout/.git'), 'git_metadata',
            ],
            'native state that is somewhere else' => [function (self $test): void {
                rename($test->root.'/state', $test->root.'/moved');
                symlink($test->root.'/moved', $test->root.'/state');
            }, 'native_state'],
        ];
    }

    public function test_finding_it_in_one_place_does_not_hide_that_another_was_not_read(): void
    {
        $this->write('state/session.db', self::TOKEN);
        $this->deny('checkout/src/index.php');

        $residue = $this->search();

        $this->assertSame('found', $residue['state']);
        $this->assertSame(['native_state'], $residue['found']);
        $this->assertSame(['checkout'], $residue['unsearched']);
    }

    public function test_a_log_that_was_never_written_hides_nothing(): void
    {
        File::delete($this->root.'/state/server.log');

        $this->assertSame('none_found', $this->search()['state']);
    }

    public function test_a_container_without_the_tools_to_search_has_not_been_searched(): void
    {
        $this->before = 'grep() { return 2; }';

        $residue = $this->search();

        $this->assertSame('not_established', $residue['state']);
        $this->assertCount(6, $residue['unsearched']);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** Where the server's log is, under the fixture root. */
    private string $log = 'state/server.log';

    /** Shell that runs ahead of the script, in the same shell. */
    private string $before = '';

    /** @return array{state: string, found: array<int, string>, unsearched: array<int, string>, because: string|null} */
    private function search(): array
    {
        $grant = new PublishingGrant(
            repositoryId: '01ARZ3NDEKTSV4RRFFQ69G5FAV',
            repository: 'acme/widgets',
            cloneUrl: 'https://github.com/acme/widgets.git',
            branch: 'factory/x',
            base: 'main',
            token: self::TOKEN,
            before: new RemoteWork(null, null),
        );

        return app(Publishing::class)->residue($grant, $this->prepared, $this->root.'/state', $this->root.'/'.$this->log);
    }

    /** @param  array<int, string>  $command */
    private function searchForReal(array $command, string $input): mixed
    {
        $process = function (string $id, string $environment): string {
            return sprintf(
                'mkdir -p "%1$s/proc/%2$s"; printf \'State:\tS (sleeping)\nUid:\t%%s\t0\t0\t0\n\' "$(id -u)" >"%1$s/proc/%2$s/status"; '
                    .'[ -e "%1$s/proc/%2$s/environ" ] || printf \'%3$s\' >"%1$s/proc/%2$s/environ"'."\n",
                $this->root, $id, $environment,
            );
        };

        // This shell has to find itself in the table, and another one beside it.
        $script = $process('$$', 'A=1\000').$process('4242', 'B=2\000').$this->before."\n".strtr(
            $command[array_search('-c', $command, true) + 1],
            ['/var/tmp' => $this->root.'/var-tmp', '/tmp' => $this->root.'/tmp', '/proc/' => $this->root.'/proc/'],
        );

        $search = new Subprocess(
            ['sh', '-c', $script, 'sh', $this->root.'/state', $this->root.'/'.$this->log, $this->root.'/checkout'],
            input: $input,
            timeout: 30,
        );
        $search->run();

        return Process::result($search->getOutput(), $search->getErrorOutput(), (int) $search->getExitCode());
    }

    private function write(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname($this->root.'/'.$path));
        File::put($this->root.'/'.$path, $contents);
    }

    private function deny(string $path): void
    {
        if (posix_getuid() === 0) {
            $this->markTestSkipped('Nothing is unreadable to root.');
        }

        if (! file_exists($this->root.'/'.$path)) {
            $this->write($path, '');
        }

        chmod($this->root.'/'.$path, 0);
    }
}
