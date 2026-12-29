<?php

namespace Tests\Feature\Configuration;

use App\Jobs\QualifyFactoryRequest;
use Illuminate\Support\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The timeout chain that spans the AI provider, the job, the queue backend and
 * the qualification claim.
 *
 * Nothing in the application enforces the ordering at runtime — these are
 * configuration defaults — so it is asserted here instead, including for the
 * leasing backends an operator may switch to.
 */
class TimeoutConfigurationTest extends TestCase
{
    public function test_the_default_timeouts_are_the_documented_values(): void
    {
        $this->assertSame(60, (int) config('factory.qualification.timeout'));
        $this->assertSame(120, (int) config('factory.qualification.job_timeout'));
        $this->assertSame(150, (int) config('queue.connections.database.retry_after'));
        $this->assertSame(900, (int) config('factory.qualification.lease'));
    }

    /**
     * The Git timeout is not part of the chain above — it bounds a subprocess,
     * not a queued attempt — but it must be far larger than the two timeouts
     * that bound a version banner and a metadata request, because it has to
     * bound a full clone of a repository the Factory does not choose the size
     * of.
     */
    public function test_git_operations_get_a_timeout_of_their_own(): void
    {
        $git = (int) config('factory.git.timeout');

        $this->assertSame(600, $git);
        $this->assertGreaterThan((int) config('factory.doctor.timeout'), $git);
        $this->assertGreaterThan((int) config('factory.repositories.timeout'), $git);
    }

    public function test_the_queue_cannot_redeliver_a_job_before_its_attempt_times_out(): void
    {
        $providerTimeout = (int) config('factory.qualification.timeout');
        $jobTimeout = (int) config('factory.qualification.job_timeout');
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $lease = (int) config('factory.qualification.lease');

        $this->assertLessThan($jobTimeout, $providerTimeout);
        $this->assertLessThan($retryAfter, $jobTimeout);
        $this->assertLessThan($lease, $retryAfter);
    }

    /**
     * Every backend that leases reserved work must satisfy the same ordering,
     * because switching the queue connection must not reintroduce the early
     * redelivery the default avoids.
     */
    #[DataProvider('leasingConnections')]
    public function test_a_leasing_backend_waits_longer_than_an_attempt_can_run(string $connection): void
    {
        $retryAfter = (int) config("queue.connections.{$connection}.retry_after");

        $this->assertGreaterThan((int) config('factory.qualification.job_timeout'), $retryAfter);
        $this->assertLessThan((int) config('factory.qualification.lease'), $retryAfter);
    }

    public static function leasingConnections(): array
    {
        return [
            'database' => ['database'],
            'redis' => ['redis'],
            'beanstalkd' => ['beanstalkd'],
        ];
    }

    public function test_the_job_reads_its_per_attempt_timeout_from_configuration(): void
    {
        config(['factory.qualification.job_timeout' => 181]);

        $this->assertSame(181, (new QualifyFactoryRequest('01ARZ3NDEKTSV4RRFFQ69G5FAV'))->timeout);
    }

    #[DataProvider('environmentOverrides')]
    public function test_every_timeout_can_be_overridden_from_the_environment(
        string $file,
        string $variable,
        string $key,
    ): void {
        $this->assertSame(222, $this->configuredWith($file, $variable, '222', $key));
    }

    public static function environmentOverrides(): array
    {
        return [
            'provider timeout' => ['factory', 'FACTORY_QUALIFICATION_TIMEOUT', 'qualification.timeout'],
            'job timeout' => ['factory', 'FACTORY_QUALIFICATION_JOB_TIMEOUT', 'qualification.job_timeout'],
            'claim lease' => ['factory', 'FACTORY_QUALIFICATION_LEASE', 'qualification.lease'],
            'git timeout' => ['factory', 'FACTORY_GIT_TIMEOUT', 'git.timeout'],
            'database retry-after' => ['queue', 'DB_QUEUE_RETRY_AFTER', 'connections.database.retry_after'],
            'redis retry-after' => ['queue', 'REDIS_QUEUE_RETRY_AFTER', 'connections.redis.retry_after'],
            'beanstalkd retry-after' => ['queue', 'BEANSTALKD_QUEUE_RETRY_AFTER', 'connections.beanstalkd.retry_after'],
        ];
    }

    /**
     * Re-evaluate one configuration file with a single environment variable
     * set, which is the only way to observe an env() default being overridden
     * after the framework has already booted.
     */
    private function configuredWith(string $file, string $variable, string $value, string $key): int
    {
        $repository = Env::getRepository();
        $original = $repository->get($variable);

        try {
            $repository->set($variable, $value);

            return (int) data_get(require base_path("config/{$file}.php"), $key);
        } finally {
            $original === null
                ? $repository->clear($variable)
                : $repository->set($variable, $original);
        }
    }
}
