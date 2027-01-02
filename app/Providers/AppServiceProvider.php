<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->useTheQualificationKey();
    }

    /**
     * Give the qualification provider the key set for qualification, if there is one.
     *
     * The AI SDK reads a provider's key from "ai.providers" and nowhere else.
     * Qualification is the only thing here that uses the SDK. A provider that
     * is not defined stays undefined, and is reported as that.
     */
    private function useTheQualificationKey(): void
    {
        $key = config('factory.qualification.api_key');
        $provider = 'ai.providers.'.config('factory.qualification.provider');

        if (filled($key) && is_array(config($provider))) {
            config()->set($provider.'.key', $key);
        }
    }
}
