<?php

namespace App\OpenCode;

/**
 * One invocation's permission to publish one branch of one repository.
 *
 * Only {@see Publishing::authorise()} makes one, from the registered repository
 * and the prepared workspace. Nothing in it comes from a prompt, and an
 * invocation without one gets no repository authentication at all.
 *
 * It names the two native commands the policies allow. The push is exact: one
 * URL, one branch, no force. The pull request command fixes the repository, base
 * and head and leaves the title and body free, so it ends in a wildcard.
 * **Neither is a boundary.** Measured: "sh -c", "env git", "/usr/bin/git" and
 * "git -C" all pass a "git push*" rule. What a push can do is decided by the
 * token's own permissions and the repository's rules on GitHub.
 */
final readonly class PublishingGrant
{
    /**
     * The name the token is delivered under.
     *
     * Not GH_TOKEN, which the dev container tooling refuses to forward and goes
     * on refusing. The launch renames it inside the container.
     */
    public const TOKEN = 'FACTORY_REPOSITORY_TOKEN';

    public function __construct(
        public string $repositoryId,
        public string $repository,
        public string $cloneUrl,
        public string $branch,
        /** The branch a pull request asks to be merged into. */
        public string $base,
        private string $token,
        /** What GitHub held before the invocation. */
        public RemoteWork $before,
    ) {}

    public function pushCommand(): string
    {
        return sprintf('git push %s refs/heads/%s:refs/heads/%s', $this->cloneUrl, $this->branch, $this->branch);
    }

    /** Everything up to the title, which is the part that is fixed. */
    public function pullRequestCommand(): string
    {
        return sprintf('gh pr create --repo %s --base %s --head %s --title', $this->repository, $this->base, $this->branch);
    }

    /** @return array<int, string> The shell commands to allow, as native patterns. */
    public function permittedCommands(): array
    {
        return [$this->pushCommand(), $this->pullRequestCommand().' *'];
    }

    /** What the agent is told, after the administrator's own instructions. */
    public function instructions(): string
    {
        return sprintf(
            'For this invocation only, the Factory has authorised publishing, which replaces any instruction above not '
                .'to push or open a pull request. Publish only if the task asks for it. Commit to the branch %1$s, then '
                .'run exactly this, on its own, with nothing added: %2$s'."\n"
                .'To open a pull request, run this and complete the title and body: %3$s "<title>" --body "<body>"'."\n"
                .'Pushing again updates an open pull request. Every other push, remote and gh command is refused. Never '
                .'push to %4$s, never force a push, never merge, and never print environment variables: they hold '
                .'credentials.',
            $this->branch,
            $this->pushCommand(),
            $this->pullRequestCommand(),
            $this->base,
        );
    }

    /**
     * Non-secret settings that let native Git authenticate without storing anything.
     *
     * Git reads these from its environment as its last word on configuration, so
     * nothing is written to a file. The empty helper discards every helper
     * configured before it. The remaining one answers for github.com alone and
     * names the variable, never the value.
     *
     * @return array<string, string>
     */
    public function settings(): array
    {
        $configuration = [
            'credential.helper' => '',
            'credential.https://github.com.helper' => '!f() { test "$1" = get && printf '
                .'\'username=x-access-token\npassword=%s\n\' "$GH_TOKEN"; }; f',
            'credential.interactive' => 'never',
            'http.followRedirects' => 'false',
        ];

        $settings = [
            'GIT_TERMINAL_PROMPT' => '0',
            'GH_PROMPT_DISABLED' => '1',
            'GH_NO_UPDATE_NOTIFIER' => '1',
            'GIT_CONFIG_COUNT' => (string) count($configuration),
        ];

        foreach (array_keys($configuration) as $index => $key) {
            $settings['GIT_CONFIG_KEY_'.$index] = $key;
            $settings['GIT_CONFIG_VALUE_'.$index] = $configuration[$key];
        }

        return $settings;
    }

    public function token(): string
    {
        return $this->token;
    }

    /**
     * Every form of the token that must never be kept.
     *
     * The second is what an HTTP client sends, and what a trace of one prints.
     *
     * @return array<int, string>
     */
    public function secrets(): array
    {
        return [$this->token, base64_encode('x-access-token:'.$this->token)];
    }

    /** @return array<string, string> */
    public function describe(): array
    {
        return [
            'repository_id' => $this->repositoryId,
            'repository' => $this->repository,
            'branch' => $this->branch,
            'base' => $this->base,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe() + ['token' => '[redacted]'];
    }

    /** @throws OpenCodeException */
    public function __serialize(): array
    {
        throw OpenCodeException::publishingNotAuthorised('a grant belongs to one invocation and cannot be stored');
    }
}
