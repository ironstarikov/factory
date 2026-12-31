<?php

namespace App\Enums;

/**
 * How far one durable engineering invocation got.
 *
 * A record of progress, not a workflow. Nothing reads this to decide what to
 * do next, nothing advances it on a schedule, and nothing is resumed from it:
 * each state is written by the step that reached it, in order, so that a
 * Factory process which stops in the middle leaves behind an exact statement
 * of where it stopped.
 *
 * The normal path is:
 *
 *   created → preparing → starting → submitting → executing → resolved
 *
 * Three of them are load-bearing in a way the others are not.
 *
 * {@see self::Created} is written **before anything external happens** — no
 * runtime installed, no server started, no prompt sent — so an invocation that
 * dies at the worst possible moment still names its workspace, its selection
 * and the native message identifier it was going to submit under.
 *
 * {@see self::Submitting} is written **before the prompt is sent** and is the
 * one state that is genuinely dangerous to misread: an invocation found in it
 * may or may not have reached the runtime, and the only honest reading is that
 * nobody knows without asking the runtime. It is never resubmitted from here.
 *
 * {@see self::Executing} means the prompt was accepted and supervision is
 * watching. An invocation found in it had a Factory process watching real
 * engineering work, and that process is gone.
 *
 * The three terminal states say *who* ended it. {@see self::Resolved} is the
 * invocation ending itself, whatever the outcome — completed, failed, blocked,
 * interrupted or uncertain are all recorded in the outcome columns and none of
 * them is a different state here. {@see self::Failed} is an operational
 * failure that stopped the invocation before it could record one.
 * {@see self::Abandoned} is a human saying so, which is the only way an
 * invocation whose Factory process never came back is ever resolved.
 */
enum EngineeringInvocationState: string
{
    /** The durable record exists. Nothing has been installed, started or sent. */
    case Created = 'created';

    /** The runtime and its configuration are being established in the container. */
    case Preparing = 'preparing';

    /** A private server is being started and verified engineering-ready. */
    case Starting = 'starting';

    /** The prompt is about to be sent, or has been sent and not yet answered. */
    case Submitting = 'submitting';

    /** The prompt was accepted and its execution is being supervised. */
    case Executing = 'executing';

    /** The invocation ended and recorded its own outcomes, whatever they were. */
    case Resolved = 'resolved';

    /** It stopped on an operational failure before it could record an outcome. */
    case Failed = 'failed';

    /** An operator resolved an invocation whose Factory process never came back. */
    case Abandoned = 'abandoned';

    /**
     * Whether an invocation in this state is finished with.
     *
     * The question the workspace's one-invocation-at-a-time rule is decided
     * on. Anything else is unresolved — which is not the same as running, and
     * is deliberately treated more carefully than running would be.
     */
    public function resolved(): bool
    {
        return in_array($this, [self::Resolved, self::Failed, self::Abandoned], true);
    }

    /**
     * Whether reaching this state means a prompt may have reached the runtime.
     *
     * True from {@see self::Submitting} onwards. An invocation abandoned in
     * one of these states is an invocation that may have left an engineering
     * agent running in a container, and the operator resolving it is told so.
     */
    public function mayHaveSubmitted(): bool
    {
        return in_array($this, [self::Submitting, self::Executing], true);
    }
}
