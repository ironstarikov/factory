<?php

namespace App\Execution;

use App\Enums\QualificationStrategy;
use App\Models\FactoryRequest;
use RuntimeException;

/**
 * A strategy execution that did not begin.
 *
 * Whatever the reason, no strategy code ran on behalf of this attempt and the
 * request was left exactly as it was found.
 */
class StrategyExecutionRefused extends RuntimeException
{
    public const NOT_ELIGIBLE = 'not_eligible';

    public const UNRECOGNISED_STRATEGY = 'unrecognised_strategy';

    public const STRATEGY_NOT_IMPLEMENTED = 'strategy_not_implemented';

    /** The administrator has switched it off. */
    public const STRATEGY_DISABLED = 'strategy_disabled';

    public const NOT_CLAIMED = 'not_claimed';

    public const INVALID_IDENTITY = 'invalid_identity';

    public const INVALID_CONSTRAINTS = 'invalid_constraints';

    public const REPOSITORY_UNAVAILABLE = 'repository_unavailable';

    public const WORKSPACE_NOT_FREE = 'workspace_not_free';

    public const INCOMPATIBLE_TIMEOUTS = 'incompatible_timeouts';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function notEligible(FactoryRequest $request): self
    {
        return new self(self::NOT_ELIGIBLE, sprintf(
            'Factory request [%s] is [%s], and is not accepted work with a prepared workspace awaiting its strategy.',
            $request->id,
            $request->status->value,
        ));
    }

    public static function unrecognised(?string $identifier): self
    {
        return new self(self::UNRECOGNISED_STRATEGY, sprintf(
            '[%s] is not a strategy the Factory recognises.',
            $identifier ?? 'null',
        ));
    }

    public static function notImplemented(QualificationStrategy $strategy): self
    {
        return new self(self::STRATEGY_NOT_IMPLEMENTED, sprintf(
            'The Factory recognises strategy [%s] and has no implementation that can execute it.',
            $strategy->value,
        ));
    }

    public static function disabled(QualificationStrategy $strategy): self
    {
        return new self(self::STRATEGY_DISABLED, sprintf(
            'Strategy [%s] is implemented, and the administrator has not enabled it.', $strategy->value,
        ));
    }

    public static function invalidIdentity(): self
    {
        return new self(self::INVALID_IDENTITY, 'A strategy execution is identified by a ULID, and was given something else.');
    }

    public static function invalidConstraints(string $because): self
    {
        return new self(self::INVALID_CONSTRAINTS, sprintf(
            'The configured strategy execution constraints are not usable: %s.', $because,
        ));
    }

    public static function incompatibleTimeouts(string $because): self
    {
        return new self(self::INCOMPATIBLE_TIMEOUTS, sprintf(
            'No strategy is executed from the queue under the configured timeouts. %s.', $because,
        ));
    }

    public static function repositoryUnavailable(FactoryRequest $request): self
    {
        return new self(self::REPOSITORY_UNAVAILABLE, sprintf(
            'The repository of factory request [%s] is not currently available for work.', $request->id,
        ));
    }

    public static function workspaceNotFree(FactoryRequest $request, string $because): self
    {
        return new self(self::WORKSPACE_NOT_FREE, sprintf(
            'The workspace of factory request [%s] cannot be given to a strategy: %s.', $request->id, rtrim($because, '. '),
        ));
    }

    public static function notClaimed(FactoryRequest $request): self
    {
        return new self(self::NOT_CLAIMED, sprintf(
            'Factory request [%s] was claimed, or moved, by something else before this attempt could claim it.',
            $request->id,
        ));
    }
}
