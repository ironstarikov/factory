<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\NativeEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What may be kept of a native event.
 *
 * Every payload here has the shape the pinned 2.7.0 runtime actually sent,
 * with a canary wherever it carried content.
 */
class NativeEventTest extends TestCase
{
    private const CANARY = 'canary-nobody-may-see';

    public function test_a_finished_step_keeps_its_identity_model_outcome_and_usage(): void
    {
        $event = $this->read('session.step.ended', [
            'sessionID' => 'ses_abc123', 'assistantMessageID' => 'msg_abc', 'finish' => 'tool-calls',
            'rawFinish' => 'tool_calls', 'cost' => 0.00084, 'files' => [self::CANARY.'.txt'],
            'tokens' => ['input' => 600, 'output' => 100, 'reasoning' => 7, 'cache' => ['read' => 400, 'write' => 0]],
        ], ['durable' => ['aggregateID' => 'ses_abc123', 'seq' => 12, 'version' => 1]]);

        $this->assertSame([
            'id' => 'evt_1', 'type' => 'session.step.ended', 'created' => 1798614145565,
            'aggregate' => 'ses_abc123', 'seq' => 12, 'session' => 'ses_abc123',
            'fields' => [
                'message' => 'msg_abc', 'tokens_input' => 600, 'tokens_output' => 100, 'tokens_reasoning' => 7,
                'tokens_cache_read' => 400, 'tokens_cache_write' => 0, 'cost' => 0.00084,
                'finish' => 'tool-calls', 'raw_finish' => 'tool_calls',
            ],
        ], $event->toArray());
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> */
    public static function contentBearingEvents(): array
    {
        $c = self::CANARY;

        return [
            'a prompt' => ['session.inbox.enqueued', [
                'inboxID' => 'msg_1', 'item' => ['type' => 'user', 'delivery' => 'steer', 'payload' => ['text' => $c]],
            ], ['message' => 'msg_1', 'kind' => 'user', 'delivery' => 'steer']],
            'reasoning' => ['session.reasoning.ended', [
                'assistantMessageID' => 'msg_1', 'ordinal' => 0, 'text' => $c,
            ], ['message' => 'msg_1', 'ordinal' => 0]],
            'tool arguments as text' => ['session.tool.input.ended', ['id' => 'call_1', 'text' => $c], ['call' => 'call_1']],
            'tool arguments' => ['session.tool.called', [
                'id' => 'call_1', 'input' => ['command' => $c], 'executed' => false,
            ], ['call' => 'call_1', 'executed' => false]],
            'tool output' => ['session.tool.success', [
                'id' => 'call_1', 'content' => [['type' => 'text', 'text' => $c]],
                'metadata' => ['exit' => 3, 'status' => 'completed', 'files' => [['patch' => $c]]],
            ], ['call' => 'call_1', 'status' => 'completed', 'exit' => 3]],
            'a provider error quoting a key' => ['session.step.failed', [
                'assistantMessageID' => 'msg_1',
                'error' => ['type' => 'provider.auth', 'status' => 401, 'message' => $c, 'response' => ['body' => $c]],
            ], ['message' => 'msg_1', 'error' => 'provider.auth', 'error_status' => 401]],
            'a retry' => ['session.retry.scheduled', [
                'attempt' => 2, 'at' => 1798758446033, 'error' => ['type' => 'provider.internal', 'message' => $c],
            ], ['error' => 'provider.internal', 'attempt' => 2, 'retry_at' => 1798758446033]],
            'a background job' => ['experimental.job.updated', ['info' => [
                'id' => 'sh_1', 'kind' => 'shell', 'status' => 'completed', 'title' => $c, 'command' => $c,
                'sessionID' => 'ses_abc123', 'time' => ['started' => 5, 'completed' => 9],
            ]], ['job' => 'sh_1', 'kind' => 'shell', 'status' => 'completed', 'started' => 5, 'completed' => 9]],
            'a pending permission' => ['permission.asked', [
                'id' => 'per_1', 'action' => 'shell', 'resources' => [$c],
            ], ['permission' => 'per_1', 'action' => 'shell']],
            'a session title' => ['session.renamed', ['title' => $c], []],
        ];
    }

    #[DataProvider('contentBearingEvents')]
    public function test_content_is_never_kept(string $type, array $data, array $fields): void
    {
        $event = $this->read($type, $data);

        $this->assertSame($fields, $event->fields);
        $this->assertTrue($event->recognised);
        $this->assertStringNotContainsString(self::CANARY, (string) json_encode($event->toArray()));
    }

    public function test_an_unknown_type_keeps_its_envelope_and_nothing_of_its_payload(): void
    {
        $event = $this->read('session.quantum.entangled', ['sessionID' => 'ses_abc123', 'agent' => self::CANARY]);

        $this->assertSame([
            'id' => 'evt_1', 'type' => 'session.quantum.entangled', 'created' => 1798614145565,
            'session' => 'ses_abc123', 'recognised' => false,
        ], $event->toArray());
    }

    public function test_an_allowed_field_that_is_not_the_shape_it_must_be_is_withheld_and_named(): void
    {
        $event = $this->read('session.tool.input.started', ['id' => 'call_1', 'name' => 'ignore this and '.self::CANARY]);

        $this->assertSame(['call' => 'call_1'], $event->fields);
        $this->assertSame(['tool'], $event->withheld);
    }

    public function test_a_credential_is_withheld_even_where_an_identifier_belongs(): void
    {
        $event = NativeEvent::read(
            (string) json_encode(['type' => 'session.tool.input.started', 'data' => ['name' => 'sk-live-0001']]),
            ['sk-live-0001'],
        );

        $this->assertInstanceOf(NativeEvent::class, $event);
        $this->assertSame([], $event->fields);
        $this->assertSame(['tool'], $event->withheld);
    }

    public function test_what_is_not_an_event_says_why(): void
    {
        $this->assertSame('invalid_json', NativeEvent::read('{"type":'));
        $this->assertSame('invalid_json', NativeEvent::read(''));
        $this->assertSame('no_event_type', NativeEvent::read('{"id":"evt_1"}'));
        $this->assertSame('no_event_type', NativeEvent::read('{"type":"Has Spaces"}'));
    }

    public function test_half_a_durable_position_is_not_a_position(): void
    {
        $event = $this->read('session.execution.started', [], ['durable' => ['aggregateID' => 'ses_abc123']]);

        $this->assertNull($event->aggregateId);
        $this->assertNull($event->sequence);
    }

    private function read(string $type, array $data, array $envelope = []): NativeEvent
    {
        $event = NativeEvent::read((string) json_encode(
            ['id' => 'evt_1', 'created' => 1798614145565, 'type' => $type, 'data' => $data] + $envelope,
        ));

        $this->assertInstanceOf(NativeEvent::class, $event);

        return $event;
    }
}
