<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\OpenCodeException;
use App\OpenCode\ServerOwnership;
use PHPUnit\Framework\TestCase;

/**
 * Reading back the Factory's claim on one server process.
 *
 * Validation here is deliberately unforgiving, and the reason is worth stating
 * plainly: a record that half-describes a server is not a weaker claim than one
 * that fully describes it. It is a reason to stop, because the process it
 * half-describes may well be running, and the only thing worse than refusing to
 * start is starting a second server over a live one.
 */
class ServerOwnershipTest extends TestCase
{
    private const WORKSPACE = '01JQBVQ2M2N8Y3M4P5R6S7T8U9';

    private const CONTAINER = 'a42d519714d616e9411dbceec4b52808bd6b1ee53e6f6497a281d655357d8b71';

    private function record(array $overrides = []): array
    {
        return array_replace([
            'workspace_id' => self::WORKSPACE,
            'container_id' => self::CONTAINER,
            'development_user' => 'vscode',
            'state' => ServerOwnership::RUNNING,
            'executable' => '/opt/factory/bin/opencode',
            'directory' => '/workspaces/repository',
            'hostname' => '127.0.0.1',
            'port' => 4731,
            'marker' => 'f1e2d3c4b5a697887766554433221100',
            'started_at' => '2026-12-31T09:00:00+00:00',
            'owner' => ['host' => 'factory-host', 'pid' => 4821, 'started_at' => '2026-12-31T08:59:59+00:00'],
            'boot_id' => '7f3a9c1e-0000-4000-8000-0123456789ab',
            'pid' => 1454,
            'start_ticks' => '910000',
            'version' => '2.7.0',
            'configuration_sha256' => str_repeat('c', 64),
        ], $overrides);
    }

    /** @param  array<string, mixed>  $overrides */
    private function assertRefused(array $overrides, string $because): void
    {
        try {
            ServerOwnership::fromArray($this->record($overrides), self::WORKSPACE);
            $this->fail('An unusable ownership record was accepted.');
        } catch (OpenCodeException $e) {
            $this->assertSame('server_record_not_readable', $e->type);
            $this->assertStringContainsString($because, $e->getMessage());
        }
    }

    public function test_it_reads_a_complete_record_back(): void
    {
        $ownership = ServerOwnership::fromArray($this->record(), self::WORKSPACE);

        $this->assertSame(self::WORKSPACE, $ownership->workspaceId);
        $this->assertSame(self::CONTAINER, $ownership->containerId);
        $this->assertSame(4731, $ownership->port);
        $this->assertSame(1454, $ownership->pid);
        $this->assertSame('910000', $ownership->startTicks);
        $this->assertTrue($ownership->isRunning());
        $this->assertTrue($ownership->identifiesProcess());
    }

    public function test_it_reads_an_interrupted_launch_back(): void
    {
        $ownership = ServerOwnership::fromArray(
            $this->record(['state' => ServerOwnership::STARTING, 'pid' => null, 'start_ticks' => null]),
            self::WORKSPACE,
        );

        $this->assertTrue($ownership->isStarting());
        $this->assertFalse($ownership->identifiesProcess());
        $this->assertSame('f1e2d3c4b5a697887766554433221100', $ownership->marker);
    }

    public function test_a_record_naming_another_workspace_is_refused(): void
    {
        $this->assertRefused(['workspace_id' => 'something-else'], 'names a different workspace');
    }

    public function test_a_record_with_no_state_is_refused(): void
    {
        $this->assertRefused(['state' => 'stopped'], 'does not say whether the server was launched or recorded');
    }

    public function test_a_record_with_no_container_is_refused(): void
    {
        $this->assertRefused(['container_id' => 'abc'], 'does not name the container');
    }

    public function test_a_record_with_no_launch_marker_is_refused(): void
    {
        $this->assertRefused(['marker' => ''], 'carries no usable launch marker');
    }

    public function test_a_record_with_no_port_is_refused(): void
    {
        $this->assertRefused(['port' => '4731'], 'does not name the port');
    }

    public function test_a_record_that_does_not_name_its_owning_process_is_refused(): void
    {
        $this->assertRefused(['owner' => ['host' => 'factory-host']], 'which Factory process started the server');
    }

    public function test_a_running_record_without_a_process_id_is_refused(): void
    {
        $this->assertRefused(['pid' => null], 'no process id');
    }

    public function test_a_running_record_without_a_process_start_time_is_refused(): void
    {
        $this->assertRefused(['start_ticks' => null], 'what rules out PID reuse');
    }

    public function test_a_claim_transitions_once_from_launched_to_recorded(): void
    {
        $starting = ServerOwnership::fromArray(
            $this->record(['state' => ServerOwnership::STARTING, 'pid' => null, 'start_ticks' => null, 'boot_id' => null]),
            self::WORKSPACE,
        );

        $running = $starting->asRunning('a-boot-id', 1454, '910000');

        $this->assertTrue($running->isRunning());
        $this->assertSame(1454, $running->pid);
        $this->assertSame('910000', $running->startTicks);
        $this->assertSame('a-boot-id', $running->bootId);
        // Everything the first write established is carried over untouched.
        $this->assertSame($starting->marker, $running->marker);
        $this->assertSame($starting->port, $running->port);
        $this->assertSame($starting->startedAt, $running->startedAt);
        $this->assertSame($starting->owner, $running->owner);
    }

    public function test_the_record_carries_no_secret(): void
    {
        $written = ServerOwnership::fromArray($this->record(), self::WORKSPACE)->toArray();
        $serialised = strtolower((string) json_encode($written));

        $this->assertStringNotContainsString('password', $serialised);
        $this->assertStringNotContainsString('apikey', $serialised);
        $this->assertStringNotContainsString('factory_engineering_', $serialised);
        $this->assertStringNotContainsString('token', $serialised);
    }

    public function test_an_owner_on_another_host_is_not_answerable_from_here(): void
    {
        $ownership = ServerOwnership::fromArray(
            $this->record(['owner' => ['host' => 'a-different-host', 'pid' => 1, 'started_at' => '']]),
            self::WORKSPACE,
        );

        $this->assertNull($ownership->ownerAlive());
    }

    public function test_an_owner_on_this_host_is_answerable(): void
    {
        $ownership = ServerOwnership::fromArray(
            $this->record(['owner' => ['host' => (string) gethostname(), 'pid' => (int) getmypid(), 'started_at' => '']]),
            self::WORKSPACE,
        );

        $this->assertTrue($ownership->ownerAlive());
    }
}
