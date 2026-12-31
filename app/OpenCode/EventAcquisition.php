<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use Throwable;

/**
 * Begins collecting the native events of one engineering invocation.
 *
 * Called with a verified server and before the prompt is submitted, because
 * the runtime replays nothing: an event emitted before the subscription is
 * live is gone. {@see EventCollection} is what comes back, already confirmed
 * by the runtime or already saying why it is not.
 */
class EventAcquisition
{
    /** The runtime's one event stream. It is not scoped to a session, and a private server has no other work. */
    private const PATH = '/api/event';

    public function __construct(
        private readonly OpenCodeTransport $transport,
        private readonly OpenCodeConfiguration $configuration,
    ) {}

    /**
     * Subscribe, and wait — boundedly — for the runtime to confirm it.
     *
     * Never raises. An invocation whose instrumentation failed to start is an
     * invocation with incomplete evidence, not one that may not run.
     */
    public function begin(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $invocationId,
        bool $continued = false,
    ): EventCollection {
        $collection = new EventCollection(
            invocationId: $invocationId,
            subscribe: fn (): OpenCodeStream => $this->transport->stream($prepared, $running->connection, self::PATH),
            secrets: $this->secrets($running),
            continued: $continued,
        );

        $collection->begin();

        return $collection;
    }

    /**
     * Every value this invocation delivered that must never be recorded.
     *
     * The field allowlist is what keeps credentials out of the journal. This
     * is the second lock, for a runtime or a model that puts one where an
     * identifier belongs.
     *
     * @return array<int, string>
     */
    private function secrets(RunningServer $running): array
    {
        $secrets = [$running->connection->password()];

        try {
            $secrets = [...$secrets, ...array_values($this->configuration->credentialsFor()->variables())];
        } catch (Throwable) {
            // A configuration that names a credential nobody mapped was
            // refused long before a server existed.
        }

        return array_values(array_filter($secrets, fn (string $secret) => $secret !== ''));
    }
}
