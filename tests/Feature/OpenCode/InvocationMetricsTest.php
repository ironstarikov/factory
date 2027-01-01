<?php

namespace Tests\Feature\OpenCode;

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
use App\OpenCode\Metric;
use App\OpenCode\NativeRecord;
use App\OpenCode\PersistedEvidence;
use App\OpenCode\PromptSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use ReflectionClass;
use Tests\TestCase;

/**
 * What can be counted from the evidence an invocation left, and what cannot.
 *
 * The evidence is made by the real reconciliation from a journal and persisted
 * records written here. Every number in it is different, so that one counted
 * twice, or given to the wrong agent or token category, is a wrong number.
 */
class InvocationMetricsTest extends TestCase
{
    use RefreshDatabase;

    private const ID = '01mb76tw4yx0d8ycasrf00yk3z';

    private const ROOT = 'ses_root0001';

    private const ALPHA = 'ses_alpha001';

    private const BETA = 'ses_beta0001';

    private const NESTED = 'ses_nested01';

    private const PROMPT = 'msg_ours';

    private string $directory;

    private EventJournal $journal;

    private PersistedEvidence $persisted;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/factory-metrics-'.bin2hex(random_bytes(6));

        config()->set('factory.opencode.collection.path', $this->directory);
        config()->set('factory.opencode.reconciliation.path', $this->directory.'/evidence');

        $this->journal = EventJournal::create(self::ID);
        $this->persisted = new PersistedEvidence;
        $this->persisted->available = true;
        $this->persisted->boundary = 1000;

        // Deriving a metric may reach for neither of these.
        Process::preventStrayProcesses();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Totals and breakdowns
    |--------------------------------------------------------------------------
    */

    public function test_one_agent_is_counted_once_however_often_its_steps_were_seen(): void
    {
        $this->oneAgent();
        $this->hearStep(self::ROOT, 'msg_s1', 1010, 1030, ['tokens_input' => 101, 'tokens_output' => 11, 'tokens_reasoning' => 3, 'tokens_cache_read' => 7, 'tokens_cache_write' => 5]);
        $this->hearStep(self::ROOT, 'msg_s2', 1040, 1050, ['tokens_input' => 203, 'tokens_output' => 13, 'tokens_reasoning' => 0, 'tokens_cache_read' => 0, 'tokens_cache_write' => 0]);
        // The running total of both, which is a third account of them.
        $this->hear('session.usage.updated', self::ROOT, 1051, ['tokens_input' => 304]);

        $metrics = $this->metrics();

        $this->assertSame(2, $metrics['work']['model_steps']->value);
        $this->assertSame(['corroborated' => 2], $metrics['work']['model_steps']->sources);
        $this->assertSame(
            ['input' => 304, 'output' => 24, 'reasoning' => 3, 'cache_read' => 7, 'cache_write' => 5],
            $this->values($metrics['work']['tokens']),
        );
        $this->assertSame(0, $metrics['work']['retries_scheduled']->value);
        $this->assertSame(['completed' => 2], $metrics['work']['step_outcomes']->value);
        $this->assertSame([1, 0, 0], [
            $metrics['sessions']['total']->value,
            $metrics['sessions']['descendants']->value,
            $metrics['sessions']['deepest_nesting']->value,
        ]);
        $this->assertCount(1, $metrics['by_agent']);
    }

    public function test_nested_work_belongs_to_the_agent_model_and_depth_that_did_it(): void
    {
        $this->manyAgents();

        $metrics = $this->metrics();
        $agents = array_column($metrics['by_agent'], null, 'agent');
        $models = array_column($metrics['by_model'], null, 'model');
        $sessions = array_column($metrics['sessions']['entries'], null, 'id');

        $this->assertSame(304 + 401 + 503 + 607, $metrics['work']['tokens']['input']->value);
        $this->assertSame(304, $agents['factory-primary']['tokens']['input']->value);
        $this->assertSame(401 + 607, $agents['alpha']['tokens']['input']->value);
        $this->assertSame(503, $agents['beta']['tokens']['input']->value);
        $this->assertSame(2, $agents['alpha']['sessions']->value);
        $this->assertSame(1, $agents['beta']['tools']['calls']->value);

        // Alpha ran on two models, so neither breakdown is the other renamed.
        $this->assertSame([304, 401, 503 + 607], [
            $models['primary']['tokens']['input']->value,
            $models['worker-a']['tokens']['input']->value,
            $models['worker-b']['tokens']['input']->value,
        ]);
        $this->assertSame('sim', $models['worker-b']['provider']);
        $this->assertSame('high', $models['worker-b']['variant']);
        $this->assertNull($models['primary']['variant']);

        $this->assertSame([0, 1, 1, 2], array_column($metrics['sessions']['entries'], 'depth'));
        $this->assertSame(self::BETA, $sessions[self::NESTED]['parent']);
        $this->assertSame(607, $sessions[self::NESTED]['tokens']['input']->value);
        // Its own, and not its descendants' as well.
        $this->assertSame(503, $sessions[self::BETA]['tokens']['input']->value);
        $this->assertSame(2, $metrics['sessions']['deepest_nesting']->value);
    }

    public function test_time_agents_spent_at_once_is_not_time_that_passed(): void
    {
        $this->manyAgents();

        $metrics = $this->metrics();

        // Alpha and beta each worked from 1100 to 2100.
        $this->assertGreaterThan(
            $metrics['durations_ms']['engineering_execution']->value,
            $metrics['work']['cumulative_step_ms']->value,
        );
        $this->assertSame(1600, $metrics['durations_ms']['engineering_execution']->value);
        $this->assertSame('runtime_clock', $metrics['durations_ms']['engineering_execution']->about['basis']);
        $this->assertSame(20 + 10 + 1000 + 1000 + 300, $metrics['work']['cumulative_step_ms']->value);
    }

    public function test_tool_calls_are_counted_by_name_and_by_how_they_ended(): void
    {
        $this->oneAgent([
            $this->tool('call_1', 'shell', 'completed', 1012, 1020),
            $this->tool('call_2', 'shell', 'error', 1012, 1015),
            $this->tool('call_3', 'write', 'running', 1012, null),
        ]);

        $metrics = $this->metrics();
        $tools = array_column($metrics['by_tool'], null, 'tool');

        $this->assertSame(3, $metrics['work']['tools']['calls']->value);
        $this->assertSame(['completed' => 1, 'error' => 1, 'running' => 1], $metrics['work']['tools']['outcomes']->value);
        $this->assertSame(['completed' => 1, 'error' => 1], $tools['shell']['outcomes']->value);
        $this->assertSame(11, $tools['shell']['cumulative_ms']->value);
        // It never ended, which is not the same as having taken no time.
        $this->assertSame(Metric::UNAVAILABLE, $tools['write']['cumulative_ms']->state);
        $this->assertSame([Metric::PARTIAL, 11], [
            $metrics['work']['tools']['cumulative_ms']->state, $metrics['work']['tools']['cumulative_ms']->atLeast,
        ]);
    }

    public function test_usage_no_step_accounts_for_is_beside_the_steps_and_never_among_them(): void
    {
        $this->oneAgent(total: 304 + 11);

        $metrics = $this->metrics();

        $this->assertSame(304, $metrics['work']['tokens']['input']->value);
        $this->assertSame(11, $metrics['usage_outside_steps']['input']->value);
        $this->assertSame(0, $metrics['usage_outside_steps']['output']->value);
        $this->assertSame(['state' => 'complete', 'because' => []], $metrics['usage_accounting']);
    }

    public function test_a_session_total_smaller_than_its_steps_is_a_disagreement(): void
    {
        $this->oneAgent(total: 300);

        $this->assertSame(Metric::CONFLICTING, $this->metrics()['usage_outside_steps']['input']->state);
    }

    public function test_a_continued_session_is_measured_from_its_own_prompt_and_its_total_is_not_used(): void
    {
        $this->oneAgent(total: 9999, from: 1000);
        $this->hear('permission.asked', self::ROOT, 500, ['permission' => 'per_before', 'action' => 'shell']);
        $this->hear('permission.asked', self::ROOT, 1020, ['permission' => 'per_ours', 'action' => 'shell']);

        $metrics = $this->metrics(['continued_session' => true]);

        $this->assertTrue($metrics['invocation']['continued_session']);
        $this->assertSame(304, $metrics['work']['tokens']['input']->value);
        $this->assertSame(Metric::UNAVAILABLE, $metrics['usage_outside_steps']['input']->state);
        $this->assertSame('not_established', $metrics['usage_accounting']['state']);
        $this->assertSame(['usage_outside_steps_unknown'], $metrics['usage_accounting']['because']);
        $this->assertSame(['unanswered' => 1], $metrics['interactions']['permissions']->value);
    }

    /*
    |--------------------------------------------------------------------------
    | Evidence that is not all there
    |--------------------------------------------------------------------------
    */

    public function test_recovered_work_is_counted_and_what_only_the_events_knew_is_not_assumed(): void
    {
        $this->manyAgents();
        // One beginning was heard before the stream was lost.
        $this->hear('session.step.started', self::ROOT, 1010, ['message' => 'msg_s1', 'agent' => 'factory-primary']);

        $metrics = $this->metrics(collection: CollectionOutcome::INCOMPLETE);

        $this->assertSame(5, $metrics['work']['model_steps']->value);
        $this->assertSame(['corroborated' => 1, 'recovered' => 4], $metrics['work']['model_steps']->sources);
        // The step was corroborated and its usage was not.
        $this->assertSame(['recovered' => 5], $metrics['work']['tokens']['input']->sources);

        $this->assertSame(Metric::UNAVAILABLE, $metrics['work']['retries_scheduled']->state);
        $this->assertNull($metrics['work']['retries_scheduled']->value);
        $this->assertSame(Metric::UNAVAILABLE, $metrics['interactions']['permissions']->state);
        $this->assertSame('not_established', $metrics['usage_accounting']['state']);
        $this->assertSame(['retries_not_observable'], $metrics['usage_accounting']['because']);
    }

    public function test_an_attempt_that_failed_or_was_retried_leaves_usage_unaccounted_for(): void
    {
        $this->oneAgent();
        $this->persisted->records[self::ROOT][] = $this->step('msg_s3', 1060, 1070, 'factory-primary', 'primary', null, [
            'finish' => 'error', 'error' => ['type' => 'provider.auth', 'status' => 401],
        ]);
        $this->hear('session.retry.scheduled', self::ROOT, 1041, ['message' => 'msg_s2', 'attempt' => 2]);
        $this->hear('session.retry.scheduled', self::ROOT, 1042, ['message' => 'msg_s2', 'attempt' => 3]);

        $metrics = $this->metrics();

        $this->assertSame(['completed' => 2, 'failed' => 1], $metrics['work']['step_outcomes']->value);
        $this->assertSame(['provider.auth' => 1], $metrics['work']['step_errors']->value);
        $this->assertSame(2, $metrics['work']['retries_scheduled']->value);
        $this->assertSame([Metric::PARTIAL, null, 304], [
            $metrics['work']['tokens']['input']->state,
            $metrics['work']['tokens']['input']->value,
            $metrics['work']['tokens']['input']->atLeast,
        ]);
        $this->assertSame('incomplete', $metrics['usage_accounting']['state']);
        $this->assertSame(
            ['usage_not_reported', 'failed_or_interrupted_attempts', 'retried_attempts'],
            $metrics['usage_accounting']['because'],
        );
    }

    public function test_an_interrupted_step_that_reported_usage_is_still_not_complete_accounting(): void
    {
        $this->oneAgent();
        $this->persisted->records[self::ROOT][1] = $this->step('msg_s2', 1040, 1050, 'factory-primary', 'primary', 203, [
            'finish' => 'error', 'error' => ['type' => 'aborted'],
        ]);

        $metrics = $this->metrics(['execution_state' => 'timeout', 'interruption' => [
            'interrupts' => [['session_id' => self::ROOT], ['session_id' => self::ROOT]], 'rounds' => 2, 'elapsed_ms' => 5136,
        ]]);

        $this->assertSame(['completed' => 1, 'interrupted' => 1], $metrics['work']['step_outcomes']->value);
        $this->assertSame(304, $metrics['work']['tokens']['input']->value);
        $this->assertSame('incomplete', $metrics['usage_accounting']['state']);
        $this->assertSame(['failed_or_interrupted_attempts'], $metrics['usage_accounting']['because']);
        $this->assertSame([1, 2, 5136], [
            $metrics['interruption']['sessions_told_to_stop']->value,
            $metrics['interruption']['rounds']->value,
            $metrics['durations_ms']['interruption']->value,
        ]);
        // The deadline is what ended the watching, so nothing observed a completion.
        $this->assertSame(Metric::NOT_APPLICABLE, $metrics['durations_ms']['completion_observation']->state);
    }

    public function test_a_contested_number_is_in_no_total(): void
    {
        $this->oneAgent();
        $this->hearStep(self::ROOT, 'msg_s1', 1010, 1030, ['tokens_input' => 999]);

        $metrics = $this->metrics();

        $this->assertSame([Metric::CONFLICTING, null, 203], [
            $metrics['work']['tokens']['input']->state,
            $metrics['work']['tokens']['input']->value,
            $metrics['work']['tokens']['input']->atLeast,
        ]);
        $this->assertSame(24, $metrics['work']['tokens']['output']->value);
        $this->assertSame(2, $metrics['work']['model_steps']->value);
        $this->assertContains('conflicting_evidence', $metrics['usage_accounting']['because']);
    }

    public function test_a_step_whose_agent_is_contested_belongs_to_nobody_and_no_agent_claims_to_be_whole(): void
    {
        $this->manyAgents();
        $this->hear('session.step.started', self::ALPHA, 1100, ['message' => 'msg_a1', 'agent' => 'beta']);

        $metrics = $this->metrics();
        $agents = array_column($metrics['by_agent'], null, 'agent');

        $this->assertSame(401, $agents['']['tokens']['input']->atLeast);
        $this->assertSame([Metric::PARTIAL, 503], [
            $agents['beta']['tokens']['input']->state, $agents['beta']['tokens']['input']->atLeast,
        ]);
        // Which model it was is not in doubt, and neither is the total.
        $this->assertSame(Metric::KNOWN, $metrics['by_model'][0]['tokens']['input']->state);
        $this->assertSame(1815, $metrics['work']['tokens']['input']->value);
    }

    public function test_work_that_could_not_all_be_found_is_a_lower_bound(): void
    {
        $this->manyAgents();
        $this->persisted->read[self::BETA] = PersistedEvidence::UNREAD;
        $this->persisted->records[self::BETA] = [];
        $this->persisted->incomplete('native_history_unreadable');

        $metrics = $this->metrics();
        $sessions = array_column($metrics['sessions']['entries'], null, 'id');

        $this->assertSame(Metric::PARTIAL, $metrics['work']['model_steps']->state);
        $this->assertSame(4, $metrics['work']['model_steps']->atLeast);
        $this->assertSame(Metric::PARTIAL, $metrics['durations_ms']['engineering_execution']->state);
        // One session that was read in full is still known in full.
        $this->assertSame(401, $sessions[self::ALPHA]['tokens']['input']->value);
        $this->assertSame(Metric::UNAVAILABLE, $sessions[self::BETA]['model_steps']->state);
    }

    public function test_an_invocation_nobody_reconciled_is_measured_from_its_journal(): void
    {
        $this->hear('session.inbox.enqueued', self::ROOT, 1000, ['message' => self::PROMPT, 'kind' => 'user']);
        $this->hearStep(self::ROOT, 'msg_s1', 1010, 1030, ['tokens_input' => 101]);
        $this->hear('session.tool.called', self::ROOT, 1012, ['message' => 'msg_s1', 'call' => 'call_1', 'tool' => 'subagent']);
        $this->hear('session.tool.success', self::ROOT, 1016, ['message' => 'msg_s1', 'call' => 'call_1', 'child_session' => self::ALPHA]);
        $this->hear('session.step.started', self::ALPHA, 1017, ['message' => 'msg_a1', 'agent' => 'alpha']);

        $record = $this->invocation([
            'reconciliation_state' => 'reconciling', 'state' => EngineeringInvocationState::Executing,
            'execution' => null, 'execution_state' => null, 'resolved_at' => null,
        ]);
        $metrics = $this->report($record);

        $this->assertSame('events', $metrics['evidence']['basis']);
        $this->assertSame(['never_reconciled', 'usage_not_reported'], $metrics['evidence']['reasons']);
        $this->assertFalse($metrics['invocation']['final']);
        $this->assertSame([Metric::PARTIAL, 2, ['observed' => 2]], [
            $metrics['work']['model_steps']->state,
            $metrics['work']['model_steps']->atLeast,
            $metrics['work']['model_steps']->sources,
        ]);
        $this->assertSame(101, $metrics['work']['tokens']['input']->atLeast);
        $this->assertSame(20, $metrics['work']['cumulative_step_ms']->atLeast);
        $this->assertSame(4, $metrics['work']['tools']['cumulative_ms']->atLeast);
        // Nothing announced who created it. Who delegated to it is known.
        $this->assertSame([0, 1], array_column($metrics['sessions']['entries'], 'depth'));
        $this->assertSame(Metric::UNAVAILABLE, $metrics['durations_ms']['invocation']->state);
        $this->assertSame(Metric::UNAVAILABLE, $metrics['durations_ms']['execution_observation']->state);
        // And reading it did not finish what the Factory never did.
        $this->assertFileDoesNotExist(EvidenceRecord::pathFor(self::ID));
    }

    public function test_an_evidence_record_that_is_not_the_one_it_wrote_is_not_used(): void
    {
        $this->oneAgent();
        $this->metrics();
        $path = EvidenceRecord::pathFor(self::ID);
        file_put_contents($path, str_replace('"tokens_input": 101', '"tokens_input": 1', (string) file_get_contents($path)));

        $metrics = $this->report(EngineeringInvocation::query()->findOrFail(self::ID));

        $this->assertSame('altered', $metrics['evidence']['integrity']);
        $this->assertSame(Metric::UNAVAILABLE, $metrics['work']['tokens']['input']->state);
        $this->assertSame(['evidence_record_altered'], $metrics['work']['tokens']['input']->because);
        $this->assertSame([], $metrics['by_agent']);
    }

    public function test_an_invocation_that_submitted_nothing_did_no_work_rather_than_an_unknown_amount(): void
    {
        $record = $this->invocation([
            'submission' => null, 'submission_outcome' => null, 'submitted_at' => null, 'submission_intended_at' => null,
            'execution' => null, 'execution_state' => null, 'native_session_id' => null,
            'ready_at' => null, 'failure' => 'runtime_not_engineering_ready', 'state' => EngineeringInvocationState::Failed,
        ]);

        $metrics = $this->report($record);

        $this->assertSame(Metric::NOT_APPLICABLE, $metrics['work']['model_steps']->state);
        $this->assertSame(Metric::NOT_APPLICABLE, $metrics['durations_ms']['engineering_execution']->state);
        $this->assertSame(Metric::UNAVAILABLE, $metrics['durations_ms']['runtime_readiness']->state);
        $this->assertSame(Metric::NOT_APPLICABLE, $metrics['durations_ms']['event_subscription']->state);
        $this->assertSame('not_applicable', $metrics['usage_accounting']['state']);
    }

    /*
    |--------------------------------------------------------------------------
    | Time
    |--------------------------------------------------------------------------
    */

    public function test_a_measurement_is_preferred_and_a_timestamp_says_how_coarse_it_is(): void
    {
        $this->oneAgent();
        $record = $this->reconciled();

        $durations = $this->report($record)['durations_ms'];
        $this->assertSame([3000, 'timestamps', 1000], [
            $durations['server_startup']->value, ...array_values($durations['server_startup']->about),
        ]);
        // Both of its timestamps are the same second.
        $this->assertSame([null, ['shorter_than_timestamps_resolve']], [
            $durations['event_subscription']->value, $durations['event_subscription']->because,
        ]);
        $this->assertSame(Metric::UNAVAILABLE, $this->report($record)['native_requests']['requests']->state);

        $record->forceFill(['measurements' => ['total_ms' => 20123, 'phases' => [
            'server_startup' => ['ms' => 2876, 'finished' => true, 'requests' => 3, 'requests_ms' => 700],
            'supervision' => ['ms' => 4000, 'finished' => true, 'requests' => 10, 'requests_ms' => 2100],
            'server_shutdown' => ['ms' => 900, 'finished' => false, 'requests' => 0, 'requests_ms' => 0],
        ]], 'shutdown' => null])->save();

        $metrics = $this->report($record);
        $this->assertSame([20123, 2876, 900], [
            $metrics['durations_ms']['invocation']->value,
            $metrics['durations_ms']['server_startup']->value,
            $metrics['durations_ms']['server_shutdown']->value,
        ]);
        $this->assertFalse($metrics['durations_ms']['server_shutdown']->about['finished']);
        $this->assertSame([13, 2800], [
            $metrics['native_requests']['requests']->value, $metrics['native_requests']['waited_ms']->value,
        ]);
        $this->assertSame(['server_startup', 'supervision'], array_keys((array) $metrics['native_requests']['by_phase']));
    }

    public function test_watching_past_the_end_of_the_work_is_told_apart_from_the_work(): void
    {
        $this->oneAgent();

        $durations = $this->metrics(['execution' => ['elapsed_ms' => 4100, 'settled_ms' => 2015, 'blocked_on' => []]])['durations_ms'];

        $this->assertSame([60, 4100, 4040, 2015], [
            $durations['engineering_execution']->value,
            $durations['execution_observation']->value,
            $durations['completion_observation']->value,
            $durations['completion_settling']->value,
        ]);
    }

    public function test_how_long_an_abandoned_invocation_waited_for_a_human_is_not_its_duration(): void
    {
        $this->oneAgent();

        $metrics = $this->metrics(['state' => EngineeringInvocationState::Abandoned]);

        $this->assertSame(['abandoned'], $metrics['durations_ms']['invocation']->because);
    }

    public function test_what_the_work_waited_for_a_human_to_answer_is_counted_by_kind(): void
    {
        $this->oneAgent();
        $this->hear('permission.asked', self::ROOT, 1020, ['permission' => 'per_1', 'action' => 'shell']);
        $this->hear('permission.replied', self::ROOT, 1021, ['permission' => 'per_1', 'reply' => 'once']);
        $this->hear('permission.asked', self::ROOT, 1022, ['permission' => 'per_2', 'action' => 'shell']);
        $this->hear('permission.asked', 'ses_stranger1', 1022, ['permission' => 'per_3', 'action' => 'shell']);

        $interactions = $this->metrics(['execution_state' => 'blocked', 'execution' => ['elapsed_ms' => 100, 'blocked_on' => [
            ['kind' => 'permission', 'id' => 'per_2', 'concerns' => 'shell: cat secret-canary'],
        ]]])['interactions'];

        $this->assertSame(['once' => 1, 'unanswered' => 1], $interactions['permissions']->value);
        $this->assertSame(['permission' => 1], $interactions['blocking_when_observation_ended']->value);
    }

    public function test_losing_sight_of_the_work_does_not_establish_that_nothing_blocked_it(): void
    {
        $this->oneAgent();

        $metrics = $this->metrics(['execution_state' => 'uncertain']);

        $this->assertSame(Metric::UNAVAILABLE, $metrics['interactions']['blocking_when_observation_ended']->state);
        $this->assertSame(Metric::NOT_APPLICABLE, $metrics['durations_ms']['completion_observation']->state);
    }

    /*
    |--------------------------------------------------------------------------
    | The command
    |--------------------------------------------------------------------------
    */

    public function test_the_command_prints_one_reproducible_document_and_nothing_private(): void
    {
        $this->manyAgents();
        $this->reconciled(['execution_state' => 'blocked', 'notes' => ['secret-canary-note'], 'execution' => [
            'elapsed_ms' => 100, 'reason' => 'secret-canary-reason', 'failures' => ['secret-canary-failure'],
            'blocked_on' => [['kind' => 'permission', 'id' => 'per_2', 'concerns' => 'shell: cat secret-canary']],
        ]]);
        $before = $this->kept();

        $this->assertSame(0, Artisan::call('factory:opencode:metrics', ['invocation' => strtoupper(self::ID), '--json' => true]));
        $first = Artisan::output();
        Artisan::call('factory:opencode:metrics', ['invocation' => self::ID, '--json' => true]);

        $this->assertSame($first, Artisan::output());
        $this->assertSame(1815, json_decode($first, true, flags: JSON_THROW_ON_ERROR)['work']['tokens']['input']['value']);
        $this->assertStringNotContainsString('canary', $first);
        $this->assertStringContainsString('"by_phase": {}', $first);
        $this->assertSame($before, $this->kept());

        Artisan::call('factory:opencode:metrics', ['invocation' => self::ID]);
        $this->assertStringContainsString('Agent alpha', $read = Artisan::output());
        $this->assertStringNotContainsString('canary', $read);
    }

    public function test_the_command_refuses_an_invocation_that_does_not_exist(): void
    {
        $this->artisan('factory:opencode:metrics', ['invocation' => self::ID, '--json' => true])->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** @param  array<int, array<string, mixed>>  $tools */
    private function oneAgent(array $tools = [], int $total = 304, ?int $from = null): void
    {
        $this->persistedSession(self::ROOT, null, $total, [
            $this->step('msg_s1', 1010, 1030, 'factory-primary', 'primary', 101, ['content' => $tools, 'tokens' => [
                'input' => 101, 'output' => 11, 'reasoning' => 3, 'cache' => ['read' => 7, 'write' => 5],
            ]]),
            $this->step('msg_s2', 1040, 1050, 'factory-primary', 'primary', 203),
            $this->message(['id' => 'msg_idle', 'type' => 'idle', 'outcome' => 'succeeded', 'time' => ['created' => 1060]]),
        ], $from, [24, 3, 7, 5]);
    }

    /** The root delegates to alpha and beta at once, and beta to alpha again, on another model. */
    private function manyAgents(): void
    {
        $this->oneAgent([
            $this->tool('call_1', 'subagent', 'completed', 1012, 1014, self::ALPHA),
            $this->tool('call_2', 'subagent', 'completed', 1012, 1014, self::BETA),
        ]);
        $this->persistedSession(self::ALPHA, self::ROOT, 401, [$this->step('msg_a1', 1100, 2100, 'alpha', 'worker-a', 401)]);
        $this->persistedSession(self::BETA, self::ROOT, 503, [
            $this->step('msg_b1', 1100, 2100, 'beta', 'worker-b', 503, [
                'content' => [$this->tool('call_1', 'subagent', 'completed', 1200, 1201, self::NESTED)],
                'model' => ['id' => 'worker-b', 'providerID' => 'sim', 'variant' => 'high'],
            ]),
        ]);
        $this->persistedSession(self::NESTED, self::BETA, 607, [$this->step('msg_n1', 2300, 2600, 'alpha', 'worker-b', 607, [
            'model' => ['id' => 'worker-b', 'providerID' => 'sim', 'variant' => 'high'],
        ])]);
    }

    /**
     * @param  array<int, NativeRecord>  $records
     * @param  array<int, int>  $others
     */
    private function persistedSession(string $id, ?string $parent, int $input, array $records, ?int $from = null, ?array $others = null): void
    {
        [$output, $reasoning, $read, $write] = $others ?? [13, 0, 0, 0];
        $this->persisted->sessions[$id] = NativeRecord::session(array_filter([
            'id' => $id, 'parentID' => $parent, 'outcome' => 'succeeded', 'time' => ['created' => 1001, 'updated' => 3000],
            'tokens' => ['input' => $input, 'output' => $output, 'reasoning' => $reasoning, 'cache' => ['read' => $read, 'write' => $write]],
        ]));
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
            'id' => self::ID,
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
        $outcome = (new EvidenceReconciliation)->reconcile(self::ID, new PromptSubmission(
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

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function metrics(array $attributes = [], string $collection = CollectionOutcome::COMPLETE): array
    {
        return $this->report($this->reconciled($attributes, $collection));
    }

    /** @return array<string, mixed> */
    private function report(EngineeringInvocation $record): array
    {
        return InvocationMetrics::of($record, new EvidenceReconciliation);
    }

    /**
     * @param  array<string, Metric>  $metrics
     * @return array<string, mixed>
     */
    private function values(array $metrics): array
    {
        return array_map(fn (Metric $metric): mixed => $metric->value, $metrics);
    }

    /** @return array<int, mixed> */
    private function kept(): array
    {
        return [
            EngineeringInvocation::query()->findOrFail(self::ID)->getAttributes(),
            hash_file('sha256', $this->journal->path),
            hash_file('sha256', EvidenceRecord::pathFor(self::ID)),
        ];
    }
}
