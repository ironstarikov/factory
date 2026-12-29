<?php

namespace App\Console\Commands;

use App\Models\Repository;
use Illuminate\Console\Command;

/**
 * List the repositories registered with the Factory.
 *
 * Entirely local: the registry is persisted state, and reading it must not
 * depend on GitHub being reachable or on any token still being valid. Whether
 * a stored credential still works is a question for repository verification,
 * which costs an API call and belongs in a command that says so. The
 * verification columns are therefore history — what was true when the
 * repository last passed — and nothing here re-verifies, re-checks or refreshes
 * anything.
 *
 * Nothing about a credential is printed — not the token, not a prefix, not a
 * fingerprint, not a length. Only whether one is stored at all.
 */
class ListRepositories extends Command
{
    protected $signature = 'factory:repository:list';

    protected $description = 'List the GitHub repositories registered with the Factory';

    public function handle(): int
    {
        $repositories = Repository::query()->orderBy('name')->get();

        if ($repositories->isEmpty()) {
            $this->components->info(
                'No repositories are registered. Register one with: php artisan factory:repository:add owner/repository'
            );

            return self::SUCCESS;
        }

        $this->table(
            ['Internal ID', 'Repository', 'Default branch', 'Credentials', 'State', 'Registered', 'Verified', 'Verified commit'],
            $repositories->map(fn (Repository $repository) => [
                $repository->id,
                $repository->name,
                $repository->default_branch,
                $repository->hasCredentials() ? 'configured' : 'missing',
                $repository->enabled ? 'enabled' : 'disabled',
                $repository->created_at?->toDateString() ?? '',
                $repository->verified_at?->toDateTimeString() ?? 'never',
                // Abbreviated the way Git itself abbreviates an object name:
                // the full 40 characters would make the row unreadable in a
                // terminal, and the exact commit is in the verification
                // report. "factory:repository:verify" prints it in full.
                $repository->verified_commit === null ? '—' : substr($repository->verified_commit, 0, 12),
            ])->all(),
        );

        return self::SUCCESS;
    }
}
