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

        if (! $this->callsRealProviders()) {
            Http::preventStrayRequests();
        }
    }

    /** Whether this is a live evaluation, which an operator has to enable explicitly. */
    protected function callsRealProviders(): bool
    {
        return false;
    }
}
