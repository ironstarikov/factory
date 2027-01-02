<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\EffectiveConfiguration;
use App\OpenCode\EngineeringInvocation;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\NativeSessions;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeInstallation;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\PromptSubmission;
use App\OpenCode\RunningServer;
use App\OpenCode\RuntimeReadiness;
use App\OpenCode\ServerReadiness;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Creating and continuing native OpenCode sessions, and submitting one
 * engineering prompt to a runtime that has been verified ready.
 *
 * The workspace, the installed configuration, the server lifecycle, readiness
 * verification and the transport are all real. What is faked is the container
 * and the runtime's own answers, in the shapes the feasibility study measured
 * the real 2.7.0 runtime answering in — including the one that governs this
 * whole chapter: **`POST …/prompt` answers with the user message**, so a
 * successful answer is acceptance and is not, and cannot be, completion.
 *
 * Three things these tests exist to pin down, in order of how expensive
 * getting them wrong would be:
 *
 * 1. **Nothing is ever retried.** Every failing submission is asserted to have
 *    made exactly one request to the prompt route. A retried POST against a
 *    session API is a duplicated instruction — an engineering agent doing the
 *    work twice, with real file changes no retry can take back.
 * 2. **Three outcomes, not two.** A request whose fate was not established is
 *    uncertain, and is neither reported as accepted nor resubmitted.
 * 3. **Authorisation comes from the administrator's document.** A model the
 *    runtime resolved from a provider's catalogue is not selectable.
 *
 * The real pinned executable against real servers in real containers is
 * exercised separately, by hand, and reported in the README.
 */
class EngineeringInvocationTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    /** A session this workspace's runtime holds, in the shape the real one answers in. */
    private const SESSION = 'ses_factory0000000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $archive = $this->releaseArchive('the-executable');

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->approveConfiguration();
        $this->provideEngineeringCredentials();
        $this->fakeDownload($archive);
        $this->fakeContainer();

        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $this->prepared = (new DevContainers)->provision($this->workspace);

        app(OpenCodeInstallation::class)->install($this->prepared);
        app(OpenCodeConfiguration::class)->configure($this->prepared);

        config()->set('factory.opencode.readiness.timeout', 3);
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Native sessions
    |--------------------------------------------------------------------------
    */

    public function test_it_creates_a_native_session_on_the_selected_agent_and_model(): void
    {
        $running = $this->started($this->runtime());

        $session = app(EngineeringInvocation::class)->session(
            $this->prepared,
            $running,
            $this->selection('factory-primary', 'deepseek/deepseek-flash#high'),
        );

        $this->assertSame(self::SESSION, $session->id);
        $this->assertNull($session->parentID);
        $this->assertFalse($session->isDescendant());

        $body = $this->bodyOf('POST', '/api/session');

        $this->assertSame('factory-primary', $body['agent']);
        // Model.Ref is {"id","providerID"}, never "modelID".
        $this->assertSame(
            ['providerID' => 'deepseek', 'id' => 'deepseek-flash', 'variant' => 'high'],
            $body['model'],
        );
        $this->assertSame($this->prepared->workspaceId(), $body['metadata'][NativeSessions::WORKSPACE_KEY]);
    }

    public function test_it_records_the_workspace_on_every_session_it_creates(): void
    {
        $running = $this->started($this->runtime());

        app(EngineeringInvocation::class)->session(
            $this->prepared,
            $running,
            $this->selection(),
            metadata: [NativeSessions::REQUEST_KEY => '01FACTORYREQUEST'],
        );

        $metadata = $this->bodyOf('POST', '/api/session')['metadata'];

        $this->assertSame('01FACTORYREQUEST', $metadata[NativeSessions::REQUEST_KEY]);
        $this->assertSame($this->prepared->workspaceId(), $metadata[NativeSessions::WORKSPACE_KEY]);
    }

    public function test_a_caller_cannot_overwrite_the_recorded_workspace(): void
    {
        $running = $this->started($this->runtime());

        app(EngineeringInvocation::class)->session(
            $this->prepared,
            $running,
            $this->selection(),
            metadata: [NativeSessions::WORKSPACE_KEY => 'someone-elses-workspace'],
        );

        $this->assertSame(
            $this->prepared->workspaceId(),
            $this->bodyOf('POST', '/api/session')['metadata'][NativeSessions::WORKSPACE_KEY],
        );
    }

    public function test_it_retrieves_an_existing_session(): void
    {
        $running = $this->started($this->runtime());

        $session = app(EngineeringInvocation::class)->session(
            $this->prepared, $running, $this->selection(), self::SESSION,
        );

        $this->assertSame(self::SESSION, $session->id);
        $this->assertSame('factory-primary', $session->agent);
        $this->assertSame('deepseek/deepseek-flash', $session->model);
        $this->assertSame('/workspaces/repository', $session->directory);

        // Retrieval reads; it does not create.
        $this->assertSame([], $this->requestsTo('POST', '/api/session'));
    }

    public function test_it_refuses_a_session_another_workspace_recorded(): void
    {
        $running = $this->started($this->runtime([
            '/api/session/'.self::SESSION => $this->answer($this->sessionObject([
                'metadata' => [NativeSessions::WORKSPACE_KEY => '01ANOTHERWORKSPACE000000000'],
            ])),
        ]));

        $this->assertRefusal('session_not_in_workspace', fn () => app(EngineeringInvocation::class)->session(
            $this->prepared, $running, $this->selection(), self::SESSION,
        ));
    }

    public function test_it_refuses_a_session_the_runtime_reports_against_another_directory(): void
    {
        $running = $this->started($this->runtime([
            '/api/session/'.self::SESSION => $this->answer($this->sessionObject([
                'metadata' => [],
                'location' => ['directory' => '/workspaces/some-other-checkout'],
            ])),
        ]));

        $this->assertRefusal('session_not_in_workspace', fn () => app(EngineeringInvocation::class)->session(
            $this->prepared, $running, $this->selection(), self::SESSION,
        ));
    }

    public function test_it_refuses_a_session_this_workspaces_runtime_does_not_have(): void
    {
        // Exactly what the study measured workspace 2 getting when it asked
        // for workspace 1's session: the data directories are separate.
        $running = $this->started($this->runtime([
            '/api/session/ses_otherworkspace0000000001' => [
                'status' => 404,
                'body' => '{"_tag":"SessionNotFoundError","sessionID":"ses_otherworkspace0000000001"}',
            ],
        ]));

        $this->assertRefusal('session_not_found', fn () => app(EngineeringInvocation::class)->session(
            $this->prepared, $running, $this->selection(), 'ses_otherworkspace0000000001',
        ));
    }

    public function test_it_refuses_an_identifier_that_is_not_a_native_session_id_without_asking_the_runtime(): void
    {
        $running = $this->started($this->runtime());

        $this->assertRefusal('invalid_session_identifier', fn () => app(EngineeringInvocation::class)->session(
            $this->prepared, $running, $this->selection(), '../../api/info',
        ));

        $this->assertSame([], $this->transportRequests());
    }

    public function test_it_retrieves_the_messages_of_a_session(): void
    {
        $running = $this->started($this->runtime());

        $messages = app(EngineeringInvocation::class)->messages($this->prepared, $running, self::SESSION);

        $this->assertCount(2, $messages);
        $this->assertSame('user', $messages[0]->type);
        $this->assertSame('Write the experiment file.', $messages[0]->text);
        $this->assertSame('assistant', $messages[1]->type);
        // "default" is the runtime saying "no variant", not a variant name.
        $this->assertSame('deepseek/deepseek-flash', $messages[1]->model);
        $this->assertSame(['text', 'tool'], $messages[1]->parts);
        $this->assertSame(['write'], $messages[1]->tools);

        // Oldest first, explicitly: the runtime answers newest-first by default.
        $this->assertStringContainsString(
            'order=asc',
            (string) $this->requestsTo('GET', '/api/session/'.self::SESSION.'/message')[0]['target'],
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Prompt submission
    |--------------------------------------------------------------------------
    */

    public function test_it_submits_a_prompt_to_a_session_it_creates(): void
    {
        $submission = $this->submit('Write EXPERIMENT.txt in the repository root.');

        $this->assertSame(PromptSubmission::ACCEPTED, $submission->outcome);
        $this->assertTrue($submission->accepted());
        $this->assertSame(self::SESSION, $submission->sessionId);
        $this->assertFalse($submission->continued);
        $this->assertSame('msg_user0000000000000000001', $submission->messageId);
        $this->assertTrue($submission->sent);
        $this->assertNull($submission->reason);

        $body = $this->bodyOf('POST', '/api/session/'.self::SESSION.'/prompt');

        // The pinned runtime's prompt body accepts "text" and attachments and
        // nothing else — no agent and no model — so the selection lives on the
        // session, which is what create() and select() put it there for.
        $this->assertSame('Write EXPERIMENT.txt in the repository root.', $body['text']);
        $this->assertSame($this->prepared->workspaceId(), $body['metadata'][NativeSessions::WORKSPACE_KEY]);
        $this->assertArrayNotHasKey('agent', $body);
        $this->assertArrayNotHasKey('model', $body);
    }

    public function test_a_caller_may_name_the_message_the_prompt_will_be_recorded_under(): void
    {
        $submission = $this->submit(
            'Do the work.',
            messageId: 'msg_factorynamedthisone00001',
        );

        $this->assertTrue($submission->accepted(), $submission->summary());

        // The pinned runtime accepts the user message's own identifier on the
        // prompt body's "id", returns it verbatim, treats a repeat of it in
        // the same session as the original message rather than a second one,
        // and answers 409 for a repeat in another session. All four were
        // measured against a real server.
        $this->assertSame('msg_factorynamedthisone00001', $this->bodyOf('POST', '/api/session/'.self::SESSION.'/prompt')['id']);
        $this->assertSame('msg_factorynamedthisone00001', $submission->requestedMessageId);
        $this->assertSame('msg_factorynamedthisone00001', $submission->messageId);
    }

    public function test_a_prompt_that_names_no_message_leaves_the_runtime_to_mint_one(): void
    {
        $submission = $this->submit('Do the work.');

        $this->assertArrayNotHasKey('id', $this->bodyOf('POST', '/api/session/'.self::SESSION.'/prompt'));
        $this->assertNull($submission->requestedMessageId);
        $this->assertSame('msg_user0000000000000000001', $submission->messageId);
    }

    public function test_an_identifier_the_runtime_would_refuse_is_refused_before_anything_is_sent(): void
    {
        // Measured: a bare ULID, a UUID, an empty string and anything with a
        // dash or a space are all answered 400 by the pinned runtime. Sending
        // one would turn a durable identity into a failed submission.
        $submission = $this->submit('Do the work.', messageId: '01mb71jmgew0j95cy3vstvh12t');

        $this->assertTrue($submission->rejected());
        $this->assertSame('invalid_message_identifier', $submission->failure);
        $this->assertFalse($submission->sent);
        $this->assertSame([], $this->requestsTo('POST', '/api/session/'.self::SESSION.'/prompt'));
    }

    public function test_acceptance_is_never_reported_as_completion(): void
    {
        $submission = $this->submit('Do the work.');

        $this->assertTrue($submission->accepted());
        $this->assertFalse($submission->engineeringComplete());
        $this->assertFalse($submission->describe()['engineering_complete']);
        $this->assertStringContainsString('acceptance and not completion', $submission->summary());
    }

    public function test_it_continues_an_existing_session_without_creating_one(): void
    {
        $submission = $this->submit('Continue: summarise what you already did.', sessionId: self::SESSION);

        $this->assertTrue($submission->accepted());
        $this->assertTrue($submission->continued);
        $this->assertSame(self::SESSION, $submission->sessionId);

        $this->assertSame([], $this->requestsTo('POST', '/api/session'));
        $this->assertCount(1, $this->requestsTo('GET', '/api/session/'.self::SESSION));
    }

    public function test_the_prompt_text_never_reaches_a_host_argument_list(): void
    {
        $this->submit('CANARY-PROMPT-TEXT-0001');

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString('CANARY-PROMPT-TEXT-0001', $invocation['command']);
        }

        // It travelled on standard input instead, and was assembled inside the
        // container.
        $this->assertStringContainsString(
            'CANARY-PROMPT-TEXT-0001',
            (string) json_encode($this->bodyOf('POST', '/api/session/'.self::SESSION.'/prompt')),
        );
    }

    public function test_the_model_variant_is_put_on_the_session_the_prompt_runs_in(): void
    {
        $submission = $this->submit('Think hard.', selection: $this->selection(
            'factory-primary', 'deepseek/deepseek-flash', 'high',
        ));

        $this->assertTrue($submission->accepted());
        $this->assertSame(
            ['providerID' => 'deepseek', 'id' => 'deepseek-flash', 'variant' => 'high'],
            $this->bodyOf('POST', '/api/session')['model'],
        );
    }

    public function test_it_puts_the_selection_on_a_session_it_continues(): void
    {
        // A continued session carries whatever the last invocation left on it,
        // and the prompt body cannot carry an agent or a model, so the
        // selection is applied to the session before the prompt is sent.
        $submission = $this->submit(
            'Continue.',
            sessionId: self::SESSION,
            selection: $this->selection('factory-primary', 'deepseek/deepseek-flash', 'high'),
        );

        $this->assertTrue($submission->accepted());
        $this->assertSame(
            ['agent' => 'factory-primary'],
            $this->bodyOf('POST', '/api/session/'.self::SESSION.'/agent'),
        );
        $this->assertSame(
            ['model' => ['providerID' => 'deepseek', 'id' => 'deepseek-flash', 'variant' => 'high']],
            $this->bodyOf('POST', '/api/session/'.self::SESSION.'/model'),
        );
    }

    public function test_a_selection_the_runtime_refuses_prevents_the_prompt(): void
    {
        $submission = $this->submit('Continue.', sessionId: self::SESSION, responses: [
            'POST /api/session/'.self::SESSION.'/model' => ['status' => 400, 'body' => '{"error":"no"}'],
        ]);

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertSame('selection_not_applied', $submission->failure);
        $this->assertFalse($submission->sent);
        $this->assertSame([], $this->requestsTo('POST', '/api/session/'.self::SESSION.'/prompt'));
    }

    /*
    |--------------------------------------------------------------------------
    | Refusals, with nothing on the wire
    |--------------------------------------------------------------------------
    */

    public function test_it_refuses_to_submit_to_a_runtime_that_is_not_engineering_ready(): void
    {
        $running = $this->started($this->runtime());

        $submission = app(EngineeringInvocation::class)->submit(
            $this->prepared,
            $running,
            new ServerReadiness(
                workspaceId: $this->prepared->workspaceId(),
                state: ServerReadiness::INITIALISING,
                effective: EffectiveConfiguration::none(),
            ),
            $this->selection(),
            'Do the work.',
        );

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertSame('runtime_not_engineering_ready', $submission->failure);
        $this->assertFalse($submission->sent);
        $this->assertTrue($submission->safeToSubmitAgain());
        $this->assertSame([], $this->transportRequests());
    }

    public function test_it_refuses_a_readiness_verification_from_another_workspace(): void
    {
        $running = $this->started($this->runtime());

        $submission = app(EngineeringInvocation::class)->submit(
            $this->prepared,
            $running,
            new ServerReadiness(
                workspaceId: '01SOMEOTHERWORKSPACE0000000',
                state: ServerReadiness::READY,
                effective: EffectiveConfiguration::none(),
            ),
            $this->selection(),
            'Do the work.',
        );

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertSame('runtime_not_engineering_ready', $submission->failure);
        $this->assertStringContainsString('not transferable', (string) $submission->reason);
        $this->assertSame([], $this->transportRequests());
    }

    public function test_it_refuses_an_empty_prompt(): void
    {
        $submission = $this->submit("   \n  ");

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertSame('invalid_prompt', $submission->failure);
        $this->assertSame([], $this->transportRequests());
    }

    public function test_it_refuses_a_prompt_beyond_the_configured_ceiling(): void
    {
        config()->set('factory.opencode.invocation.max_prompt_bytes', 64);

        $submission = $this->submit(str_repeat('a', 65));

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertSame('invalid_prompt', $submission->failure);
        $this->assertSame([], $this->transportRequests());
    }

    public function test_it_refuses_a_second_invocation_while_the_workspace_already_has_one_running(): void
    {
        $submission = $this->submit('Do more work.', responses: [
            '/api/session/active' => $this->answer([self::SESSION => ['sessionID' => self::SESSION]]),
        ]);

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertSame('invocation_already_active', $submission->failure);
        $this->assertStringContainsString(self::SESSION, (string) $submission->reason);
        $this->assertSame([], $this->requestsTo('POST', '/api/session'));
    }

    public function test_it_refuses_to_submit_when_running_work_cannot_be_established(): void
    {
        $submission = $this->submit('Do the work.', responses: [
            '/api/session/active' => ['status' => 500, 'body' => '{"error":"nope"}'],
        ]);

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertSame('session_activity_unknown', $submission->failure);
        $this->assertSame([], $this->requestsTo('POST', '/api/session/'.self::SESSION.'/prompt'));
    }

    public function test_it_reports_a_refused_prompt_as_rejected(): void
    {
        $submission = $this->submit('Do the work.', responses: [
            'POST /api/session/'.self::SESSION.'/prompt' => ['status' => 400, 'body' => '{"error":"bad request"}'],
        ]);

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertSame('prompt_refused', $submission->failure);
        $this->assertTrue($submission->sent);
        // It was sent, so it is not safe to simply send again.
        $this->assertFalse($submission->safeToSubmitAgain());
        $this->assertCount(1, $this->requestsTo('POST', '/api/session/'.self::SESSION.'/prompt'));
    }

    public function test_it_never_retries_a_prompt_the_runtime_refused_with_a_server_error(): void
    {
        $submission = $this->submit('Do the work.', responses: [
            'POST /api/session/'.self::SESSION.'/prompt' => ['status' => 500, 'body' => '{"error":"boom"}'],
        ]);

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertCount(1, $this->requestsTo('POST', '/api/session/'.self::SESSION.'/prompt'));
    }

    /*
    |--------------------------------------------------------------------------
    | Uncertainty
    |--------------------------------------------------------------------------
    */

    public function test_it_reports_a_submission_whose_fate_is_unknown_as_uncertain(): void
    {
        // The server stopped answering between the admission checks and the
        // prompt: the request may have arrived, may have been accepted, and
        // may be running right now.
        $submission = $this->submit('Do the work.', responses: [
            'POST /api/session/'.self::SESSION.'/prompt' => ['refused' => true],
        ]);

        $this->assertSame(PromptSubmission::UNCERTAIN, $submission->outcome);
        $this->assertTrue($submission->uncertain());
        $this->assertFalse($submission->accepted());
        $this->assertFalse($submission->safeToSubmitAgain());
        $this->assertSame('transport_unreachable', $submission->failure);
        $this->assertStringContainsString('NOT resubmitted', $submission->summary());
        $this->assertCount(1, $this->requestsTo('POST', '/api/session/'.self::SESSION.'/prompt'));
    }

    public function test_it_reports_an_unreadable_successful_answer_as_uncertain(): void
    {
        $submission = $this->submit('Do the work.', responses: [
            'POST /api/session/'.self::SESSION.'/prompt' => ['status' => 200, 'body' => 'not-json'],
        ]);

        $this->assertSame(PromptSubmission::UNCERTAIN, $submission->outcome);
        $this->assertSame('prompt_answer_not_understood', $submission->failure);
        $this->assertCount(1, $this->requestsTo('POST', '/api/session/'.self::SESSION.'/prompt'));
    }

    public function test_it_reports_an_authentication_rejection_as_a_refusal_because_nothing_was_sent(): void
    {
        // The native client makes a version handshake before every call, and
        // a server that refuses the password refuses it there — so the prompt
        // route was never reached and a rejection is the honest answer.
        $submission = $this->submit('Do the work.', responses: [
            'POST /api/session/'.self::SESSION.'/prompt' => ['unauthorised' => true],
        ]);

        $this->assertSame(PromptSubmission::REJECTED, $submission->outcome);
        $this->assertSame('transport_authentication_rejected', $submission->failure);
        $this->assertFalse($submission->sent);
        $this->assertTrue($submission->safeToSubmitAgain());
    }

    /*
    |--------------------------------------------------------------------------
    | The invocation boundary
    |--------------------------------------------------------------------------
    */

    public function test_it_refuses_a_running_server_belonging_to_another_workspace(): void
    {
        $running = $this->started($this->runtime());

        $other = $this->prepareWorkspaceFixture();
        $elsewhere = new PreparedWorkspace(
            workspace: $other,
            containerId: $this->prepared->containerId,
            containerWorkspaceFolder: $this->prepared->containerWorkspaceFolder,
            remoteUser: $this->prepared->remoteUser,
            configPath: $this->prepared->configPath,
            idLabels: $this->prepared->idLabels,
            composeProject: $this->prepared->composeProject,
            readiness: $this->prepared->readiness,
        );

        $this->assertRefusal('stale_connection', fn () => app(EngineeringInvocation::class)->submit(
            $elsewhere, $running, $this->ready(), $this->selection(), 'Do the work.',
        ));
    }

    public function test_it_refuses_a_second_concurrent_submission_in_one_workspace(): void
    {
        $running = $this->started($this->runtime());

        // Hold the workspace's own lock the way a competing invocation would.
        $handle = fopen(dirname(app(OpenCodeConfiguration::class)->recordPath($this->prepared)).'/.lock', 'c');
        flock($handle, LOCK_EX | LOCK_NB);

        try {
            $this->assertRefusal('invocation_busy', fn () => app(EngineeringInvocation::class)->submit(
                $this->prepared, $running, $this->ready(), $this->selection(), 'Do the work.',
            ));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->assertSame([], $this->transportRequests());
    }

    public function test_readiness_verification_itself_submits_nothing(): void
    {
        $running = $this->started($this->runtime());

        app(RuntimeReadiness::class)->verify($this->prepared, $running, 'factory-primary');

        foreach ($this->transportRequests() as $request) {
            $this->assertSame('GET', $request['method'], 'readiness made a '.$request['method'].' request');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Submit one prompt against a ready runtime, with the runtime's answers a
     * test is about.
     *
     * @param  array<string, mixed>  $responses
     */
    private function submit(
        string $prompt,
        ?string $sessionId = null,
        ?EngineeringSelection $selection = null,
        array $responses = [],
        ?string $messageId = null,
    ): PromptSubmission {
        $running = $this->started($this->runtime($responses));

        return app(EngineeringInvocation::class)->submit(
            $this->prepared,
            $running,
            $this->ready(),
            $selection ?? $this->selection(),
            $prompt,
            $sessionId,
            messageId: $messageId,
        );
    }

    /**
     * A completed, successful readiness verification for this workspace.
     *
     * Constructed rather than performed, because what these tests are about is
     * what happens *after* readiness; that verification itself works is the
     * readiness suite's subject, and the one test above asserts the two meet.
     */
    private function ready(): ServerReadiness
    {
        return new ServerReadiness(
            workspaceId: $this->prepared->workspaceId(),
            state: ServerReadiness::READY,
            effective: EffectiveConfiguration::none(),
        );
    }

    private function selection(
        string $agent = 'factory-primary',
        ?string $model = null,
        ?string $variant = null,
    ): EngineeringSelection {
        return app(EngineeringInvocation::class)->authorise($agent, $model, $variant);
    }

    /**
     * The native answers of a resolved runtime that also holds one session.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function runtime(array $overrides = []): array
    {
        return $this->resolvedRuntime(overrides: array_replace([
            '/api/session/active' => $this->answer([]),
            'POST /api/session' => $this->answer($this->sessionObject()),
            '/api/session/'.self::SESSION => $this->answer($this->sessionObject()),
            // Measured: the prompt route answers with the user message,
            // immediately, before the assistant has produced a token.
            'POST /api/session/'.self::SESSION.'/prompt' => $this->answer([
                'id' => 'msg_user0000000000000000001',
                'sessionID' => self::SESSION,
                'type' => 'user',
                'time' => ['created' => 1760000002],
                'payload' => ['text' => 'the prompt, echoed back as the user message'],
                'delivery' => 'steer',
            ]),
            'POST /api/session/'.self::SESSION.'/agent' => ['status' => 204, 'body' => ''],
            'POST /api/session/'.self::SESSION.'/model' => ['status' => 204, 'body' => ''],
            // Measured: messages are flat, carry a "type" and no "role", a
            // user message carries its text directly and an assistant one
            // carries "content" parts, an agent and a model reference.
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                [
                    'id' => 'msg_0001',
                    'type' => 'user',
                    'text' => 'Write the experiment file.',
                    'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
                    'time' => ['created' => 1760000002],
                ],
                [
                    'id' => 'msg_0002',
                    'type' => 'assistant',
                    'agent' => 'factory-primary',
                    'model' => ['providerID' => 'deepseek', 'id' => 'deepseek-flash', 'variant' => 'default'],
                    'content' => [
                        ['type' => 'text', 'text' => 'Done.'],
                        ['type' => 'tool', 'name' => 'write', 'id' => 'call_0001'],
                    ],
                    'time' => ['created' => 1760000003],
                ],
            ]),
        ], $overrides));
    }

    /**
     * One session object, as the runtime reports it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sessionObject(array $overrides = []): array
    {
        return array_replace([
            'id' => self::SESSION,
            'parentID' => null,
            // Measured: the session's own location is nested in the session
            // object, and is not the envelope other routes carry.
            'location' => ['directory' => '/workspaces/repository'],
            'agent' => 'factory-primary',
            'model' => ['providerID' => 'deepseek', 'id' => 'deepseek-flash'],
            'title' => 'Factory invocation',
            'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
            'time' => ['created' => 1760000000, 'updated' => 1760000001],
        ], $overrides);
    }

    /**
     * One started server, with the runtime answers one test is about.
     *
     * @param  array<string, mixed>  $responses
     */
    private function started(array $responses): RunningServer
    {
        $this->fakeContainer(['responses' => $responses]);

        $running = app(OpenCodeServer::class)->start($this->prepared);

        $this->invocations = [];
        $this->containerCommands = [];
        $this->forgetTransportRecords();

        return $running;
    }

    /**
     * Every transport request made to one route.
     *
     * @return array<int, array<string, mixed>>
     */
    private function requestsTo(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->transportRequests(),
            fn (array $request) => $request['method'] === $method && $request['path'] === $path,
        ));
    }

    /**
     * The decoded JSON body of the one request made to one route.
     *
     * @return array<string, mixed>
     */
    private function bodyOf(string $method, string $path): array
    {
        $requests = $this->requestsTo($method, $path);

        $this->assertCount(1, $requests, sprintf('expected exactly one "%s %s"', $method, $path));

        return (array) json_decode((string) $requests[0]['body'], true);
    }

    private function assertRefusal(string $type, callable $operation): void
    {
        try {
            $operation();
        } catch (OpenCodeException $e) {
            $this->assertSame($type, $e->type, $e->getMessage());

            return;
        }

        $this->fail(sprintf('Expected a [%s] refusal and nothing was refused.', $type));
    }
}
