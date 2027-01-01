<?php

namespace App\OpenCode;

/**
 * What one invocation's event journal says happened, folded to the things that
 * also have a persisted form: sessions, model steps, tool calls and how
 * executions ended.
 *
 * The journal is read and never written. Several events describe one step, so
 * each is keyed by the runtime's own identifiers and gathers what they said.
 * Whose work any of it was is not decided here.
 */
final class ObservedEvidence
{
    /** Sessions whose creation was seen. @var array<string, array<string, mixed>> */
    public array $sessions = [];

    /** Every session any event named. @var array<string, true> */
    public array $seen = [];

    /** @var array<string, array<string, mixed>> */
    public array $steps = [];

    /** @var array<string, array<string, mixed>> */
    public array $tools = [];

    /** @var array<int, array{session: string, outcome: string, created: int|null, position: int}> */
    public array $executions = [];

    /** Where each submission was delivered: session => position => message. @var array<string, array<int, string>> */
    public array $submissions = [];

    /**
     * Every permission the runtime asked a human for. Not persisted anywhere
     * the Factory reads, so these events are the only account of them.
     *
     * @var array<string, array{session: string, created: int|null, position: int, settled: string|null}>
     */
    public array $permissions = [];

    private function __construct() {}

    public static function of(string $invocationId): self
    {
        $observed = new self;

        foreach (EventJournal::read(EventJournal::pathFor($invocationId)) as $position => $record) {
            if (($record['record'] ?? null) === 'event' && is_string($record['session'] ?? null)) {
                $observed->consider($record, $position);
            }
        }

        return $observed;
    }

    /** A step's identity in both sources. */
    public static function stepKey(string $session, string $message): string
    {
        return $session.' '.$message;
    }

    /**
     * A tool call's identity in both sources.
     *
     * The call identifier is the provider's and need only be unique within one
     * answer, so it means nothing without the step that made it.
     */
    public static function toolKey(string $session, string $message, string $call): string
    {
        return $session.' '.$message.' '.$call;
    }

    /** @param  array<string, mixed>  $event */
    private function consider(array $event, int $position): void
    {
        $type = (string) ($event['type'] ?? '');
        $session = $event['session'];
        $fields = (array) ($event['fields'] ?? []);
        $at = ['session' => $session, 'created' => $event['created'] ?? null, 'position' => $position];

        $this->seen[$session] = true;

        if ($type === 'session.created') {
            $this->sessions[$session] ??= $at + $fields;
        } elseif ($type === 'session.inbox.enqueued' && ($fields['kind'] ?? null) === 'user') {
            $this->submissions[$session][$position] = (string) ($fields['message'] ?? '');
        } elseif (preg_match('/^session\.execution\.(succeeded|failed|interrupted)$/D', $type, $matches) === 1) {
            $this->executions[] = $at + ['outcome' => $matches[1]];
        } elseif (isset($fields['permission']) && str_starts_with($type, 'permission.')) {
            $this->permissions[$fields['permission']] ??= $at + ['settled' => null];

            if ($type !== 'permission.asked') {
                $this->permissions[$fields['permission']]['settled'] = $fields['reply'] ?? 'rejected';
            }
        } elseif (isset($fields['message']) && str_starts_with($type, 'session.tool.')) {
            if (isset($fields['call'])) {
                $this->tool($type, $at, $fields);
            }
        } elseif (isset($fields['message'])
            && (str_starts_with($type, 'session.step.') || $type === 'session.retry.scheduled')) {
            $this->step($type, $at, $fields);
        }
    }

    /**
     * @param  array<string, mixed>  $at
     * @param  array<string, mixed>  $fields
     */
    private function step(string $type, array $at, array $fields): void
    {
        $key = self::stepKey($at['session'], $fields['message']);
        $step = $this->steps[$key] ?? $at + ['id' => $fields['message'], 'retries' => 0, 'events' => [], 'fields' => []];

        if ($type === 'session.retry.scheduled') {
            // Its error is that attempt's and not the step's.
            $step['retries']++;
        } else {
            $step['events'][] = substr($type, strlen('session.step.'));
            $step['times'] = match ($type) {
                // The last one: a step that was retried began again.
                'session.step.started' => ['started' => $at['created']],
                'session.step.ended', 'session.step.failed' => ['ended' => $at['created']],
                default => [],
            } + ($step['times'] ?? []);
            $step['fields'] = array_diff_key($fields, ['message' => true, 'started' => true]) + $step['fields'];
        }

        $this->steps[$key] = $step;
    }

    /**
     * @param  array<string, mixed>  $at
     * @param  array<string, mixed>  $fields
     */
    private function tool(string $type, array $at, array $fields): void
    {
        $key = self::toolKey($at['session'], $fields['message'], $fields['call']);
        $tool = $this->tools[$key]
            ?? $at + ['id' => $fields['call'], 'step' => $fields['message'], 'events' => [], 'fields' => []];

        // The status an event carries is the tool's own idea of its job — a
        // delegation "succeeds" while its session is "running" — so how the
        // call ended is read from which event ended it.
        $fields = array_diff_key($fields, ['message' => true, 'call' => true, 'status' => true]);
        $status = match ($type) {
            'session.tool.success' => ['status' => 'completed'],
            'session.tool.failed' => ['status' => 'error'],
            default => [],
        };

        $tool['events'][] = substr($type, strlen('session.tool.'));
        $tool['times'] = match ($type) {
            'session.tool.called' => ['started' => $at['created']],
            'session.tool.success', 'session.tool.failed' => ['ended' => $at['created']],
            default => [],
        } + ($tool['times'] ?? []);
        $tool['fields'] = $status + $fields + $tool['fields'];

        $this->tools[$key] = $tool;
    }
}
