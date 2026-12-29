<?php

namespace App\Console\Commands;

use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Models\Repository;
use Illuminate\Console\Command;

/**
 * Replace the GitHub credentials of a registered repository.
 *
 * Tokens expire, are rotated and are revoked; that is administration, not
 * something the Factory manages. The command does one thing and guards one
 * invariant: the existing credential is destroyed only after the replacement
 * has been proven to work against the same GitHub repository. A token that
 * reads a different repository — the easiest mistake to make with a
 * repository-scoped PAT — is refused rather than stored.
 *
 * Nothing else about the repository changes. Replacing a credential is not a
 * re-verification and never enables, disables or re-synchronises anything.
 */
class ReplaceRepositoryCredentials extends Command
{
    protected $signature = 'factory:repository:credentials {repository : The internal repository identifier}';

    protected $description = 'Replace the stored GitHub credentials of a registered repository';

    public function handle(GitHub $github): int
    {
        $id = (string) $this->argument('repository');

        $repository = Repository::query()->whereKey($id)->first();

        if ($repository === null) {
            return $this->refuse(sprintf(
                'No repository is registered with the internal identifier [%s]. Run "php artisan factory:repository:list" to see the registry.',
                $id,
            ));
        }

        $token = (string) $this->secret(sprintf('Replacement GitHub personal access token for [%s]', $repository->name));

        try {
            $metadata = $github->repository($repository->name, $token);
        } catch (GitHubException $e) {
            return $this->preserve($e->getMessage());
        }

        // The stored GitHub ID is the identity. A replacement token that reads
        // some other repository is the wrong token, however valid it is.
        if ($metadata->id !== $repository->github_id) {
            return $this->preserve(sprintf(
                'The supplied token reads [%s], which is not the repository registered as [%s].',
                $metadata->name,
                $repository->name,
            ));
        }

        $repository->access_token = $token;
        $repository->save();

        $this->components->info(sprintf('Replaced the credentials for [%s].', $repository->name));
        $this->components->warn(
            'The repository state and metadata are unchanged. A working credential is not proof of cloning, '
                .'pushing or merging permissions; comprehensive re-verification is a later milestone.'
        );

        return self::SUCCESS;
    }

    /** Refuse the replacement, leaving the stored credential untouched. */
    private function preserve(string $message): int
    {
        $this->components->error($message);
        $this->components->warn('The existing credential was kept.');

        return self::FAILURE;
    }

    private function refuse(string $message): int
    {
        $this->components->error($message);

        return self::FAILURE;
    }
}
