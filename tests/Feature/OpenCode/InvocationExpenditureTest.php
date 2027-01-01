<?php

namespace Tests\Feature\OpenCode;

use App\Enums\EngineeringInvocationState;
use App\Models\EngineeringInvocation;
use App\OpenCode\CollectionOutcome;
use App\OpenCode\EvidenceRecord;
use App\OpenCode\Metric;
use App\OpenCode\NativeRecord;
use App\OpenCode\PersistedEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\PreparesInvocationEvidence;
use Tests\TestCase;

/**
 * What an invocation is estimated to have cost, and what cannot be said.
 *
 * Every expected amount is a literal worked out by hand from the prices below,
 * in millionths of a dollar: tokens times the price per million.
 */
class InvocationExpenditureTest extends TestCase
{
    use PreparesInvocationEvidence, RefreshDatabase;

    private const PRICES = [
        'sim' => [
            'primary' => ['cost' => [['input' => 1, 'output' => 2, 'cache' => ['read' => 0.1, 'write' => 1.25]]], 'supported' => true],
            // No cache rate was declared, which is not a cache rate of nothing.
            'worker-a' => ['cost' => [['input' => 10, 'output' => 20]], 'supported' => true],
            'titler' => ['cost' => [['input' => 0.01, 'output' => 0.02]], 'supported' => true],
            'free' => ['cost' => [['input' => 0, 'output' => 0, 'cache' => ['read' => 0, 'write' => 0]]], 'supported' => true],
            'unpriced' => ['cost' => [], 'supported' => true],
            'strange' => ['cost' => [], 'supported' => false],
        ],
        'other' => [
            'worker-b' => ['cost' => [
                ['input' => 3, 'output' => 15, 'cache' => ['read' => 0.3, 'write' => 3.75]],
                ['input' => 6, 'output' => 22.5, 'cache' => ['read' => 0.6, 'write' => 7.5], 'tier' => ['type' => 'context', 'size' => 200000]],
                ['input' => 9, 'output' => 30, 'cache' => ['read' => 0.9, 'write' => 9], 'tier' => ['type' => 'context', 'size' => 500000]],
            ], 'supported' => true],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareEvidence();

        Process::preventStrayProcesses();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->discardEvidence();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | What is known
    |--------------------------------------------------------------------------
    */

    public function test_one_agent_costs_what_its_tokens_and_its_title_cost_and_no_category_is_charged_twice(): void
    {
        $this->primary();

        $spent = $this->expenditure();

        // 600 + 60×2 + 40×2 + 400×0.1 + 8×1.25 = 850, and 203 + 13×2 = 229.
        $this->assertSame('0.001079', $spent['estimated']['model_steps']->value);
        // 11×0.01 + 3×0.02 = 0.17, on the small model.
        $this->assertSame('0.00000017', $spent['estimated']['internal_operations']->value);
        $this->assertSame('0.00107917', $spent['estimated']['total']->value);
        $this->assertSame([
            'input' => '0.00080311', 'output' => '0.00014606', 'reasoning' => '0.00008', 'cache_read' => '0.00004', 'cache_write' => '0.00001',
        ], array_map(fn (Metric $metric): mixed => $metric->value, $spent['estimated']['by_category']));
        $this->assertSame('0.00107917', $spent['native_reported']['total']->value);
        $this->assertSame(['USD', 1_000_000], [$spent['currency'], $spent['pricing']['per_tokens']]);
        $this->assertSame([], $spent['unknown']);
        $this->assertSame(['agree', 2, 1], [
            $spent['comparison']['state'], $spent['comparison']['compared'], $spent['comparison']['not_comparable'],
        ]);

        $title = array_column($spent['by_agent'], null, 'operation')['title'];
        $this->assertNull($title['agent']);
        $this->assertSame('0.00000017', $title['estimated']->value);
    }

    public function test_nested_work_is_charged_to_the_agent_provider_model_and_session_that_did_it(): void
    {
        $this->manyAgents();

        $spent = $this->expenditure();
        $agents = array_column($spent['by_agent'], 'estimated', 'agent');
        $providers = array_column($spent['by_provider'], 'estimated', 'provider');
        $models = array_column($spent['by_model'], null, 'model');
        $sessions = array_column($spent['by_session'], 'estimated', 'session');

        $this->assertSame('1.28804477', $spent['estimated']['total']->value);
        $this->assertSame('0.334465', $agents['alpha']->value);
        $this->assertSame('0.9525006', $agents['beta']->value);
        $this->assertSame('0.00534917', $providers['sim']->value);
        $this->assertSame('1.2826956', $providers['other']->value);
        $this->assertSame('1.2826956', $models['worker-b']['estimated']->value);
        $this->assertSame('high', $models['worker-b']['variant']);
        $this->assertSame('0.00427', $models['worker-a']['estimated']->value);
        // A session's own, and not its descendants'.
        $this->assertSame('0.9525006', $sessions[self::BETA]->value);
        $this->assertSame('0.330195', $sessions[self::NESTED]->value);
    }

    public function test_a_context_price_applies_above_its_size_and_the_largest_one_wins(): void
    {
        // Exactly the size, one more, and past the next.
        foreach ([[200000, '0.6'], [200001, '1.200006'], [500001, '4.500009']] as $index => [$input, $expected]) {
            $steps[] = $this->priced('msg_s'.$index, 'worker-b', [$input, 0, 0, 0, 0], null, 'other');
            $amounts[] = $expected;
        }

        $this->recordSession($steps, [900002, 0, 0, 0, 0]);

        $this->assertSame('6.300015', $this->expenditure()['estimated']['total']->value);
    }

    public function test_a_compaction_is_charged_to_the_model_its_record_names(): void
    {
        $this->primary(extra: [$this->compaction(['model' => ['id' => 'worker-a', 'providerID' => 'sim']])], outside: [111, 8, 0, 0, 0], cost: 0.00217917);

        $spent = $this->expenditure();
        $operations = array_column($spent['by_agent'], 'estimated', 'operation');

        // 100×10 + 5×20 = 1100, and what is left is still the title.
        $this->assertSame('0.0011', $operations['compaction']->value);
        $this->assertSame('0.00000017', $operations['title']->value);
        $this->assertSame('0.00217917', $spent['estimated']['total']->value);
        // Its summary is the conversation, and is nowhere in the evidence.
        $this->assertStringNotContainsString('canary', (string) file_get_contents(EvidenceRecord::pathFor(self::ID)));
    }

    public function test_a_compaction_that_names_no_model_ran_on_the_sessions_only_one(): void
    {
        $this->primary(extra: [$this->compaction(['status' => 'failed', 'cost' => 0.00011])], outside: [100, 5, 0, 0, 0], cost: 0.001189);

        $spent = $this->expenditure();
        $compaction = array_column($spent['by_agent'], 'estimated', 'operation')['compaction'];

        $this->assertSame([Metric::PARTIAL, '0.00011'], [$compaction->state, $compaction->atLeast]);
        $this->assertSame(['failed_or_interrupted_attempts'], $compaction->because);
    }

    /*
    |--------------------------------------------------------------------------
    | Prices
    |--------------------------------------------------------------------------
    */

    public function test_a_free_model_costs_nothing_and_an_unpriced_one_costs_an_unknown_amount(): void
    {
        $this->recordSession([$this->priced('msg_s1', 'free', [100, 10, 0, 50, 0], 0)], [100, 10, 0, 50, 0]);
        $free = $this->expenditure()['estimated']['total'];
        $this->assertSame([Metric::KNOWN, '0'], [$free->state, $free->value]);

        $this->startAgain();
        $this->recordSession([$this->priced('msg_s1', 'unpriced', [100, 10, 0, 0, 0], 0)], [100, 10, 0, 0, 0]);
        $spent = $this->expenditure();

        $this->assertSame([Metric::UNAVAILABLE, null, null], [
            $spent['estimated']['total']->state, $spent['estimated']['total']->value, $spent['estimated']['total']->atLeast,
        ]);
        $this->assertSame(['pricing_not_declared'], $spent['estimated']['total']->because);
        $this->assertSame(['input' => 100, 'output' => 10], (array) $spent['unknown'][0]['unpriced_tokens']);
        // The runtime says zero. That is beside it, and agrees with nothing.
        $this->assertSame('0', $spent['native_reported']['total']->value);
        $this->assertSame('not_comparable', $spent['comparison']['state']);
    }

    public function test_a_cache_rate_nobody_declared_leaves_only_the_cache_unpriced(): void
    {
        $this->recordSession([$this->priced('msg_s1', 'worker-a', [100, 10, 0, 50, 0], 0.0012)], [100, 10, 0, 50, 0]);

        $spent = $this->expenditure();

        $this->assertSame([Metric::PARTIAL, '0.0012', ['rate_not_declared']], [
            $spent['estimated']['total']->state, $spent['estimated']['total']->atLeast, $spent['estimated']['total']->because,
        ]);
        $this->assertSame(['cache_read' => 50], (array) $spent['unknown'][0]['unpriced_tokens']);
    }

    public function test_a_price_the_runtime_does_not_act_on_is_not_applied(): void
    {
        $this->recordSession([$this->priced('msg_s1', 'strange', [100, 10, 0, 0, 0], 0.5)], [100, 10, 0, 0, 0]);

        $this->assertSame(['pricing_not_supported'], $this->expenditure()['estimated']['total']->because);
    }

    public function test_changing_the_configuration_afterwards_changes_nothing(): void
    {
        $this->primary();
        $record = $this->reconciled(['configuration_snapshot' => $this->snapshot()]);
        $before = json_encode($this->report($record)['expenditure']);

        $dearer = json_decode((string) file_get_contents(resource_path('opencode/examples/simulated.example.json')), true);
        $dearer['providers']['sim']['models']['primary']['cost'] = ['input' => 900, 'output' => 900];
        file_put_contents($this->directory.'/opencode.json', json_encode($dearer));
        config()->set('factory.opencode.configuration.path', $this->directory.'/opencode.json');

        $this->assertSame($before, json_encode($this->report($record->refresh())['expenditure']));
    }

    public function test_an_older_invocation_has_a_price_for_the_model_it_named_and_no_other(): void
    {
        $this->manyAgents();

        $spent = $this->expenditure(['configuration_snapshot' => [
            'selection' => ['provider' => 'sim', 'model' => 'primary'],
            'model' => ['cost' => ['input' => 1, 'output' => 2, 'cache' => ['read' => 0.1, 'write' => 1.25]], 'variants' => []],
            'agents' => ['factory-primary' => 'primary'], 'small_model' => 'sim/titler',
        ]]);

        $this->assertSame('selected_model_only', $spent['pricing']['recorded']);
        $this->assertSame([Metric::PARTIAL, '0.001079'], [$spent['estimated']['total']->state, $spent['estimated']['total']->atLeast]);
        $this->assertContains('pricing_not_recorded', $spent['estimated']['total']->because);
    }

    /*
    |--------------------------------------------------------------------------
    | What is not known
    |--------------------------------------------------------------------------
    */

    public function test_failed_retried_and_interrupted_attempts_make_the_rest_a_lower_bound(): void
    {
        $this->primary(extra: [
            $this->priced('msg_s3', 'primary', null, null, overrides: ['finish' => 'error', 'error' => ['type' => 'provider.auth', 'status' => 401]]),
            // It was cut off, and said what it had used until then.
            $this->priced('msg_s4', 'primary', [100, 0, 0, 0, 0], 0.0001, overrides: ['finish' => 'error', 'error' => ['type' => 'aborted']]),
        ], outside: [11, 3, 0, 0, 0], cost: 0.00117917);
        $this->hear('session.retry.scheduled', self::ROOT, 1041, ['message' => 'msg_s2', 'attempt' => 2]);

        $spent = $this->expenditure(['execution_state' => 'completed']);

        $this->assertSame([Metric::PARTIAL, null, '0.00117917'], [
            $spent['estimated']['total']->state, $spent['estimated']['total']->value, $spent['estimated']['total']->atLeast,
        ]);
        $this->assertSame(
            ['usage_not_reported', 'retried_attempts', 'failed_or_interrupted_attempts'], $spent['estimated']['total']->because,
        );
        $this->assertSame([
            'msg_s2' => ['retried_attempts'],
            'msg_s3' => ['usage_not_reported', 'failed_or_interrupted_attempts'],
            'msg_s4' => ['failed_or_interrupted_attempts'],
        ], array_column($spent['unknown'], 'because', 'id'));
    }

    public function test_a_model_call_reported_as_using_nothing_at_all_did_not_report_its_usage(): void
    {
        $this->recordSession([$this->priced('msg_s1', 'primary', [0, 0, 0, 0, 0], 0)], [0, 0, 0, 0, 0]);

        $total = $this->expenditure()['estimated']['total'];

        $this->assertSame([Metric::UNAVAILABLE, ['usage_not_reported']], [$total->state, $total->because]);
    }

    public function test_contested_usage_is_in_no_amount(): void
    {
        $this->primary();
        $this->hearStep(self::ROOT, 'msg_s1', 1010, 1030, ['tokens_input' => 999]);

        $total = $this->expenditure()['estimated']['model_steps'];

        // Everything but the 600 that were disputed.
        $this->assertSame([Metric::CONFLICTING, null, '0.000479'], [$total->state, $total->value, $total->atLeast]);
    }

    public function test_a_lost_stream_leaves_the_amount_known_and_its_completeness_not(): void
    {
        $this->primary();

        $total = $this->expenditure(collection: CollectionOutcome::INCOMPLETE)['estimated']['total'];

        $this->assertSame([Metric::PARTIAL, '0.00107917', ['retries_not_observable']], [$total->state, $total->atLeast, $total->because]);
    }

    public function test_an_invocation_nobody_reconciled_is_priced_from_its_journal(): void
    {
        $this->hear('session.inbox.enqueued', self::ROOT, 1000, ['message' => self::PROMPT, 'kind' => 'user']);
        $this->hearStep(self::ROOT, 'msg_s1', 1010, 1030, [
            'tokens_input' => 203, 'tokens_output' => 13, 'tokens_reasoning' => 0, 'tokens_cache_read' => 0, 'tokens_cache_write' => 0, 'cost' => 0.000229,
        ]);

        $spent = $this->report($this->invocation([
            'configuration_snapshot' => $this->snapshot(), 'state' => EngineeringInvocationState::Abandoned,
            'reconciliation_state' => 'reconciling', 'execution' => null, 'execution_state' => null,
        ]))['expenditure'];

        $this->assertSame([Metric::PARTIAL, '0.000229'], [$spent['estimated']['total']->state, $spent['estimated']['total']->atLeast]);
        $this->assertSame(
            ['retries_not_observable', 'usage_outside_steps_unknown', 'evidence_incomplete'], $spent['estimated']['total']->because,
        );
        $this->assertSame('agree', $spent['comparison']['state']);
    }

    public function test_work_without_an_owner_is_named_and_not_priced(): void
    {
        $this->primary();
        $this->persisted->unattributed['ses_stranger1'] = 'boundary_not_established';
        $this->persisted->incomplete('unattributed_evidence');

        $total = $this->expenditure()['estimated']['total'];

        $this->assertSame([Metric::PARTIAL, '0.00107917'], [$total->state, $total->atLeast]);
        $this->assertSame(['retries_not_observable', 'unattributed_usage', 'evidence_incomplete'], $total->because);
    }

    public function test_a_step_that_does_not_name_its_model_has_no_price_and_no_group_claims_to_be_whole(): void
    {
        $this->primary();
        $this->hear('session.step.started', self::ROOT, 1040, ['message' => 'msg_s2', 'model' => 'worker-a', 'provider' => 'sim', 'agent' => 'factory-primary']);

        $spent = $this->expenditure();
        $models = array_column($spent['by_model'], 'estimated', 'model');

        $this->assertSame(['input' => 203, 'output' => 13], (array) $spent['unknown'][0]['unpriced_tokens']);
        $this->assertSame([Metric::PARTIAL, '0.00085', ['unattributed_usage']], [
            $models['primary']->state, $models['primary']->atLeast, $models['primary']->because,
        ]);
    }

    public function test_usage_outside_the_steps_that_a_title_would_not_have_cost_is_not_called_one(): void
    {
        // What the same tokens cost on the engineering model.
        $this->primary(cost: 0.001096);

        $spent = $this->expenditure();

        $this->assertSame(['not_identified'], array_column($spent['unknown'], 'operation'));
        $this->assertSame(['input' => 11, 'output' => 3], (array) $spent['unknown'][0]['unpriced_tokens']);
        $this->assertSame([Metric::UNAVAILABLE, '0.000017'], [
            $spent['estimated']['internal_operations']->state, $spent['native_reported']['internal_operations']->value,
        ]);
        $this->assertSame('0.001079', $spent['estimated']['total']->atLeast);
        // It is no agent's, and every agent is still known.
        $this->assertSame('0.001079', array_column($spent['by_agent'], 'estimated', 'agent')['factory-primary']->value);
    }

    public function test_a_total_smaller_than_its_steps_is_a_conflict(): void
    {
        $this->primary(outside: [-5, 0, 0, 0, 0]);

        $this->assertSame(Metric::CONFLICTING, $this->expenditure()['estimated']['internal_operations']->state);
    }

    public function test_a_continued_session_is_charged_from_its_own_prompt(): void
    {
        $this->primary(from: 1000, cost: 99.0);

        $spent = $this->expenditure(['continued_session' => true]);

        $this->assertSame('0.001079', $spent['estimated']['model_steps']->value);
        $this->assertSame([Metric::PARTIAL, '0.001079', ['usage_outside_steps_unknown']], [
            $spent['estimated']['total']->state, $spent['estimated']['total']->atLeast, $spent['estimated']['total']->because,
        ]);
        $this->assertSame('0.001079', $spent['native_reported']['total']->atLeast);
    }

    /*
    |--------------------------------------------------------------------------
    | The runtime's figure, and reading both
    |--------------------------------------------------------------------------
    */

    public function test_a_step_the_runtime_costed_differently_is_named_and_neither_figure_is_corrected(): void
    {
        $this->recordSession([
            $this->priced('msg_s1', 'primary', [600, 60, 40, 400, 8], 0.00085),
            $this->priced('msg_s2', 'primary', [203, 13, 0, 0, 0], 0.0005),
        ], [803, 73, 40, 400, 8]);

        $spent = $this->expenditure();

        $this->assertSame('disagree', $spent['comparison']['state']);
        $this->assertSame('-0.000271', $spent['comparison']['difference']);
        $this->assertCount(1, $spent['comparison']['discrepancies']);
        $this->assertSame(['msg_s2', '0.000229', '0.0005', '-0.000271'], array_values(array_intersect_key(
            $spent['comparison']['discrepancies'][0], array_flip(['id', 'estimated', 'native_reported', 'difference']),
        )));
        $this->assertSame(['0.001079', '0.00135'], [
            $spent['estimated']['model_steps']->value, $spent['native_reported']['model_steps']->value,
        ]);
    }

    public function test_whether_the_work_succeeded_says_nothing_about_whether_its_cost_is_known(): void
    {
        $this->primary();

        $this->assertSame(Metric::KNOWN, $this->expenditure(['execution_state' => 'failed', 'failure' => 'x'])['estimated']['total']->state);
    }

    public function test_an_invocation_that_submitted_nothing_had_nothing_to_cost(): void
    {
        $spent = $this->report($this->invocation([
            'configuration_snapshot' => $this->snapshot(), 'submission' => null, 'submission_outcome' => null,
            'submission_intended_at' => null, 'execution' => null, 'execution_state' => null, 'native_session_id' => null,
        ]))['expenditure'];

        $this->assertSame(Metric::NOT_APPLICABLE, $spent['estimated']['total']->state);
        $this->assertSame([], $spent['by_model']);
    }

    public function test_the_command_accounts_offline_and_identically_every_time(): void
    {
        $this->manyAgents();
        $this->reconciled(['configuration_snapshot' => $this->snapshot()]);
        $before = $this->kept();

        Artisan::call('factory:opencode:metrics', ['invocation' => self::ID, '--json' => true]);
        $first = Artisan::output();
        Artisan::call('factory:opencode:metrics', ['invocation' => self::ID, '--json' => true]);

        $this->assertSame($first, Artisan::output());
        // An amount is a string, so that no reader of the document rounds it.
        $this->assertSame('1.28804477', json_decode($first, true)['expenditure']['estimated']['total']['value']);

        Artisan::call('factory:opencode:metrics', ['invocation' => self::ID]);
        $read = Artisan::output();
        $this->assertStringContainsString('1.28804477 USD', $read);
        $this->assertStringContainsString('Internal title', $read);
        $this->assertSame($before, $this->kept());
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Two steps of 0.00085 and 0.000229, and a title of 0.00000017 beside them.
     *
     * @param  array<int, NativeRecord>  $extra
     * @param  array<int, int>  $outside
     */
    private function primary(array $extra = [], array $outside = [11, 3, 0, 0, 0], ?float $cost = 0.00107917, ?int $from = null, array $tools = []): void
    {
        $steps = [
            $this->priced('msg_s1', 'primary', [600, 60, 40, 400, 8], 0.00085, overrides: ['content' => $tools]),
            $this->priced('msg_s2', 'primary', [203, 13, 0, 0, 0], 0.000229),
            ...$extra,
        ];
        $totals = $outside;

        foreach ($steps as $step) {
            foreach ($step->kind === NativeRecord::STEP ? ['input', 'output', 'reasoning', 'cache_read', 'cache_write'] : [] as $index => $name) {
                $totals[$index] += $step->fields['tokens_'.$name] ?? 0;
            }
        }

        $this->recordSession($steps, $totals, $cost, $from);
    }

    private function manyAgents(): void
    {
        $this->primary(tools: [
            $this->tool('call_1', 'subagent', 'completed', 1012, 1014, self::ALPHA),
            $this->tool('call_2', 'subagent', 'completed', 1012, 1014, self::BETA),
        ]);
        // 401×10 + 13×20 = 4270.
        $this->recordSession([$this->priced('msg_a1', 'worker-a', [401, 13, 0, 0, 0], 0.00427, agent: 'alpha')], [401, 13, 0, 0, 0], 0.00427, id: self::ALPHA, parent: self::ROOT);
        // One token over: 150000×6 + 1000×22.5 + 50001×0.6 = 952500.6.
        $this->recordSession([$this->priced('msg_b1', 'worker-b', [150000, 1000, 0, 50001, 0], 0.9525006, 'other', 'beta', [
            'content' => [$this->tool('call_1', 'subagent', 'completed', 1200, 1201, self::NESTED)],
            'model' => ['id' => 'worker-b', 'providerID' => 'other', 'variant' => 'high'],
        ])], [150000, 1000, 0, 50001, 0], 0.9525006, id: self::BETA, parent: self::ROOT);
        // Exactly the size, so the flat price: 300000 + 13×15 + 100000×0.3 = 330195.
        $this->recordSession([$this->priced('msg_n1', 'worker-b', [100000, 13, 0, 100000, 0], 0.330195, 'other', 'alpha', [
            'model' => ['id' => 'worker-b', 'providerID' => 'other', 'variant' => 'high'],
        ])], [100000, 13, 0, 100000, 0], 0.330195, id: self::NESTED, parent: self::BETA);
    }

    /**
     * @param  array<int, NativeRecord>  $records
     * @param  array<int, int>  $totals  Input, output, reasoning, cache read and cache write.
     */
    private function recordSession(array $records, array $totals, ?float $cost = 0.0, ?int $from = null, string $id = self::ROOT, ?string $parent = null): void
    {
        $this->persistedSession($id, $parent, $totals[0], $records, $from, array_slice($totals, 1), ['cost' => $cost]);
    }

    /**
     * @param  array<int, int>|null  $tokens  Input, output, reasoning, cache read and cache write.
     * @param  array<string, mixed>  $overrides
     */
    private function priced(string $id, string $model, ?array $tokens, int|float|null $cost, string $provider = 'sim', string $agent = 'factory-primary', array $overrides = []): NativeRecord
    {
        return $this->step($id, 1010, 1030, $agent, $model, null, $overrides + [
            'model' => ['id' => $model, 'providerID' => $provider], 'cost' => $cost,
            'tokens' => $tokens === null ? null : [
                'input' => $tokens[0], 'output' => $tokens[1], 'reasoning' => $tokens[2],
                'cache' => ['read' => $tokens[3], 'write' => $tokens[4]],
            ],
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function compaction(array $overrides = []): NativeRecord
    {
        return $this->message($overrides + [
            'id' => 'msg_c1', 'type' => 'compaction', 'status' => 'completed', 'reason' => 'auto', 'summary' => 'secret-canary-summary',
            'cost' => 0.0011, 'tokens' => ['input' => 100, 'output' => 5, 'reasoning' => 0, 'cache' => ['read' => 0, 'write' => 0]],
            'time' => ['created' => 1035],
        ]);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return ['pricing' => [
            'currency' => 'USD', 'per_tokens' => 1_000_000, 'models' => self::PRICES,
            'internal_models' => ['title' => ['provider' => 'sim', 'model' => 'titler', 'variant' => null], 'compaction' => null],
        ]];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function expenditure(array $attributes = [], string $collection = CollectionOutcome::COMPLETE): array
    {
        return $this->report($this->reconciled($attributes + ['configuration_snapshot' => $this->snapshot()], $collection))['expenditure'];
    }

    private function startAgain(): void
    {
        EngineeringInvocation::query()->delete();
        unlink(EvidenceRecord::pathFor(self::ID));
        $this->persisted = new PersistedEvidence;
        $this->persisted->available = true;
        $this->persisted->boundary = 1000;
    }
}
