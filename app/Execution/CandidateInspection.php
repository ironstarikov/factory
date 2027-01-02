<?php

namespace App\Execution;

use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * Asks Git what is in a strategy's checkout. It changes nothing.
 *
 * Asked **inside the container**, and not from the host. An agent has been able
 * to write to the checkout's Git configuration by then, and a file system
 * monitor, a filter or a hook named there is a command: run on the host, it
 * would run as the Factory. The price is that the answer comes from the
 * environment the agent worked in. It does not rest on what the agent said, and
 * it is not proof against an agent that set out to falsify it.
 */
class CandidateInspection
{
    private const SCRIPT = <<<'SH'
        dir=$1; source=$2
        export LC_ALL=C GIT_GRAFT_FILE=/dev/null GIT_NO_LAZY_FETCH=1 GIT_TERMINAL_PROMPT=0
        unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_OBJECT_DIRECTORY GIT_ALTERNATE_OBJECT_DIRECTORIES GIT_NAMESPACE
        g() {
            git --no-replace-objects --no-optional-locks -c core.fsmonitor=false -c core.hooksPath=/dev/null \
                -c core.quotePath=true -C "$dir" "$@" 2>/dev/null
        }
        count() { [ -z "$1" ] && echo 0 || printf '%s\n' "$1" | wc -l | tr -d ' '; }
        fail() { echo "candidate_failed=$1"; exit 0; }
        # Nothing checked out is an answer, and is said by there being none.
        branch=$(g symbolic-ref --quiet HEAD); case $? in 0|1) ;; *) fail branch ;; esac
        head=$(g rev-parse --verify --quiet 'HEAD^{commit}') || fail commit
        g cat-file -e "$source^{commit}" || fail source
        g merge-base --is-ancestor "$source" "$head"
        case $? in 0) descends=yes ;; 1) descends=no ;; *) fail ancestry ;; esac
        commits=$(g rev-list --count "$source..$head") || fail commits
        files=$(g diff-tree -r --name-only --no-renames --no-ext-diff --no-textconv "$source" "$head") || fail files
        status=$(g status --porcelain=v1 --untracked-files=all --ignore-submodules=none --no-renames) || fail status
        digest=$(printf '%s' "$status" | g hash-object --stdin) || fail digest
        # A lower case letter is a file assumed unchanged, and "S" one that is skipped.
        flags=$(g ls-files -v) || fail flags
        concealed=$(printf '%s\n' "$flags" | grep -c '^[a-zS] ')
        echo "candidate_branch=$branch"
        echo "candidate_commit=$head"
        echo "candidate_descends=$descends"
        echo "candidate_commits=$commits"
        echo "candidate_files=$(count "$files")"
        echo "candidate_uncommitted=$(count "$status")"
        echo "candidate_digest=$digest"
        echo "candidate_concealed=$concealed"
        echo 'candidate=inspected'
        SH;

    public function __construct(private readonly DevContainers $containers) {}

    /** @throws WorkspaceException When not all of it could be established. */
    public function inspect(PreparedWorkspace $prepared): Candidate
    {
        $workspace = $prepared->workspace;
        $result = $this->containers->executeAsDevelopmentUser(
            $prepared,
            ['sh', '-c', self::SCRIPT, 'sh', $prepared->containerWorkspaceFolder, $workspace->commit],
            timeout: (int) config('factory.git.timeout'),
        );

        $found = preg_match(
            '/\Acandidate_branch=(?:refs\/heads\/)?(?<branch>.*)\n'
                .'candidate_commit=(?<commit>[0-9a-f]{40})\n'
                .'candidate_descends=(?<descends>yes|no)\n'
                .'candidate_commits=(?<commits>\d+)\n'
                .'candidate_files=(?<files>\d+)\n'
                .'candidate_uncommitted=(?<uncommitted>\d+)\n'
                .'candidate_digest=(?<digest>[0-9a-f]{40})\n'
                .'candidate_concealed=(?<concealed>\d+)\n'
                .'candidate=inspected\n\z/',
            $result->output,
            $fact,
        );

        if ($result->failed() || $found !== 1) {
            throw WorkspaceException::checkoutNotUsable(
                preg_match('/^candidate_failed=([a-z]+)$/m', $result->output, $failed) === 1
                    ? sprintf('Git could not establish its %s', $failed[1])
                    : 'Git did not answer for it in full',
            );
        }

        return new Candidate(
            expectedBranch: $workspace->branch,
            source: $workspace->commit,
            branch: $fact['branch'] === '' ? null : $fact['branch'],
            commit: $fact['commit'],
            descendsFromSource: $fact['descends'] === 'yes',
            commits: (int) $fact['commits'],
            filesChanged: (int) $fact['files'],
            uncommitted: (int) $fact['uncommitted'],
            uncommittedDigest: $fact['digest'],
            concealed: (int) $fact['concealed'],
        );
    }
}
