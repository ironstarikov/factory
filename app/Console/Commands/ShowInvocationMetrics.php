<?php

namespace App\Console\Commands;

use App\Models\EngineeringInvocation;
use App\OpenCode\EvidenceReconciliation;
use App\OpenCode\InvocationMetrics;
use App\OpenCode\Metric;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Show what one engineering invocation did, in numbers.
 *
 * Everything is derived, now, from what the invocation already left behind:
 * its record, its evidence and its event journal. No server is started,
 * nothing in a container is touched and no provider is contacted, so it
 * answers the same for an invocation whose workspace was released long ago.
 *
 * `--json` is the whole document and the only thing printed.
 */
class ShowInvocationMetrics extends Command
{
    protected $signature = 'factory:opencode:metrics
        {invocation : The engineering invocation identifier}
        {--json : Print every metric as one JSON document}';

    protected $description = 'Show the operational metrics of one engineering invocation';

    public function handle(EvidenceReconciliation $reconciliation): int
    {
        $id = strtolower((string) $this->argument('invocation'));
        $invocation = EngineeringInvocation::query()->find($id);

        if ($invocation === null) {
            // Not on standard output, which a caller may be parsing.
            $this->output->getErrorStyle()->error(sprintf('No engineering invocation [%s] exists.', $id));

            return self::FAILURE;
        }

        $metrics = InvocationMetrics::of($invocation, $reconciliation);

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode(
                $metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $this->show($metrics);

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $metrics */
    private function show(array $metrics): void
    {
        $evidence = $metrics['evidence'];

        $this->section('Invocation '.$metrics['invocation']['id'], [
            'State' => $metrics['invocation']['state'].($metrics['invocation']['final'] ? '' : ' (not final)'),
        ] + array_map(
            fn (mixed $outcome): string => is_bool($outcome) ? ($outcome ? 'yes' : 'no') : $outcome ?? 'none',
            $metrics['invocation']['outcomes'],
        ) + [
            'Evidence' => sprintf(
                '%s, %s%s', $evidence['basis'], $evidence['reconciliation'] ?? 'never reconciled',
                $evidence['reasons'] === [] ? '' : ' ('.implode(', ', $evidence['reasons']).')',
            ),
            'Event collection' => $evidence['event_collection'] ?? 'none',
        ]);

        $this->section('Durations', $metrics['durations_ms'], ' ms');
        $this->section('Native requests', [
            'Requests' => $metrics['native_requests']['requests'],
            'Waited' => $metrics['native_requests']['waited_ms']->summary(' ms'),
        ]);
        $this->section('Sessions', [
            'Total' => $metrics['sessions']['total'],
            'Descendants' => $metrics['sessions']['descendants'],
            'Deepest nesting' => $metrics['sessions']['deepest_nesting'],
        ]);
        $this->section('All work', $this->work($metrics['work']) + [
            'Executions' => $metrics['executions'],
            'Permissions' => $metrics['interactions']['permissions'],
            'Blocking when observation ended' => $metrics['interactions']['blocking_when_observation_ended'],
            'Sessions told to stop' => $metrics['interruption']['sessions_told_to_stop'],
            'Input tokens outside any step' => $metrics['usage_outside_steps']['input'],
            'Output tokens outside any step' => $metrics['usage_outside_steps']['output'],
            'Usage accounting' => trim(sprintf(
                '%s (%s)', $metrics['usage_accounting']['state'], implode(', ', $metrics['usage_accounting']['because']),
            ), ' ()'),
        ]);

        foreach ($metrics['by_agent'] as $group) {
            $this->section('Agent '.($group['agent'] ?? 'not established'), $this->work($group));
        }

        foreach ($metrics['by_model'] as $group) {
            $this->section(sprintf(
                'Model %s/%s#%s', $group['provider'] ?? '?', $group['model'] ?? '?', $group['variant'] ?? 'none',
            ), $this->work($group));
        }

        foreach ($metrics['by_tool'] as $group) {
            $this->section('Tool '.($group['tool'] ?? 'not established'), [
                'Calls' => $group['calls'], 'Outcomes' => $group['outcomes'],
                'Cumulative time' => $group['cumulative_ms']->summary(' ms'),
            ]);
        }

        $this->newLine();
        $this->components->info(
            'Cumulative time adds up work that may have overlapped and is not time that passed. None of this says '
                .'whether the engineering objective was achieved. Use --json for every session, source and reason.'
        );
    }

    /**
     * @param  array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function work(array $work): array
    {
        $tokens = [];

        foreach ($work['tokens'] as $name => $metric) {
            $tokens[ucfirst(str_replace('_', ' ', $name)).' tokens'] = $metric;
        }

        return [
            'Model steps' => $work['model_steps'],
            'Step outcomes' => $work['step_outcomes'],
            'Retries scheduled' => $work['retries_scheduled'],
        ] + $tokens + [
            'Tool calls' => $work['tools']['calls'],
            'Tool outcomes' => $work['tools']['outcomes'],
            'Cumulative step time' => $work['cumulative_step_ms']->summary(' ms'),
        ];
    }

    /** @param  array<string, mixed>  $rows */
    private function section(string $title, array $rows, string $unit = ''): void
    {
        $this->newLine();
        $this->components->twoColumnDetail('<options=bold>'.$title.'</>');

        foreach ($rows as $label => $value) {
            $this->components->twoColumnDetail(
                ucfirst(str_replace('_', ' ', $label)),
                $value instanceof Metric ? $value->summary($unit) : (string) $value,
            );
        }
    }
}
