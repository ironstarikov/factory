<?php

namespace Tests\Feature\Configuration;

use App\OpenCode\OpenCodeConfiguration;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the suite must never depend on: the keys of whoever is running it.
 */
class TestIsolationTest extends TestCase
{
    private const NAME = 'FACTORY_ENGINEERING_DEEPSEEK_API_KEY';

    public function test_a_credential_in_the_environment_does_not_reach_the_application_under_test(): void
    {
        putenv(self::NAME.'=ambient-canary');
        $_ENV[self::NAME] = $_SERVER[self::NAME] = 'ambient-canary';

        $this->refreshApplication();

        $this->assertSame(
            [self::NAME],
            app(OpenCodeConfiguration::class)->credentialsFor('factory-primary')->missing,
        );
    }

    public function test_an_unfaked_request_to_a_provider_is_refused(): void
    {
        $this->expectException(StrayRequestException::class);

        Http::post('https://api.deepseek.com/chat/completions');
    }
}
