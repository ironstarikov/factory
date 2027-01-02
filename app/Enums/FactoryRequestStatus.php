<?php

namespace App\Enums;

/**
 * The lifecycle of one factory request.
 *
 * Three steps own it in turn: qualification up to {@see self::Qualified},
 * workspace preparation up to {@see self::Prepared}, and the request's strategy
 * from {@see self::Executing} onwards. The normal path is:
 *
 *   received → qualifying → qualified → preparing → prepared → executing → completed
 *
 * Prepared means the request has a development environment: its source was
 * acquired at an exact commit, its environment was provisioned from the
 * repository's own Dev Container definition, and that environment passed
 * readiness verification. It says nothing about the engineering objective the
 * request asked for — no strategy has run.
 *
 * {@see self::Denied}, {@see self::Unsuccessful} and {@see self::Interrupted}
 * each belong to one step. {@see self::Failed} is the operational answer of all
 * three, and the record beside it says whose: `qualification_result`,
 * `execution_failure` for preparation, or `strategy_result`.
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

    /** The request's strategy was claimed. Found with no process behind it, its outcome is unknown. */
    case Executing = 'executing';

    /** The strategy established that the objective was satisfied. */
    case Completed = 'completed';

    /** The strategy concluded without satisfying the objective. */
    case Unsuccessful = 'unsuccessful';

    /** The strategy reported that it was interrupted, or that its effects are uncertain. */
    case Interrupted = 'interrupted';

    /** Semantically denied: the Factory does not support this request. */
    case Denied = 'denied';

    /** Operational failure — an AI provider error, workspace preparation or strategy execution; not evidence of denial. */
    case Failed = 'failed';
}
