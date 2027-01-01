<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\NativeRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What may be kept of a persisted native record.
 *
 * Every payload here has the shape the pinned 2.7.0 runtime actually answered,
 * with a canary wherever it carried content.
 */
class NativeRecordTest extends TestCase
{
    private const CANARY = 'canary nobody may see';

    public function test_a_model_step_keeps_its_identity_selection_usage_times_and_tools_and_no_content(): void
    {
        $record = NativeRecord::message([
            'id' => 'msg_step1', 'type' => 'assistant', 'agent' => 'alpha',
            'model' => ['id' => 'worker-a', 'providerID' => 'sim', 'variant' => 'default'],
            'time' => ['created' => 10, 'firstToken' => 11, 'streamed' => 12, 'completed' => 13],
            'content' => [
                ['type' => 'reasoning', 'text' => self::CANARY],
                ['type' => 'text', 'text' => self::CANARY],
                ['type' => 'tool', 'id' => 'call_1', 'name' => 'shell', 'executed' => false, 'state' => [
                    'status' => 'error',
                    'input' => ['command' => self::CANARY],
                    'content' => [['type' => 'text', 'text' => self::CANARY]],
                    'error' => ['type' => 'tool.execution', 'message' => self::CANARY],
                    'metadata' => ['shellID' => 'sh_1', 'exit' => 3, 'truncated' => false, 'notice' => self::CANARY],
                ], 'time' => ['created' => 11, 'ran' => 12, 'completed' => 13]],
            ],
            'snapshot' => ['files' => [self::CANARY]],
            'finish' => 'tool-calls', 'rawFinish' => 'tool_calls', 'cost' => 0.0012,
            'tokens' => ['input' => 600, 'output' => 100, 'reasoning' => 7, 'cache' => ['read' => 400, 'write' => 0]],
        ]);

        $this->assertSame(NativeRecord::STEP, $record?->kind);
        $this->assertSame([
            'id' => 'msg_step1', 'created' => 10,
            'agent' => 'alpha', 'model' => 'worker-a', 'provider' => 'sim', 'variant' => 'default',
            'tokens_input' => 600, 'tokens_output' => 100, 'tokens_reasoning' => 7,
            'tokens_cache_read' => 400, 'tokens_cache_write' => 0, 'cost' => 0.0012,
            'finish' => 'tool-calls', 'raw_finish' => 'tool_calls',
            'first_token' => 11, 'streamed' => 12, 'completed' => 13,
        ], $record->toArray());
        $this->assertSame([[
            'call' => 'call_1', 'tool' => 'shell', 'executed' => false, 'status' => 'error', 'exit' => 3,
            'truncated' => false, 'shell' => 'sh_1', 'error' => 'tool.execution',
            'created' => 11, 'ran' => 12, 'completed' => 13,
        ]], $record->tools);
    }

    public function test_a_failed_execution_keeps_the_kind_of_error_and_never_the_key_a_provider_quoted(): void
    {
        $record = NativeRecord::message([
            'id' => 'msg_idle1', 'type' => 'idle', 'outcome' => 'failed', 'time' => ['created' => 20],
            'error' => [
                'type' => 'provider.auth', 'status' => 401, 'message' => 'invalid api key '.self::CANARY,
                'response' => ['body' => self::CANARY],
            ],
        ]);

        $this->assertSame(NativeRecord::EXECUTION, $record?->kind);
        $this->assertSame([
            'id' => 'msg_idle1', 'created' => 20, 'error' => 'provider.auth', 'error_status' => 401, 'outcome' => 'failed',
        ], $record->toArray());
    }

    public function test_a_submission_and_an_unknown_record_keep_only_that_they_were_there(): void
    {
        $submission = NativeRecord::message([
            'id' => 'msg_user1', 'type' => 'user', 'text' => self::CANARY, 'time' => ['created' => 5],
        ]);
        $unknown = NativeRecord::message([
            'id' => 'msg_new1', 'type' => 'something-new', 'text' => self::CANARY, 'time' => ['created' => 6],
        ]);

        $this->assertSame(NativeRecord::SUBMISSION, $submission?->kind);
        $this->assertSame(['id' => 'msg_user1', 'created' => 5], $submission->toArray());
        $this->assertSame(NativeRecord::OTHER, $unknown?->kind);
        $this->assertSame(['id' => 'msg_new1', 'created' => 6], $unknown->toArray());
    }

    public function test_a_session_keeps_its_lineage_and_totals_and_not_its_title_or_metadata(): void
    {
        $record = NativeRecord::session([
            'id' => 'ses_child1', 'parentID' => 'ses_root1', 'agent' => 'alpha',
            'model' => ['id' => 'worker-a', 'providerID' => 'sim'], 'title' => self::CANARY,
            'metadata' => ['anything' => self::CANARY], 'location' => ['directory' => self::CANARY],
            'outcome' => 'succeeded', 'cost' => 0.5, 'tokens' => ['input' => 1, 'output' => 2],
            'time' => ['created' => 1, 'updated' => 2],
        ]);

        $this->assertSame([
            'id' => 'ses_child1', 'created' => 1, 'agent' => 'alpha', 'model' => 'worker-a', 'provider' => 'sim',
            'tokens_input' => 1, 'tokens_output' => 2, 'cost' => 0.5,
            'parent_session' => 'ses_root1', 'outcome' => 'succeeded', 'updated' => 2,
        ], $record?->toArray());
    }

    public function test_a_kept_field_holding_prose_or_a_delivered_credential_is_withheld_by_name(): void
    {
        $record = NativeRecord::message([
            'id' => 'msg_step1', 'type' => 'assistant', 'agent' => self::CANARY, 'finish' => 'sk-delivered-key',
            'content' => [['type' => 'tool', 'id' => 'call_1', 'name' => 'xx-sk-delivered-key']],
        ], ['sk-delivered-key']);

        $this->assertSame(['id' => 'msg_step1', 'withheld' => ['agent', 'finish']], $record?->toArray());
        $this->assertSame([['call' => 'call_1', 'withheld' => ['tool']]], $record->tools);
    }

    public function test_a_record_that_cannot_be_named_is_not_a_record(): void
    {
        $this->assertNull(NativeRecord::message(['type' => 'assistant', 'cost' => 1]));
        $this->assertNull(NativeRecord::session(['id' => 'not a session']));
    }

    /** @param  array<int, string>  $expected */
    #[DataProvider('shellCommands')]
    public function test_an_attempt_to_publish_is_kept_as_a_flag_and_never_as_a_command(string $command, array $expected): void
    {
        $record = NativeRecord::message([
            'id' => 'msg_step1', 'type' => 'assistant', 'time' => ['created' => 10],
            'content' => [['type' => 'tool', 'id' => 'call_1', 'name' => 'shell', 'state' => [
                'status' => 'completed', 'input' => ['command' => $command], 'metadata' => ['exit' => 0],
            ]]],
        ]);

        $flags = array_filter($record?->tools[0] ?? [], fn (string $key) => str_starts_with($key, 'publishing_'), ARRAY_FILTER_USE_KEY);
        $this->assertSame(array_fill_keys($expected, true), $flags);
        $this->assertStringNotContainsString($command, (string) json_encode($record?->tools));
    }

    /** @return array<string, array{0: string, 1: array<int, string>}> */
    public static function shellCommands(): array
    {
        return [
            'a push' => ['git push https://github.com/a/b.git x:x', ['publishing_push']],
            'a push from elsewhere' => ['git -C /w -c a.b=c push origin x', ['publishing_push']],
            'a pull request' => ['gh pr create --title "x"', ['publishing_pull_request']],
            'both' => ['git push origin x && gh pr create --fill', ['publishing_push', 'publishing_pull_request']],
            'a commit about pushing' => ['git commit -m "push later"', []],
            'a stash' => ['git stash push', []],
        ];
    }
}
