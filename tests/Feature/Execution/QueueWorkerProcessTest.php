<?php

namespace Tests\Feature\Execution;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Jobs\ExecuteFactoryRequest;
use App\Models\FactoryRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Queue workers in processes of their own: killed, timed out and competing.
 *
 * What is real is the worker, its alarm and signals, the queue and the
 * database, which is a file so that processes can share it. The workspace and
 * the strategy are not: see tests/Doubles/queue-worker.php. That engineering
 * work survives its worker is therefore not shown here.
 */
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
class QueueWorkerProcessTest extends TestCase
{
    private string $directory;

    /** @var array<int, Process> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $path = sys_get_temp_dir().'/factory-workers-'.bin2hex(random_bytes(6));
        mkdir($path.'/workspaces', 0o700, true);
        $this->directory = realpath($path);
        touch($this->directory.'/queue.sqlite');

        config()->set($this->settings());
        DB::purge();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful()->run();
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $worker->stop(0);
        }

        DB::purge();
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[DataProvider('pointsToDieAt')]
    public function test_a_killed_worker_leaves_its_state_and_the_redelivery_only_fails_the_job(
        string $point,
        FactoryRequestStatus $status,
    ): void {
        $request = $this->dispatched();
        $worker = $this->worker($point);
        $this->waitFor(fn (): bool => $this->reached($point) === 1, $worker);

        $worker->signal(SIGKILL);
        $this->waitUntilKilled($worker);
        $left = $request->fresh()->getAttributes();

        $this->assertSame($status->value, $left['status']);
        $this->assertSame(1, DB::table('jobs')->count(), 'The killed worker\'s reservation is still there.');

        $this->redeliver();

        $this->assertSame($left, $request->fresh()->getAttributes());
        $this->assertSame(1, $this->reached($point));
        $this->assertFailedWith(MaxAttemptsExceededException::class);
    }

    public static function pointsToDieAt(): array
    {
        return [
            'while preparing' => ['checkout', FactoryRequestStatus::Preparing],
            'while executing' => ['strategy', FactoryRequestStatus::Executing],
        ];
    }

    #[DataProvider('pointsToDieAt')]
    public function test_a_redelivery_does_not_disturb_the_worker_that_is_still_running(string $point, FactoryRequestStatus $status): void
    {
        $request = $this->dispatched();
        $worker = $this->worker($point);
        $this->waitFor(fn (): bool => $this->reached($point) === 1, $worker);
        $during = $request->fresh()->getAttributes();

        $this->redeliver();

        $this->assertSame($status->value, $during['status']);
        $this->assertSame($during, $request->fresh()->getAttributes());
        $this->assertFailedWith(MaxAttemptsExceededException::class);

        touch($this->directory.'/release');
        $worker->wait();

        $this->assertSame(FactoryRequestStatus::Completed, $request->fresh()->status);
        $this->assertSame(1, $this->reached('strategy'));
    }

    public function test_the_workers_own_alarm_ends_it_and_keeps_the_request_executing(): void
    {
        $request = $this->dispatched();
        $worker = $this->worker('strategy');

        $this->waitUntilKilled($worker);

        $this->assertSame(1, $this->reached('strategy'));
        $request = $request->fresh();
        $this->assertSame(FactoryRequestStatus::Executing, $request->status);
        $this->assertNull($request->strategy_result);
        $this->assertNull($request->execution_failure);
        $this->assertFailedWith(TimeoutExceededException::class);
    }

    public function test_an_alarm_during_preparation_records_the_timeout(): void
    {
        $request = $this->dispatched();

        $this->waitUntilKilled($this->worker('checkout'));

        $this->assertSame(FactoryRequestStatus::Failed, $request->fresh()->status);
        $this->assertSame(0, $this->reached('strategy'));
        $this->assertFailedWith(TimeoutExceededException::class);
    }

    public function test_competing_workers_execute_a_request_once(): void
    {
        $request = $this->dispatched(messages: 4);

        $workers = [$this->worker(start: false), $this->worker(start: false)];
        $this->waitFor(fn (): bool => count(glob($this->directory.'/ready-*')) === 2, ...$workers);
        touch($this->directory.'/start');

        foreach ($workers as $worker) {
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
        }

        $this->assertSame(FactoryRequestStatus::Completed, $request->fresh()->status);
        $this->assertSame(1, $this->reached('checkout'));
        $this->assertSame(1, $this->reached('strategy'));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Every ceiling as short as it goes, which makes the shortest safe job timeout eight seconds.
     *
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return [
            'app.key' => config('app.key'),
            'logging.default' => 'null',
            'cache.default' => 'array',
            'queue.default' => 'database',
            'queue.connections.database.retry_after' => 9,
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => $this->directory.'/queue.sqlite',
            'database.connections.sqlite.busy_timeout' => 10000,
            'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
            'factory.workspace.root' => $this->directory.'/workspaces',
            'factory.git.timeout' => 0,
            'factory.devcontainer.provision_timeout' => 0,
            'factory.execution.margin' => 0,
            'factory.execution.job_timeout' => 8,
            'factory.strategy.limits.maximum_duration' => 1,
            'factory.opencode.download_timeout' => 1,
            'factory.opencode.install_timeout' => 1,
            'factory.opencode.execution.interruption.deadline' => 1,
            'factory.opencode.execution.interruption.cleanup_deadline' => 1,
            'factory.opencode.reconciliation.deadline' => 1,
            'factory.opencode.server.shutdown_timeout' => 1,
            'factory.opencode.publishing.timeout' => 1,
            'factory.opencode.collection.final_drain' => 0,
        ];
    }

    private function dispatched(int $messages = 1): FactoryRequest
    {
        $request = Model::unguarded(fn () => FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => ['accepted' => true, 'strategy' => QualificationStrategy::FixBug->value, 'reason' => 'One objective.'],
        ]));

        for ($message = 0; $message < $messages; $message++) {
            ExecuteFactoryRequest::dispatch($request->id)->onQueue('execution');
        }

        return $request;
    }

    private function worker(?string $waitAt = null, bool $start = true): Process
    {
        if ($start) {
            touch($this->directory.'/start');
        }

        $worker = new Process([PHP_BINARY, base_path('tests/Doubles/queue-worker.php')], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_URL' => '',
            'DB_DATABASE' => $this->directory.'/queue.sqlite',
            'FACTORY_TEST_WORKER' => json_encode([
                'directory' => $this->directory, 'waitAt' => $waitAt, 'config' => $this->settings(),
            ]),
        ], timeout: 40);
        $worker->start();

        return $this->workers[] = $worker;
    }

    /** Let the reservation expire now rather than in a while, and have another worker take the message. */
    private function redeliver(): void
    {
        DB::table('jobs')->update(['reserved_at' => now()->subHour()->getTimestamp()]);

        $worker = $this->worker();
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
    }

    /** Wait without Process::wait(), which reports a signal it did not send as an error. */
    private function waitUntilKilled(Process $worker): void
    {
        $this->waitFor(fn (): bool => ! $worker->isRunning());

        $this->assertSame(SIGKILL, $worker->getTermSignal(), $worker->getErrorOutput());
    }

    private function reached(string $point): int
    {
        $reached = is_file($this->directory.'/reached') ? (string) file_get_contents($this->directory.'/reached') : '';

        return substr_count($reached, $point.' ');
    }

    private function waitFor(callable $condition, Process ...$workers): void
    {
        $until = microtime(true) + 20;

        while (! $condition()) {
            foreach ($workers as $worker) {
                $this->assertTrue($worker->isRunning(), 'A worker ended early: '.$worker->getOutput().$worker->getErrorOutput());
            }

            $this->assertLessThan($until, microtime(true), 'A worker never got where it was expected.');
            usleep(10_000);
        }
    }

    private function assertFailedWith(string $exception): void
    {
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringStartsWith($exception, (string) DB::table('failed_jobs')->value('exception'));
    }
}
