<?php

namespace App\OpenCode;

/**
 * What one bounded interruption has done and seen so far.
 *
 * The mutable half of ExecutionInterruption, kept out of it so the algorithm
 * reads as the sequence of decisions it is rather than as bookkeeping. Nothing
 * here decides anything: it accumulates the tree as it grows, the requests
 * that were made, the observations they were judged by, and the one piece of
 * arithmetic the loop would otherwise do inline — how long the tree has been
 * continuously quiet, and across how many separate looks.
 *
 * **Two observations at the least, whatever the clock says.** A settling
 * window one round trip could satisfy is a window that measured the transport
 * and not the runtime, and that is as true of confirming that work stopped as
 * it is of confirming that work finished.
 *
 * **Any activity restarts it, and so does a newly discovered session.** A
 * descendant nobody knew about is a descendant nobody has interrupted, so the
 * quiet that preceded it was quiet about the wrong tree.
 */
final class InterruptionState
{
    /** @var array<int, ExecutionObservation> */
    public array $observations = [];

    /** @var array<int, SessionInterrupt> */
    public array $interrupts = [];

    /** Sessions that appeared after this interruption began. @var array<int, string> */
    public array $discovered = [];

    /** How many times the whole tree has been asked to stop. */
    public int $rounds = 0;

    /** When the tree last became quiet, on the monotonic clock. */
    private ?int $quietSince = null;

    /** How many consecutive quiet observations have been taken. */
    private int $quietObservations = 0;

    /** Sessions whose pending forms this runtime would not report. @var array<string, bool> */
    private array $unobservedForms = [];

    public function __construct(
        public SessionTree $tree,
    ) {}

    /** Take one look into account. */
    public function record(ExecutionObservation $observation, SessionTree $tree): void
    {
        $this->observations[] = $observation;
        $this->tree = $tree;

        foreach ($observation->discovered as $sessionId) {
            if (! in_array($sessionId, $this->discovered, true)) {
                $this->discovered[] = $sessionId;
            }
        }

        foreach ($observation->formsUnobserved as $sessionId) {
            $this->unobservedForms[$sessionId] = true;
        }

        if ($observation->expanded()) {
            // A session discovered now is a session that has never been told
            // to stop, so whatever quiet preceded it is about the wrong tree.
            $this->working();
        }
    }

    /**
     * How long the tree has been quiet, once that is long enough to mean
     * something, and null until then.
     */
    public function quiet(int $settling): ?int
    {
        $this->quietSince ??= hrtime(true);
        $this->quietObservations++;

        $settled = (int) round((hrtime(true) - $this->quietSince) / 1_000_000);

        return $settled >= $settling && $this->quietObservations >= 2 ? $settled : null;
    }

    /** The tree is doing something, so nothing has settled. */
    public function working(): void
    {
        $this->quietSince = null;
        $this->quietObservations = 0;
    }

    /** The most recent look, or null if there has not been one. */
    public function last(): ?ExecutionObservation
    {
        return $this->observations === [] ? null : $this->observations[count($this->observations) - 1];
    }

    /** The session this interruption is rooted at. */
    public function root(): string
    {
        return $this->tree->ids[0] ?? '';
    }

    /**
     * The caller's notes, plus whatever could not be asked about.
     *
     * @param  array<int, string>  $notes
     * @return array<int, string>
     */
    public function formNotes(array $notes): array
    {
        if ($this->unobservedForms === []) {
            return $notes;
        }

        return [...$notes, sprintf(
            'this runtime did not implement the pending-forms route for %d session(s) (%s), so whether anything is '
                .'still waiting for a human was established from pending permission requests alone',
            count($this->unobservedForms),
            implode(', ', array_keys($this->unobservedForms)),
        )];
    }
}
