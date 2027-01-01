<?php

namespace App\OpenCode;

use Throwable;

/**
 * One account of an invocation from two sources that each saw part of it.
 *
 * The event stream says when things happened and forgets whatever was not
 * being listened to. The persisted state says what was kept and has no idea
 * what was streamed. They name model steps and tool calls by the same
 * identifiers, so one step is one entry here, however many times and places it
 * was seen, and every entry says where it came from:
 *
 * | `source` | Meaning |
 * |---|---|
 * | `corroborated` | Both have it. |
 * | `recovered` | Only the persisted state has it. |
 * | `observed` | Only the event stream has it. |
 *
 * `recovered` as a list names the individual fields the stream reports and did
 * not, for an entry both have, and `unconfirmed` the ones only the stream
 * reported. **Recovering a step does not recover its
 * events**: what was streamed, and when, is still missing, the collection's own
 * outcome is copied here unimproved, and everything under `persisted_times` is
 * the runtime's record rather than something the Factory saw.
 *
 * Where the sources disagree, the entry has the field under `conflicts` with
 * both values and **not** among its fields, so that nobody can use a contested
 * number without noticing.
 *
 * It adds nothing up. Usage and native cost are recorded per step, and per
 * session as the runtime's own running total.
 */
class EvidenceReconciliation
{
    public const CORROBORATED = 'corroborated';

    public const RECOVERED = 'recovered';

    public const OBSERVED = 'observed';

    private const TIMES = ['created', 'first_token', 'streamed', 'ran', 'completed', 'updated'];

    /** What the event stream also reports, and so could have been missed there. */
    private const COMPARABLE = [
        'parent_session', 'agent', 'model', 'provider', 'variant', 'finish', 'raw_finish', 'error', 'error_status',
        'tokens_input', 'tokens_output', 'tokens_reasoning', 'tokens_cache_read', 'tokens_cache_write', 'cost',
        'tool', 'executed', 'status', 'exit', 'truncated', 'child_session', 'shell',
    ];

    /**
     * Reconcile what was read with what was heard, and write it down.
     *
     * Never raises: a reconciliation that fails is an outcome that says so.
     *
     * @param  bool  $settled  Whether execution was established to have stopped before persisted state was read.
     */
    public function reconcile(
        string $invocationId,
        PromptSubmission $submission,
        PersistedEvidence $persisted,
        ?CollectionOutcome $collected = null,
        bool $settled = true,
    ): ReconciliationOutcome {
        $counts = [];
        $written = null;

        if (! $settled) {
            $persisted->incomplete('execution_not_established_stopped');
        }

        try {
            $evidence = $this->evidence(
                ObservedEvidence::of($invocationId),
                $persisted,
                (string) $submission->sessionId,
                array_filter([$submission->messageId, $submission->requestedMessageId]),
                $submission->accepted() && ! $submission->continued,
            );
            $counts = $evidence['counts'];
            $written = EvidenceRecord::write($invocationId, [
                'state' => $this->state($persisted),
                'reasons' => $persisted->reasons(),
                'submission' => [
                    'session' => $submission->sessionId,
                    'message' => $submission->messageId ?? $submission->requestedMessageId,
                    'continued_session' => $submission->continued,
                    'recorded_at' => $persisted->boundary,
                ],
                'event_collection' => $collected?->describe(),
                'persisted_state' => [
                    'available' => $persisted->available,
                    'requests' => $persisted->requests,
                    'elapsed_ms' => $persisted->elapsedMs,
                ],
            ] + $evidence);
        } catch (Throwable $e) {
            $persisted->incomplete(($e instanceof OpenCodeException ? $e->type : null) ?? 'reconciliation_failed');
        }

        return new ReconciliationOutcome(
            state: $this->state($persisted),
            reasons: $persisted->reasons(),
            counts: $counts,
            record: $written['path'] ?? null,
            sha256: $written['sha256'] ?? null,
            requests: $persisted->requests,
            elapsedMs: $persisted->elapsedMs,
        );
    }

    /**
     * What the events alone establish, for an invocation nobody reconciled.
     *
     * The same attribution, with no persisted state to hold it against, and
     * nothing is written. Its Factory process is gone, so this is as much as
     * will ever be known.
     *
     * @param  array<int, string>  $messages  The identifiers the prompt was or may have been recorded under.
     * @param  bool  $created  Whether the session was created to receive that prompt.
     * @return array<string, mixed>
     */
    public function fromEvents(
        ObservedEvidence $observed,
        string $root,
        array $messages,
        bool $created,
        string $because,
    ): array {
        $persisted = PersistedEvidence::unavailable($because);
        $evidence = $this->evidence($observed, $persisted, $root, $messages, $created);

        return [
            'state' => $this->state($persisted),
            'reasons' => $persisted->reasons(),
            'submission' => ['session' => $root, 'recorded_at' => null],
        ] + $evidence;
    }

    private function state(PersistedEvidence $persisted): string
    {
        return match (true) {
            ! $persisted->available => ReconciliationOutcome::UNAVAILABLE,
            $persisted->reasons() === [] => ReconciliationOutcome::RECONCILED,
            default => ReconciliationOutcome::INCOMPLETE,
        };
    }

    /**
     * @param  array<int, string>  $messages
     * @return array<string, mixed>
     */
    private function evidence(
        ObservedEvidence $observed,
        PersistedEvidence $persisted,
        string $root,
        array $messages,
        bool $created,
    ): array {
        $this->attribute($observed, $persisted, $root, $messages, $created);

        [$steps, $tools] = $this->persistedWork($persisted);
        $kept = $steps + $tools;

        $steps = $this->merge($observed->steps, $steps, $persisted);
        $tools = $this->merge($observed->tools, $tools, $persisted);
        $sessions = $this->sessions($observed, $persisted);

        foreach ($steps as $step) {
            if (! isset($step['tokens_input']) && ! isset($step['conflicts']['tokens_input'])) {
                // The provider may have charged for it. Nobody here knows.
                $persisted->incomplete('usage_not_reported');
            }

            if (($step['retries'] ?? 0) > 0) {
                $persisted->incomplete('retries_without_usage');
            }
        }

        $entries = ['sessions' => $sessions, 'steps' => $steps, 'tools' => $tools];

        if (array_filter(array_merge(...array_values($entries)), fn (array $entry) => isset($entry['conflicts'])) !== []) {
            $persisted->incomplete('conflicting_evidence');
        }

        $unattributed = $this->unattributed($observed, $persisted, $kept);

        if ($unattributed !== []) {
            $persisted->incomplete('unattributed_evidence');
        }

        return [
            'counts' => array_map(fn (array $of) => array_count_values(array_column($of, 'source')), $entries)
                + ['unattributed' => count($unattributed)],
        ] + $entries + ['unattributed' => $unattributed];
    }

    /*
    |--------------------------------------------------------------------------
    | Attribution
    |--------------------------------------------------------------------------
    */

    /**
     * Extend the scope to what only the events can establish.
     *
     * The rules are the persisted ones with the journal's order in place of
     * the runtime's. What reading the persisted state decided is not reopened:
     * a message the runtime demonstrably does not hold is not found again in
     * an event, and a session refused there is refused here.
     *
     * @param  array<int, string>  $messages
     */
    private function attribute(
        ObservedEvidence $observed,
        PersistedEvidence $persisted,
        string $root,
        array $messages,
        bool $created,
    ): void {
        $scope = $persisted->scope;

        if ($root === '' || $persisted->refuted) {
            return;
        }

        if (! $scope->has($root)) {
            $submissions = $observed->submissions[$root] ?? [];
            $ours = array_find_key($submissions, fn (string $message) => in_array($message, $messages, true));

            if ($ours !== null) {
                $scope->admit(
                    $root,
                    InvocationScope::SUBMITTED,
                    after: $ours,
                    before: array_find_key($submissions, fn (string $message, int $position) => $position > $ours),
                );
            } elseif ($created && $submissions === []) {
                $scope->admit($root, InvocationScope::CREATED);
            } else {
                // Neither source says where the invocation begins.
                $persisted->incomplete('boundary_not_established');
                $persisted->unattributed[$root] ??= 'boundary_not_established';

                return;
            }

            unset($persisted->unattributed[$root]);
        }

        do {
            $admitted = count($scope->sessions());

            foreach ($observed->tools as $tool) {
                $child = $tool['fields']['child_session'] ?? null;

                if ($child !== null
                    && ! $scope->has($child)
                    && ! isset($persisted->unattributed[$child])
                    && $scope->covers($tool['session'], $tool['created'], $tool['position'])) {
                    // Its creation may have been missed or may be long ago,
                    // so without one it is only this invocation's from here.
                    $scope->admit($child, InvocationScope::DELEGATED, from: isset($observed->sessions[$child])
                        ? null
                        : $tool['created'] ?? PHP_INT_MAX);
                }
            }

            foreach ($observed->sessions as $id => $session) {
                $parent = $session['parent_session'] ?? null;

                if ($parent !== null
                    && ! $scope->has($id)
                    && ! isset($persisted->unattributed[$id])
                    && $scope->covers($parent, $session['created'], $session['position'])) {
                    $scope->admit($id, InvocationScope::DESCENDED);
                }
            }
        } while (count($scope->sessions()) > $admitted);
    }

    /**
     * Everything that happened and could not be given an owner, by session.
     *
     * Identifiers and a reason. What it amounted to is deliberately not here:
     * a number beside an invocation's record is a number somebody will add.
     *
     * @param  array<string, mixed>  $kept  Everything persisted that was attributed, by key.
     * @return array<int, array<string, mixed>>
     */
    private function unattributed(ObservedEvidence $observed, PersistedEvidence $persisted, array $kept): array
    {
        $entries = [];

        foreach ($persisted->unattributed as $session => $reason) {
            $entries[$session] = ['session' => $session, 'because' => $reason];
        }

        foreach (['steps' => $observed->steps, 'tools' => $observed->tools] as $kind => $things) {
            foreach ($things as $key => $thing) {
                // The runtime's own record order outranks a comparison of clocks.
                if (! isset($kept[$key])
                    && ! $persisted->scope->covers($thing['session'], $thing['created'], $thing['position'])) {
                    $session = $thing['session'];
                    $entries[$session] ??= ['session' => $session, 'because' => $persisted->scope->has($session)
                        ? 'outside_this_invocation'
                        : 'not_a_descendant_of_this_invocation'];
                    $entries[$session]['observed_'.$kind][] = $thing['id'];
                }
            }
        }

        return array_values($entries);
    }

    /*
    |--------------------------------------------------------------------------
    | Merging
    |--------------------------------------------------------------------------
    */

    /**
     * This invocation's persisted steps and tool calls, under the keys the events use.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function persistedWork(PersistedEvidence $persisted): array
    {
        $steps = [];
        $tools = [];

        foreach ($persisted->records as $session => $records) {
            foreach ($records as $record) {
                if ($record->kind !== NativeRecord::STEP) {
                    continue;
                }

                $steps[ObservedEvidence::stepKey($session, $record->id)] = ['session' => $session] + $record->toArray();

                foreach ($record->tools as $tool) {
                    if (! isset($tool['call'])) {
                        $persisted->incomplete('unreadable_record');

                        continue;
                    }

                    $tools[ObservedEvidence::toolKey($session, $record->id, $tool['call'])] = [
                        'session' => $session, 'step' => $record->id, 'id' => $tool['call'],
                    ] + array_diff_key($tool, ['call' => true]);
                }
            }
        }

        return [$steps, $tools];
    }

    /**
     * One entry per step or tool call, whichever sources have it.
     *
     * @param  array<string, array<string, mixed>>  $observed
     * @param  array<string, array<string, mixed>>  $kept
     * @return array<int, array<string, mixed>>
     */
    private function merge(array $observed, array $kept, PersistedEvidence $persisted): array
    {
        $entries = [];

        foreach ($kept as $key => $record) {
            $entries[] = $this->entry($record, $observed[$key] ?? null, $record);
        }

        foreach (array_diff_key($observed, $kept) as $thing) {
            if (! $persisted->scope->covers($thing['session'], $thing['created'], $thing['position'])) {
                continue;
            }

            if (($persisted->read[$thing['session']] ?? null) === PersistedEvidence::COMPLETE) {
                $persisted->incomplete('observed_and_not_persisted');
            }

            $entries[] = $this->entry($thing, $thing, null);
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $identity
     * @param  array<string, mixed>|null  $observed
     * @param  array<string, mixed>|null  $kept
     * @return array<string, mixed>
     */
    private function entry(array $identity, ?array $observed, ?array $kept): array
    {
        $values = $this->compare($observed['fields'] ?? [], $kept);

        return array_filter([
            'id' => $identity['id'],
            'session' => $identity['session'],
            'step' => $identity['step'] ?? null,
            'source' => match (true) {
                $observed === null => self::RECOVERED,
                $kept === null => self::OBSERVED,
                default => self::CORROBORATED,
            },
        ] + $values['fields'] + [
            'conflicts' => $values['conflicts'],
            'recovered' => $observed === null ? null : $values['recovered'],
            'unconfirmed' => $kept === null ? null : $values['unconfirmed'],
            'retries' => ($observed['retries'] ?? 0) ?: null,
            // Which events described it. Absent means none was received.
            'events' => $observed['events'] ?? null,
            'persisted_times' => array_intersect_key($kept ?? [], array_flip(self::TIMES)),
            'withheld' => $kept['withheld'] ?? null,
            'publishing_push' => $kept['publishing_push'] ?? null,
            'publishing_pull_request' => $kept['publishing_pull_request'] ?? null,
        ], fn (mixed $value) => $value !== null && $value !== []);
    }

    /**
     * @param  array<string, mixed>  $observed
     * @param  array<string, mixed>|null  $kept
     * @return array{fields: array<string, mixed>, conflicts: array<string, array<string, mixed>>, recovered: array<int, string>, unconfirmed: array<int, string>}
     */
    private function compare(array $observed, ?array $kept): array
    {
        $fields = [];
        $conflicts = [];
        $recovered = [];
        $unconfirmed = [];

        foreach (self::COMPARABLE as $name) {
            $heard = $observed[$name] ?? null;
            $held = $kept[$name] ?? null;

            if ($heard !== null && $held !== null && ! self::same($heard, $held)) {
                $conflicts[$name] = ['observed' => $heard, 'persisted' => $held];
            } elseif ($heard !== null || $held !== null) {
                $fields[$name] = $held ?? $heard;

                if ($heard === null) {
                    $recovered[] = $name;
                } elseif ($held === null) {
                    $unconfirmed[] = $name;
                }
            }
        }

        return compact('fields', 'conflicts', 'recovered', 'unconfirmed');
    }

    /** `0` and `0.0` are one amount written by two encoders. */
    private static function same(mixed $one, mixed $other): bool
    {
        return (is_int($one) || is_float($one)) && (is_int($other) || is_float($other))
            ? (float) $one === (float) $other
            : $one === $other;
    }

    /*
    |--------------------------------------------------------------------------
    | Sessions
    |--------------------------------------------------------------------------
    */

    /** @return array<int, array<string, mixed>> */
    private function sessions(ObservedEvidence $observed, PersistedEvidence $persisted): array
    {
        $entries = [];

        foreach ($persisted->scope->sessions() as $id) {
            $row = $persisted->sessions[$id] ?? null;
            $created = $observed->sessions[$id] ?? null;
            $whole = $persisted->scope->whole($id);

            // Agent and model may be selected again after creation, so only
            // the parent is something the two can disagree about.
            $parent = $this->compare(
                array_intersect_key($created ?? [], ['parent_session' => true]),
                array_intersect_key($row->fields ?? [], ['parent_session' => true]),
            );

            $totals = array_intersect_key($row->fields ?? [], NativeFields::USAGE);
            $executions = $this->executions($id, $observed, $persisted);

            $entries[] = array_filter([
                'id' => $id,
                'attributed_by' => $persisted->scope->basis($id),
                // From when, for a session that had a history.
                'attributed_from' => $persisted->scope->from($id),
                'source' => match (true) {
                    $row === null => self::OBSERVED,
                    isset($observed->seen[$id]) => self::CORROBORATED,
                    default => self::RECOVERED,
                },
                'creation_observed' => $created !== null,
                'persisted_records' => $persisted->read[$id] ?? PersistedEvidence::UNREAD,
            ] + $parent['fields'] + ['conflicts' => $parent['conflicts'] + $executions['conflicts']]
              + array_intersect_key($row->fields ?? $created ?? [], NativeFields::SELECTION) + [
                  'outcome' => $row->fields['outcome'] ?? null,
                  'executions' => $executions['entries'],
                  // The runtime's running total for the session alone. For
                  // one that had a history it covers that history too.
                  'session_totals' => $totals === [] ? null : [
                      'cover' => $whole ? 'this_invocation' : 'the_whole_session',
                  ] + $totals,
                  'usage_outside_steps' => $whole ? $this->usageOutsideSteps($id, $totals, $persisted) : null,
                  // Model calls of the runtime's own, and part of what is outside.
                  'compactions' => array_values(array_map(
                      fn (NativeRecord $record): array => $record->toArray(),
                      array_filter(
                          $persisted->records[$id] ?? [],
                          fn (NativeRecord $record): bool => $record->kind === NativeRecord::COMPACTION,
                      ),
                  )),
                  'persisted_times' => array_filter([
                      'created' => $row?->createdAt, 'updated' => $row->fields['updated'] ?? null,
                  ]),
                  'withheld' => $row?->withheld,
              ], fn (mixed $value) => $value !== null && $value !== []);
        }

        return $entries;
    }

    /**
     * How a session's executions ended.
     *
     * Both sources report each one and they share no identifier for it, so
     * they are counted against each other and never paired: the persisted ones
     * are listed, and an ending that was heard more often than it was kept is
     * a conflict.
     *
     * @return array{entries: array<string, mixed>, conflicts: array<string, mixed>}
     */
    private function executions(string $session, ObservedEvidence $observed, PersistedEvidence $persisted): array
    {
        $kept = [];
        $heard = [];

        foreach ($persisted->records[$session] ?? [] as $record) {
            if ($record->kind === NativeRecord::EXECUTION) {
                $kept[] = $record->toArray();
            }
        }

        foreach ($observed->executions as $execution) {
            if ($execution['session'] === $session
                && $persisted->scope->covers($session, $execution['created'], $execution['position'])) {
                $heard[$execution['outcome']] = ($heard[$execution['outcome']] ?? 0) + 1;
            }
        }

        $counted = array_count_values(array_column($kept, 'outcome'));
        $excess = ($persisted->read[$session] ?? null) === PersistedEvidence::COMPLETE
            && array_filter($heard, fn (int $times, string $outcome) => $times > ($counted[$outcome] ?? 0), ARRAY_FILTER_USE_BOTH) !== [];

        return [
            'entries' => array_filter(['persisted' => $kept, 'observed' => $heard]),
            'conflicts' => $excess ? ['executions' => ['observed' => $heard, 'persisted' => $counted]] : [],
        ];
    }

    /**
     * Tokens the runtime counted for a session that no step of it accounts for.
     *
     * Ordinary, and measured: the runtime generates a title for a session with
     * a model call that is no step and has no record of its own. Only knowable
     * for a session that is this invocation's from its beginning and was read
     * to its end.
     *
     * @param  array<string, int|float>  $totals
     * @return array<string, int>|null
     */
    private function usageOutsideSteps(string $session, array $totals, PersistedEvidence $persisted): ?array
    {
        if ($totals === [] || ($persisted->read[$session] ?? null) !== PersistedEvidence::COMPLETE) {
            return null;
        }

        unset($totals['cost']);

        foreach ($persisted->records[$session] ?? [] as $record) {
            if ($record->kind !== NativeRecord::STEP) {
                continue;
            }

            foreach ($totals as $name => $total) {
                $totals[$name] = $total - ($record->fields[$name] ?? 0);
            }
        }

        return array_filter($totals);
    }
}
