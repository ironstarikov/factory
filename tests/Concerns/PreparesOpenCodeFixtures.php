<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * Deterministic OpenCode release archives, and a fake container to install
 * them into.
 *
 * No OpenCode binary is committed and none is downloaded: a release artifact
 * here is a few bytes of payload inside a tar archive this trait builds header
 * by header, which is what makes assertions about digests, unsafe entries and
 * truncated downloads possible at all. The 268 MB reality is exercised by the
 * real integration run, not by the suite.
 *
 * The container side is faked the same way the Dev Container fixtures fake
 * provisioning: "docker cp" and "docker exec" are answered from a small
 * in-memory filesystem that records ownership and mode, and every invocation
 * is recorded with the user it ran as — which is how "installed as root" and
 * "executed as the development user" become things a test can assert rather
 * than hope for.
 */
trait PreparesOpenCodeFixtures
{
    /** The configured artifact cache for one test. */
    private string $openCodeCache;

    /** Where event journals are written for one test. */
    private string $eventJournals;

    /** The faked container: its platform, its files and what it reports. */
    private array $fakeContainer = [];

    /** Every faked "docker exec", as [user, command]. */
    private array $containerCommands = [];

    /** Every faked "docker cp", as [source, destination]. */
    private array $containerTransfers = [];

    /** The full argument list of the most recent faked "docker exec". */
    private array $lastExec = [];

    /** Synthetic credential names this test put in the process environment. */
    private array $providedCredentials = [];

    /**
     * The placeholder a scripted response uses for the identifier the Factory
     * actually submitted.
     *
     * A test cannot know a ULID minted at run time, and a fixture that
     * answered a fixed identifier instead would hide the difference between a
     * submission that named its message and one that did not.
     */
    public const SUBMITTED_MESSAGE = '{submitted_message_id}';

    /** The identifier the last prompt was submitted under, when it named one. */
    private ?string $submittedMessageId = null;

    /** Every API request the transport made, as method, target and marker. */
    private array $transportRequests = [];

    /** Every subscription the transport opened. */
    private array $transportStreams = [];

    /*
    |--------------------------------------------------------------------------
    | Configuration
    |--------------------------------------------------------------------------
    */

    /**
     * Point the artifact cache at a temporary directory, and approve one
     * release whose digests this test controls.
     *
     * @param  array<string, string>  $archives  Target name => archive contents.
     */
    protected function approveRelease(array $archives, string $version = '2.7.0'): void
    {
        $this->openCodeCache ??= $this->openCodeTemporaryDirectory();

        config()->set('factory.opencode.cache', $this->openCodeCache);

        // Outside the cache, whose contents tests assert about.
        $this->eventJournals ??= $this->openCodeTemporaryDirectory();
        config()->set('factory.opencode.collection.path', $this->eventJournals);
        config()->set('factory.opencode.reconciliation.path', $this->eventJournals.'/evidence');
        config()->set('factory.opencode.version', $version);

        $releases = [];

        foreach ($archives as $target => $contents) {
            $releases[$version][$target] = [
                'asset' => 'opencode-'.$target.'.tar.gz',
                'sha256' => hash('sha256', $contents),
            ];
        }

        config()->set('factory.opencode.releases', $releases);
    }

    /**
     * Put synthetic engineering credentials in this process's environment.
     *
     * Values only ever travel through "getenv", which is how the real
     * credential resolution reads them, and every name is removed again in
     * tearDown. Nothing here is a real key and nothing reaches a provider: the
     * suite makes no model calls at all.
     *
     * @param  array<string, string>  $credentials
     */
    protected function provideEngineeringCredentials(array $credentials = [
        'FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => 'sim-canary-DEEPSEEK-0001',
    ]): void
    {
        foreach ($credentials as $name => $value) {
            putenv($name.'='.$value);

            $this->providedCredentials[] = $name;
        }
    }

    /** Remove everything this trait created. */
    protected function discardOpenCodeFixtures(): void
    {
        if (isset($this->openCodeCache) && is_dir($this->openCodeCache)) {
            exec('rm -rf '.escapeshellarg($this->openCodeCache));
        }

        if (isset($this->eventJournals) && is_dir($this->eventJournals)) {
            exec('rm -rf '.escapeshellarg($this->eventJournals));
        }

        foreach ($this->providedCredentials as $name) {
            putenv($name);
        }

        $this->providedCredentials = [];
        $this->transportRequests = [];
        $this->transportStreams = [];
    }

    /*
    |--------------------------------------------------------------------------
    | Release archives
    |--------------------------------------------------------------------------
    */

    /**
     * A gzipped tar containing exactly one regular file, as an OpenCode
     * release archive does.
     */
    protected function releaseArchive(string $payload = 'factory-opencode-fixture', string $name = 'opencode'): string
    {
        return $this->archive([['name' => $name, 'content' => $payload]]);
    }

    /**
     * A gzipped tar built from explicit entries, including ones no release
     * would ever contain.
     *
     * @param  array<int, array{name: string, content?: string, type?: string, mode?: string, prefix?: string, linkname?: string}>  $entries
     */
    protected function archive(array $entries, bool $terminate = true): string
    {
        $tar = '';

        foreach ($entries as $entry) {
            $content = $entry['content'] ?? '';
            $tar .= $this->header(
                name: $entry['name'],
                size: strlen($content),
                type: $entry['type'] ?? '0',
                mode: $entry['mode'] ?? '0000755',
                prefix: $entry['prefix'] ?? '',
                linkname: $entry['linkname'] ?? '',
            );

            if ($content !== '') {
                $tar .= $content.str_repeat("\0", (512 - (strlen($content) % 512)) % 512);
            }
        }

        if ($terminate) {
            $tar .= str_repeat("\0", 1024);
        }

        return (string) gzencode($tar);
    }

    /** One 512-byte ustar header, with the checksum the format requires. */
    private function header(
        string $name,
        int $size,
        string $type,
        string $mode,
        string $prefix,
        string $linkname,
    ): string {
        $header = pack('a100', $name)
            .pack('a8', $mode)
            .pack('a8', '0000000')
            .pack('a8', '0000000')
            .pack('a12', sprintf('%011o', $size))
            .pack('a12', '00000000000')
            .str_repeat(' ', 8)
            .pack('a1', $type)
            .pack('a100', $linkname)
            .pack('a6', 'ustar')
            .pack('a2', '00')
            .pack('a32', '')
            .pack('a32', '')
            .pack('a8', '')
            .pack('a8', '')
            .pack('a155', $prefix)
            .str_repeat("\0", 12);

        $checksum = 0;

        for ($i = 0; $i < 512; $i++) {
            $checksum += ord($header[$i]);
        }

        return substr_replace($header, pack('a8', sprintf('%06o', $checksum)."\0 "), 148, 8);
    }

    /*
    |--------------------------------------------------------------------------
    | Downloads
    |--------------------------------------------------------------------------
    */

    /** Serve one body for every approved distribution location. */
    protected function fakeDownload(string $body, int $status = 200): void
    {
        // A closure, not one response object: a stubbed response's body is a
        // stream, and the sink consumes it, so a reused one answers the second
        // request with nothing.
        $this->fakeHttp([
            'github.com/*' => fn () => Http::response($body, $status),
        ]);
    }

    /** Serve a different body per asset name. */
    protected function fakeDownloads(array $bodies): void
    {
        $responses = [];

        foreach ($bodies as $asset => $body) {
            $responses['*'.$asset] = fn () => Http::response($body);
        }

        $this->fakeHttp($responses);
    }

    /**
     * Replace every stub, rather than adding to them.
     *
     * "Http::fake()" merges its stubs and the earliest matching one answers, so
     * a test that approves a second release and serves its archive would
     * otherwise still be served the first one.
     */
    private function fakeHttp(array $responses): void
    {
        Http::swap(new HttpFactory);
        Http::fake($responses);
    }

    /*
    |--------------------------------------------------------------------------
    | The faked container
    |--------------------------------------------------------------------------
    */

    /**
     * Describe the container one installation will run against.
     *
     * The defaults are the environment the feasibility study ran in: Debian 12
     * on aarch64, glibc, a "vscode" development user, nothing installed yet.
     */
    protected function fakeContainer(array $overrides = []): void
    {
        $this->fakeContainer = array_replace([
            'os' => 'Linux',
            'machine' => 'aarch64',
            'libc' => 'glibc',
            'banner' => 'ldd (Debian GLIBC 2.36-9+deb12u14) 2.36',
            'flags' => '',
            'libstdcxx' => 'yes',
            'version' => 'opencode v2.7.0',
            'service' => false,
            // Whether the container has a readable process table at all, and
            // an escape hatch for a probe that answers with something else.
            'procfs' => true,
            'serviceProbe' => null,
            // The native OpenCode state directories, as name => owner.
            'state' => [],
            'files' => [],
            'directories' => ['/', '/opt'],
            'symlinks' => [],
            'sha256sum' => true,
            'executable' => true,
            'failures' => [],
            // The server lifecycle's view of the container: its kernel boot,
            // whether it has curl (and so which of the two probe clients is
            // used), which ports are already bound, and a small simulated
            // process table.
            'boot' => '7f3a9c1e-0000-4000-8000-0123456789ab',
            'client' => true,
            'logdir' => true,
            'procNet' => true,
            'listening' => [],
            'processes' => [],
            'nextPid' => 1400,
            'clock' => 900000,
            'uid' => '1000',
            // Escape hatches for the states a real container reaches and a
            // simulated process table cannot: a server that refuses to start,
            // an endpoint that rejects the password, a process that survives
            // SIGKILL, and a process table that cannot be read.
            'launch' => 'ok',
            // The launch claims the container holds, a launch Docker accepted
            // and has not performed yet, and whether one is being performed.
            'claims' => [],
            'stalledLaunch' => null,
            'launching' => '',
            'http' => 'ok',
            // Scripted API answers, as "METHOD /path" or "/path" => status
            // and body, for the transport's own tests.
            'responses' => [],
            // What a subscription emits, and for how many polls it stays open.
            'streamFrames' => [],
            'streamIterations' => 1,
            'terminate' => 'graceful',
            // Whether the residue probe can read the process table at all.
            'residue' => 'ok',
            // Something that happens to the container while the Factory is
            // mid-operation, keyed to one API call: the only way to express
            // "a process was re-parented while the tree was being
            // interrupted", which is the thing residue detection exists for.
            'onRequest' => null,
            'hidepid' => 'no',
            'unreadable' => 0,
            // What the container lacks for publishing ("git", "https",
            // "branch", "gh"). What the credential search says of each place
            // it is not clear of ("in", "unsearched"), or something that
            // answers the whole command instead.
            'publishingLacks' => [],
            'credentialResidue' => [],
            'credentialSearch' => null,
        ], $this->fakeContainer, $overrides);
    }

    /** Put a file in the faked container, as though something else had. */
    protected function containerFile(string $path, string $contents, string $owner = 'root:root', string $mode = '755'): void
    {
        $this->fakeContainer();

        $this->fakeContainer['files'][$path] = [
            'sha256' => hash('sha256', $contents),
            'owner' => $owner,
            'mode' => $mode,
        ];
    }

    /** What the faked container holds at one path, or null. */
    protected function containerFileAt(string $path): ?array
    {
        return $this->fakeContainer['files'][$path] ?? null;
    }

    /** Every faked "docker exec" that ran as one user. */
    protected function commandsAs(string $user): array
    {
        return array_values(array_map(
            fn (array $invocation) => $invocation['command'],
            array_filter($this->containerCommands, fn (array $i) => $i['user'] === $user),
        ));
    }

    /** The files transferred into the container, as [source, destination]. */
    protected function transfers(): array
    {
        return $this->containerTransfers;
    }

    /**
     * Answer "docker cp" and "docker exec" the way Docker does, against the
     * faked container above.
     *
     * Returns null for anything else, so the Dev Container fixtures' own
     * Docker fake keeps answering inspections and listings.
     */
    protected function answerContainer(array $arguments): mixed
    {
        $this->fakeContainer();

        return match ($arguments[1] ?? '') {
            'cp' => $this->answerCopy($arguments),
            'exec' => $this->answerExecAsUser($arguments),
            default => null,
        };
    }

    private function answerCopy(array $arguments): mixed
    {
        $destination = (string) array_pop($arguments);
        $source = (string) array_pop($arguments);

        $this->containerTransfers[] = [$source, $destination];

        if (in_array('cp', $this->fakeContainer['failures'], true)) {
            return Process::result(output: '', errorOutput: 'Error response from daemon: no such directory', exitCode: 1);
        }

        [, $path] = array_pad(explode(':', $destination, 2), 2, '');

        // "docker cp" writes the file with the host's ownership, which inside
        // the container is an unprivileged UID: the installation has to give it
        // to root itself, and a test can see that it did.
        $this->fakeContainer['files'][$path] = [
            'sha256' => (string) hash_file('sha256', $source),
            'owner' => '1000:1000',
            'mode' => '644',
        ];

        return Process::result('');
    }

    /** One "docker exec", dispatched by which of the Factory's probes it is. */
    private function answerExecAsUser(array $arguments): mixed
    {
        $position = 0;
        $user = '';

        foreach ($arguments as $index => $argument) {
            if ($argument === '--user') {
                $user = (string) ($arguments[$index + 1] ?? '');
            }

            // The container ID is the first 64-hex argument; the command
            // follows it.
            if (preg_match('/^[0-9a-f]{64}$/', (string) $argument) === 1) {
                $position = $index;
            }
        }

        $command = array_values(array_slice($arguments, $position + 1));
        $script = implode("\n", $command);

        $this->containerCommands[] = ['user' => $user, 'command' => $command];
        $this->lastExec = $arguments;

        if (in_array('exec', $this->fakeContainer['failures'], true)) {
            return Process::result(output: '', errorOutput: 'Error: No such container', exitCode: 1);
        }

        return match (true) {
            str_contains($script, 'uname -s') => $this->answerPlatform(),
            str_contains($script, 'publishing_%s') => Process::result(implode('', array_map(
                fn (string $what): string => sprintf(
                    "publishing_%s=%s\n", $what, in_array($what, $this->fakeContainer['publishingLacks'], true) ? 'no' : 'yes',
                ),
                ['git', 'https', 'branch', 'gh'],
            ))),
            str_contains($script, 'residue=searched') => $this->answerCredentialSearch($command),
            // The server lifecycle probes, most specific marker first: each of
            // them also prints "probe=unavailable", which is the stray-service
            // probe's own marker.
            str_contains($script, 'logdir=yes') => $this->answerPreflight($command),
            str_contains($script, 'launch=no_directory') => $this->answerLaunch($command),
            str_contains($script, 'claim=revoked') => $this->answerLaunchConclusion($command),
            str_contains($script, 'alive=recycled') => $this->answerIdentity($command),
            str_contains($script, 'pids=%s') => $this->answerSweep($command),
            str_contains($script, 'orphans=%s') => $this->answerResidue($command),
            str_contains($script, 'hasbody=$5') => $this->answerTransportRequest($command),
            str_contains($script, 'api --server "$server" GET "$target"') => $this->answerTransportStream($command),
            str_contains($script, 'outcome=already_gone') => $this->answerTermination($command),
            str_contains($script, 'probe=unavailable') => $this->answerServiceProbe(),
            // Ordered from the most specific marker to the least: several of
            // these scripts legitimately share a failure token.
            str_contains($script, 'state=symlink') => $this->answerExamine($command),
            str_contains($script, 'config=symlink') => $this->answerExamineConfiguration($command),
            str_contains($script, 'state_%s') => $this->answerExamineState($command),
            str_contains($script, 'unsafe=parent') => $this->answerPrepareConfigurationDirectory($command),
            str_contains($script, 'chmod 0700') => $this->answerPrepareState($command),
            str_contains($script, 'fail=symlink') => $this->answerInstallConfiguration($command),
            str_contains($script, 'unsafe=symlink') => $this->answerPrepareDirectory($command),
            str_contains($script, 'fail=staged') => $this->answerInstall($command),
            ($command[1] ?? '') === '--version' => $this->answerVersion(),
            ($command[0] ?? '') === 'rm' => Process::result(''),
            default => Process::result(''),
        };
    }

    /** The search for what is left of a repository credential. */
    private function answerCredentialSearch(array $command): mixed
    {
        if ($this->fakeContainer['credentialSearch'] !== null) {
            return ($this->fakeContainer['credentialSearch'])($command, (string) $this->lastInput());
        }

        $places = array_replace(array_fill_keys([
            'native_state', 'server_log', 'git_metadata', 'checkout', 'temporary_files', 'running_process',
        ], 'clear'), $this->fakeContainer['credentialResidue']);

        return Process::result(implode('', array_map(
            fn (string $place, string $verdict): string => sprintf("residue_%s=%s\n", $verdict, $place),
            array_keys($places),
            $places,
        ))."residue=searched\n");
    }

    private function answerPlatform(): mixed
    {
        return Process::result(implode("\n", [
            'os='.$this->fakeContainer['os'],
            'machine='.$this->fakeContainer['machine'],
            'libc='.$this->fakeContainer['libc'],
            'libcbanner='.$this->fakeContainer['banner'],
            'flags='.$this->fakeContainer['flags'],
            'libstdcxx='.$this->fakeContainer['libstdcxx'],
        ])."\n");
    }

    private function answerVersion(): mixed
    {
        if (! $this->fakeContainer['executable']) {
            return Process::result(output: '', errorOutput: 'sh: Permission denied', exitCode: 126);
        }

        return Process::result($this->fakeContainer['version']."\n");
    }

    private function answerExamine(array $command): mixed
    {
        $path = (string) end($command);

        if (in_array($path, $this->fakeContainer['symlinks'], true)) {
            return Process::result("state=symlink\n");
        }

        $file = $this->fakeContainer['files'][$path] ?? null;

        if ($file === null) {
            return Process::result("state=absent\n");
        }

        if (! $this->fakeContainer['sha256sum']) {
            return Process::result("state=present\nsha256=\nexecutable=yes\nowner=root:root\nmode=755\n");
        }

        return Process::result(implode("\n", [
            'state=present',
            'sha256='.$file['sha256'],
            'executable='.($file['mode'] === '644' ? 'no' : 'yes'),
            'owner='.$file['owner'],
            'mode='.$file['mode'],
        ])."\n");
    }

    private function answerPrepareDirectory(array $command): mixed
    {
        [$runtime, $binary] = array_slice($command, -2);

        foreach ([dirname($runtime), $runtime, $binary] as $directory) {
            if (in_array($directory, $this->fakeContainer['symlinks'], true)) {
                return Process::result(output: "unsafe=symlink\n", errorOutput: '', exitCode: 1);
            }
        }

        if (in_array('mkdir', $this->fakeContainer['failures'], true)) {
            return Process::result(output: "unsafe=create\n", errorOutput: '', exitCode: 1);
        }

        $this->fakeContainer['directories'][] = $runtime;
        $this->fakeContainer['directories'][] = $binary;

        return Process::result("ready\n");
    }

    private function answerInstall(array $command): mixed
    {
        [$staged, $final] = array_slice($command, -2);

        if (! isset($this->fakeContainer['files'][$staged])) {
            return Process::result(output: "fail=staged\n", errorOutput: '', exitCode: 1);
        }

        if (in_array('chown', $this->fakeContainer['failures'], true)) {
            return Process::result(output: "fail=chown\n", errorOutput: '', exitCode: 1);
        }

        $file = $this->fakeContainer['files'][$staged];
        unset($this->fakeContainer['files'][$staged]);

        $this->fakeContainer['files'][$final] = [
            'sha256' => $file['sha256'],
            'owner' => 'root:root',
            'mode' => '755',
        ];

        return Process::result("installed\n");
    }

    /*
    |--------------------------------------------------------------------------
    | Configuration and native state
    |--------------------------------------------------------------------------
    */

    /** What the "is an OpenCode process running?" probe answers. */
    private function answerServiceProbe(): mixed
    {
        if ($this->fakeContainer['serviceProbe'] !== null) {
            return $this->fakeContainer['serviceProbe'];
        }

        if (! $this->fakeContainer['procfs']) {
            return Process::result(output: "probe=unavailable\n", errorOutput: '', exitCode: 1);
        }

        // A server this lifecycle launched is a running OpenCode process, and
        // the real probe sees it. Answering otherwise let a component call
        // runtime verification while the Factory's own server was running and
        // pass in the suite, which a real container refused outright.
        $launched = array_filter(
            $this->fakeContainer['processes'],
            fn (array $facts) => ($facts['variable'] ?? '') === 'FACTORY_OPENCODE_SERVER',
        );

        return Process::result(implode("\n", [
            'probe=ok',
            'hidden=no',
            'seen=4',
            'unreadable=0',
            'self=yes',
            'running='.($this->fakeContainer['service'] || $launched !== [] ? 'yes' : 'no'),
        ])."\n");
    }

    private function answerExamineConfiguration(array $command): mixed
    {
        $path = (string) end($command);

        if (in_array($path, $this->fakeContainer['symlinks'], true)) {
            return Process::result("config=symlink\n");
        }

        $file = $this->fakeContainer['files'][$path] ?? null;

        if ($file === null) {
            return Process::result("config=absent\n");
        }

        return Process::result(implode("\n", [
            'config=present',
            'sha256='.$file['sha256'],
            'owner='.$file['owner'],
            'mode='.$file['mode'],
        ])."\n");
    }

    private function answerPrepareConfigurationDirectory(array $command): mixed
    {
        [$parent, $directory] = array_slice($command, -2);

        if (in_array($parent, $this->fakeContainer['symlinks'], true)) {
            return Process::result(output: "unsafe=parent\n", errorOutput: '', exitCode: 1);
        }

        if (in_array($directory, $this->fakeContainer['symlinks'], true)) {
            return Process::result(output: "unsafe=symlink\n", errorOutput: '', exitCode: 1);
        }

        if (in_array('etc', $this->fakeContainer['failures'], true)) {
            return Process::result(output: "unsafe=create\n", errorOutput: '', exitCode: 1);
        }

        $this->fakeContainer['directories'][] = $directory;

        return Process::result("ready\n");
    }

    private function answerInstallConfiguration(array $command): mixed
    {
        [$staged, $final] = array_slice($command, -2);

        if (! isset($this->fakeContainer['files'][$staged])) {
            return Process::result(output: "fail=staged\n", errorOutput: '', exitCode: 1);
        }

        if (in_array($final, $this->fakeContainer['symlinks'], true)) {
            return Process::result(output: "fail=symlink\n", errorOutput: '', exitCode: 1);
        }

        $file = $this->fakeContainer['files'][$staged];
        unset($this->fakeContainer['files'][$staged]);

        $this->fakeContainer['files'][$final] = [
            'sha256' => $file['sha256'],
            'owner' => 'root:root',
            'mode' => '644',
        ];

        return Process::result("installed\n");
    }

    private function answerPrepareState(array $command): mixed
    {
        // ['sh', '-c', <script>, 'sh', <root>, <user>, ...<names>]
        $arguments = array_slice($command, 4);
        $root = (string) array_shift($arguments);
        $user = (string) array_shift($arguments);

        if (in_array($root, $this->fakeContainer['symlinks'], true)
            || in_array(dirname($root), $this->fakeContainer['symlinks'], true)) {
            return Process::result(output: "unsafe=symlink\n", errorOutput: '', exitCode: 1);
        }

        if (in_array('state', $this->fakeContainer['failures'], true)) {
            return Process::result(output: "unsafe=create\n", errorOutput: '', exitCode: 1);
        }

        foreach ($arguments as $name) {
            // Existing directories keep whatever they hold: the real script
            // creates only what is absent and never touches contents.
            $this->fakeContainer['state'][(string) $name] ??= $user;
        }

        return Process::result("ready\n");
    }

    private function answerExamineState(array $command): mixed
    {
        // ['sh', '-c', <script>, 'sh', <root>, ...<names>]
        $arguments = array_slice($command, 5);

        $lines = [];

        foreach ($arguments as $name) {
            $owner = $this->fakeContainer['state'][(string) $name] ?? null;

            $lines[] = sprintf('state_%s=%s', $name, match (true) {
                $owner === null => 'absent',
                $owner === 'vscode' => 'writable',
                default => 'readonly',
            });
        }

        return Process::result(implode("\n", $lines)."\n");
    }

    /** Declare a native state directory the container already has. */
    protected function containerStateDirectory(string $name, string $owner = 'vscode'): void
    {
        $this->fakeContainer();

        $this->fakeContainer['state'][$name] = $owner;
    }

    /** The native state directories the faked container holds, as name => owner. */
    protected function containerState(): array
    {
        return $this->fakeContainer['state'] ?? [];
    }

    /*
    |--------------------------------------------------------------------------
    | The server process lifecycle
    |--------------------------------------------------------------------------
    |
    | A small simulated process table, rather than a set of canned answers. The
    | lifecycle's whole job is to tell one process from another, so a fixture
    | that only replayed strings would agree with an implementation that never
    | looked. Launching adds a process with a start time from a monotonic
    | clock; identifying, sweeping and terminating all read that same table;
    | and the HTTP probe answers out of it too, so "the endpoint reports the
    | PID that was launched" is a fact about the fixture rather than a
    | restatement of the assertion.
    |
    */

    /** Put a process in the faked container's table, as though something else had. */
    protected function containerProcess(
        int $pid,
        string $argv0 = '/opt/factory/bin/opencode',
        ?string $marker = null,
        ?int $port = null,
        ?string $ticks = null,
        string $uid = '1000',
        bool $zombie = false,
        string $variable = 'FACTORY_OPENCODE_SERVER',
        int $ppid = 0,
    ): void {
        $this->fakeContainer();

        $this->fakeContainer['processes'][$pid] = [
            'pid' => $pid,
            'argv0' => $argv0,
            'variable' => $variable,
            'marker' => $marker,
            'port' => $port,
            'ticks' => $ticks ?? (string) ($this->fakeContainer['clock'] += 1000),
            'uid' => $uid,
            'zombie' => $zombie,
            // 1 is the container's init having adopted it, which is what a
            // process re-parented out of a dead server's tree looks like.
            'ppid' => $ppid,
        ];
    }

    /**
     * Put a process in the table that the container's init has adopted.
     *
     * The observable signature of a tool process outliving the session or the
     * server that started it: it had a parent, the parent is gone, and PID 1
     * picked it up.
     */
    protected function containerOrphan(int $pid, bool $runtime = false): void
    {
        $this->containerProcess(
            pid: $pid,
            argv0: $runtime ? $this->installedExecutable() : '/bin/sh',
            variable: 'FACTORY_OPENCODE_SHELL',
            ppid: 1,
        );
    }

    /** Where the pinned executable is installed inside a prepared container. */
    private function installedExecutable(): string
    {
        return (string) config('factory.opencode.install_path');
    }

    /** Every API request the transport made in this test. */
    protected function transportRequests(): array
    {
        return $this->transportRequests;
    }

    /** Every subscription the transport opened in this test. */
    protected function transportStreams(): array
    {
        return $this->transportStreams;
    }

    /** Forget what the transport did, so a test can assert about what follows. */
    protected function forgetTransportRecords(): void
    {
        $this->transportRequests = [];
        $this->transportStreams = [];
    }

    /** The faked container's process table, as pid => facts. */
    protected function containerProcesses(): array
    {
        return $this->fakeContainer['processes'] ?? [];
    }

    /** The one process the lifecycle launched, as [pid, facts], or null. */
    protected function launchedProcess(): ?array
    {
        foreach ($this->containerProcesses() as $pid => $facts) {
            if ($facts['marker'] !== null) {
                return [$pid, $facts];
            }
        }

        return null;
    }

    /**
     * The positional arguments of one "sh -c <script> sh a b c" invocation.
     *
     * Needed because a command carrying an invocation environment is wrapped
     * as "env -u NAME ... -- sh -c ...", so the script's own arguments are not
     * at a fixed offset from the start of the command.
     *
     * @return array<int, string>
     */
    private function scriptArguments(array $command): array
    {
        $position = array_search('-c', $command, true);

        return $position === false ? [] : array_values(array_slice($command, $position + 3));
    }

    /** The standard input of the most recent faked invocation, when it had any. */
    private function lastInput(): ?string
    {
        $last = $this->invocations === [] ? null : $this->invocations[array_key_last($this->invocations)];

        return is_string($last['input'] ?? null) ? $last['input'] : null;
    }

    /** The value of one inline "--env NAME=value" on the last faked exec. */
    private function inlineEnvironment(string $name): ?string
    {
        foreach ($this->lastExec as $argument) {
            if (str_starts_with((string) $argument, $name.'=')) {
                return substr((string) $argument, strlen($name) + 1);
            }
        }

        return null;
    }

    /** What the container can offer before a launch: boot, client, log, ports. */
    private function answerPreflight(array $command): mixed
    {
        [$ports] = array_pad($this->scriptArguments($command), 1, '');

        $free = array_values(array_diff(
            array_map(intval(...), array_filter(explode(' ', (string) $ports), 'strlen')),
            array_map(intval(...), $this->fakeContainer['listening']),
        ));

        return Process::result(implode("\n", array_filter([
            'probe=ok',
            'boot='.$this->fakeContainer['boot'],
            'logdir='.($this->fakeContainer['logdir'] ? 'yes' : 'no'),
            'checked='.($this->fakeContainer['procNet'] ? 'yes' : 'no'),
            'free='.($this->fakeContainer['procNet'] ? implode(',', $free) : ''),
        ]))."\n");
    }

    /** Start a server: a new process in the table, carrying the launch marker. */
    private function answerLaunch(array $command): mixed
    {
        [$bin, , , $port, , $claim] = array_pad($this->scriptArguments($command), 6, '');

        $outcome = (string) $this->fakeContainer['launch'];

        // The host's client reaches its deadline and is gone. What it asked
        // for is still Docker's to perform, whenever it gets round to it.
        if ($outcome === 'stalls') {
            $this->fakeContainer['stalledLaunch'] = [$command, $this->lastExec];

            throw new ProcessTimedOutException(
                new SymfonyTimeoutException(new SymfonyProcess(['docker', 'exec']), SymfonyTimeoutException::TYPE_GENERAL),
                new FakeProcessResult(exitCode: 143),
            );
        }

        if (in_array($claim, $this->fakeContainer['claims'], true)) {
            return Process::result("launch=revoked\n");
        }

        $this->fakeContainer['claims'][] = $claim;

        if ($outcome !== 'ok') {
            return Process::result('launch='.$outcome."\npid=".$this->fakeContainer['nextPid']."\n");
        }

        $pid = (int) $this->fakeContainer['nextPid']++;
        $ticks = (string) ($this->fakeContainer['clock'] += 1000);

        $this->fakeContainer['processes'][$pid] = [
            'pid' => $pid,
            'argv0' => (string) $bin,
            'variable' => 'FACTORY_OPENCODE_SERVER',
            'marker' => $this->inlineEnvironment('FACTORY_OPENCODE_SERVER'),
            'port' => (int) $port,
            'ticks' => $ticks,
            'uid' => (string) $this->fakeContainer['uid'],
            'zombie' => false,
            'ppid' => 0,
        ];

        return Process::result(sprintf("launch=ok\npid=%d\nticks=%s\n", $pid, $ticks));
    }

    /** Docker finally performs the launch nobody is waiting for any more. */
    protected function performStalledLaunch(): void
    {
        [$command, $exec] = $this->fakeContainer['stalledLaunch'];

        $this->fakeContainer(['launch' => 'ok', 'stalledLaunch' => null]);
        $this->lastExec = $exec;
        $this->answerLaunch($command);
    }

    /** Take the claim a launch would need, or say that the launch has it. */
    private function answerLaunchConclusion(array $command): mixed
    {
        [$claim] = $this->scriptArguments($command);

        if (! in_array($claim, $this->fakeContainer['claims'], true)) {
            $this->fakeContainer['claims'][] = $claim;

            return Process::result("claim=revoked\n");
        }

        return Process::result(sprintf(
            "claim=taken\nself=yes\nunreadable=%d\nlaunching=%s\n",
            $this->fakeContainer['unreadable'],
            $this->fakeContainer['launching'],
        ));
    }

    /** Whether the process a record names is the process that was launched. */
    private function answerIdentity(array $command): mixed
    {
        [$pid, $want, $marker, $port] = array_pad($this->scriptArguments($command), 4, '');

        if (! $this->fakeContainer['procfs']) {
            return Process::result("probe=unavailable\n");
        }

        $facts = $this->fakeContainer['processes'][(int) $pid] ?? null;
        $head = "probe=ok\nme=".$this->fakeContainer['uid']."\n";

        if ($facts === null) {
            return Process::result($head."alive=no\n");
        }

        if ($facts['zombie']) {
            return Process::result($head."alive=zombie\n");
        }

        if ($want !== 'none' && $facts['ticks'] !== $want) {
            return Process::result($head."alive=recycled\n");
        }

        return Process::result($head.implode("\n", [
            'alive=yes',
            'ticks='.$facts['ticks'],
            'argv0='.$facts['argv0'],
            'uid='.$facts['uid'],
            'port='.((int) $facts['port'] === (int) $port ? 'yes' : 'no'),
            'marker='.match (true) {
                $facts['marker'] === null => 'no',
                $facts['marker'] === $marker => 'yes',
                default => 'no',
            },
        ])."\n");
    }

    /** Every process in the table carrying one launch marker. */
    private function answerSweep(array $command): mixed
    {
        [$marker, $bin] = array_pad($this->scriptArguments($command), 2, '');

        if (! $this->fakeContainer['procfs']) {
            return Process::result("probe=unavailable\n");
        }

        $pids = [];

        foreach ($this->fakeContainer['processes'] as $pid => $facts) {
            if ($facts['argv0'] === $bin && $facts['marker'] === $marker) {
                $pids[] = $pid;
            }
        }

        return Process::result(implode("\n", [
            'probe=ok',
            'hidden='.$this->fakeContainer['hidepid'],
            'seen='.(count($this->fakeContainer['processes']) + 4),
            'unreadable='.$this->fakeContainer['unreadable'],
            'self=yes',
            'pids='.implode(',', $pids),
        ])."\n");
    }

    /**
     * Every one of the development user's processes that init has adopted.
     *
     * The probe reports a process id and whether its "argv[0]" is the pinned
     * executable, and nothing else: no argument list, no environment and no
     * process name ever leaves the container.
     */
    private function answerResidue(array $command): mixed
    {
        [$bin] = array_pad($this->scriptArguments($command), 1, '');

        if (! $this->fakeContainer['procfs'] || $this->fakeContainer['residue'] === 'unavailable') {
            return Process::result("probe=unavailable\n");
        }

        $orphans = [];

        foreach ($this->fakeContainer['processes'] as $pid => $facts) {
            if ((int) ($facts['ppid'] ?? 0) !== 1 || $facts['zombie']) {
                continue;
            }

            if ((string) $facts['uid'] !== (string) $this->fakeContainer['uid']) {
                continue;
            }

            $orphans[] = $pid.':'.($facts['argv0'] === $bin ? 'runtime' : 'other');
        }

        return Process::result(implode("\n", [
            'probe=ok',
            'hidden='.$this->fakeContainer['hidepid'],
            'seen='.(count($this->fakeContainer['processes']) + 4),
            'unreadable='.($this->fakeContainer['residue'] === 'unreadable' ? 1 : 0),
            'self=yes',
            'orphans='.implode(',', $orphans),
        ])."\n");
    }

    /**
     * One authenticated API request, answered from the simulated table.
     *
     * The shape it answers in is the pinned native client's own, measured
     * against the real executable: the body on standard output, an exact
     * "HTTP <code> <reason>" line on standard error for every response outside
     * 2xx, nothing at all on standard error for one inside it, and an exit
     * status that is zero for 2xx and one for everything else.
     */
    private function answerTransportRequest(array $command): mixed
    {
        [, $server, $method, $target] = array_pad($this->scriptArguments($command), 4, '');

        $port = (int) substr((string) strrchr((string) $server, ':'), 1);
        $path = (string) strtok((string) $target, '?');

        $this->transportRequests[] = [
            'method' => (string) $method,
            'target' => (string) $target,
            'path' => $path,
            'server' => (string) $server,
            'marker' => $this->inlineEnvironment('FACTORY_OPENCODE_TRANSPORT'),
            'password' => $this->namedEnvironment('OPENCODE_SERVER_PASSWORD'),
            // Assembled inside the container from standard input, which is
            // why it is read from there and not from the argument list.
            'body' => $this->lastInput(),
        ];

        // Remembered before anything is answered, and deliberately before the
        // scripted outcome is even looked at: a prompt whose transport then
        // died still named its message, and that is precisely the case where
        // the identifier matters.
        if (str_ends_with($path, '/prompt')) {
            $submitted = json_decode((string) $this->lastInput(), true);
            $submitted = is_array($submitted) ? ($submitted['id'] ?? null) : null;

            if (is_string($submitted) && $submitted !== '') {
                $this->submittedMessageId = $submitted;
            }
        }

        $hook = $this->fakeContainer['onRequest'] ?? null;

        if (is_callable($hook)) {
            $hook((string) $method, $path);
        }

        $facts = $this->processListeningOn($port);

        // A route this test scripted explicitly wins over everything else.
        $key = array_key_exists($method.' '.$path, $this->fakeContainer['responses'])
            ? $method.' '.$path
            : $path;

        $scripted = $this->fakeContainer['responses'][$key] ?? null;

        if ($scripted !== null) {
            // A list is a sequence of answers, consumed one per call and its
            // last entry repeating from then on. Readiness is a *polling*
            // question — the study measured the provider list changing between
            // one poll and the next — so a fixture that could only answer the
            // same thing every time could not express the thing readiness
            // exists to handle.
            if (array_is_list($scripted)) {
                $this->fakeContainer['responses'][$key] = count($scripted) > 1
                    ? array_slice($scripted, 1)
                    : $scripted;

                $scripted = $scripted[0];
            }

            // A scripted refusal is what the native client prints when nothing
            // is listening any more: the server was terminated between one
            // poll and the next, which a status code cannot express because
            // there is no status.
            // A scripted authentication rejection is what the client prints
            // when the server refuses the password during the version
            // handshake it makes *before* the request: no status, non-zero
            // exit, and the route never reached.
            if (($scripted['unauthorised'] ?? false) === true) {
                return $this->nativeClientRejectedThePassword();
            }

            return ($scripted['refused'] ?? false) === true
                ? $this->nativeClientRefused()
                : $this->nativeClientResult(
                    (int) ($scripted['status'] ?? 200),
                    $this->withSubmittedMessageId($path, (string) ($scripted['body'] ?? '')),
                );
        }

        if ($facts === null || $facts['zombie']) {
            return $this->nativeClientRefused();
        }

        return match ((string) $this->fakeContainer['http']) {
            'unauthorised' => $this->nativeClientRejectedThePassword(),
            'timeout' => $this->nativeClientRefused(),
            'unavailable' => Process::result(output: '', errorOutput: 'Error: No such container', exitCode: 1),
            'wrong_pid' => $this->nativeClientResult(200, (string) json_encode([
                'version' => $this->openCodeVersion(),
                'pid' => (int) $facts['pid'] + 1,
                'hostname' => 'container',
            ])),
            'wrong_version' => $this->nativeClientResult(200, (string) json_encode([
                'version' => '2.6.0',
                'pid' => (int) $facts['pid'],
                'hostname' => 'container',
            ])),
            'garbage' => $this->nativeClientResult(200, 'not-json'),
            default => $this->nativeClientResult(200, (string) json_encode([
                'version' => $this->openCodeVersion(),
                'pid' => (int) $facts['pid'],
                'hostname' => 'container',
                'urls' => ['http://127.0.0.1:'.$port],
                'capabilities' => ['persistentPty' => true],
            ])),
        };
    }

    /**
     * Answer a prompt with the identifier it was submitted under.
     *
     * The pinned runtime accepts the user message's own identifier on the
     * prompt body's `id` and returns it verbatim — measured against a real
     * server, along with its idempotence within a session and its 409 across
     * sessions. A fixture that answered a fixed identifier whatever was
     * submitted would let a submission that silently failed to send one look
     * exactly like one that did, so this reproduces the echo rather than the
     * constant.
     *
     * A prompt that submitted no identifier is answered exactly as the test
     * scripted it, which is what the runtime does too: it mints one.
     */
    private function withSubmittedMessageId(string $path, string $body): string
    {
        if (str_ends_with($path, '/prompt') && $this->submittedMessageId !== null) {
            $answer = json_decode($body, true);

            if (is_array($answer) && is_array($answer['data'] ?? null)) {
                $answer['data']['id'] = $this->submittedMessageId;
                $body = (string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        // Every other route a test scripts may refer to the same message —
        // the session's own message list above all — and cannot know an
        // identifier the Factory minted at run time. The placeholder is how a
        // fixture says "the message that was actually submitted".
        return $this->submittedMessageId === null
            ? $body
            : str_replace(self::SUBMITTED_MESSAGE, $this->submittedMessageId, $body);
    }

    /**
     * One subscription, answered as a running transport process.
     *
     * The process is registered in the simulated table carrying the transport
     * marker, which is what makes "closing a stream terminates its own client
     * and nothing else" a thing a test can assert rather than hope for.
     */
    private function answerTransportStream(array $command): mixed
    {
        [, $server, $target] = array_pad($this->scriptArguments($command), 3, '');

        $pid = (int) $this->fakeContainer['nextPid']++;

        $this->fakeContainer['processes'][$pid] = [
            'pid' => $pid,
            'argv0' => $this->installedExecutable(),
            'variable' => 'FACTORY_OPENCODE_TRANSPORT',
            'marker' => $this->inlineEnvironment('FACTORY_OPENCODE_TRANSPORT'),
            'port' => (int) substr((string) strrchr((string) $server, ':'), 1),
            'ticks' => (string) ($this->fakeContainer['clock'] += 1000),
            'uid' => (string) $this->fakeContainer['uid'],
            'zombie' => false,
            'ppid' => 0,
        ];

        $this->transportStreams[] = [
            'target' => (string) $target,
            'pid' => $pid,
            'marker' => $this->inlineEnvironment('FACTORY_OPENCODE_TRANSPORT'),
            'password' => $this->namedEnvironment('OPENCODE_SERVER_PASSWORD'),
        ];

        $description = Process::describe()->runsFor(iterations: $this->fakeContainer['streamIterations']);

        foreach ($this->fakeContainer['streamFrames'] as $frame) {
            $description->output($frame);
        }

        return $description->exitCode(0);
    }

    /** What the native client prints for one response. */
    private function nativeClientResult(int $status, string $body): mixed
    {
        if ($status >= 200 && $status < 300) {
            // Measured: no code at all is printed for a successful response.
            return Process::result(output: $body, errorOutput: '', exitCode: 0);
        }

        return Process::result(
            output: $body,
            errorOutput: sprintf("HTTP %d %s\n", $status, self::REASONS[$status] ?? 'Status'),
            exitCode: 1,
        );
    }

    /** What the native client prints when the server refuses its password. */
    private function nativeClientRejectedThePassword(): mixed
    {
        return Process::result(
            output: '',
            // Prose and a stack trace, which is all the client gives: no status
            // line, because the refusal happens during its own handshake.
            errorOutput: "Error: Server at http://127.0.0.1:4321 rejected the password\n"
                ."    at cli.server-connection.resolve (/\$bunfs/root/chunk-bzpa7az8.js:2:1143)\n",
            exitCode: 1,
        );
    }

    /** What the native client prints when nothing is listening. */
    private function nativeClientRefused(): mixed
    {
        return Process::result(
            output: '',
            errorOutput: "Error: Could not reach server at http://127.0.0.1:4321: ECONNREFUSED: Unable to connect.\n",
            exitCode: 1,
        );
    }

    /** The process in the simulated table listening on one port, if any. */
    private function processListeningOn(int $port): ?array
    {
        foreach ($this->fakeContainer['processes'] as $pid => $facts) {
            if ((int) $facts['port'] === $port && ($facts['variable'] ?? '') === 'FACTORY_OPENCODE_SERVER') {
                return ['pid' => $pid, ...$facts];
            }
        }

        return null;
    }

    /**
     * The value of a variable delivered by name, read the way Docker would:
     * from this process's own environment.
     */
    private function namedEnvironment(string $name): ?string
    {
        $named = false;

        foreach ($this->lastExec as $index => $argument) {
            if ($argument === '--env' && ($this->lastExec[$index + 1] ?? '') === $name) {
                $named = true;
            }
        }

        if (! $named) {
            return null;
        }

        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : '';
    }

    /** Reason phrases the native client prints alongside a status code. */
    private const REASONS = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        409 => 'Conflict',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        503 => 'Service Unavailable',
    ];

    /** Terminate one positively identified process. */
    private function answerTermination(array $command): mixed
    {
        [$pid, $want, $marker, $bin] = array_pad($this->scriptArguments($command), 4, '');

        if (! $this->fakeContainer['procfs']) {
            return Process::result("probe=unavailable\n");
        }

        $facts = $this->fakeContainer['processes'][(int) $pid] ?? null;
        $head = "probe=ok\n";

        if ($facts === null) {
            return Process::result($head."outcome=already_gone\nsignalled=no\n");
        }

        if ($facts['zombie']) {
            return Process::result($head."outcome=zombie\nsignalled=no\n");
        }

        if ($want !== 'none' && $facts['ticks'] !== $want) {
            return Process::result($head."outcome=recycled\nsignalled=no\n");
        }

        if ($facts['argv0'] !== $bin) {
            return Process::result($head."outcome=mismatch\nsignalled=no\n");
        }

        if ($facts['uid'] !== (string) $this->fakeContainer['uid']) {
            return Process::result($head."outcome=foreign\nsignalled=no\n");
        }

        if ($facts['marker'] !== $marker) {
            return Process::result($head."outcome=unmarked\nsignalled=no\n");
        }

        return match ((string) $this->fakeContainer['terminate']) {
            'alive' => Process::result($head."outcome=alive\nsignalled=yes\nforced=yes\n"),
            'unreadable' => Process::result($head."outcome=unreadable\nsignalled=no\n"),
            'forced' => tap(
                Process::result($head."outcome=terminated\nsignalled=yes\nforced=yes\n"),
                fn () => $this->forgetContainerProcess((int) $pid),
            ),
            default => tap(
                Process::result($head."outcome=terminated\nsignalled=yes\nforced=no\n"),
                fn () => $this->forgetContainerProcess((int) $pid),
            ),
        };
    }

    private function forgetContainerProcess(int $pid): void
    {
        unset($this->fakeContainer['processes'][$pid]);
    }

    private function openCodeVersion(): string
    {
        return (string) str_replace('opencode v', '', (string) $this->fakeContainer['version']);
    }

    /*
    |--------------------------------------------------------------------------
    | Administrator-owned configuration
    |--------------------------------------------------------------------------
    */

    /**
     * The Factory's own shipped baseline configuration, decoded.
     *
     * Tests start from the real document rather than from a miniature of it,
     * so a baseline that stops satisfying the Factory's own requirements fails
     * the suite.
     */
    protected function baselineConfiguration(): array
    {
        return json_decode((string) file_get_contents(resource_path('opencode/opencode.json')), true);
    }

    /**
     * Make one document the approved administrator-owned configuration.
     *
     * Written to the test's own temporary directory and pointed at through
     * Factory configuration, which is the only way a configuration path is
     * ever chosen.
     */
    protected function approveConfiguration(?array $document = null, string $name = 'opencode.json'): string
    {
        $this->openCodeCache ??= $this->openCodeTemporaryDirectory();

        $path = $this->openCodeCache.'/'.$name;

        file_put_contents($path, (string) json_encode(
            $document ?? $this->baselineConfiguration(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        config()->set('factory.opencode.configuration.path', $path);

        return $path;
    }

    /** The approved configuration, with one dotted key replaced. */
    protected function configurationWith(string $key, mixed $value): array
    {
        $document = $this->baselineConfiguration();

        data_set($document, $key, $value);

        return $document;
    }

    /*
    |--------------------------------------------------------------------------
    | A resolved runtime
    |--------------------------------------------------------------------------
    |
    | What a running OpenCode server answers once it has finished resolving the
    | Factory's configuration: the native routes readiness reads, answered in
    | the shapes the feasibility study measured the real 2.7.0 runtime
    | answering in.
    |
    | Two of them deliberately carry a resolved API key — the study found one
    | in "GET /api/provider" and in "GET /api/model/default" — because the only
    | way to assert that readiness never discloses a credential is to hand it
    | one and then prove it did not.
    |
    */

    /** The resolved credential the fixture's configuration routes hand back. */
    public const RESOLVED_KEY = 'sim-canary-DEEPSEEK-0001';

    /**
     * The native answers of a runtime that has fully resolved one document.
     *
     * Built from the approved configuration rather than written out by hand,
     * so a fixture cannot drift from the document the Factory actually ships,
     * and shaped the way the **real 2.7.0 runtime** was measured answering:
     *
     * - every route but `/api/config` wraps its answer in
     *   `{"location":{"directory":…},"data":…}`, and `/api/config` answers a
     *   bare list;
     * - a provider answer carries **no models** and reports enablement as
     *   `"activation":"enabled"`;
     * - models come only from `GET /api/model`, each naming its own
     *   `providerID`, and the runtime resolves its provider's whole catalogue
     *   rather than only the configured models;
     * - `/api/agent` lists the runtime's own built-in agents alongside the
     *   configured ones;
     * - a command carries a `name` and no `id`;
     * - a configuration source carries its whole document in `info`.
     *
     * Each entry is a scripted response for "responses"; a test overrides the
     * one route whose answer it is about.
     *
     * @param  array<string, mixed>  $overrides  Route => scripted answer, replacing or adding one.
     * @return array<string, array<string, mixed>|array<int, array<string, mixed>>>
     */
    protected function resolvedRuntime(?array $document = null, array $overrides = []): array
    {
        $document ??= $this->baselineConfiguration();

        $providers = [];
        $models = [];

        foreach ((array) ($document['providers'] ?? []) as $id => $provider) {
            $providers[] = $this->resolvedProvider((string) $id, (array) $provider);

            foreach ($this->resolvedModels((string) $id, (array) $provider) as $model) {
                $models[$model['providerID'].'/'.$model['id']] = $model;
            }
        }

        $agents = [];

        // The runtime's own, which every real answer carries and which
        // readiness must not mistake for something unapproved.
        foreach (['build' => 'primary', 'general' => 'subagent'] as $id => $mode) {
            $agents[$id] = ['id' => $id, 'name' => $id, 'mode' => $mode];
        }

        foreach ((array) ($document['agent'] ?? []) as $id => $agent) {
            $agents[(string) $id] = [
                'id' => (string) $id,
                'name' => (string) $id,
                'mode' => (string) ($agent['mode'] ?? 'primary'),
                'model' => $this->resolvedModelReference(
                    (string) ($agent['model'] ?? ($document['model'] ?? '')),
                ),
            ];
        }

        $routes = [
            '/api/provider' => $this->answer($providers),
            '/api/model' => $this->answer(array_values($models)),
            '/api/model/default' => $this->answer(
                $models[self::reference((string) ($document['model'] ?? ''))] ?? null,
            ),
            '/api/agent' => $this->answer(array_values($agents)),
            // A bare list, with the loaded document in "info" — including a
            // nested "path" that nothing may read as a configuration source.
            '/api/config' => ['status' => 200, 'body' => (string) json_encode([[
                'type' => 'document',
                'path' => '/etc/opencode/opencode.json',
                'info' => ['policies' => $document['policies'] ?? [], 'nested' => ['path' => '/workspaces/repository/not-a-source.json']],
            ]])],
            '/api/mcp' => $this->answer([]),
            '/api/integration' => $this->answer([]),
            '/api/skill' => $this->answer([]),
            '/api/command' => $this->answer([]),
        ];

        foreach ($agents as $id => $agent) {
            $routes['/api/agent/'.$id] = $this->answer($agent);
        }

        return array_replace($routes, $overrides);
    }

    /**
     * One provider as a running runtime reports it, resolved API key included.
     *
     * @param  array<string, mixed>  $provider
     * @return array<string, mixed>
     */
    protected function resolvedProvider(string $id, array $provider): array
    {
        return [
            'id' => $id,
            'integrationID' => $id,
            'name' => (string) ($provider['name'] ?? $id),
            'activation' => 'enabled',
            'package' => (string) ($provider['package'] ?? ''),
            'settings' => [
                'baseURL' => (string) ($provider['settings']['baseURL'] ?? ''),
                // Resolved, exactly as the real runtime answers it.
                'apiKey' => self::RESOLVED_KEY,
            ],
        ];
    }

    /**
     * One provider's models as a running runtime reports them.
     *
     * @param  array<string, mixed>  $provider
     * @return array<int, array<string, mixed>>
     */
    protected function resolvedModels(string $id, array $provider): array
    {
        $models = [];

        foreach ((array) ($provider['models'] ?? []) as $model => $definition) {
            $models[] = [
                'id' => (string) $model,
                'modelID' => (string) $model,
                'providerID' => $id,
                'name' => (string) ($definition['name'] ?? $model),
                'variants' => array_values(array_map(
                    fn (array $variant) => ['id' => (string) ($variant['id'] ?? '')],
                    (array) ($definition['variants'] ?? []),
                )),
                'settings' => [
                    'baseURL' => (string) ($provider['settings']['baseURL'] ?? ''),
                    'apiKey' => self::RESOLVED_KEY,
                ],
                'status' => 'active',
                'enabled' => true,
            ];
        }

        return $models;
    }

    /** One scripted 2xx answer, in the envelope the real routes use. */
    protected function answer(mixed $data, int $status = 200): array
    {
        return ['status' => $status, 'body' => (string) json_encode([
            'location' => ['directory' => '/workspaces/repository'],
            'data' => $data,
        ])];
    }

    /** One native model object, as an agent or the default-model route reports it. */
    private function resolvedModelReference(string $reference): array
    {
        [$provider, $model] = array_pad(explode('/', self::reference($reference), 2), 2, '');

        return ['providerID' => $provider, 'id' => $model];
    }

    /** One model reference without its variant suffix. */
    private static function reference(string $reference): string
    {
        return explode('#', $reference, 2)[0];
    }

    private function openCodeTemporaryDirectory(): string
    {
        $path = sys_get_temp_dir().'/factory-opencode-'.bin2hex(random_bytes(6));

        mkdir($path, 0o700, true);

        return realpath($path) ?: $path;
    }
}
