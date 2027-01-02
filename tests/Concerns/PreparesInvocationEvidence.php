<?php

namespace Tests\Concerns;

use App\Enums\EngineeringInvocationState;
use App\Models\EngineeringInvocation;
use App\Models\FactoryRequest;
use App\OpenCode\CollectionOutcome;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\EventJournal;
use App\OpenCode\EvidenceReconciliation;
use App\OpenCode\EvidenceRecord;
use App\OpenCode\InvocationMetrics;
use App\OpenCode\InvocationScope;
use App\OpenCode\NativeRecord;
use App\OpenCode\PersistedEvidence;
use App\OpenCode\PromptSubmission;
use ReflectionClass;

/**
 * One invocation's evidence, made by the real reconciliation from a journal and
 * persisted records written by a test.
 */
trait PreparesInvocationEvidence
{
    private const ID = '01mb76tw4yx0d8ycasrf00yk3z';

    private const ROOT = 'ses_root0001';

    private const ALPHA = 'ses_alpha001';

    private const BETA = 'ses_beta0001';

    private const NESTED = 'ses_nested01';

    private const PROMPT = 'msg_ours';

    private string $directory;

    private string $evidenceId = self::ID;

    private EventJournal $journal;

    private PersistedEvidence $persisted;

    private function prepareEvidence(): void
    {
        $this->directory = sys_get_temp_dir().'/factory-metrics-'.bin2hex(random_bytes(6));

        config()->set('factory.opencode.collection.path', $this->directory);
        config()->set('factory.opencode.reconciliation.path', $this->directory.'/evidence');

        $this->evidenceFor(self::ID);
    }

    /** Begin the evidence of another invocation, beside whatever is already there. */
    private function evidenceFor(string $id): void
    {
        $this->evidenceId = $id;
        $this->journal = EventJournal::create($id);
        $this->persisted = new PersistedEvidence;
        $this->persisted->available = true;
        $this->persisted->boundary = 1000;
    }

    private function discardEvidence(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));
    }

    /**
     * @param  array<int, NativeRecord>  $records
     * @param  array<int, int>  $others
     * @param  array<string, mixed>  $overrides
     */
    private function persistedSession(string $id, ?string $parent, int $input, array $records, ?int $from = null, ?array $others = null, array $overrides = []): void
    {
        [$output, $reasoning, $read, $write] = $others ?? [13, 0, 0, 0];
        $this->persisted->sessions[$id] = NativeRecord::session(array_replace(array_filter([
            'id' => $id, 'parentID' => $parent, 'outcome' => 'succeeded', 'time' => ['created' => 1001, 'updated' => 3000],
            'tokens' => ['input' => $input, 'output' => $output, 'reasoning' => $reasoning, 'cache' => ['read' => $read, 'write' => $write]],
        ]), $overrides));
        $this->persisted->scope->admit(
            $id, $parent === null ? InvocationScope::SUBMITTED : InvocationScope::DELEGATED, from: $from,
        );
        $this->persisted->records[$id] = $records;
        $this->persisted->read[$id] = PersistedEvidence::COMPLETE;
    }

    /** @param  array<string, mixed>  $overrides */
    private function step(string $id, int $created, int $completed, string $agent, string $model, ?int $input, array $overrides = []): NativeRecord
    {
        return $this->message(array_replace([
            'id' => $id, 'type' => 'assistant', 'agent' => $agent, 'model' => ['id' => $model, 'providerID' => 'sim'],
            'finish' => 'stop', 'time' => ['created' => $created, 'completed' => $completed],
            'tokens' => $input === null ? null : [
                'input' => $input, 'output' => 13, 'reasoning' => 0, 'cache' => ['read' => 0, 'write' => 0],
            ],
        ], $overrides));
    }

    /** @param  array<string, mixed>  $message */
    private function message(array $message): NativeRecord
    {
        $record = NativeRecord::message($message);
        $this->assertNotNull($record);

        return $record;
    }

    /** @return array<string, mixed> */
    private function tool(string $call, string $name, string $status, int $ran, ?int $completed, ?string $child = null): array
    {
        return [
            'type' => 'tool', 'id' => $call, 'name' => $name,
            'state' => ['status' => $status, 'metadata' => ['sessionID' => $child]],
            'time' => ['created' => $ran - 1, 'ran' => $ran, 'completed' => $completed],
        ];
    }

    /** @param  array<string, mixed>  $fields */
    private function hear(string $type, string $session, int $created, array $fields = []): void
    {
        $this->journal->append('event', compact('type', 'session', 'created', 'fields'));
    }

    /** @param  array<string, int>  $usage */
    private function hearStep(string $session, string $message, int $from, int $to, array $usage): void
    {
        $this->hear('session.step.started', $session, $from, [
            'message' => $message, 'agent' => 'factory-primary', 'model' => 'primary', 'provider' => 'sim',
        ]);
        $this->hear('session.step.ended', $session, $to, ['message' => $message, 'finish' => 'stop'] + $usage);
    }

    /** @param  array<string, mixed>  $attributes */
    private function invocation(array $attributes = []): EngineeringInvocation
    {
        $at = now()->startOfSecond()->toImmutable();

        $record = (new EngineeringInvocation)->forceFill($attributes + [
            'id' => $this->evidenceId,
            'factory_request_id' => FactoryRequest::factory()->create()->getKey(),
            'workspace_id' => '01MB3CS5HC82WFW5JRPR01NTB4',
            'state' => EngineeringInvocationState::Resolved,
            'agent' => 'factory-primary', 'provider' => 'sim', 'model' => 'primary',
            'prompt' => 'secret-canary-prompt', 'prompt_sha256' => hash('sha256', 'x'), 'prompt_bytes' => 20,
            'native_message_id' => self::PROMPT, 'native_session_id' => self::ROOT,
            'owner' => ['host' => 'elsewhere', 'pid' => 1],
            'submission' => ['elapsed_ms' => 807], 'submission_outcome' => 'accepted',
            'execution' => ['elapsed_ms' => 4100, 'settled_ms' => 2015, 'blocked_on' => []], 'execution_state' => 'completed',
            'created_at' => $at, 'prepared_at' => $at->addSeconds(2), 'server_started_at' => $at->addSeconds(5),
            'ready_at' => $at->addSeconds(9), 'submission_intended_at' => $at->addSeconds(9),
            'submitted_at' => $at->addSeconds(10), 'resolved_at' => $at->addSeconds(20),
        ]);
        $record->save();

        return $record;
    }

    /** @param  array<string, mixed>  $attributes */
    private function reconciled(array $attributes = [], string $collection = CollectionOutcome::COMPLETE): EngineeringInvocation
    {
        $outcome = (new EvidenceReconciliation)->reconcile($this->evidenceId, new PromptSubmission(
            workspaceId: 'workspace',
            outcome: PromptSubmission::ACCEPTED,
            selection: (new ReflectionClass(EngineeringSelection::class))->newInstanceWithoutConstructor(),
            sessionId: self::ROOT,
            continued: (bool) ($attributes['continued_session'] ?? false),
            messageId: self::PROMPT,
        ), $this->persisted);

        $this->assertNotNull($outcome->record);

        return $this->invocation($attributes + [
            'collection_state' => $collection, 'collection' => ['state' => $collection, 'reasons' => []],
            'reconciliation_state' => $outcome->state, 'reconciliation' => $outcome->describe(),
        ]);
    }

    /** @return array<string, mixed> */
    private function report(EngineeringInvocation $record): array
    {
        return InvocationMetrics::of($record, new EvidenceReconciliation);
    }

    /** @return array<int, mixed> */
    private function kept(): array
    {
        return [
            EngineeringInvocation::query()->findOrFail($this->evidenceId)->getAttributes(),
            hash_file('sha256', $this->journal->path),
            hash_file('sha256', EvidenceRecord::pathFor($this->evidenceId)),
        ];
    }
}
