<?php

namespace App\Enums;

/**
 * The lifecycle of one factory request.
 *
 * Qualification owns everything up to and including {@see self::Qualified};
 * execution owns the two states after it. The normal path is:
 *
 *   received → qualifying → qualified → preparing → prepared
 *
 * {@see self::Denied} and {@see self::Failed} are the two ways out of it.
 * Denied is a semantic answer about the request; Failed is an operational
 * answer about the Factory, and now covers both a qualification that could not
 * reach a decision and a workspace preparation that could not complete.
 *
 * Nothing beyond {@see self::Prepared} exists yet. Prepared means the request
 * has a development environment: its source was acquired at an exact commit,
 * its environment was provisioned from the repository's own Dev Container
 * definition, and that environment passed readiness verification. It says
 * nothing whatsoever about the engineering objective the request asked for —
 * no strategy has run, no file has changed and no command has been executed on
 * the request's behalf. Strategy-specific execution statuses belong to the
 * milestone that introduces strategies.
 */
enum FactoryRequestStatus: string
{
    /** Durably recorded, not yet interpreted. */
    case Received = 'received';

    /** Semantic qualification is in progress. */
    case Qualifying = 'qualifying';

    /** A supported strategy was selected and the minimum input is present. */
    case Qualified = 'qualified';

    /** The Factory has claimed the qualified request and is acquiring its development environment. */
    case Preparing = 'preparing';

    /** Source acquisition, environment provisioning and readiness verification all completed. */
    case Prepared = 'prepared';

    /** Semantically denied: the Factory does not support this request. */
    case Denied = 'denied';

    /** Operational failure — an AI provider error, or workspace preparation; not evidence of denial. */
    case Failed = 'failed';
}
