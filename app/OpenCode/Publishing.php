<?php

namespace App\OpenCode;

use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Models\FactoryRequest;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * The Factory's side of an engineering agent publishing its own work.
 *
 * The agent pushes and opens the pull request itself, with native Git and the
 * GitHub CLI. This decides whether it may, checks that it can, and afterwards
 * asks GitHub what happened. It publishes nothing, merges nothing and retries
 * nothing.
 *
 * GitHub is always asked from the host and never through the checkout. By the
 * time there is anything to verify, the agent has been able to write to that
 * checkout's Git configuration, and an authenticated Git command run in it would
 * take a URL rewrite, a proxy or a helper from whatever was left there.
 */
class Publishing
{
    /** Everywhere the credential is looked for, as the search itself names them. */
    private const SEARCHED = [
        'native_state', 'server_log', 'git_metadata', 'checkout', 'temporary_files', 'running_process',
    ];

    public function __construct(
        private readonly WorkspaceManager $workspaces,
        private readonly GitHub $github,
        private readonly DevContainers $containers,
    ) {}

    /**
     * Authorise one invocation to publish its workspace's own branch.
     *
     * Everything is established before a record exists or a container is touched:
     * the repository is the one the workspace was prepared from, it is still
     * enabled, GitHub still says it is the same repository, and its credential
     * can read the branch that is about to be written.
     *
     * @throws OpenCodeException
     */
    public function authorise(FactoryRequest $request, PreparedWorkspace $prepared): PublishingGrant
    {
        $repository = $request->repository;
        $workspace = $prepared->workspace;

        if ($repository === null || (string) $repository->getKey() !== $workspace->repositoryId) {
            throw OpenCodeException::publishingNotAuthorised('the workspace was not prepared from the request\'s own repository');
        }

        if (! $repository->isAvailableForWork()) {
            throw OpenCodeException::publishingNotAuthorised(sprintf(
                'repository [%s] is not enabled, verified and holding a credential', $repository->name,
            ));
        }

        if ($workspace->branch !== Workspace::branchName($workspace->id)) {
            throw OpenCodeException::publishingNotAuthorised('the workspace is not on its own Factory branch');
        }

        try {
            $this->workspaces->confirmIdentity($repository);

            $token = (string) $repository->accessToken();
            $name = (string) $repository->name;
            $base = (string) $repository->default_branch;

            // Work that began on another branch is proposed to that branch. A
            // tag or a commit is not one, and goes to the default.
            if ($workspace->reference !== $base
                && $this->github->branchCommit($name, $workspace->reference, $token) !== null) {
                $base = $workspace->reference;
            }

            return new PublishingGrant(
                repositoryId: $workspace->repositoryId,
                repository: $name,
                cloneUrl: (string) $repository->clone_url,
                branch: $workspace->branch,
                base: $base,
                token: $token,
                before: $this->observe($name, $workspace->branch, $token),
            );
        } catch (WorkspaceException|GitHubException $e) {
            throw OpenCodeException::publishingNotAuthorised($e->getMessage());
        } catch (DecryptException) {
            throw OpenCodeException::publishingNotAuthorised('the stored credential could not be decrypted');
        }
    }

    /**
     * Refuse when the container cannot do what was authorised.
     *
     * Asked with no credential, before one is delivered and before any model is
     * paid for. Nothing is installed to make it pass: what a repository's
     * environment contains is the repository's to say.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function requirePrerequisites(PreparedWorkspace $prepared): void
    {
        $result = $this->containers->executeAsDevelopmentUser($prepared, ['sh', '-c', <<<'SH'
            dir=$1; branch=$2
            say() { printf 'publishing_%s=%s\n' "$1" "$2"; }
            if command -v git >/dev/null 2>&1; then
                say git yes
                if [ -x "$(git --exec-path)/git-remote-https" ]; then say https yes; else say https no; fi
                if git -C "$dir" rev-parse --verify --quiet "refs/heads/$branch" >/dev/null 2>&1; then say branch yes; else say branch no; fi
            else say git no; fi
            if gh --version >/dev/null 2>&1; then say gh yes; else say gh no; fi
            SH, 'sh', $prepared->containerWorkspaceFolder, $prepared->workspace->branch], timeout: $this->timeout());

        $has = fn (string $what): bool => str_contains($result->output, 'publishing_'.$what."=yes\n");

        $missing = array_keys(array_filter([
            'Git' => ! $has('git'),
            'Git\'s HTTPS transport (git-remote-https)' => $has('git') && ! $has('https'),
            'the Factory branch, readable by Git in the checkout' => $has('git') && ! $has('branch'),
            'the GitHub CLI (gh)' => ! $has('gh'),
        ]));

        if ($result->failed() || $missing !== []) {
            throw OpenCodeException::publishingPrerequisitesMissing(
                $missing === [] ? ['an answer from the container'] : $missing,
            );
        }
    }

    /**
     * Say what was published, without ever raising.
     *
     * @param  array{state: string, found: array<int, string>, unsearched: array<int, string>, because: string|null}  $residue
     * @param  array<int, array<string, mixed>>|null  $tools  Every tool call the evidence attributes to this invocation, or null when it was not read.
     */
    public function verify(PublishingGrant $grant, array $residue, ?array $tools): Publication
    {
        $after = null;
        $because = null;

        try {
            $after = $this->observe($grant->repository, $grant->branch, $grant->token());
        } catch (GitHubException $e) {
            $because = $e->getMessage();
        }

        return new Publication(
            grant: $grant,
            after: $after,
            reported: [
                'push' => self::reported($tools, 'push'),
                'pull_request' => self::reported($tools, 'pull_request'),
            ],
            residue: $residue,
            because: $because,
        );
    }

    /**
     * Look for the token where it must not have been left.
     *
     * Asked after the server is stopped. The places are the ones a process
     * running as the development user ordinarily writes to, and the processes
     * still holding it. It is a search for one exact value: compressed, encoded
     * or split across database pages, the same token is not found. Nothing it
     * answers is proof that the token is nowhere.
     *
     * "none_found" takes every place having been read in full. Anything less is
     * "not_established", and a place that was not read is named even when the
     * token was found in another.
     *
     * The token arrives on standard input and is compared through a pipe, so it
     * is in no argument list, no environment and no file. Only labels come back.
     *
     * @return array{state: string, found: array<int, string>, unsearched: array<int, string>, because: string|null}
     */
    public function residue(PublishingGrant $grant, PreparedWorkspace $prepared, string $statePath, string $logPath): array
    {
        try {
            $result = $this->containers->executeAsDevelopmentUser($prepared, ['sh', '-c', <<<'SH'
                exec 2>/dev/null
                state=$1; log=$2; checkout=$3
                first=; second=
                IFS= read -r first; IFS= read -r second
                [ -n "$first" ] && [ -n "$second" ] || { echo 'residue=no_pattern'; exit 0; }
                # "in", "clear" or "unsearched". Clear needs both halves: the whole of
                # it was read, and the value was not in it. A pipeline's own status is
                # the last command's, so what could not be read says so on descriptor 4.
                # NUL becomes a line ending because a binary without one is a single
                # line, and BusyBox takes minutes over a large one.
                verdict() {
                    ends=$({ {
                        { printf '%s\n%s\n' "$first" "$second" | {
                            exec 3<&0
                            { "$@" </dev/null 3<&- || echo unread >&4; } | { tr '\000' '\n' || echo unread >&4; } | grep -qaF -f /dev/fd/3
                            echo "grep=$?" >&4
                        }; } >/dev/null
                    } 4>&1; })
                    case $ends in
                        *grep=0*) echo in ;;
                        grep=1) echo clear ;;
                        *) echo unsearched ;;
                    esac
                }
                files() {
                    from=$1; shift
                    [ -d "$from" ] && [ ! -L "$from" ] || return 1
                    find "$from" "$@" -type f -exec sh -c 'cat "$@" || echo unread >&4' sh {} +
                }
                # Established absent, as opposed to somewhere this user may not look.
                missing() { [ ! -e "$1" ] && [ ! -L "$1" ] && [ -x "${1%/*}/" ]; }
                temporary() {
                    for from in /tmp /var/tmp; do missing "$from" || files "$from" || echo unread >&4; done
                }
                server_log() { missing "$log" || cat "$log"; }
                # The development user's own processes. One that ends while it is being
                # read, or is waiting to be reaped, has no environment left to search.
                environments() {
                    self=; mine=$(id -u) && [ -n "$mine" ] || return 1
                    for p in /proc/[0-9]*; do
                        [ "$p" = "/proc/$$" ] && self=yes
                        owner=; condition=
                        while read -r name value rest; do
                            case $name in State:) condition=$value ;; Uid:) owner=$value ;; esac
                        done <"$p/status"
                        if [ -z "$owner" ]; then [ ! -d "$p" ] || echo unread >&4; continue; fi
                        [ "$owner" = "$mine" ] && [ "$condition" != Z ] || continue
                        cat "$p/environ" || [ ! -d "$p" ] || echo unread >&4
                    done
                    [ -n "$self" ]
                }
                # A search that cannot tell the three answers apart gives none of them.
                shown() { printf 'x%sx\n' "$first"; }
                [ "$(verdict shown)" = in ] && [ "$(verdict true)" = clear ] && [ "$(verdict false)" = unsearched ] \
                    || { echo 'residue=cannot_search'; exit 0; }
                say() { where=$1; shift; echo "residue_$(verdict "$@")=$where"; }
                say native_state files "$state"
                say server_log server_log
                say git_metadata files "$checkout/.git" -path '*/objects' -prune -o
                say checkout files "$checkout" -path "$checkout/.git" -prune -o
                say temporary_files temporary
                say running_process environments
                echo 'residue=searched'
                SH, 'sh', $statePath, $logPath, $prepared->containerWorkspaceFolder],
                timeout: $this->timeout(),
                input: implode("\n", $grant->secrets())."\n",
            );
        } catch (WorkspaceException) {
            return [
                'state' => Publication::RESIDUE_UNKNOWN,
                'found' => [],
                'unsearched' => self::SEARCHED,
                'because' => 'the container could not be searched in time',
            ];
        }

        $answered = fn (string $verdict): array => array_values(array_filter(
            self::SEARCHED,
            fn (string $place): bool => preg_match('/^residue_'.$verdict.'='.$place.'$/m', $result->output) === 1,
        ));

        $found = $answered('in');
        $unsearched = array_values(array_diff(self::SEARCHED, $found, $answered('clear')));
        $finished = ! $result->failed() && preg_match('/^residue=searched$/m', $result->output) === 1;

        return [
            'state' => match (true) {
                $found !== [] => Publication::RESIDUE_FOUND,
                $finished && $unsearched === [] => Publication::RESIDUE_NONE_FOUND,
                default => Publication::RESIDUE_UNKNOWN,
            },
            'found' => $found,
            'unsearched' => $unsearched,
            'because' => match (true) {
                ! $finished => 'the search did not complete inside the container',
                $unsearched !== [] => 'not everything could be read in: '.str_replace('_', ' ', implode(', ', $unsearched)),
                default => null,
            },
        ];
    }

    /** @throws GitHubException */
    private function observe(string $repository, string $branch, string $token): RemoteWork
    {
        return new RemoteWork(
            commit: $this->github->branchCommit($repository, $branch, $token),
            pullRequest: $this->github->pullRequestFrom($repository, $branch, $token),
        );
    }

    /**
     * How the agent's own commands of one kind ended.
     *
     * One success is enough: an agent that was refused and then got the command
     * right has reported a success.
     *
     * @param  array<int, array<string, mixed>>|null  $tools
     */
    private static function reported(?array $tools, string $kind): string
    {
        if ($tools === null) {
            return Publication::UNKNOWN;
        }

        $attempts = array_filter($tools, fn (array $tool): bool => ($tool['publishing_'.$kind] ?? false) === true);

        return match (true) {
            $attempts === [] => Publication::NOT_ATTEMPTED,
            array_any($attempts, fn (array $tool): bool => ($tool['status'] ?? null) === 'completed'
                && ($tool['exit'] ?? null) === 0) => Publication::REPORTED_SUCCEEDED,
            default => Publication::REPORTED_FAILED,
        };
    }

    private function timeout(): int
    {
        return (int) config('factory.opencode.publishing.timeout');
    }
}
