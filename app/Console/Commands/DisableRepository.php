<?php

namespace App\Console\Commands;

use App\Models\Repository;
use Illuminate\Console\Command;

/**
 * Withdraw a repository from Factory work.
 *
 * The counterpart of enabling, and deliberately the smallest operation in the
 * registry: it sets one flag. The repository keeps its identity, its
 * credential and the record of its last successful verification, because
 * disabling is an availability decision and not a deregistration — an
 * administrator who disables a repository for an afternoon should not have to
 * re-onboard it afterwards.
 *
 * It is purely local, and it stops nothing that is already running. Workspaces
 * stay as they are, containers stay up, and work in flight is not cancelled:
 * enforcing availability when work is admitted belongs to the request pipeline,
 * which is the only place that has a request to refuse.
 *
 * Disabling an already-disabled repository is a success. An administrator
 * reaching for this command wants the repository disabled, and whether it
 * already was is not their problem.
 */
class DisableRepository extends Command
{
    protected $signature = 'factory:repository:disable {repository : The internal repository identifier}';

    protected $description = 'Disable a registered repository, keeping its identity, credential and verification';

    public function handle(): int
    {
        $id = (string) $this->argument('repository');

        $repository = Repository::query()->whereKey($id)->first();

        if ($repository === null) {
            $this->components->error(sprintf(
                'No repository is registered with the internal identifier [%s]. Run "php artisan factory:repository:list" to see the registry.',
                $id,
            ));

            return self::FAILURE;
        }

        $alreadyDisabled = ! $repository->enabled;

        // Applied even when the flag is already false. Disabling is an
        // administrative decision, and it has to invalidate a verification
        // that is at that moment preparing to enable this repository —
        // which it does by moving the registration revision, whether or not
        // any column changes.
        if (! $repository->applyAdministrativeChange(['enabled' => false])) {
            $this->components->error(
                'The registration changed while it was being disabled, so nothing was written. Check the registry '
                    .'with "php artisan factory:repository:list" and run the command again.'
            );

            return self::FAILURE;
        }

        $this->components->info($alreadyDisabled
            ? sprintf('[%s] was already disabled; nothing changed.', $repository->name)
            : sprintf('Disabled [%s].', $repository->name));

        $this->components->twoColumnDetail('Repository', $repository->name);
        $this->components->twoColumnDetail('Credentials', $repository->hasCredentials() ? 'kept' : 'none stored');
        $this->components->twoColumnDetail(
            'Last verified',
            $repository->verified_at?->toDateTimeString() ?? 'never',
        );

        if ($repository->verified_commit !== null) {
            $this->components->twoColumnDetail('Verified commit', $repository->verified_commit);
        }

        $this->components->warn(
            'Any verification that was running when this command ran will refuse to record its result or enable this '
                .'repository: the administrative decision made here is the most recent one, and it stands.'
        );

        $this->components->warn(
            'Nothing was revoked, deleted or stopped. The credential is kept, the verification record is kept, and '
                .'any workspace or container that exists is still there. Re-enable it with '
                .'"php artisan factory:repository:verify '.$repository->id.' --enable", which verifies it again first.'
        );

        return self::SUCCESS;
    }
}
