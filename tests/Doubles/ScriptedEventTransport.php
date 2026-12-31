<?php

namespace Tests\Doubles;

use App\OpenCode\OpenCodeStream;
use App\OpenCode\OpenCodeTransport;
use App\OpenCode\ServerConnection;
use App\Workspaces\PreparedWorkspace;
use Closure;

/**
 * The real transport, with its subscriptions answered by scripted feeds.
 *
 * Requests are untouched and still reach the faked container, so a test can
 * emit events from the container's own request hook and assert what order the
 * Factory did things in.
 */
class ScriptedEventTransport extends OpenCodeTransport
{
    /** @var Closure(int): ScriptedEventFeed What each subscription reads, by its number from one. */
    public Closure $feeds;

    /** @var array<int, ScriptedEventFeed> */
    public array $opened = [];

    /** How many subscriptions had their container-side process terminated. */
    public int $terminated = 0;

    public function stream(
        PreparedWorkspace $prepared,
        ServerConnection $connection,
        string $path,
        array $query = [],
        ?int $idleTimeout = null,
    ): OpenCodeStream {
        $feed = ($this->feeds)(count($this->opened) + 1);
        $this->opened[] = $feed;

        return new OpenCodeStream(
            process: $feed,
            path: $path,
            marker: str_repeat('c', 32),
            idleTimeout: 60,
            terminator: function (): array {
                $this->terminated++;

                return ['state' => 'terminated', 'because' => 'its transport process was terminated'];
            },
        );
    }
}
