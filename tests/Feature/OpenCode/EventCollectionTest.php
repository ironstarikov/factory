<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\CollectionOutcome;
use App\OpenCode\EventCollection;
use App\OpenCode\EventJournal;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeStream;
use Closure;
use RuntimeException;
use Tests\Doubles\ScriptedEventFeed;
use Tests\TestCase;

/**
 * One invocation's events, from the subscription to a closed journal.
 *
 * What is defended here is honesty about evidence: everything that could make
 * a collection less than whole has to end up in its outcome *and* in its
 * journal, and none of it may ever raise.
 */
class EventCollectionTest extends TestCase
{
    private const ID = '01mb76tw4yx0d8ycasrf00yk3z';

    private const ROOT = 'ses_root0001';

    private const CHILD = 'ses_child001';

    private string $directory;

    private ScriptedEventFeed $feed;

    private int $terminated = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/factory-events-'.bin2hex(random_bytes(6));
        $this->feed = (new ScriptedEventFeed)->connected();

        config()->set('factory.opencode.collection.path', $this->directory);
        config()->set('factory.opencode.collection.subscription_timeout', 1);
        config()->set('factory.opencode.collection.final_drain', 60);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);

        parent::tearDown();
    }

    public function test_an_uninterrupted_collection_is_complete_and_its_journal_says_so(): void
    {
        $collection = $this->begun();
        $this->assertTrue($collection->active());

        $this->feed->durable('session.created', self::ROOT, 0, ['agent' => 'factory-primary']);
        $collection->drain();
        $this->feed->durable('session.execution.started', self::ROOT, 1)->push(": heartbeat\n\n");

        $outcome = $this->stopped($collection);

        $this->assertSame(CollectionOutcome::COMPLETE, $outcome->state);
        $this->assertSame([], $outcome->reasons);
        $this->assertSame(2, $outcome->counts['recorded']);
        $this->assertSame(1, $outcome->counts['heartbeats']);
        $this->assertTrue($outcome->transportReleased);
        $this->assertSame(1, $this->terminated);
        $this->assertSame(['opened', 'subscribed', 'event', 'event', 'ended', 'closed'], $this->kinds());

        // And what the file says for itself is what was reported.
        $this->assertEquals($outcome, CollectionOutcome::fromJournal(self::ID));
        $this->assertSame($outcome, $collection->finish());
    }

    public function test_each_event_is_on_disk_as_soon_as_it_is_drained(): void
    {
        $collection = $this->begun();

        $this->feed->durable('session.created', self::ROOT, 0);
        $collection->drain();
        $this->assertCount(1, $this->records('event'));

        $this->feed->durable('session.execution.started', self::ROOT, 1);
        $this->assertCount(1, $this->records('event'));
        $collection->drain();
        $this->assertCount(2, $this->records('event'));
        $this->assertSame('0600', substr(sprintf('%o', fileperms(EventJournal::pathFor(self::ID))), -4));
    }

    public function test_a_journal_that_was_never_closed_is_incomplete_and_keeps_what_it_had(): void
    {
        $collection = $this->begun();
        $this->feed->durable('session.created', self::ROOT, 0)->durable('session.execution.started', self::ROOT, 1);
        $collection->drain();

        // The Factory is killed here, half way through writing a line.
        file_put_contents(EventJournal::pathFor(self::ID), '{"record":"event","id":"evt_to', FILE_APPEND);

        $outcome = CollectionOutcome::fromJournal(self::ID);

        $this->assertSame(CollectionOutcome::INCOMPLETE, $outcome?->state);
        $this->assertSame(['never_closed', 'torn_record'], $outcome->reasons);
        $this->assertSame(2, $outcome->counts['recorded']);
    }

    public function test_events_survive_every_possible_chunk_boundary(): void
    {
        $scripted = (new ScriptedEventFeed)->connected()
            ->push(": heartbeat\n\n")
            ->durable('session.created', self::ROOT, 0)
            ->durable('session.execution.started', self::ROOT, 1)
            ->latestOutput();

        // Enough to confirm the subscription, then one byte per read.
        $confirmation = strpos($scripted, "\n\n") + 2;
        $this->feed = (new ScriptedEventFeed)->push(substr($scripted, 0, $confirmation));
        $collection = $this->begun();

        foreach (str_split(substr($scripted, $confirmation)) as $byte) {
            $this->feed->push($byte);
            $collection->drain();
        }

        $outcome = $this->stopped($collection);

        $this->assertSame(CollectionOutcome::COMPLETE, $outcome->state, implode(', ', $outcome->reasons));
        $this->assertSame(2, $outcome->counts['recorded']);
        $this->assertSame(1, $outcome->counts['heartbeats']);
    }

    public function test_concurrent_sessions_are_followed_separately(): void
    {
        $collection = $this->begun();

        $this->feed
            ->durable('session.created', self::ROOT, 0)
            ->durable('session.created', self::CHILD, 0, ['parentID' => self::ROOT])
            ->durable('session.execution.started', self::CHILD, 1)
            ->durable('session.execution.succeeded', self::ROOT, 1)
            ->durable('session.execution.succeeded', self::CHILD, 2);

        $outcome = $this->stopped($collection);

        $this->assertSame(CollectionOutcome::COMPLETE, $outcome->state);
        $this->assertSame(self::ROOT, $this->records('event')[1]['fields']['parent_session']);
    }

    public function test_duplicates_are_recorded_once_and_reported_without_making_a_collection_incomplete(): void
    {
        $collection = $this->begun();

        $this->feed
            ->durable('session.created', self::ROOT, 0, id: 'evt_one')
            ->durable('session.created', self::ROOT, 0, id: 'evt_one')
            ->durable('session.created', self::ROOT, 0, id: 'evt_other');

        $outcome = $this->stopped($collection);

        $this->assertSame(CollectionOutcome::COMPLETE, $outcome->state);
        $this->assertSame(1, $outcome->counts['recorded']);
        $this->assertSame(2, $outcome->counts['duplicates']);
        $this->assertSame(['id', 'sequence'], array_column($this->records('duplicate'), 'identity'));
    }

    public function test_an_unexplained_sequence_gap_is_recorded_where_it_was_seen_and_is_incomplete(): void
    {
        $collection = $this->begun();
        $this->feed->durable('session.created', self::ROOT, 0)->durable('session.execution.started', self::ROOT, 4);

        $outcome = $this->stopped($collection);

        $this->assertSame(CollectionOutcome::INCOMPLETE, $outcome->state);
        $this->assertSame(['sequence_gap'], $outcome->reasons);
        $this->assertSame([1, 3], [$outcome->gaps[0]['from'], $outcome->gaps[0]['to']]);
        $this->assertSame([1, 3], [$this->records('gap')[0]['from'], $this->records('gap')[0]['to']]);
    }

    public function test_the_runtimes_unpublished_usage_record_is_reported_as_a_gap_and_not_as_a_loss(): void
    {
        // Measured: a title is generated, its usage takes sequence 1 and is
        // not published, and a running total follows that no step explains.
        $collection = $this->begun();
        $this->feed
            ->durable('session.created', self::ROOT, 0)
            ->event(['id' => 'evt_u', 'created' => 1, 'type' => 'session.usage.updated', 'data' => ['sessionID' => self::ROOT, 'cost' => 0.1]])
            ->durable('session.renamed', self::ROOT, 2);

        $outcome = $this->stopped($collection);

        $this->assertSame(CollectionOutcome::COMPLETE, $outcome->state);
        $this->assertCount(1, $outcome->gaps);
        $this->assertTrue($outcome->gaps[0]['unpublished_usage']);
    }

    public function test_a_session_whose_beginning_was_missed_is_incomplete_unless_it_was_continued(): void
    {
        $collection = $this->begun();
        $this->feed->durable('session.execution.started', self::ROOT, 40);
        $this->assertSame(['beginning_not_observed'], $this->stopped($collection)->reasons);

        unlink(EventJournal::pathFor(self::ID));
        $this->feed = (new ScriptedEventFeed)->connected();
        $continued = $this->collection(continued: true);
        $continued->begin();
        $this->feed->durable('session.execution.started', self::ROOT, 40);

        $this->assertSame(CollectionOutcome::COMPLETE, $this->stopped($continued)->state);
        $this->assertSame([self::ROOT => 40], $this->records('closed')[0]['joined_at']);
    }

    public function test_malformed_events_are_counted_and_do_not_end_the_collection(): void
    {
        $collection = $this->begun();
        $this->feed
            ->push("data: {\"id\":\"evt_broken\",\"secret\":\n\n")
            ->push("event: ping\n\n")
            ->durable('session.created', self::ROOT, 0);

        $outcome = $this->stopped($collection);

        $this->assertSame(['malformed_event'], $outcome->reasons);
        $this->assertSame(2, $outcome->counts['malformed']);
        $this->assertSame(1, $outcome->counts['recorded']);
        $this->assertStringNotContainsString('secret', $this->contents());
    }

    public function test_an_event_too_large_to_read_is_discarded_and_said_to_have_been(): void
    {
        $collection = $this->begun(maxFrameBytes: 400);
        $this->feed->push('data: {"type":"session.tool.success","data":{"output":"'.str_repeat('x', 500));
        $collection->drain();
        $this->feed->push(str_repeat('x', 500)."\"}}\n\n")->durable('session.created', self::ROOT, 0);

        $outcome = $this->stopped($collection);

        $this->assertSame(1, $outcome->counts['malformed']);
        $this->assertSame('frame_too_large', $this->records('malformed')[0]['because']);
        $this->assertSame(1, $outcome->counts['recorded']);
    }

    public function test_unknown_types_are_kept_and_token_fragments_are_only_counted(): void
    {
        $collection = $this->begun();
        $this->feed
            ->durable('session.created', self::ROOT, 0)
            ->event(['id' => 'evt_d', 'type' => 'session.text.delta', 'data' => ['delta' => 'canary-text']])
            ->event(['id' => 'evt_x', 'type' => 'location.something.new', 'data' => ['path' => 'canary-path']]);

        $outcome = $this->stopped($collection);

        $this->assertSame(CollectionOutcome::COMPLETE, $outcome->state);
        $this->assertSame(1, $outcome->counts['fragments']);
        $this->assertSame(1, $outcome->counts['unrecognised']);
        $this->assertStringNotContainsString('canary', $this->contents());

        // The fragment is not there, and its ordinal shows that it was.
        $this->assertSame([2, 4], array_column($this->records('event'), 'n'));
    }

    public function test_a_lost_subscription_is_opened_again_and_never_called_complete(): void
    {
        $collection = $this->begun();
        $this->feed->durable('session.created', self::ROOT, 0)->end();
        $collection->drain();
        $collection->drain();
        $this->assertFalse($collection->active());

        $this->feed = (new ScriptedEventFeed)->connected()->durable('session.execution.started', self::ROOT, 3);
        usleep(1_050_000);
        $collection->drain();
        $collection->drain();

        $outcome = $this->stopped($collection);

        $this->assertSame(CollectionOutcome::INCOMPLETE, $outcome->state);
        $this->assertContains('disconnected', $outcome->reasons);
        $this->assertContains('sequence_gap', $outcome->reasons);
        $this->assertTrue($outcome->gaps[0]['disconnected']);
        $this->assertSame(2, $outcome->counts['subscriptions']);
        $this->assertSame([1, 2], array_column($this->records('event'), 'segment'));
        // Both transports were terminated, including the one that had ended.
        $this->assertSame(2, $this->terminated);
    }

    public function test_reopening_is_bounded(): void
    {
        config()->set('factory.opencode.collection.resubscriptions', 0);

        $collection = $this->begun();
        $this->feed->end();
        $collection->drain();
        usleep(1_050_000);
        $collection->drain();

        $this->assertSame(1, $collection->finish()->counts['subscriptions']);
    }

    public function test_an_ending_the_factory_did_not_ask_for_is_a_disconnection(): void
    {
        $collection = $this->begun();
        $this->feed->end();

        $this->assertSame(['disconnected'], $collection->finish()->reasons);
    }

    public function test_a_frame_cut_off_by_the_end_of_the_stream_is_not_ignored(): void
    {
        $collection = $this->begun();
        $this->feed->push('data: {"type":"session.exec');

        $this->assertSame(['malformed_event'], $this->stopped($collection)->reasons);
        $this->assertSame('frame_never_completed', $this->records('malformed')[0]['because']);
    }

    public function test_a_subscription_the_runtime_never_confirms_is_bounded_and_unavailable(): void
    {
        $this->feed = new ScriptedEventFeed;
        $collection = $this->collection();

        $startedAt = hrtime(true);
        $collection->begin();

        $this->assertLessThan(3_000_000_000, hrtime(true) - $startedAt);
        $this->assertFalse($collection->active());
        $this->assertSame(1, $this->terminated);

        $outcome = $collection->finish();
        $this->assertSame(CollectionOutcome::UNAVAILABLE, $outcome->state);
        $this->assertSame(['subscription_failed', 'not_subscribed_before_submission'], $outcome->reasons);
    }

    public function test_a_refused_subscription_never_raises_and_its_message_is_not_recorded(): void
    {
        $collection = new EventCollection(self::ID, fn () => throw new RuntimeException('canary-in-a-message'));
        $collection->begin();
        $collection->drain();

        $this->assertSame(CollectionOutcome::UNAVAILABLE, $collection->finish()->state);
        $this->assertSame('RuntimeException', $this->records('subscription_failed')[0]['because']);
        $this->assertStringNotContainsString('canary', $this->contents());
    }

    public function test_a_journal_that_cannot_be_written_never_raises_and_releases_the_subscription(): void
    {
        file_put_contents($this->directory, 'not a directory');

        $collection = $this->collection();
        $collection->begin();
        $collection->drain();
        $outcome = $collection->finish();

        unlink($this->directory);

        $this->assertSame(CollectionOutcome::UNAVAILABLE, $outcome->state);
        $this->assertContains('event_journal_unusable', $outcome->reasons);
        $this->assertNull($outcome->journal);
    }

    public function test_an_existing_journal_is_never_appended_to_by_another_collection(): void
    {
        $this->stopped($this->begun());
        $before = $this->contents();

        $this->expectException(OpenCodeException::class);

        try {
            EventJournal::create(self::ID);
        } finally {
            $this->assertSame($before, $this->contents());
        }
    }

    public function test_a_full_journal_stops_recording_and_keeps_draining(): void
    {
        config()->set('factory.opencode.collection.max_journal_bytes', 900);

        $collection = $this->begun();

        for ($i = 0; $i < 20; $i++) {
            $this->feed->durable('session.execution.started', self::ROOT, $i);
        }

        $outcome = $this->stopped($collection);

        $this->assertSame(['journal_full'], $outcome->reasons);
        $this->assertSame(21, $outcome->counts['received']);
        $this->assertLessThan(20, $outcome->counts['recorded']);
        $this->assertCount($outcome->counts['recorded'], $this->records('event'));
    }

    private function begun(?int $maxFrameBytes = null): EventCollection
    {
        $collection = $this->collection(maxFrameBytes: $maxFrameBytes);
        $collection->begin();

        return $collection;
    }

    private function collection(bool $continued = false, ?int $maxFrameBytes = null): EventCollection
    {
        return new EventCollection(self::ID, $this->subscribing($maxFrameBytes), continued: $continued);
    }

    /** @return Closure(): OpenCodeStream */
    private function subscribing(?int $maxFrameBytes): Closure
    {
        return fn (): OpenCodeStream => new OpenCodeStream(
            process: $this->feed,
            path: '/api/event',
            marker: str_repeat('c', 32),
            idleTimeout: 60,
            terminator: function (): array {
                $this->terminated++;

                return ['state' => 'terminated', 'because' => 'its transport process was terminated'];
            },
            maxFrameBytes: $maxFrameBytes,
        );
    }

    /** What a stopped server looks like from here: the stream ends. */
    private function stopped(EventCollection $collection): CollectionOutcome
    {
        $collection->expectServerStop();
        $this->feed->end();

        return $collection->finish();
    }

    private function contents(): string
    {
        return (string) file_get_contents(EventJournal::pathFor(self::ID));
    }

    /** @return array<int, string> */
    private function kinds(): array
    {
        return array_column(iterator_to_array(EventJournal::read(EventJournal::pathFor(self::ID)), false), 'record');
    }

    /** @return array<int, array<string, mixed>> */
    private function records(string $kind): array
    {
        return array_values(array_filter(
            iterator_to_array(EventJournal::read(EventJournal::pathFor(self::ID)), false),
            fn (?array $record) => ($record['record'] ?? null) === $kind,
        ));
    }
}
