<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Intake
    |--------------------------------------------------------------------------
    |
    | The HTTP intake endpoint accepts remote work for the Factory, so it is
    | never unauthenticated. Requests must present the shared secret below as
    | a bearer token. When no secret is configured the endpoint refuses every
    | request rather than falling open.
    |
    */

    'intake' => [
        'token' => env('FACTORY_INTAKE_TOKEN'),

        // Queue that the queue-based intake entry point is dispatched onto.
        'queue' => env('FACTORY_INTAKE_QUEUE', 'default'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Qualification
    |--------------------------------------------------------------------------
    |
    | Qualification classifies a recorded request against the supported
    | strategy catalogue using the Laravel AI SDK. The provider named here must
    | exist in "ai.providers" and must have an API key configured; without one
    | the job fails the request immediately rather than retrying against a
    | provider that can never answer.
    |
    | Leaving the model empty uses the cheapest text model the provider
    | offers, which is what this three-field classification needs.
    |
    */

    'qualification' => [
        'provider' => env('FACTORY_QUALIFICATION_PROVIDER', 'openai'),

        'model' => env('FACTORY_QUALIFICATION_MODEL'),

        // Queue that the qualification job is dispatched onto.
        'queue' => env('FACTORY_QUALIFICATION_QUEUE', 'default'),

        // How long to wait for the provider to answer, in seconds.
        'timeout' => env('FACTORY_QUALIFICATION_TIMEOUT', 60),

        // Per-attempt limit for the whole job; must exceed the timeout above.
        'job_timeout' => env('FACTORY_QUALIFICATION_JOB_TIMEOUT', 120),

        // Bounded retries for technical failures. A denial never retries.
        'tries' => env('FACTORY_QUALIFICATION_TRIES', 3),

        // Seconds to wait before each subsequent attempt.
        'backoff' => [10, 30],

        // How long a claim on a request stays valid. A worker that dies mid
        // qualification leaves the request in "qualifying"; once the claim is
        // this old, a new attempt may reclaim it, so an interrupted
        // qualification is recoverable by re-dispatching the job.
        'lease' => env('FACTORY_QUALIFICATION_LEASE', 900),
    ],

];
