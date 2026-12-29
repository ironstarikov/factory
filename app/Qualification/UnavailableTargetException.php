<?php

namespace App\Qualification;

use App\Models\FactoryRequest;
use RuntimeException;

/**
 * A claimed request cannot be qualified, because its target is unavailable.
 *
 * Qualification rechecks the target before it spends anything on an AI call:
 * admission happened when the request was recorded, and a repository can be
 * disabled in the meantime. This is an operational failure, never a semantic
 * denial — the Factory has said nothing about whether the request is supported,
 * only that it will not work on this repository right now.
 *
 * It is permanent for this attempt. A repository is re-enabled by a sysadmin,
 * not by a retry, and the request is resumed by the documented manual reset
 * once it has been.
 *
 * Its messages are written here and name nothing but an internal ID, which is
 * why {@see FactoryRequest::safeFailureMessage()} keeps them: they
 * are served to callers through the status endpoint, and quote no credential,
 * no configuration and no provider response.
 */
class UnavailableTargetException extends RuntimeException
{
    public static function untargeted(string $factoryRequestId): self
    {
        return new self(sprintf(
            'Factory request [%s] carries no repository target, so it cannot be qualified for execution. '
                .'It was recorded before repository targeting became mandatory; submit the work again '
                .'naming a registered repository.',
            $factoryRequestId,
        ));
    }

    public static function unavailableRepository(string $repositoryId): self
    {
        return new self(sprintf(
            'Repository [%s] is no longer available for Factory work, so qualification was not performed.',
            $repositoryId,
        ));
    }
}
