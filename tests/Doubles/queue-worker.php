<?php

/*
 * A real queue worker, in a process of its own, for QueueWorkerProcessTest.
 *
 * It is "php artisan queue:work --queue=execution --stop-when-empty" with the
 * Workspace Manager and the strategy replaced by ones that touch nothing. They
 * report where they are in files and wait there for the test. Everything it
 * needs arrives in one environment variable, and it refuses to start against
 * anything but the temporary database of the test that started it.
 */

use App\Enums\StrategyOutcome;
use App\Execution\StrategyExecution;
use App\Execution\StrategyResolver;
use App\Execution\StrategyResult;
use App\Workspaces\WorkspaceManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Doubles\RecordingWorkspaceManager;
use Tests\Doubles\ScriptedStrategy;

require __DIR__.'/../../vendor/autoload.php';

$given = json_decode((string) getenv('FACTORY_TEST_WORKER'), true, flags: JSON_THROW_ON_ERROR);
$directory = $given['directory'];

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config()->set($given['config']);
DB::purge();

if (DB::connection()->getDatabaseName() !== $directory.'/queue.sqlite') {
    fwrite(STDERR, 'Refusing to work any database but the test\'s own.');
    exit(3);
}

$reach = function (string $point) use ($directory, $given): void {
    file_put_contents($directory.'/reached', $point.' '.getmypid()."\n", FILE_APPEND | LOCK_EX);

    // A worker nobody releases is one whose test has gone away.
    for ($waited = 0; $given['waitAt'] === $point && ! file_exists($directory.'/release') && $waited < 3000; $waited++) {
        usleep(10_000);
    }
};

$workspaces = new RecordingWorkspaceManager;
$workspaces->afterCheckout = fn () => $reach('checkout');
$app->instance(WorkspaceManager::class, $workspaces);

$app->instance(ScriptedStrategy::class, new ScriptedStrategy(
    function ($request, $workspace, StrategyExecution $execution) use ($reach): StrategyResult {
        $reach('strategy');

        return new StrategyResult(StrategyOutcome::Completed, 'Done.', 'objective_satisfied', ['Checked.']);
    },
));
$app->bind(StrategyResolver::class, fn ($app) => new StrategyResolver($app, ['FixBug' => ScriptedStrategy::class]));

// Workers that are meant to compete start together.
file_put_contents($directory.'/ready-'.getmypid(), '');
for ($waited = 0; ! file_exists($directory.'/start') && $waited < 1000; $waited++) {
    usleep(10_000);
}

exit(Artisan::call('queue:work', [
    '--queue' => 'execution', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--memory' => 0,
]));
