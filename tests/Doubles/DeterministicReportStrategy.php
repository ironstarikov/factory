<?php

namespace Tests\Doubles;

use App\Enums\StrategyOutcome;
use App\Execution\Strategy;
use App\Execution\StrategyExecution;
use App\Execution\StrategyResult;
use App\Models\FactoryRequest;
use App\Workspaces\PreparedWorkspace;
use Illuminate\Filesystem\Filesystem;

/** Reports on the checkout with an injected collaborator, and no engineering agent at all. */
class DeterministicReportStrategy implements Strategy
{
    public function __construct(private readonly Filesystem $files) {}

    public function execute(FactoryRequest $request, PreparedWorkspace $workspace, StrategyExecution $execution): StrategyResult
    {
        $names = array_map(
            static fn ($file): string => $file->getFilename(),
            $this->files->files($workspace->repositoryPath()),
        );

        return new StrategyResult(
            outcome: StrategyOutcome::Completed,
            summary: 'Listed the files at the root of the checkout.',
            terminationReason: 'report_produced',
            acceptanceEvidence: ['files_read' => count($names)],
            deliverables: ['report' => implode("\n", $names)],
        );
    }
}
