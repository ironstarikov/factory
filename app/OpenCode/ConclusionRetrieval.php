<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use Throwable;

/**
 * Reads the conclusion an invocation was asked for out of its final message.
 *
 * Which message that is comes from what {@see EvidenceRecovery} has already
 * attributed: the last model step of the root session after this invocation's
 * own submission, in a session that was read in full and that nobody submitted
 * to afterwards. A subagent's answer is in another session and is never it.
 *
 * One request, to the server that is still there. Everything in the answer
 * except the delimited object is dropped here. It never raises, and whatever it
 * cannot establish is a reason and not a conclusion.
 */
class ConclusionRetrieval
{
    public const OPENING = '<factory-conclusion>';

    public const CLOSING = '</factory-conclusion>';

    /** The most an agent may report, in bytes. */
    public const MAXIMUM_BYTES = 32768;

    /** How far back the final message is looked for. Only notices can follow it. */
    private const RECENT = 10;

    public function __construct(
        private readonly NativeSessions $sessions,
        private readonly OpenCodeConfiguration $configuration,
    ) {}

    public function retrieve(
        PreparedWorkspace $prepared,
        RunningServer $running,
        PromptSubmission $submission,
        PersistedEvidence $persisted,
    ): InvocationConclusion {
        $commands = $this->commandsSucceeded($persisted);
        $root = (string) $submission->sessionId;
        $final = array_find(
            array_reverse($persisted->records[$root] ?? []),
            fn (NativeRecord $record): bool => $record->kind === NativeRecord::STEP,
        );

        if ($final === null
            || ($persisted->read[$root] ?? null) !== PersistedEvidence::COMPLETE
            || isset($persisted->unattributed[$root])
            || ($final->fields['finish'] ?? null) !== 'stop'
            || isset($final->fields['error'])) {
            return InvocationConclusion::unavailable(InvocationConclusion::NOT_ATTRIBUTABLE, $commands);
        }

        try {
            $message = array_find(
                $this->sessions->recent($prepared, $running, $root, self::RECENT),
                fn (SessionMessage $message): bool => $message->id === $final->id && $message->type === 'assistant',
            );
            $secrets = $this->configuration->deliveredSecrets($running->connection);
        } catch (Throwable) {
            return InvocationConclusion::unavailable(InvocationConclusion::NOT_READ, $commands);
        }

        if ($message === null || ($message->agent !== null && $message->agent !== $submission->selection->agent)) {
            return InvocationConclusion::unavailable(InvocationConclusion::NOT_ATTRIBUTABLE, $commands);
        }

        return self::parse($message->text, $secrets, $commands);
    }

    /** @param  array<int, string>  $secrets  Values that may not be kept, wherever they turn up. */
    public static function parse(string $text, array $secrets = [], int $commandsSucceeded = 0): InvocationConclusion
    {
        $unavailable = fn (string $because) => InvocationConclusion::unavailable($because, $commandsSucceeded);
        $opened = substr_count($text, self::OPENING);
        $closed = substr_count($text, self::CLOSING);

        if ($opened === 0 && $closed === 0) {
            return $unavailable(InvocationConclusion::MISSING);
        }

        if ($opened > 1 || $closed > 1) {
            return $unavailable(InvocationConclusion::AMBIGUOUS);
        }

        $from = strpos($text, self::OPENING);
        $to = strpos($text, self::CLOSING);

        if ($from === false || $to === false || $to < $from) {
            return $unavailable(InvocationConclusion::MALFORMED);
        }

        $from += strlen(self::OPENING);
        $json = trim(substr($text, $from, $to - $from));

        if (strlen($json) > self::MAXIMUM_BYTES) {
            return $unavailable(InvocationConclusion::TOO_LARGE);
        }

        // A code fence around it is a habit of models and changes nothing.
        $json = preg_replace('/\A```(?:json)?\s*\n(.*)\n\s*```\z/s', '$1', $json) ?? $json;
        $content = json_decode($json, true, 8);

        if (! is_array($content) || ! str_starts_with(ltrim($json), '{')) {
            return $unavailable(InvocationConclusion::MALFORMED);
        }

        // As it was written and as it decodes: an escape is not a disguise.
        $values = [$json];
        array_walk_recursive($content, function (mixed $value) use (&$values): void {
            $values[] = (string) $value;
        });

        foreach ($secrets as $secret) {
            if ($secret !== '' && array_any($values, fn (string $value): bool => str_contains($value, $secret))) {
                return $unavailable(InvocationConclusion::WITHHELD);
            }
        }

        return InvocationConclusion::reported($content, $commandsSucceeded);
    }

    private function commandsSucceeded(PersistedEvidence $persisted): int
    {
        $succeeded = 0;

        foreach ($persisted->records as $records) {
            foreach ($records as $record) {
                $succeeded += count(array_filter($record->tools, fn (array $tool): bool => ($tool['tool'] ?? null) === 'shell'
                    && ($tool['status'] ?? null) === 'completed'
                    && ($tool['exit'] ?? null) === 0));
            }
        }

        return $succeeded;
    }
}
