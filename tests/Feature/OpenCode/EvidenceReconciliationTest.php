<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\EngineeringSelection;
use App\OpenCode\EventJournal;
use App\OpenCode\EvidenceReconciliation;
use App\OpenCode\EvidenceRecord;
use App\OpenCode\EvidenceRecovery;
use App\OpenCode\InvocationScope;
use App\OpenCode\NativeHistory;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeResponse;
use App\OpenCode\OpenCodeTransport;
use App\OpenCode\PersistedEvidence;
use App\OpenCode\PromptSubmission;
use App\OpenCode\ReconciliationOutcome;
use App\OpenCode\RunningServer;
use App\OpenCode\ServerConnection;
use App\Workspaces\PreparedWorkspace;
use Closure;
use ReflectionClass;
use ReflectionProperty;
use Tests\TestCase;

/**
 * One invocation's evidence, from two sources, attributed and merged.
 *
 * The runtime here is a script of what it persisted, answered a page at a
 * time, and the journal is one written by the real journal. What is defended
 * is that nothing is counted twice, nothing is attributed on a guess, and
 * nothing that is missing goes unsaid.
 */
class EvidenceReconciliationTest extends TestCase
{
    private const ID = '01mb76tw4yx0d8ycasrf00yk3z';

    private const ROOT = 'ses_root0001';

    private const ALPHA = 'ses_alpha001';

    private const BETA = 'ses_beta0001';

    private const NESTED = 'ses_nested01';

    private const PROMPT = 'msg_ours';

    private string $directory;

    private EventJournal $journal;

    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $messages = [];

    /** @var (Closure(string): void)|null */
    private ?Closure $onRead = null;

    /** @var array<int, string> */
    private array $reads = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/factory-evidence-'.bin2hex(random_bytes(6));

        config()->set('factory.opencode.collection.path', $this->directory);
        config()->set('factory.opencode.reconciliation.path', $this->directory.'/evidence');
        config()->set('factory.opencode.reconciliation.page_size', 3);

        $this->journal = EventJournal::create(self::ID);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Merging
    |--------------------------------------------------------------------------
    */

    public function test_a_step_and_a_tool_seen_by_both_sources_are_each_one_entry(): void
    {
        $this->singleAgentInvocation();
        $this->hearEverything();

        [$outcome, $evidence] = $this->reconcile();

        $this->assertSame(ReconciliationOutcome::RECONCILED, $outcome->state, implode(', ', $outcome->reasons));
        $this->assertSame(['corroborated' => 2], $evidence['counts']['steps']);
        $this->assertSame(['corroborated' => 1], $evidence['counts']['tools']);
        $this->assertSame(['msg_s1', 'msg_s2'], array_column($evidence['steps'], 'id'));
        $this->assertSame(100, $evidence['steps'][0]['tokens_input']);
        $this->assertSame(['started', 'ended'], $evidence['steps'][0]['events']);
        $this->assertArrayNotHasKey('recovered', $evidence['steps'][0]);
        $this->assertSame([], $evidence['unattributed']);
        $this->assertSame(hash_file('sha256', (string) $outcome->record), $outcome->sha256);
    }

    public function test_steps_whose_events_were_lost_are_recovered_and_say_that_no_event_was_seen(): void
    {
        $this->singleAgentInvocation();
        $this->hear('session.step.started', self::ROOT, 1010, ['message' => 'msg_s1', 'agent' => 'factory-primary']);

        [$outcome, $evidence] = $this->reconcile();

        $this->assertSame(ReconciliationOutcome::RECONCILED, $outcome->state);
        $this->assertSame(['corroborated' => 1, 'recovered' => 1], $evidence['counts']['steps']);

        // The beginning was heard and the end was not, and it says which.
        $this->assertSame(['started'], $evidence['steps'][0]['events']);
        $this->assertContains('tokens_input', $evidence['steps'][0]['recovered']);
        $this->assertNotContains('agent', $evidence['steps'][0]['recovered']);

        // The usage is back. When it was streamed is the runtime's account.
        $this->assertSame('recovered', $evidence['steps'][1]['source']);
        $this->assertSame(200, $evidence['steps'][1]['tokens_input']);
        $this->assertArrayNotHasKey('events', $evidence['steps'][1]);
        $this->assertArrayHasKey('completed', $evidence['steps'][1]['persisted_times']);
    }

    public function test_a_contested_value_is_reported_twice_and_offered_as_neither(): void
    {
        $this->singleAgentInvocation();
        $this->hear('session.step.ended', self::ROOT, 1010, [
            'message' => 'msg_s1', 'tokens_input' => 999, 'cost' => 0.1, 'finish' => 'stop',
        ]);

        [$outcome, $evidence] = $this->reconcile();

        $this->assertContains('conflicting_evidence', $outcome->reasons);
        $this->assertSame(
            ['tokens_input' => ['observed' => 999, 'persisted' => 100]],
            $evidence['steps'][0]['conflicts'],
        );
        $this->assertArrayNotHasKey('tokens_input', $evidence['steps'][0]);
        $this->assertSame(0.1, $evidence['steps'][0]['cost']);
    }

    public function test_a_field_only_the_events_had_is_not_called_corroborated_by_the_step_around_it(): void
    {
        $this->singleAgentInvocation();
        unset($this->messages[self::ROOT][1]['tokens']);
        $this->hearEverything();

        [, $evidence] = $this->reconcile();

        $this->assertSame('corroborated', $evidence['steps'][0]['source']);
        $this->assertSame(['tokens_input'], $evidence['steps'][0]['unconfirmed']);
        $this->assertArrayNotHasKey('unconfirmed', $evidence['steps'][1]);
    }

    public function test_one_call_identifier_used_by_two_steps_is_two_tool_calls(): void
    {
        $this->singleAgentInvocation();
        $this->messages[self::ROOT][2]['content'] = [$this->tool('call_1', 'write', 1021)];

        [, $evidence] = $this->reconcile();

        $this->assertSame(['msg_s1', 'msg_s2'], array_column($evidence['tools'], 'step'));
    }

    public function test_a_step_that_was_heard_and_not_kept_is_attributed_and_reported(): void
    {
        $this->singleAgentInvocation();
        $this->hear('session.step.ended', self::ROOT, 1025, ['message' => 'msg_gone', 'tokens_input' => 5]);

        [$outcome, $evidence] = $this->reconcile();

        $this->assertContains('observed_and_not_persisted', $outcome->reasons);
        $this->assertSame('observed', $evidence['steps'][2]['source']);
    }

    public function test_execution_endings_are_counted_against_each_other_and_never_paired(): void
    {
        $this->singleAgentInvocation();
        $this->hear('session.execution.succeeded', self::ROOT, 1031);
        [, $evidence] = $this->reconcile();
        $this->assertSame(['succeeded' => 1], $evidence['sessions'][0]['executions']['observed']);
        $this->assertSame('succeeded', $evidence['sessions'][0]['executions']['persisted'][0]['outcome']);
        $this->assertArrayNotHasKey('conflicts', $evidence['sessions'][0]);

        unlink(EvidenceRecord::pathFor(self::ID));
        $this->hear('session.execution.failed', self::ROOT, 1032);
        [$outcome, $evidence] = $this->reconcile();
        $this->assertContains('conflicting_evidence', $outcome->reasons);
        $this->assertArrayHasKey('executions', $evidence['sessions'][0]['conflicts']);
    }

    public function test_usage_no_step_accounts_for_is_named_and_not_spread_over_the_steps(): void
    {
        $this->singleAgentInvocation();
        $this->sessions[self::ROOT]['tokens']['input'] = 311;

        [, $evidence] = $this->reconcile();

        $this->assertSame(['tokens_input' => 11], $evidence['sessions'][0]['usage_outside_steps']);
        $this->assertSame('this_invocation', $evidence['sessions'][0]['session_totals']['cover']);
    }

    public function test_consumption_nobody_reported_keeps_the_evidence_incomplete(): void
    {
        $this->singleAgentInvocation();
        unset($this->messages[self::ROOT][2]['tokens'], $this->messages[self::ROOT][2]['cost']);
        $this->hear('session.retry.scheduled', self::ROOT, 1021, [
            'message' => 'msg_s2', 'error' => 'provider.internal', 'attempt' => 2,
        ]);

        [$outcome, $evidence] = $this->reconcile();

        $this->assertSame(ReconciliationOutcome::INCOMPLETE, $outcome->state);
        $this->assertSame(['usage_not_reported', 'retries_without_usage'], $outcome->reasons);
        $this->assertSame(1, $evidence['steps'][1]['retries']);
        // The attempt's error is not the step's.
        $this->assertArrayNotHasKey('error', $evidence['steps'][1]);
    }

    /*
    |--------------------------------------------------------------------------
    | Descendants
    |--------------------------------------------------------------------------
    */

    public function test_parallel_and_nested_descendants_are_found_without_a_single_event(): void
    {
        $this->delegatingInvocation();

        [$outcome, $evidence] = $this->reconcile();

        $this->assertSame(ReconciliationOutcome::RECONCILED, $outcome->state, implode(', ', $outcome->reasons));
        $sessions = array_column($evidence['sessions'], null, 'id');
        $this->assertEqualsCanonicalizing(
            [self::ROOT, self::ALPHA, self::BETA, self::NESTED], array_keys($sessions),
        );
        $this->assertSame(self::BETA, $sessions[self::NESTED]['parent_session']);
        $this->assertSame(InvocationScope::DELEGATED, $sessions[self::NESTED]['attributed_by']);
        $this->assertSame('recovered', $sessions[self::NESTED]['source']);
        $this->assertFalse($sessions[self::NESTED]['creation_observed']);
        $this->assertContains('msg_n1', array_column($evidence['steps'], 'id'));
    }

    public function test_a_descendant_no_delegation_names_is_attributed_by_its_descent(): void
    {
        // Interrupted before the call that created it was finished.
        $this->delegatingInvocation();
        unset($this->messages[self::BETA][1]['content'][0]['state']['metadata']);

        [, $evidence] = $this->reconcile();

        $this->assertSame(
            InvocationScope::DESCENDED,
            array_column($evidence['sessions'], 'attributed_by', 'id')[self::NESTED],
        );
    }

    public function test_a_session_the_runtime_no_longer_has_is_reported_and_the_rest_is_kept(): void
    {
        $this->delegatingInvocation();
        unset($this->sessions[self::ALPHA]);

        [$outcome, $evidence] = $this->reconcile();

        $this->assertContains('session_not_persisted', $outcome->reasons);
        $this->assertSame(
            [['session' => self::ALPHA, 'because' => 'session_not_persisted']], $evidence['unattributed'],
        );
        $this->assertContains('msg_n1', array_column($evidence['steps'], 'id'));
    }

    /*
    |--------------------------------------------------------------------------
    | Continued sessions
    |--------------------------------------------------------------------------
    */

    public function test_a_continued_session_attributes_only_what_follows_its_own_submission(): void
    {
        $this->continuedInvocation();

        [$outcome, $evidence] = $this->reconcile(continued: true);

        $this->assertSame(ReconciliationOutcome::RECONCILED, $outcome->state, implode(', ', $outcome->reasons));
        $this->assertSame(['msg_s1', 'msg_s2'], array_column($evidence['steps'], 'id'));
        $this->assertSame([self::ROOT], array_column($evidence['sessions'], 'id'));
        $this->assertSame('the_whole_session', $evidence['sessions'][0]['session_totals']['cover']);
        $this->assertArrayNotHasKey('usage_outside_steps', $evidence['sessions'][0]);
    }

    public function test_the_boundary_is_the_records_order_and_not_a_clock(): void
    {
        $this->continuedInvocation();

        // An earlier step whose timestamp is later than the submission's.
        $this->messages[self::ROOT][1]['time']['created'] = 5000;

        [, $evidence] = $this->reconcile(continued: true);

        $this->assertSame(['msg_s1', 'msg_s2'], array_column($evidence['steps'], 'id'));
    }

    public function test_an_old_descendant_delegated_to_again_contributes_only_its_new_work(): void
    {
        $this->continuedInvocation();
        $this->messages[self::ROOT][4]['content'] = [$this->delegation('call_9', self::ALPHA, 1011)];
        $this->sessions[self::ALPHA] = $this->nativeSession(self::ALPHA, self::ROOT, 100);
        $this->messages[self::ALPHA] = [
            $this->user('msg_a_old', 101), $this->step('msg_a1', 102), $this->idle('msg_a_idle', 103),
            $this->user('msg_a_new', 1012), $this->step('msg_a2', 1013), $this->idle('msg_a_idle2', 1014),
        ];

        [$outcome, $evidence] = $this->reconcile(continued: true);

        $this->assertSame(ReconciliationOutcome::RECONCILED, $outcome->state, implode(', ', $outcome->reasons));
        $alpha = array_column($evidence['sessions'], null, 'id')[self::ALPHA];
        $this->assertSame(InvocationScope::RESUMED, $alpha['attributed_by']);
        $this->assertSame(1011, $alpha['attributed_from']);
        $this->assertCount(1, $alpha['executions']['persisted']);
        $this->assertContains('msg_a2', array_column($evidence['steps'], 'id'));
        $this->assertNotContains('msg_a1', array_column($evidence['steps'], 'id'));
    }

    public function test_an_old_descendant_active_for_no_known_reason_is_not_adopted(): void
    {
        $this->continuedInvocation();
        $this->sessions[self::ALPHA] = $this->nativeSession(self::ALPHA, self::ROOT, 100, updated: 1015);
        $this->messages[self::ALPHA] = [$this->user('msg_a_old', 101), $this->step('msg_a1', 1015)];

        [$outcome, $evidence] = $this->reconcile(continued: true);

        $this->assertContains('unattributed_session', $outcome->reasons);
        $this->assertSame('active_without_a_known_delegation', $evidence['unattributed'][0]['because']);
        $this->assertNotContains('msg_a1', array_column($evidence['steps'], 'id'));
        $this->assertNotContains('/message '.self::ALPHA, $this->reads);
    }

    public function test_history_before_the_submission_is_not_fetched(): void
    {
        $this->continuedInvocation();
        array_unshift($this->messages[self::ROOT], ...array_map(
            fn (int $i): array => $this->step('msg_h'.$i, $i), range(1, 30),
        ));

        $this->reconcile(continued: true);

        // Four records of this invocation, at three to a page.
        $this->assertCount(2, array_keys($this->reads, '/message '.self::ROOT, true));
    }

    /*
    |--------------------------------------------------------------------------
    | Uncertainty
    |--------------------------------------------------------------------------
    */

    public function test_nothing_is_attributed_when_the_submitted_message_is_not_in_the_session(): void
    {
        $this->singleAgentInvocation();
        $this->hearEverything();
        $this->messages[self::ROOT][0]['id'] = 'msg_somebodyelses';

        [$outcome, $evidence] = $this->reconcile();

        // Not even from the events: the runtime was read and contradicts them.
        $this->assertSame(['submission_not_found', 'unattributed_evidence'], $outcome->reasons);
        $this->assertSame([[], []], [$evidence['steps'], $evidence['sessions']]);
        $this->assertSame(['msg_s1', 'msg_s2'], $evidence['unattributed'][0]['observed_steps']);
        $this->assertArrayNotHasKey('tokens_input', $evidence['unattributed'][0]);
    }

    public function test_what_follows_a_later_submission_is_somebody_elses(): void
    {
        $this->singleAgentInvocation();
        array_splice($this->messages[self::ROOT], 2, 0, [$this->user('msg_theirs', 1015)]);
        $this->hearEverything();

        [$outcome, $evidence] = $this->reconcile();

        $this->assertSame(['msg_s1'], array_column($evidence['steps'], 'id'));
        $this->assertSame(['later_submission', 'unattributed_evidence'], $outcome->reasons);
        $this->assertSame(['msg_s2'], $evidence['unattributed'][0]['observed_steps']);
    }

    public function test_an_unrelated_session_on_the_same_server_is_named_and_not_read(): void
    {
        $this->singleAgentInvocation();
        $this->sessions['ses_stranger1'] = $this->nativeSession('ses_stranger1', null, 1005);

        [, $evidence] = $this->reconcile();

        $this->assertSame([[
            'session' => 'ses_stranger1', 'because' => 'not_a_descendant_of_this_invocation',
        ]], $evidence['unattributed']);
    }

    /*
    |--------------------------------------------------------------------------
    | A runtime that stops answering
    |--------------------------------------------------------------------------
    */

    public function test_without_a_runtime_the_events_are_attributed_by_their_own_boundary(): void
    {
        // A continued session: something in it was heard before the prompt.
        $this->hear('session.step.ended', self::ROOT, 900, ['message' => 'msg_before', 'tokens_input' => 7]);
        $this->hearEverything();
        $this->hear('session.tool.success', self::ROOT, 1012, [
            'message' => 'msg_s1', 'call' => 'call_2', 'status' => 'running', 'child_session' => self::ALPHA,
        ]);
        $this->hear('session.created', self::ALPHA, 1012, ['parent_session' => self::ROOT, 'agent' => 'alpha']);
        $this->hear('session.step.started', self::ALPHA, 1013, ['message' => 'msg_a1']);
        $this->hear('session.step.ended', 'ses_stranger1', 1014, ['message' => 'msg_x', 'tokens_input' => 1]);

        [$outcome, $evidence] = $this->reconcile(
            continued: true, persisted: PersistedEvidence::unavailable('server_already_terminated'),
        );

        $this->assertSame(ReconciliationOutcome::UNAVAILABLE, $outcome->state);
        $this->assertContains('server_already_terminated', $outcome->reasons);
        $this->assertSame(['msg_s1', 'msg_s2', 'msg_a1'], array_column($evidence['steps'], 'id'));
        $this->assertSame(['observed' => 3], $evidence['counts']['steps']);
        $this->assertSame(
            [['msg_before'], ['msg_x']], array_column($evidence['unattributed'], 'observed_steps'),
        );
    }

    public function test_a_continued_session_with_no_boundary_in_either_source_attributes_nothing(): void
    {
        $this->hear('session.step.ended', self::ROOT, 1010, ['message' => 'msg_s1', 'tokens_input' => 7]);

        [$outcome, $evidence] = $this->reconcile(
            continued: true, persisted: PersistedEvidence::unavailable('server_already_terminated'),
        );

        $this->assertContains('boundary_not_established', $outcome->reasons);
        $this->assertSame('boundary_not_established', $evidence['unattributed'][0]['because']);
        $this->assertSame([], $evidence['steps']);
        $this->assertSame(['msg_s1'], $evidence['unattributed'][0]['observed_steps']);
    }

    public function test_a_runtime_that_stops_answering_half_way_leaves_what_was_read(): void
    {
        $this->delegatingInvocation();
        $this->onRead = function (string $read): void {
            if ($read === '/message '.self::BETA) {
                throw OpenCodeException::transportUnreachable('GET', '/anything', 'it is gone');
            }
        };

        [$outcome, $evidence] = $this->reconcile();

        $this->assertSame(ReconciliationOutcome::INCOMPLETE, $outcome->state);
        $this->assertContains('msg_a1', array_column($evidence['steps'], 'id'));
        $read = array_column($evidence['sessions'], 'persisted_records', 'id');
        $this->assertSame(PersistedEvidence::COMPLETE, $read[self::ALPHA]);
        $this->assertSame(PersistedEvidence::UNREAD, $read[self::BETA]);
    }

    public function test_one_unreadable_session_does_not_stop_the_others_being_read(): void
    {
        $this->delegatingInvocation();
        $this->onRead = function (string $read): void {
            if ($read === '/message '.self::ALPHA) {
                throw OpenCodeException::nativeHistoryUnreadable('/anything');
            }
        };

        [$outcome, $evidence] = $this->reconcile();

        $this->assertSame(['native_history_unreadable'], $outcome->reasons);
        $this->assertContains('msg_n1', array_column($evidence['steps'], 'id'));
    }

    public function test_reading_is_bounded_as_a_whole(): void
    {
        config()->set('factory.opencode.reconciliation.deadline', 1);
        $this->delegatingInvocation();
        $this->onRead = function (string $read): void {
            if ($read === '/sessions') {
                usleep(1_050_000);
            }
        };

        [$outcome] = $this->reconcile();

        $this->assertContains('deadline_reached', $outcome->reasons);
        // The root, its two pages, and the listing that took too long.
        $this->assertSame(4, $outcome->requests);
    }

    public function test_execution_that_may_still_be_running_is_never_called_reconciled(): void
    {
        $this->singleAgentInvocation();

        [$outcome] = $this->reconcile(settled: false);

        $this->assertSame(['execution_not_established_stopped'], $outcome->reasons);
    }

    /*
    |--------------------------------------------------------------------------
    | The record
    |--------------------------------------------------------------------------
    */

    public function test_the_journal_is_unchanged_and_the_record_is_private_and_written_once(): void
    {
        $this->singleAgentInvocation();
        $this->hearEverything();
        $before = hash_file('sha256', $this->journal->path);

        [$outcome] = $this->reconcile();

        $this->assertSame($before, hash_file('sha256', $this->journal->path));
        $this->assertSame('0600', substr(sprintf('%o', fileperms((string) $outcome->record)), -4));

        [$again] = $this->reconcile();
        $this->assertSame(['evidence_record_unusable'], $again->reasons);
        $this->assertNull($again->record);
        $this->assertSame($outcome->sha256, hash_file('sha256', (string) $outcome->record));
    }

    public function test_a_record_that_cannot_be_written_is_an_outcome_and_not_an_exception(): void
    {
        file_put_contents($this->directory.'/evidence', 'not a directory');
        $this->singleAgentInvocation();

        [$outcome] = $this->reconcile();

        $this->assertSame(ReconciliationOutcome::INCOMPLETE, $outcome->state);
        $this->assertSame(['evidence_record_unusable'], $outcome->reasons);
        $this->assertSame(['recovered' => 2], $outcome->counts['steps']);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** One prompt, a step that writes a file, a step that says so. */
    private function singleAgentInvocation(): void
    {
        $this->sessions[self::ROOT] = $this->nativeSession(self::ROOT, null, 1000, tokens: 300);
        $this->messages[self::ROOT] = [
            $this->user(self::PROMPT, 1005),
            $this->step('msg_s1', 1010, [$this->tool('call_1', 'write', 1011)]),
            $this->step('msg_s2', 1020, tokens: 200),
            $this->idle('msg_idle', 1030),
        ];
    }

    /** The root delegates to alpha and beta at once, and beta delegates again. */
    private function delegatingInvocation(): void
    {
        $this->singleAgentInvocation();
        $this->messages[self::ROOT][1]['content'] = [
            $this->delegation('call_1', self::ALPHA, 1011), $this->delegation('call_2', self::BETA, 1011),
        ];
        $this->sessions[self::ALPHA] = $this->nativeSession(self::ALPHA, self::ROOT, 1012);
        $this->messages[self::ALPHA] = [$this->user('msg_a0', 1012), $this->step('msg_a1', 1013)];
        $this->sessions[self::BETA] = $this->nativeSession(self::BETA, self::ROOT, 1012);
        $this->messages[self::BETA] = [
            $this->user('msg_b0', 1012), $this->step('msg_b1', 1013, [$this->delegation('call_1', self::NESTED, 1014)]),
        ];
        $this->sessions[self::NESTED] = $this->nativeSession(self::NESTED, self::BETA, 1015);
        $this->messages[self::NESTED] = [$this->user('msg_n0', 1015), $this->step('msg_n1', 1016)];
    }

    /** The single-agent invocation, at the end of a session that had one before. */
    private function continuedInvocation(): void
    {
        $this->singleAgentInvocation();
        $this->sessions[self::ROOT]['time']['created'] = 1;
        array_unshift(
            $this->messages[self::ROOT],
            $this->user('msg_earlier', 10), $this->step('msg_e1', 20), $this->idle('msg_e_idle', 30),
        );
    }

    /** Every event of the single-agent invocation. */
    private function hearEverything(): void
    {
        $this->hear('session.inbox.enqueued', self::ROOT, 1005, ['message' => self::PROMPT, 'kind' => 'user']);
        $this->hear('session.step.started', self::ROOT, 1010, ['message' => 'msg_s1', 'agent' => 'factory-primary', 'model' => 'primary', 'provider' => 'sim', 'variant' => 'default']);
        $this->hear('session.tool.input.started', self::ROOT, 1011, ['message' => 'msg_s1', 'call' => 'call_1', 'tool' => 'write']);
        $this->hear('session.tool.success', self::ROOT, 1012, ['message' => 'msg_s1', 'call' => 'call_1', 'executed' => false]);
        $this->hear('session.step.ended', self::ROOT, 1013, ['message' => 'msg_s1', 'finish' => 'stop', 'tokens_input' => 100, 'cost' => 0.1]);
        $this->hear('session.step.started', self::ROOT, 1020, ['message' => 'msg_s2', 'agent' => 'factory-primary', 'model' => 'primary', 'provider' => 'sim', 'variant' => 'default']);
        $this->hear('session.step.ended', self::ROOT, 1021, ['message' => 'msg_s2', 'finish' => 'stop', 'tokens_input' => 200, 'cost' => 0.1]);
    }

    /** @param  array<string, mixed>  $fields */
    private function hear(string $type, string $session, int $created, array $fields = []): void
    {
        $this->journal->append('event', compact('type', 'session', 'created', 'fields'));
    }

    /** @return array{0: ReconciliationOutcome, 1: array<string, mixed>} */
    private function reconcile(
        bool $continued = false,
        ?PersistedEvidence $persisted = null,
        bool $settled = true,
    ): array {
        $submission = new PromptSubmission(
            workspaceId: 'workspace',
            outcome: PromptSubmission::ACCEPTED,
            selection: (new ReflectionClass(EngineeringSelection::class))->newInstanceWithoutConstructor(),
            sessionId: self::ROOT,
            continued: $continued,
            messageId: self::PROMPT,
            requestedMessageId: self::PROMPT,
            sent: true,
        );

        $configuration = $this->mock(OpenCodeConfiguration::class);
        $configuration->shouldReceive('deliveredSecrets')->andReturn([]);

        $persisted ??= (new EvidenceRecovery($this->history(), $configuration))->recover(
            (new ReflectionClass(PreparedWorkspace::class))->newInstanceWithoutConstructor(),
            $this->runningServer(),
            $submission,
        );

        $outcome = (new EvidenceReconciliation)->reconcile(self::ID, $submission, $persisted, null, $settled);

        return [$outcome, EvidenceRecord::read(self::ID) ?? []];
    }

    /** A server handle, which nothing here opens: the reads it would carry are scripted. */
    private function runningServer(): RunningServer
    {
        $running = (new ReflectionClass(RunningServer::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($running, 'connection'))->setValue(
            $running, (new ReflectionClass(ServerConnection::class))->newInstanceWithoutConstructor(),
        );

        return $running;
    }

    /** The persisted state above, as the transport would answer for it. */
    private function history(): NativeHistory
    {
        $transport = $this->mock(OpenCodeTransport::class);
        $transport->shouldReceive('request')->andReturnUsing(
            function ($prepared, $connection, string $method, string $path, array $query = []): OpenCodeResponse {
                $this->assertSame('GET', $method);

                $id = explode('/', $path)[3] ?? null;
                $read = match (true) {
                    $id === null => '/sessions',
                    str_ends_with($path, '/message') => '/message '.$id,
                    default => '/session '.$id,
                };

                $this->reads[] = $read;

                if ($this->onRead !== null) {
                    ($this->onRead)($read);
                }

                if ($id !== null && ! isset($this->sessions[$id])) {
                    return $this->answered(['_tag' => 'SessionNotFoundError'], 404);
                }

                if ($read === '/session '.$id) {
                    return $this->answered(['data' => $this->sessions[$id]]);
                }

                $rows = $id === null
                    ? collect($this->sessions)->sortByDesc('time.updated')->values()->all()
                    : $this->messages[$id];

                // A cursor carries its direction and cannot be sent with one.
                [$offset, $order] = isset($query['cursor'])
                    ? explode(':', $query['cursor'])
                    : [0, $query['order'] ?? 'asc'];
                $rows = $order === 'desc' ? array_reverse($rows) : $rows;
                $page = array_slice($rows, (int) $offset, (int) $query['limit']);

                // The runtime offers a next page even when there is none.
                return $this->answered(['data' => $page, 'cursor' => [
                    'next' => ($offset + count($page)).':'.$order,
                ]]);
            },
        );

        return new NativeHistory($transport);
    }

    /** @param  array<string, mixed>  $body */
    private function answered(array $body, ?int $status = null): OpenCodeResponse
    {
        return new OpenCodeResponse(
            method: 'GET',
            path: '/scripted',
            successful: $status === null,
            status: $status,
            reason: null,
            body: (string) json_encode($body, JSON_PRESERVE_ZERO_FRACTION),
            elapsedMs: 1,
        );
    }

    /** @return array<string, mixed> */
    private function user(string $id, int $created): array
    {
        return ['id' => $id, 'type' => 'user', 'text' => 'content', 'time' => ['created' => $created]];
    }

    /** @return array<string, mixed> */
    private function idle(string $id, int $created): array
    {
        return ['id' => $id, 'type' => 'idle', 'outcome' => 'succeeded', 'time' => ['created' => $created]];
    }

    /**
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<string, mixed>
     */
    private function step(string $id, int $created, array $tools = [], int $tokens = 100): array
    {
        return [
            'id' => $id, 'type' => 'assistant', 'agent' => 'factory-primary',
            'model' => ['id' => 'primary', 'providerID' => 'sim', 'variant' => 'default'],
            'content' => $tools, 'finish' => 'stop', 'cost' => 0.1, 'tokens' => ['input' => $tokens],
            'time' => ['created' => $created, 'completed' => $created + 1],
        ];
    }

    /** @return array<string, mixed> */
    private function tool(string $call, string $name, int $created): array
    {
        return [
            'type' => 'tool', 'id' => $call, 'name' => $name, 'executed' => false,
            'state' => ['status' => 'completed'], 'time' => ['created' => $created],
        ];
    }

    /** @return array<string, mixed> */
    private function delegation(string $call, string $child, int $created): array
    {
        return array_replace($this->tool($call, 'subagent', $created), [
            'state' => ['status' => 'completed', 'metadata' => ['sessionID' => $child]],
        ]);
    }

    /** @return array<string, mixed> */
    private function nativeSession(string $id, ?string $parent, int $created, ?int $updated = null, int $tokens = 100): array
    {
        return [
            'id' => $id, 'parentID' => $parent, 'agent' => 'factory-primary', 'outcome' => 'succeeded',
            'cost' => 0.2, 'tokens' => ['input' => $tokens],
            'time' => ['created' => $created, 'updated' => $updated ?? max($created, $parent === null ? 1030 : $created)],
        ];
    }
}
