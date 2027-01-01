<?php

namespace App\OpenCode;

use App\Enums\EngineeringInvocationState;
use App\Models\EngineeringInvocation as InvocationRecord;
use Illuminate\Support\Carbon;

/**
 * The operational metrics of one invocation, derived when they are asked for.
 *
 * From three things that are already kept: the invocation's own record, its
 * reconciled evidence, and its event journal. Nothing is stored, started or
 * contacted, so the same evidence gives the same numbers for as long as it
 * exists. Attribution is not decided here: what belongs to the invocation is
 * what the evidence record says does.
 *
 * ## Counted once
 *
 * A model step is one entry in the evidence however many events described it,
 * and its usage is read from that entry. Running totals are never added to it.
 * The five token counts are the runtime's own and stay five: whether one of
 * them includes another depends on the provider, so there is no total.
 *
 * ## Two kinds of time
 *
 * What is under `durations` passed once, on a clock. Anything `cumulative` is
 * a sum over things that may have overlapped, and exceeds the time that passed
 * whenever agents worked at once.
 *
 * ## Not knowing
 *
 * Every number is a {@see Metric}. None of it says whether the engineering
 * work succeeded, and a successful execution does not make any of it known.
 */
final class InvocationMetrics
{
    public const VERSION = 1;

    /** Reasons evidence is incomplete that leave no doubt about which work there was. */
    private const ENUMERATED_ANYWAY = [
        'usage_not_reported', 'retries_without_usage', 'conflicting_evidence', 'observed_and_not_persisted',
    ];

    public const TOKENS = [
        'input' => 'tokens_input',
        'output' => 'tokens_output',
        'reasoning' => 'tokens_reasoning',
        'cache_read' => 'tokens_cache_read',
        'cache_write' => 'tokens_cache_write',
    ];

    private readonly ObservedEvidence $observed;

    /** @var array<string, mixed>|null */
    private ?array $evidence = null;

    /** What the evidence below was read from: `record`, `events` or `none`. */
    private string $basis = 'none';

    /** Whether the record is the one this invocation wrote. */
    private ?string $integrity = null;

    /** Why there is no evidence, when there is none. */
    private ?Metric $absent = null;

    /** @var array<string, mixed> */
    private readonly array $collection;

    /** Whether the evidence is established to name every step, tool call and session there was. */
    private readonly bool $whole;

    /** Whether nothing the event stream alone reports can have been missed. */
    private readonly bool $heardAll;

    /** @var array<string, array<string, mixed>> */
    private readonly array $sessions;

    /** @var array<string, array<string, mixed>> */
    private readonly array $steps;

    /** @var array<int, array<string, mixed>> */
    private readonly array $tools;

    private function __construct(
        private readonly InvocationRecord $record,
        private readonly EvidenceReconciliation $reconciliation,
    ) {
        $this->observed = ObservedEvidence::of((string) $record->getKey());
        $this->findEvidence();

        $this->collection = (array) ($record->collection
            ?? CollectionOutcome::fromJournal((string) $record->getKey())?->describe()
            ?? []);

        $this->whole = $this->basis === 'record'
            && array_diff((array) ($this->evidence['reasons'] ?? []), self::ENUMERATED_ANYWAY) === [];
        $this->heardAll = $this->whole && ($this->collection['state'] ?? null) === CollectionOutcome::COMPLETE;

        $this->sessions = array_column($this->evidence['sessions'] ?? [], null, 'id');
        $this->tools = $this->evidence['tools'] ?? [];
        $steps = [];

        foreach ($this->evidence['steps'] ?? [] as $step) {
            $steps[ObservedEvidence::stepKey($step['session'], $step['id'])] = $step;
        }

        $this->steps = $steps;
    }

    /** @return array<string, mixed> */
    public static function of(InvocationRecord $record, EvidenceReconciliation $reconciliation): array
    {
        return (new self($record, $reconciliation))->report();
    }

    /** @return array<string, mixed> */
    private function report(): array
    {
        $record = $this->record;

        return [
            'version' => self::VERSION,
            'invocation' => [
                'id' => (string) $record->getKey(),
                'factory_request_id' => (string) $record->factory_request_id,
                'state' => $record->state->value,
                // An unresolved invocation may still be adding to all of this.
                'final' => $record->isResolved(),
                'opencode_version' => $record->opencode_version,
                'selection' => [
                    'agent' => $record->agent, 'provider' => $record->provider,
                    'model' => $record->model, 'variant' => $record->variant,
                ],
                'session' => $record->native_session_id,
                'continued_session' => (bool) $record->continued_session,
                // Five separate facts, and never one verdict.
                'outcomes' => [
                    'submission' => $record->submission_outcome,
                    'execution' => $record->execution_state,
                    'interruption' => $record->interruption_state,
                    'shutdown_confirmed' => $record->shutdown_confirmed,
                    'workspace_held' => (bool) $record->held,
                    'failure' => $record->failure,
                ],
            ],
            'evidence' => [
                'basis' => $this->basis,
                'integrity' => $this->integrity,
                'names_all_work' => $this->whole,
                'reconciliation' => $this->evidence['state'] ?? $record->reconciliation_state,
                'reasons' => $this->evidence['reasons'] ?? [],
                'event_collection' => $this->collection['state'] ?? null,
                'event_collection_reasons' => $this->collection['reasons'] ?? [],
                'unattributed_sessions' => count($this->evidence['unattributed'] ?? []),
            ],
            'durations_ms' => $this->durations(),
            'native_requests' => $this->nativeRequests(),
            'sessions' => $this->sessionMetrics(),
            'work' => $this->work($this->steps, $this->tools, $this->whole),
            'usage_outside_steps' => $this->usageOutsideSteps(),
            'usage_accounting' => $this->usageAccounting(),
            'expenditure' => $this->expenditure(),
            'executions' => $this->executions(),
            'interactions' => $this->interactions(),
            'interruption' => $this->interruption(),
            'by_agent' => $this->breakdown(['agent']),
            'by_model' => $this->breakdown(['provider', 'model', 'variant']),
            'by_tool' => $this->byTool(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | The evidence
    |--------------------------------------------------------------------------
    */

    /**
     * The evidence record, or what the events alone establish without one.
     *
     * A record that is not the one this invocation wrote is used for nothing.
     * One that was never written is an interrupted Factory, whose journal is
     * attributed by the same rules, in memory.
     */
    private function findEvidence(): void
    {
        $id = (string) $this->record->getKey();
        $submitted = $this->record->submission_outcome;

        if (is_file(EvidenceRecord::pathFor($id))) {
            $evidence = EvidenceRecord::read($id);
            $digest = $this->record->reconciliation['sha256'] ?? null;

            $this->integrity = match (true) {
                $digest === null => 'unverified',
                hash_equals($digest, (string) hash_file('sha256', EvidenceRecord::pathFor($id))) => 'verified',
                default => 'altered',
            };

            if ($this->integrity === 'altered') {
                $this->absent = Metric::unavailable('evidence_record_altered');
            } elseif (($evidence['version'] ?? null) !== EvidenceRecord::VERSION || ($evidence['invocation'] ?? null) !== $id) {
                $this->absent = Metric::unavailable('evidence_record_unreadable');
            } else {
                $this->basis = 'record';
                $this->evidence = $evidence;
            }
        } elseif ($submitted === PromptSubmission::REJECTED
            || ($submitted === null && $this->record->submission_intended_at === null)) {
            $this->absent = Metric::notApplicable('nothing_was_submitted');
        } elseif ($this->observed->seen !== [] && $this->record->native_session_id !== null) {
            $this->basis = 'events';
            $this->evidence = $this->reconciliation->fromEvents(
                $this->observed,
                (string) $this->record->native_session_id,
                array_filter([$this->record->native_message_id, $this->record->native_message_recorded]),
                $submitted === PromptSubmission::ACCEPTED && ! $this->record->continued_session,
                ($this->record->reconciliation['recorded'] ?? false) ? 'evidence_record_missing' : 'never_reconciled',
            );
        } else {
            $this->absent = Metric::unavailable('no_evidence');
        }
    }

    /**
     * One field of one thing, and which source it was read from.
     *
     * An entry both sources have is still only as good as the field: one that
     * was recovered was not corroborated by the entry around it.
     *
     * @param  array<string, mixed>  $entry
     * @return array{0: mixed, 1: string}
     */
    public static function reading(array $entry, string $field): array
    {
        return [
            isset($entry['conflicts'][$field]) ? Metric::CONTESTED : $entry[$field] ?? null,
            match (true) {
                $entry['source'] !== EvidenceReconciliation::CORROBORATED => $entry['source'],
                in_array($field, $entry['recovered'] ?? [], true) => EvidenceReconciliation::RECOVERED,
                in_array($field, $entry['unconfirmed'] ?? [], true) => EvidenceReconciliation::OBSERVED,
                default => EvidenceReconciliation::CORROBORATED,
            },
        ];
    }

    /** @param  array<int, array<string, mixed>>  $entries */
    private function count(array $entries, bool $whole): Metric
    {
        return $this->absent ?? Metric::sum(
            array_map(fn (array $entry): array => [1, $entry['source']], array_values($entries)), $whole,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Work
    |--------------------------------------------------------------------------
    */

    /**
     * The same measurements of any set of steps and the tool calls they made.
     *
     * @param  array<string, array<string, mixed>>  $steps
     * @param  array<int, array<string, mixed>>  $tools
     * @param  bool  $whole  Whether that is established to be every one there was.
     * @return array<string, mixed>
     */
    private function work(array $steps, array $tools, bool $whole): array
    {
        $tokens = [];

        foreach (self::TOKENS as $name => $field) {
            $tokens[$name] = $this->absent ?? Metric::sum(
                array_map(fn (array $step): array => self::reading($step, $field), array_values($steps)),
                $whole,
                'usage_not_reported',
            );
        }

        return [
            'model_steps' => $this->count($steps, $whole),
            'step_outcomes' => $this->absent ?? Metric::tally(
                array_map(self::stepOutcome(...), array_values($steps)), $whole, 'outcome_not_recorded',
            ),
            'step_errors' => $this->absent ?? Metric::tally(
                array_values(array_filter(
                    array_map(fn (array $step): array => self::reading($step, 'error'), $steps),
                    fn (array $reading): bool => $reading[0] !== null,
                )),
                $whole,
            ),
            'retries_scheduled' => $this->retries($steps, $whole),
            'tokens' => $tokens,
            'cumulative_step_ms' => $this->cumulative($steps, $whole, 'created', $this->observed->steps),
            'tools' => $this->toolWork($tools, $whole),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<string, Metric>
     */
    private function toolWork(array $tools, bool $whole): array
    {
        return [
            'calls' => $this->count($tools, $whole),
            // The runtime's own word. "completed" is that the call returned:
            // a delegation returns as soon as its session has been started.
            'outcomes' => $this->absent ?? Metric::tally(
                array_map(fn (array $tool): array => self::reading($tool, 'status'), array_values($tools)),
                $whole,
                'outcome_not_recorded',
            ),
            'cumulative_ms' => $this->cumulative($tools, $whole, 'ran', $this->observed->tools),
        ];
    }

    /**
     * How a model step ended, from what it says its error was.
     *
     * @param  array<string, mixed>  $step
     * @return array{0: string|false|null, 1: string}
     */
    public static function stepOutcome(array $step): array
    {
        [$error, $source] = self::reading($step, 'error');
        [$finish, $finishSource] = self::reading($step, 'finish');

        return match (true) {
            $error === Metric::CONTESTED, $error === null && $finish === Metric::CONTESTED => [Metric::CONTESTED, $source],
            $error === 'aborted' => ['interrupted', $source],
            $error !== null => ['failed', $source],
            $finish === 'error' => ['failed', $finishSource],
            $finish !== null => ['completed', $finishSource],
            default => [null, $source],
        };
    }

    /**
     * Attempts the runtime said it would make again, whether or not it got to.
     *
     * Only the events report them. A stream that missed anything may have
     * missed one, and the step it belonged to looks like any other.
     *
     * @param  array<string, array<string, mixed>>  $steps
     */
    private function retries(array $steps, bool $whole): Metric
    {
        if ($this->absent !== null) {
            return $this->absent;
        }

        $retries = array_sum(array_column($steps, 'retries'));

        return match (true) {
            $whole && $this->heardAll => Metric::known($retries),
            $retries > 0 => Metric::atLeast($retries, 'event_stream_incomplete'),
            default => Metric::unavailable('event_stream_incomplete'),
        };
    }

    /**
     * Time added up over things that may have run at once.
     *
     * The runtime's own times where it kept them, and otherwise when it said
     * the events happened. Both are its clock.
     *
     * @param  array<array<string, mixed>>  $entries
     * @param  string  $begins  Which persisted time is when it began to run.
     * @param  array<string, array<string, mixed>>  $observed
     */
    private function cumulative(array $entries, bool $whole, string $begins, array $observed): Metric
    {
        return $this->absent ?? Metric::sum(array_map(function (array $entry) use ($begins, $observed): array {
            $heard = $observed[isset($entry['step'])
                ? ObservedEvidence::toolKey($entry['session'], $entry['step'], $entry['id'])
                : ObservedEvidence::stepKey($entry['session'], $entry['id'])]['times'] ?? [];

            foreach ([
                'persisted' => [$entry['persisted_times'][$begins] ?? null, $entry['persisted_times']['completed'] ?? null],
                'observed' => [$heard['started'] ?? null, $heard['ended'] ?? null],
            ] as $source => [$from, $to]) {
                if ($from !== null && $to !== null && $to >= $from) {
                    return [$to - $from, $source];
                }
            }

            return [null, 'persisted'];
        }, array_values($entries)), $whole, 'not_timed');
    }

    /*
    |--------------------------------------------------------------------------
    | Breakdowns
    |--------------------------------------------------------------------------
    */

    /**
     * The same measurements, for each agent or each model.
     *
     * A step that does not say which is under nulls, and while there is one no
     * other group can claim to be all there was of it.
     *
     * @param  array<int, string>  $fields
     * @return array<int, array<string, mixed>>
     */
    private function breakdown(array $fields): array
    {
        $groups = [];
        $attributed = true;

        foreach ($this->steps as $key => $step) {
            $identity = array_map(fn (string $field): mixed => self::reading($step, $field)[0] ?: null, $fields);
            $attributed = $attributed && $identity[0] !== null && ($identity[1] ?? true) !== null;
            $group = json_encode($identity);
            $groups[$group]['identity'] = array_combine($fields, $identity);
            $groups[$group]['steps'][$key] = $step;
        }

        $owners = array_map(fn (array $group): array => $group['steps'], $groups);

        foreach ($this->tools as $tool) {
            $key = ObservedEvidence::stepKey($tool['session'], $tool['step']);
            $group = array_find_key($owners, fn (array $steps): bool => isset($steps[$key]));

            if ($group === null) {
                // Its step was never seen, so neither was whose it is.
                $attributed = false;
                $group = json_encode(array_fill(0, count($fields), null));
                $groups[$group] ??= ['identity' => array_fill_keys($fields, null), 'steps' => []];
            }

            $groups[$group]['tools'][] = $tool;
        }

        return array_values(array_map(fn (array $group): array => $group['identity'] + [
            'sessions' => $this->count(array_intersect_key(
                $this->sessions, array_column([...$group['steps'], ...$group['tools'] ?? []], null, 'session'),
            ), $this->whole && $attributed),
        ] + $this->work($group['steps'], $group['tools'] ?? [], $this->whole && $attributed), $groups));
    }

    /** @return array<int, array<string, mixed>> */
    private function byTool(): array
    {
        $groups = [];

        foreach ($this->tools as $tool) {
            $groups[self::reading($tool, 'tool')[0] ?: ''][] = $tool;
        }

        $whole = $this->whole && ! isset($groups['']);

        return array_map(
            fn (string $name, array $tools): array => ['tool' => $name ?: null] + $this->toolWork($tools, $whole),
            array_map(strval(...), array_keys($groups)),
            $groups,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Sessions
    |--------------------------------------------------------------------------
    */

    /** @return array<string, mixed> */
    private function sessionMetrics(): array
    {
        $root = $this->evidence['submission']['session'] ?? null;
        $depths = array_map(fn (string $id): ?int => $this->depth($id, $root), array_combine(
            array_keys($this->sessions), array_keys($this->sessions),
        ));
        $known = array_filter($depths, is_int(...));
        $deepest = $known === [] ? null : max($known);

        return [
            'total' => $this->count($this->sessions, $this->whole),
            'descendants' => $this->count(array_diff_key($this->sessions, [(string) $root => true]), $this->whole),
            'deepest_nesting' => $this->absent ?? match (true) {
                $deepest === null => Metric::unavailable('evidence_incomplete'),
                ! $this->whole => Metric::atLeast($deepest, 'evidence_incomplete'),
                count($known) < count($depths) => Metric::atLeast($deepest, 'parent_not_established'),
                default => Metric::known($deepest),
            },
            'entries' => array_values(array_map(fn (array $session): array => [
                'id' => $session['id'],
                'parent' => $this->parent($session['id']),
                // The root is 0. Null is a parentage nobody established.
                'depth' => $depths[$session['id']],
                'agent' => $session['agent'] ?? null,
                'attributed_by' => $session['attributed_by'] ?? null,
                'source' => $session['source'],
                'outcome' => $session['outcome'] ?? null,
            ] + $this->work(
                array_filter($this->steps, fn (array $step): bool => $step['session'] === $session['id']),
                array_values(array_filter($this->tools, fn (array $tool): bool => $tool['session'] === $session['id'])),
                $this->sessionIsWhole($session),
            ), $this->sessions)),
        ];
    }

    /**
     * One session can be known in full when another is not.
     *
     * @param  array<string, mixed>  $session
     */
    private function sessionIsWhole(array $session): bool
    {
        return $this->whole || ($this->basis === 'record'
            && ($session['persisted_records'] ?? null) === PersistedEvidence::COMPLETE
            && ! in_array('unreadable_record', $this->evidence['reasons'], true)
            && ! in_array('execution_not_established_stopped', $this->evidence['reasons'], true));
    }

    /** Who a session answers to: its parent, or failing that whoever delegated to it. */
    private function parent(string $session): ?string
    {
        if (isset($this->sessions[$session]['conflicts']['parent_session'])) {
            return null;
        }

        return $this->sessions[$session]['parent_session']
            ?? array_find($this->tools, fn (array $tool): bool => ($tool['child_session'] ?? null) === $session)['session']
            ?? null;
    }

    private function depth(string $session, ?string $root): ?int
    {
        for ($depth = 0; $depth <= count($this->sessions); $depth++) {
            if ($session === $root) {
                return $depth;
            }

            $session = $this->parent($session);

            if ($session === null) {
                return null;
            }
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Usage no step accounts for
    |--------------------------------------------------------------------------
    */

    /**
     * Tokens the runtime counted for a session outside any of its steps.
     *
     * Generating a title is one: a model call that is no step, so it belongs
     * to no agent and to no model anybody recorded. Kept apart for that
     * reason. Unknowable for a session that had a history, whose running total
     * covers that too.
     *
     * @return array<string, Metric>
     */
    private function usageOutsideSteps(): array
    {
        return array_map(fn (string $field): Metric => $this->absent ?? Metric::sum(array_map(
            function (array $session) use ($field): array {
                $covered = ($session['session_totals']['cover'] ?? null) === 'this_invocation'
                    && ($session['persisted_records'] ?? null) === PersistedEvidence::COMPLETE
                    && isset($session['session_totals'][$field]);
                $outside = $covered ? $session['usage_outside_steps'][$field] ?? 0 : null;

                // Fewer than its own steps used is two accounts that disagree.
                return [$outside < 0 ? Metric::CONTESTED : $outside, 'persisted'];
            },
            array_values($this->sessions),
        ), $this->whole, 'session_total_covers_more_or_was_not_read'), self::TOKENS);
    }

    /**
     * Whether the usage above is all the usage there was.
     *
     * A provider may charge for an attempt that failed, was retried or was cut
     * off, and the runtime reports nothing for most of them. So this is never
     * claimed for an invocation that had one, even if the step did report.
     *
     * @return array{state: string, because: array<int, string>}
     */
    private function usageAccounting(): array
    {
        if ($this->absent !== null) {
            return ['state' => $this->absent->state, 'because' => $this->absent->because];
        }

        $usage = array_merge(...array_map(
            fn (string $field): array => array_map(fn (array $step): mixed => self::reading($step, $field)[0], array_values($this->steps)),
            array_values(self::TOKENS),
        ));
        $outcomes = array_column(array_map(self::stepOutcome(...), $this->steps), 0);
        $retries = $this->retries($this->steps, $this->whole);

        $missing = array_keys(array_filter([
            'usage_not_reported' => in_array(null, $usage, true),
            'conflicting_evidence' => in_array(Metric::CONTESTED, $usage, true),
            'failed_or_interrupted_attempts' => array_intersect(['failed', 'interrupted'], $outcomes) !== [],
            'retried_attempts' => ($retries->value ?? $retries->atLeast ?? 0) > 0,
        ]));
        $unknown = array_keys(array_filter([
            'evidence_incomplete' => ! $this->whole,
            'retries_not_observable' => $retries->state !== Metric::KNOWN,
            'usage_outside_steps_unknown' => array_filter(
                $this->usageOutsideSteps(), fn (Metric $metric): bool => $metric->state !== Metric::KNOWN,
            ) !== [],
        ]));

        return [
            'state' => match (true) {
                $missing !== [] => 'incomplete',
                $unknown !== [] => 'not_established',
                default => 'complete',
            },
            'because' => [...$missing, ...$unknown],
        ];
    }

    /**
     * What that usage is estimated to have cost, at the prices recorded when
     * the invocation began. Today's configuration is not consulted.
     *
     * @return array<string, mixed>
     */
    private function expenditure(): array
    {
        return (new InvocationExpenditure(
            snapshot: $this->record->configuration_snapshot,
            steps: array_values($this->steps),
            sessions: $this->sessions,
            complete: array_map($this->sessionIsWhole(...), $this->sessions),
            whole: $this->whole,
            heardAll: $this->heardAll,
            unattributed: ($this->evidence['unattributed'] ?? []) !== [],
            absent: $this->absent,
        ))->report();
    }

    /*
    |--------------------------------------------------------------------------
    | How it went
    |--------------------------------------------------------------------------
    */

    /**
     * How executions ended, over every session. One session has several: a
     * parent is run again for each background result.
     */
    private function executions(): Metric
    {
        $readings = [];

        foreach ($this->sessions as $session) {
            $persisted = $session['executions']['persisted'] ?? [];

            if (isset($session['conflicts']['executions'])) {
                $readings[] = [Metric::CONTESTED, 'persisted'];
            } elseif ($persisted !== [] || ($session['persisted_records'] ?? null) === PersistedEvidence::COMPLETE) {
                foreach ($persisted as $execution) {
                    $readings[] = [$execution['outcome'] ?? null, 'persisted'];
                }
            } else {
                foreach ($session['executions']['observed'] ?? [] as $outcome => $times) {
                    array_push($readings, ...array_fill(0, $times, [$outcome, 'observed']));
                }
            }
        }

        return $this->absent ?? Metric::tally($readings, $this->whole, 'outcome_not_recorded');
    }

    /**
     * What the work had to ask a human for.
     *
     * @return array<string, Metric>
     */
    private function interactions(): array
    {
        $asked = array_filter(
            $this->observed->permissions,
            fn (array $permission): bool => $this->covers($permission['session'], $permission['created'], $permission['position']),
        );
        $blocked = $this->record->execution['blocked_on'] ?? null;

        return [
            // Only ever announced, so a stream that missed something may have
            // missed one.
            'permissions' => $this->absent ?? Metric::tally(
                array_map(fn (array $permission): array => [$permission['settled'] ?? 'unanswered', 'observed'], array_values($asked)),
                $this->heardAll,
            ),
            // What the Factory found it waiting for when it stopped watching.
            'blocking_when_observation_ended' => match (true) {
                // An empty list means nothing was, only where something looked.
                $blocked === [] && ! in_array(
                    $this->record->execution_state, [ExecutionOutcome::COMPLETED, ExecutionOutcome::FAILED], true,
                ) => Metric::unavailable('not_established_when_observation_ended'),
                is_array($blocked) => Metric::tally(
                    array_map(fn (array $pending): array => [(string) $pending['kind'], 'supervision'], $blocked), true,
                ),
                $this->absent?->state === Metric::NOT_APPLICABLE => $this->absent,
                default => Metric::unavailable('execution_not_observed'),
            },
        ];
    }

    /** Whether something only the journal has is within what the evidence attributes. */
    private function covers(string $session, ?int $at, int $position): bool
    {
        if (! isset($this->sessions[$session])) {
            return false;
        }

        $from = $this->sessions[$session]['attributed_from'] ?? null;

        if ($from === null && $this->record->continued_session && $session === $this->record->native_session_id) {
            // Attributed from events alone: from the prompt's own position on.
            $ours = array_search($this->record->native_message_id, $this->observed->submissions[$session] ?? [], true);

            return $ours !== false && $position > $ours;
        }

        return $from === null || ($at !== null && $at >= $from);
    }

    /** @return array<string, Metric> */
    private function interruption(): array
    {
        $interruption = $this->record->interruption;
        $none = $interruption !== null ? null : ($this->record->execution !== null || $this->record->submission_outcome === PromptSubmission::REJECTED
            ? Metric::notApplicable('nothing_was_interrupted')
            : Metric::unavailable('execution_not_observed'));

        return [
            'sessions_told_to_stop' => $none ?? Metric::known(
                count(array_unique(array_column($interruption['interrupts'] ?? [], 'session_id'))),
            ),
            'rounds' => $none ?? Metric::known((int) ($interruption['rounds'] ?? 0)),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Time
    |--------------------------------------------------------------------------
    */

    /** @return array<string, Metric> */
    private function durations(): array
    {
        $record = $this->record;
        $execution = $record->execution;
        $submitted = $record->submission_outcome === PromptSubmission::ACCEPTED;
        $observed = fn (?string $field): Metric => match (true) {
            isset($execution[$field]) => Metric::known((int) $execution[$field], ['basis' => 'measured']),
            $submitted => Metric::unavailable('execution_not_observed'),
            default => Metric::notApplicable('no_prompt_was_accepted'),
        };
        $engineering = $this->engineering();

        return [
            'invocation' => match (true) {
                isset($record->measurements['total_ms']) => Metric::known($record->measurements['total_ms'], ['basis' => 'measured']),
                ! $record->isResolved() => Metric::unavailable('not_resolved'),
                // Resolved by a person, whenever they got to it.
                $record->state === EngineeringInvocationState::Abandoned => Metric::unavailable('abandoned'),
                default => $this->between($record->created_at, $record->resolved_at),
            },
            'runtime_preparation' => $this->phase(PhaseTimings::PREPARATION, $record->created_at, $record->prepared_at),
            'server_startup' => $this->phase(PhaseTimings::STARTUP, $record->prepared_at, $record->server_started_at),
            'runtime_readiness' => $this->phase(PhaseTimings::READINESS, $record->server_started_at, $record->ready_at),
            'event_subscription' => $this->phase(PhaseTimings::SUBSCRIPTION, $record->ready_at, $record->submission_intended_at),
            'prompt_submission' => isset($record->submission['elapsed_ms'])
                ? Metric::known((int) $record->submission['elapsed_ms'], ['basis' => 'measured'])
                : $this->phase(PhaseTimings::SUBMISSION, $record->submission_intended_at, null),
            'engineering_execution' => $engineering,
            'execution_observation' => $observed('elapsed_ms'),
            'completion_observation' => $this->completionObservation($engineering),
            'completion_settling' => $observed('settled_ms'),
            'interruption' => match (true) {
                isset($record->interruption['elapsed_ms']) => Metric::known((int) $record->interruption['elapsed_ms'], ['basis' => 'measured']),
                $execution !== null || ! $submitted => Metric::notApplicable('nothing_was_interrupted'),
                default => Metric::unavailable('execution_not_observed'),
            },
            'evidence_recovery' => match (true) {
                isset($record->reconciliation['elapsed_ms']) && $record->reconciliation['requests'] > 0 => Metric::known((int) $record->reconciliation['elapsed_ms'], ['basis' => 'measured']),
                $record->reconciliation !== null => Metric::notApplicable('persisted_state_was_not_read'),
                $record->reconciliation_state !== null => Metric::unavailable('never_finished'),
                $this->absent?->state === Metric::NOT_APPLICABLE => $this->absent,
                default => Metric::unavailable('not_measured'),
            },
            'evidence_merge' => $this->phase(PhaseTimings::MERGE, null, null, $record->reconciliation_state !== null),
            'publication_check' => $this->phase(PhaseTimings::PUBLICATION, null, null, (bool) $record->publishing),
            'server_shutdown' => match (true) {
                isset($record->shutdown['elapsed_ms']) => Metric::known((int) $record->shutdown['elapsed_ms'], ['basis' => 'measured']),
                ($record->shutdown['already_stopped'] ?? false) === true => Metric::notApplicable('already_stopped'),
                default => $this->phase(PhaseTimings::SHUTDOWN, $record->server_started_at, null),
            },
        ];
    }

    /**
     * One of the Factory's own steps: what it measured, or failing that what
     * the timestamps on either side of it leave room for.
     */
    private function phase(string $phase, ?Carbon $from, ?Carbon $to, ?bool $begun = null): Metric
    {
        $measured = $this->record->measurements['phases'][$phase] ?? null;

        return match (true) {
            $measured !== null => Metric::known(
                $measured['ms'], ['basis' => 'measured'] + ($measured['finished'] ? [] : ['finished' => false]),
            ),
            $from !== null && $to !== null => $this->between($from, $to),
            $begun ?? $from !== null => Metric::unavailable('not_measured'),
            default => Metric::notApplicable('never_reached'),
        };
    }

    private function between(?Carbon $from, ?Carbon $to): Metric
    {
        return match (true) {
            $from === null || $to === null || $to->lessThan($from) => Metric::unavailable('not_measured'),
            // Something that took less than a second is not nothing.
            $from->equalTo($to) => Metric::unavailable('shorter_than_timestamps_resolve'),
            default => Metric::known(
                (int) $from->diffInMilliseconds($to), ['basis' => 'timestamps', 'resolution_ms' => 1000],
            ),
        };
    }

    /**
     * From the prompt reaching the runtime until the last thing attributed to
     * it ended, on the runtime's own clock.
     */
    private function engineering(): Metric
    {
        if ($this->absent !== null) {
            return $this->absent;
        }

        $began = $this->evidence['submission']['recorded_at'] ?? $this->record->session_anchor;
        $ended = [];

        foreach (['steps' => $this->steps, 'tools' => $this->tools] as $kind => $entries) {
            foreach ($entries as $entry) {
                $key = $kind === 'steps'
                    ? ObservedEvidence::stepKey($entry['session'], $entry['id'])
                    : ObservedEvidence::toolKey($entry['session'], $entry['step'], $entry['id']);
                $ended[] = $entry['persisted_times']['completed'] ?? $this->observed->{$kind}[$key]['times']['ended'] ?? null;
            }
        }

        foreach ($this->sessions as $session) {
            array_push($ended, ...array_column($session['executions']['persisted'] ?? [], 'created'));
        }

        $last = max([0, ...array_filter($ended, is_int(...))]);
        $about = ['basis' => 'runtime_clock'];

        return match (true) {
            $began === null => Metric::unavailable('beginning_not_established'),
            $last < $began => Metric::unavailable('end_not_established'),
            ! $this->whole => Metric::atLeast($last - $began, 'evidence_incomplete', $about),
            default => Metric::known($last - $began, $about),
        };
    }

    /**
     * How long after the work had ended the Factory went on watching.
     *
     * A difference between two durations, each on one clock, rather than
     * between two clocks. Watching starts once the submission has answered,
     * so it is short by the time that answer took to come back.
     */
    private function completionObservation(Metric $engineering): Metric
    {
        $watched = $this->record->execution['elapsed_ms'] ?? null;

        return match (true) {
            ! in_array($this->record->execution_state, [ExecutionOutcome::COMPLETED, ExecutionOutcome::FAILED], true) => $this->record->execution_state === null && $this->record->submission_outcome === PromptSubmission::ACCEPTED
                ? Metric::unavailable('execution_not_observed')
                : Metric::notApplicable('completion_was_not_observed'),
            $watched === null || $engineering->value === null => Metric::unavailable('engineering_execution_not_known'),
            $watched < $engineering->value => Metric::unavailable('clocks_disagree'),
            default => Metric::known($watched - $engineering->value, ['basis' => 'derived']),
        };
    }

    /**
     * What talking to the runtime cost, by the step that did it.
     *
     * @return array<string, mixed>
     */
    private function nativeRequests(): array
    {
        $phases = $this->record->measurements['phases'] ?? null;

        if ($phases === null) {
            $unmeasured = Metric::unavailable('not_measured');

            return ['requests' => $unmeasured, 'waited_ms' => $unmeasured, 'by_phase' => (object) []];
        }

        $asked = array_filter($phases, fn (array $phase): bool => $phase['requests'] > 0);

        return [
            'requests' => Metric::known(array_sum(array_column($phases, 'requests'))),
            'waited_ms' => Metric::known(array_sum(array_column($phases, 'requests_ms'))),
            'by_phase' => (object) array_map(fn (array $phase): array => [
                'requests' => Metric::known($phase['requests']), 'waited_ms' => Metric::known($phase['requests_ms']),
            ], $asked),
        ];
    }
}
