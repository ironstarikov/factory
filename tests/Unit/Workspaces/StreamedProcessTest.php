<?php

namespace Tests\Unit\Workspaces;

use App\Workspaces\StreamedProcess;
use Illuminate\Process\Factory;
use LogicException;
use PHPUnit\Framework\TestCase;

/** Against a real subprocess, because what is claimed is about real pipes and real files. */
class StreamedProcessTest extends TestCase
{
    public function test_output_is_handed_over_once_in_full_and_kept_nowhere(): void
    {
        // Twice the size at which an ordinary handle moves what it retains
        // into a file in the system temporary directory.
        $process = new StreamedProcess((new Factory)->newPendingProcess(), [
            PHP_BINARY, '-r', 'for ($i = 0; $i < 32; $i++) { echo str_repeat("x", 65536); } fwrite(STDERR, "noise");',
        ]);

        $before = memory_get_usage();
        $bytes = 0;

        do {
            $running = $process->running();
            $bytes += strlen($process->latestOutput());
            usleep(1_000);
        } while ($running);

        $this->assertSame(32 * 65536, $bytes);
        $this->assertSame('', $process->latestOutput());
        $this->assertLessThan(512 * 1024, memory_get_usage() - $before);

        $this->expectException(LogicException::class);
        $process->output();
    }
}
