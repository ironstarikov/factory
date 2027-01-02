<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * Boot an application that holds no real engineering credential and cannot
     * reach a provider.
     *
     * The application reads the developer's own ".env", so a key configured for
     * real work is otherwise present in every test: it turns "no credential"
     * into a credential, and stands in for the synthetic one a fixture provides.
     * A test that wants a credential supplies its own after this.
     *
     * The same goes for what qualifies, which real providers may be paid, whether
     * features are implemented and published, and for the timeouts
     * without which no strategy is executed from the queue.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $name) {
            if (str_starts_with((string) $name, 'FACTORY_ENGINEERING_')) {
                putenv((string) $name);
                unset($_ENV[$name], $_SERVER[$name]);
            }
        }

        config()->set([
            'factory.opencode.invocation.authorised_providers' => [],
            'factory.strategy.implement_feature.mode' => 'disabled',
            'factory.strategy.implement_feature.maximum_corrections' => 1,
            'factory.execution.job_timeout' => 19800,
            'queue.connections.database.retry_after' => 20400,
            'factory.qualification.lease' => 21600,
        ]);

        if (! $this->callsRealProviders()) {
            config()->set(['factory.qualification.provider' => 'openai', 'factory.qualification.model' => null]);
            Http::preventStrayRequests();
        }
    }

    /** Whether this is a live evaluation, which an operator has to enable explicitly. */
    protected function callsRealProviders(): bool
    {
        return false;
    }
}
