<?php

namespace Tests\Feature\Configuration;

use App\Jobs\ExecuteFactoryRequest;
use App\Jobs\QualifyFactoryRequest;
use Illuminate\Support\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The timeout chain that spans the AI provider, the two queued jobs, the queue
 * backend and the qualification claim.
 *
 * Nothing in the application enforces the ordering at runtime — these are
 * configuration defaults — so it is asserted here instead, including for the
 * leasing backends an operator may switch to. "php artisan factory:doctor"
 * asserts the same chain against whatever an installation is actually
 * configured with.
 */
class TimeoutConfigurationTest extends TestCase
{
    public function test_the_default_timeouts_are_the_documented_values(): void
    {
        $this->assertSame(60, (int) config('factory.qualification.timeout'));
        $this->assertSame(120, (int) config('factory.qualification.job_timeout'));
        $this->assertSame(5400, (int) config('factory.execution.job_timeout'));
        $this->assertSame(5700, (int) config('queue.connections.database.retry_after'));
        $this->assertSame(7200, (int) config('factory.qualification.lease'));
    }

    /**
     * The execution job is the longest-running thing the Factory queues, and
     * the timeout that bounds it has to contain the whole of preparation.
     *
     * Source acquisition and provisioning run one after the other, so the
     * budget is their sum rather than the larger of the two: a single
     * subprocess timeout is not the preparation time budget.
     */
    public function test_the_execution_job_timeout_contains_the_whole_of_preparation(): void
    {
        $execution = (int) config('factory.execution.job_timeout');
        $git = (int) config('factory.git.timeout');
        $provision = (int) config('factory.devcontainer.provision_timeout');

        $this->assertGreaterThan($git + $provision, $execution);

        // Longer than every other job, and still shorter than a redelivery.
        $this->assertGreaterThan((int) config('factory.qualification.job_timeout'), $execution);
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), $execution);
    }

    public function test_execution_has_a_queue_of_its_own_and_one_attempt(): void
    {
        $this->assertSame('execution', (string) config('factory.execution.queue'));

        // Intake and qualification stay where they were.
        $this->assertSame('default', (string) config('factory.intake.queue'));
        $this->assertSame('default', (string) config('factory.qualification.queue'));

        // One attempt, and deliberately not configurable: preparation clones
        // repositories and builds containers.
        $this->assertSame(1, (new ExecuteFactoryRequest('01ARZ3NDEKTSV4RRFFQ69G5FAV'))->tries);
    }

    public function test_the_execution_job_reads_its_per_attempt_timeout_from_configuration(): void
    {
        config(['factory.execution.job_timeout' => 4321]);

        $this->assertSame(4321, (new ExecuteFactoryRequest('01ARZ3NDEKTSV4RRFFQ69G5FAV'))->timeout);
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

    /**
     * Provisioning a development environment is in a different league again:
     * it builds or pulls an image, installs the repository's features and runs
     * the repository's own preparation. It gets three timeouts of its own, and
     * none of them is the Doctor's, the registry's or Git's.
     */
    public function test_development_environments_get_timeouts_of_their_own(): void
    {
        $provision = (int) config('factory.devcontainer.provision_timeout');
        $command = (int) config('factory.devcontainer.command_timeout');
        $release = (int) config('factory.devcontainer.release_timeout');

        $this->assertSame(1800, $provision);
        $this->assertSame(900, $command);
        $this->assertSame(120, $release);

        // Independently configurable, and ordered by what each actually bounds:
        // a container build, a test suite, and stopping a container.
        $this->assertGreaterThan($command, $provision);
        $this->assertGreaterThan($release, $command);

        // Not the Doctor's, which bounds a version banner, and not Git's,
        // which bounds a clone.
        $this->assertGreaterThan((int) config('factory.doctor.timeout'), $provision);
        $this->assertGreaterThan((int) config('factory.git.timeout'), $provision);
        $this->assertNotSame((int) config('factory.doctor.timeout'), $release);
    }

    public function test_the_queue_cannot_redeliver_a_job_before_its_attempt_times_out(): void
    {
        $providerTimeout = (int) config('factory.qualification.timeout');
        $jobTimeout = (int) config('factory.qualification.job_timeout');
        $executionTimeout = (int) config('factory.execution.job_timeout');
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $lease = (int) config('factory.qualification.lease');

        $this->assertLessThan($jobTimeout, $providerTimeout);
        $this->assertLessThan($executionTimeout, $jobTimeout);
        $this->assertLessThan($retryAfter, $executionTimeout);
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

        // Against the longest job, not merely against qualification's.
        $this->assertGreaterThan((int) config('factory.execution.job_timeout'), $retryAfter);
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
            'execution job timeout' => ['factory', 'FACTORY_EXECUTION_JOB_TIMEOUT', 'execution.job_timeout'],
            'claim lease' => ['factory', 'FACTORY_QUALIFICATION_LEASE', 'qualification.lease'],
            'git timeout' => ['factory', 'FACTORY_GIT_TIMEOUT', 'git.timeout'],
            'environment provisioning' => ['factory', 'FACTORY_DEVCONTAINER_PROVISION_TIMEOUT', 'devcontainer.provision_timeout'],
            'development commands' => ['factory', 'FACTORY_DEVCONTAINER_COMMAND_TIMEOUT', 'devcontainer.command_timeout'],
            'environment release' => ['factory', 'FACTORY_DEVCONTAINER_RELEASE_TIMEOUT', 'devcontainer.release_timeout'],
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
