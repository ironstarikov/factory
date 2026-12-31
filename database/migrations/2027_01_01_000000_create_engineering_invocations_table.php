<?php

use App\Enums\EngineeringInvocationState;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One durable record per engineering invocation.
 *
 * The first entity in the Factory that is not a request or a repository, and
 * it exists because an invocation is the first thing the Factory does that it
 * cannot afterwards reconstruct. A workspace can be rebuilt from the request
 * row; a container can be inspected; a native session is persisted by the
 * runtime itself. What *was asked for*, *under which selection*, *against
 * which runtime*, *with which outcome* and *whether anything was left running*
 * exist nowhere once the Factory process ends, and this is where they live.
 *
 * A Factory Request may have several: the association is deliberately
 * one-to-many, because a request that is retried, continued or split across
 * prompts is one request and several invocations, and collapsing them onto the
 * request row would mean the second overwriting the first's account of itself.
 * The request's own lifecycle is untouched by all of it — nothing here reads
 * or writes `factory_requests.status`.
 *
 * ## Three guarantees are in the schema rather than in PHP
 *
 * **One active invocation per workspace.** `active_workspace_id` holds the
 * workspace identifier while the invocation is unresolved and null once it is
 * finished with, and it is unique. A second invocation for the same workspace
 * therefore cannot be inserted at all, by anything, in any process — the
 * uniqueness is the guarantee and the PHP check is the legible half of it.
 * NULLs do not collide in any supported database, which is what lets the same
 * workspace have any number of *resolved* invocations.
 *
 * **The request association outlives the registration.** The foreign key
 * restricts deletion rather than cascading it, for the same reason the request
 * table's own does: an invocation records what was asked of a repository, and
 * losing that because a row was later removed rewrites history.
 *
 * **Outcomes are recorded independently.** Submission, execution, interruption
 * and shutdown each have their own column, and none of them is derived from
 * another. An execution that succeeded and a shutdown that could not be
 * confirmed are both true at once, and the schema is incapable of letting the
 * first conceal the second.
 *
 * ## What is deliberately not here
 *
 * No credential, in any column — the configuration snapshot is assembled from
 * an allowlist of fields rather than copied from the installed document, so
 * there is nothing to redact. No token counts, no costs and no provider
 * responses: economic attribution is a later milestone, and this keeps only
 * the identities and prices that milestone will need to do it against the
 * runtime's own books. No event transcript: the runtime holds the session.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engineering_invocations', function (Blueprint $table) {
            // Internal invocation ID. ULID: externally opaque, sortable by the
            // order invocations were created, and generated before anything
            // external to the Factory has happened.
            $table->ulid('id')->primary();

            // The request this invocation was performed for. Restricted on
            // delete: an invocation is a record of work done on a request's
            // behalf and does not outlive its association with it.
            $table->foreignUlid('factory_request_id')
                ->constrained('factory_requests')
                ->restrictOnDelete();

            // The workspace the invocation ran in, and the container that
            // workspace had when it started. The container identity is
            // recorded because a PID, a session and a server log all mean
            // nothing outside the container they were observed in.
            $table->string('workspace_id', 26);
            $table->string('container_id')->nullable();

            // The workspace identifier again, held only while this invocation
            // is unresolved, and unique. This column is the one-invocation-
            // per-workspace rule: it is set at creation and cleared when the
            // invocation reaches a terminal state, so two unresolved
            // invocations for one workspace cannot both exist.
            $table->string('active_workspace_id', 26)->nullable()->unique();

            // How far it got. Written by the step that reached each state, in
            // order, so a Factory process that stops leaves an exact statement
            // of where it stopped.
            $table->string('state')->default(EngineeringInvocationState::Created->value);

            // The authorised selection, decomposed. Recorded as four columns
            // rather than one reference because economic attribution asks
            // about providers and variants separately, and because a model
            // reference is a parsing problem nobody should have twice.
            $table->string('agent');
            $table->string('provider');
            $table->string('model');
            $table->string('variant')->nullable();

            // Whether the model was named by the caller rather than inherited
            // from the agent's own configuration.
            $table->boolean('explicit_model')->default(false);

            // The engineering instruction, exactly as it was submitted, with
            // its digest and length beside it. Kept verbatim because an
            // invocation nobody can read the instruction of is an invocation
            // nobody can account for; the ceiling on it is administrative and
            // enforced before anything reaches here.
            $table->text('prompt');
            $table->string('prompt_sha256', 64);
            $table->unsignedInteger('prompt_bytes');

            // The native identifier this prompt was submitted under, minted by
            // the Factory *before* the submission. The pinned runtime accepts
            // it on the prompt body, returns it verbatim, treats a repeat
            // within the session as the original message and answers 409 for a
            // repeat in another session — so this is a durable handle on the
            // instruction that survives a submission answering nothing at all.
            $table->string('native_message_id');

            // What the runtime reported back, when it reported anything. Kept
            // beside the submitted identifier rather than instead of it: the
            // two being different is a fact about the runtime worth having.
            $table->string('native_message_recorded')->nullable();

            // The native root session, and whether it already existed. A
            // continued session is one conversation and several invocations,
            // which is exactly why the invocation has an identity of its own.
            $table->string('native_session_id')->nullable();
            $table->boolean('continued_session')->default(false);

            // The runtime's own clock as of the prompt's arrival: the boundary
            // between this invocation's activity and whatever the session was
            // doing before it. Null means no boundary was established, and
            // nothing may be attributed to this invocation on that basis.
            $table->unsignedBigInteger('session_anchor')->nullable();

            // The descendant sessions discovered under the root *after* that
            // boundary. Historical descendants of a continued session are not
            // in here, deliberately.
            $table->json('descendant_session_ids')->nullable();

            // What was actually running: the pinned version, the digest of the
            // executable inside the container, the digest of the installed
            // configuration document and the fingerprint that covers it
            // together with the runtime settings it was delivered with.
            $table->string('opencode_version')->nullable();
            $table->string('executable_sha256', 64)->nullable();
            $table->string('configuration_digest', 64)->nullable();
            $table->string('configuration_fingerprint', 64)->nullable();

            // A credential-free description of the configuration this
            // invocation ran under: providers, agents, the default and small
            // models, and the price list of the selected model. Assembled from
            // an allowlist, never copied from the installed document, so there
            // is no credential in it to redact.
            $table->json('configuration_snapshot')->nullable();

            // The private server's process inside the container, and the
            // Factory host process that owned the whole invocation — host,
            // PID and start time, exactly as the server ownership record keeps
            // them. The second is what distinguishes an invocation whose
            // Factory process was interrupted from one that finished.
            $table->unsignedInteger('server_pid')->nullable();
            $table->json('owner');

            // The four outcomes, recorded independently and never folded into
            // one. Each JSON column is the outcome object's own describe(),
            // and each string beside it is the one word a query needs.
            $table->json('submission')->nullable();
            $table->string('submission_outcome')->nullable();
            $table->json('execution')->nullable();
            $table->string('execution_state')->nullable();
            $table->json('interruption')->nullable();
            $table->string('interruption_state')->nullable();
            $table->json('shutdown')->nullable();
            $table->boolean('shutdown_confirmed')->nullable();

            // Whether the workspace was left held against further engineering
            // work, which is a statement about the container and not about
            // this invocation's success.
            $table->boolean('held')->default(false);

            // The named failure type that ended the invocation, when one did,
            // and the sentence the Factory wrote about it. Nothing a
            // subprocess or a provider printed reaches either.
            $table->string('failure')->nullable();
            $table->json('notes')->nullable();

            // The lifecycle, one column per boundary that was actually
            // crossed. A null is "this never happened", which is a different
            // fact from "this happened and produced nothing".
            $table->timestamp('prepared_at')->nullable();
            $table->timestamp('server_started_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('submission_intended_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('execution_finished_at')->nullable();
            $table->timestamp('interrupted_at')->nullable();
            $table->timestamp('shutdown_at')->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->timestamps();

            $table->index('workspace_id');
            $table->index('state');
            $table->index('native_session_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engineering_invocations');
    }
};
