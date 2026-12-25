<?php

namespace App\Intake;

use App\Models\FactoryRequest;

/** The outcome of a durable intake attempt. */
class IntakeResult
{
    public function __construct(
        public readonly FactoryRequest $request,
        /** False when an identified submission was already recorded. */
        public readonly bool $created,
    ) {}
}
