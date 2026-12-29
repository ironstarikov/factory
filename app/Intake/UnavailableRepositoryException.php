<?php

namespace App\Intake;

use RuntimeException;

/**
 * A new submission named a repository the Factory will not work on.
 *
 * This is an administrative rejection, decided entirely from persisted
 * registry information: the repository is not registered, has been disabled,
 * has never passed verification, or has no stored credential. Nothing was
 * recorded and no qualification was scheduled, and no retry can change the
 * outcome — a sysadmin registers, verifies or re-enables the repository, and
 * the caller submits again.
 *
 * It carries a stable machine-readable reason alongside its sentence, because
 * the caller that chose the repository ID is the one that has to act on it.
 * Neither says anything about credentials, configuration or why verification
 * went the way it did: an intake caller is told which of its own inputs the
 * Factory will not accept, and nothing about the installation.
 */
class UnavailableRepositoryException extends RuntimeException
{
    public const NOT_REGISTERED = 'repository_not_registered';

    public const DISABLED = 'repository_disabled';

    public const NOT_VERIFIED = 'repository_not_verified';

    public const NO_CREDENTIALS = 'repository_has_no_credentials';

    public const UNUSABLE_DEFAULT_BRANCH = 'repository_default_branch_unusable';

    private function __construct(
        public readonly string $reason,
        public readonly string $field,
        string $message,
    ) {
        parent::__construct($message);
    }

    /** @return array<string, array<int, string>> */
    public function errors(): array
    {
        return [$this->field => [$this->getMessage()]];
    }

    public static function notRegistered(string $repositoryId): self
    {
        return new self(self::NOT_REGISTERED, 'repository_id', sprintf(
            'No repository is registered with the ID [%s]. Submit the ID of a registered repository; '
                .'a sysadmin registers one with "php artisan repository:add".',
            $repositoryId,
        ));
    }

    public static function disabled(string $repositoryId): self
    {
        return new self(self::DISABLED, 'repository_id', sprintf(
            'Repository [%s] is registered but disabled, so no new work is admitted against it.',
            $repositoryId,
        ));
    }

    public static function notVerified(string $repositoryId): self
    {
        return new self(self::NOT_VERIFIED, 'repository_id', sprintf(
            'Repository [%s] has not completed repository verification, so no new work is admitted against it.',
            $repositoryId,
        ));
    }

    public static function withoutCredentials(string $repositoryId): self
    {
        return new self(self::NO_CREDENTIALS, 'repository_id', sprintf(
            'Repository [%s] has no stored credential, so the Factory cannot reach it.',
            $repositoryId,
        ));
    }

    /**
     * The registered default branch is not a reference this Factory accepts.
     *
     * Reported against `ref` rather than the repository, because supplying a
     * valid explicit reference is what lets this caller proceed; repairing the
     * registration is a sysadmin's job.
     */
    public static function unusableDefaultBranch(string $repositoryId): self
    {
        return new self(self::UNUSABLE_DEFAULT_BRANCH, 'ref', sprintf(
            'Repository [%s] has no usable registered default branch, so a reference must be supplied explicitly.',
            $repositoryId,
        ));
    }
}
