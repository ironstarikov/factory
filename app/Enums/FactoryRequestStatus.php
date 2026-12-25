<?php

namespace App\Enums;

/**
 * Lifecycle statuses owned by Step 0 (Request Qualification).
 *
 * Execution owns every status that follows Qualified; those are intentionally
 * not defined here yet.
 */
enum FactoryRequestStatus: string
{
    /** Durably recorded, not yet interpreted. */
    case Received = 'received';

    /** Semantic qualification is in progress. */
    case Qualifying = 'qualifying';

    /** A supported strategy was selected and the minimum input is present. */
    case Qualified = 'qualified';

    /** Semantically denied: the Factory does not support this request. */
    case Denied = 'denied';

    /** Processing failure (e.g. AI provider error); not evidence of denial. */
    case Failed = 'failed';
}
