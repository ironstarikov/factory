<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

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
            'http' => 'ok',
            // Scripted API answers, as "METHOD /path" or "/path" => status
            // and body, for the transport's own tests.
            'responses' => [],
            // What a subscription emits, and for how many polls it stays open.
            'streamFrames' => [],
            'streamIterations' => 1,
            'terminate' => 'graceful',
            'hidepid' => 'no',
            'unreadable' => 0,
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
            // The server lifecycle probes, most specific marker first: each of
            // them also prints "probe=unavailable", which is the stray-service
            // probe's own marker.
            str_contains($script, 'logdir=yes') => $this->answerPreflight($command),
            str_contains($script, 'launch=no_directory') => $this->answerLaunch($command),
            str_contains($script, 'alive=recycled') => $this->answerIdentity($command),
            str_contains($script, 'pids=%s') => $this->answerSweep($command),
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

        return Process::result(implode("\n", [
            'probe=ok',
            'hidden=no',
            'seen=4',
            'unreadable=0',
            'self=yes',
            'running='.($this->fakeContainer['service'] ? 'yes' : 'no'),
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
        ];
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
        [$bin, , , $port] = array_pad($this->scriptArguments($command), 4, '');

        $outcome = (string) $this->fakeContainer['launch'];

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
        ];

        return Process::result(sprintf("launch=ok\npid=%d\nticks=%s\n", $pid, $ticks));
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
        ];

        $facts = $this->processListeningOn($port);

        // A route this test scripted explicitly wins over everything else.
        $scripted = $this->fakeContainer['responses'][$method.' '.$path]
            ?? $this->fakeContainer['responses'][$path]
            ?? null;

        if ($scripted !== null) {
            return $this->nativeClientResult(
                (int) ($scripted['status'] ?? 200),
                (string) ($scripted['body'] ?? ''),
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

    private function openCodeTemporaryDirectory(): string
    {
        $path = sys_get_temp_dir().'/factory-opencode-'.bin2hex(random_bytes(6));

        mkdir($path, 0o700, true);

        return realpath($path) ?: $path;
    }
}
