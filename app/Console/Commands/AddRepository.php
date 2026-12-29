<?php

namespace App\Console\Commands;

use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\GitHub\RepositoryMetadata;
use App\Models\Repository;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Register a GitHub repository the Factory may work on.
 *
 * Registration is an administrative act, performed at a terminal by a person
 * who holds a credential. That shapes the whole command: the token is typed,
 * never passed as an argument where a shell history or a process list would
 * keep it, and the record is written only once GitHub itself has confirmed,
 * with that very token, which repository it belongs to.
 *
 * A registered repository is always disabled. What registration establishes is
 * that a credential can read the repository's metadata — nothing about
 * cloning, pushing or merging, which repository verification establishes
 * before anything is enabled.
 */
class AddRepository extends Command
{
    protected $signature = 'factory:repository:add {repository : The GitHub repository, as "owner/repository"}';

    protected $description = 'Register a GitHub repository and its credentials with the Factory';

    public function handle(GitHub $github): int
    {
        $name = (string) $this->argument('repository');

        // Checked before the administrator is asked for a token: a name that
        // can never be right should not cost a credential to find out.
        if (! GitHub::isRepositoryName($name)) {
            return $this->refuse(GitHubException::invalidRepositoryName()->getMessage());
        }

        $token = (string) $this->secret(sprintf('GitHub personal access token for [%s]', $name));

        try {
            $metadata = $github->repository($name, $token);
        } catch (GitHubException $e) {
            return $this->refuse($e->getMessage());
        }

        $existing = Repository::query()->where('github_id', $metadata->id)->first();

        if ($existing !== null) {
            return $this->reportExistingRegistration($existing, $metadata);
        }

        try {
            $repository = Repository::create([
                'github_id' => $metadata->id,
                'name' => $metadata->name,
                'clone_url' => $metadata->cloneUrl,
                'default_branch' => $metadata->defaultBranch,
                'access_token' => $token,
                'enabled' => false,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another administrator registered the same repository between the
            // lookup above and this insert. The database settled it; the
            // existing record, and its credential, stand.
            $existing = Repository::query()->where('github_id', $metadata->id)->first();

            return $existing === null
                ? $this->refuse(sprintf('Repository [%s] could not be registered.', $metadata->name))
                : $this->reportExistingRegistration($existing, $metadata);
        }

        $this->components->info(sprintf('Registered [%s].', $repository->name));
        $this->summarise($repository);
        $this->components->warn(
            'The repository is disabled. Registration proves only that the token can read repository metadata; '
                .'cloning, pushing and merging are established by repository verification, which is not yet implemented.'
        );

        return self::SUCCESS;
    }

    /**
     * Report a repository that is already registered, changing nothing.
     *
     * Re-running the command is a normal thing to do — after a restart, from a
     * provisioning script, or because an administrator is not sure. It must
     * therefore be inert: the internal ID, the credential, the enabled state
     * and the stored metadata are all left exactly as they are, including when
     * GitHub now reports something different. A rename is real news, and
     * telling an operator about it is useful; quietly rewriting a record they
     * did not ask to change is not.
     */
    private function reportExistingRegistration(Repository $existing, RepositoryMetadata $metadata): int
    {
        $this->components->info(sprintf('[%s] is already registered; nothing was changed.', $existing->name));

        $this->summarise($existing);

        $differences = array_filter([
            'name' => $existing->name === $metadata->name ? null : $metadata->name,
            'clone URL' => $existing->clone_url === $metadata->cloneUrl ? null : $metadata->cloneUrl,
            'default branch' => $existing->default_branch === $metadata->defaultBranch ? null : $metadata->defaultBranch,
        ]);

        if ($differences !== []) {
            $this->components->warn('GitHub now reports different metadata for this repository.');
            $this->components->bulletList(array_map(
                fn (string $field, string $value) => sprintf('%s is now [%s].', ucfirst($field), $value),
                array_keys($differences),
                $differences,
            ));
            $this->components->warn('The stored record was not changed. Repository metadata synchronisation is not implemented.');
        }

        $this->components->info('To replace its credentials, run: php artisan factory:repository:credentials '.$existing->id);

        return self::SUCCESS;
    }

    private function summarise(Repository $repository): void
    {
        $this->components->twoColumnDetail('Internal ID', $repository->id);
        $this->components->twoColumnDetail('GitHub ID', (string) $repository->github_id);
        $this->components->twoColumnDetail('Name', $repository->name);
        $this->components->twoColumnDetail('Default branch', $repository->default_branch);
        $this->components->twoColumnDetail('Credentials', $repository->hasCredentials() ? 'configured' : 'missing');
        $this->components->twoColumnDetail('State', $repository->enabled ? 'enabled' : 'disabled');
    }

    private function refuse(string $message): int
    {
        $this->components->error($message);

        return self::FAILURE;
    }
}
