<?php

namespace App\Console\Commands;

use App\Models\FactoryRequest;
use App\OpenCode\ExecutionHolds;
use App\OpenCode\OpenCodeException;
use App\Workspaces\PreparedWorkspace;
use Illuminate\Console\Command;

/**
 * Show, and deliberately release, a workspace's execution hold.
 *
 * A hold is placed when an interruption could not establish that engineering
 * execution had stopped — the transport died mid-interruption, the runtime
 * would not answer, the server could not be confirmed terminated, or a process
 * the container's init adopted outlived the stopping. While it is in place,
 * nothing starts a server in that workspace and nothing submits a prompt to
 * it.
 *
 * **There is no automatic way out, and that is the design.** The container,
 * the checkout, the native session database and the server's own log are left
 * exactly as the Factory found them, because they are the only evidence of
 * what was running. Releasing the hold is a human saying "I have looked at
 * that container and dealt with what was in it", and this command is where
 * they say it.
 *
 * One is also placed when a publishing invocation's repository credential was
 * found in the container, or could not be established absent from the places
 * searched. Releasing that one says the credential has been replaced.
 *
 * It releases a hold and nothing else. It does not inspect the container, kill
 * anything, remove anything or decide whether releasing is a good idea — an
 * operator who wants the container gone uses the existing workspace release,
 * which performs `docker stop` and is the one guaranteed boundary.
 */
class ResolveExecutionHold extends Command
{
    protected $signature = 'factory:opencode:hold
        {request : The Factory Request identifier}
        {--release : Release the hold, having established what was running in the container}';

    protected $description = 'Show or release the execution hold that bars a workspace from further engineering work';

    public function handle(ExecutionHolds $holds): int
    {
        $id = (string) $this->argument('request');

        $request = FactoryRequest::query()->whereKey($id)->first();

        if ($request === null) {
            $this->components->error(sprintf('No Factory Request [%s] exists.', $id));

            return self::FAILURE;
        }

        $prepared = $request->preparedWorkspace();

        if ($prepared === null) {
            $this->components->error(OpenCodeException::noPreparedEnvironment($id)->getMessage());

            return self::FAILURE;
        }

        try {
            $hold = $holds->current($prepared);
        } catch (OpenCodeException $e) {
            // An unreadable hold still refuses everything, and can still be
            // released: a workspace with a corrupt record must not be stuck
            // with no administrative way out.
            $this->components->error($e->getMessage());

            return $this->option('release') ? $this->release($holds, $prepared) : self::FAILURE;
        }

        if ($hold === null) {
            $this->components->info(sprintf(
                'Workspace [%s] is not held: engineering execution in it is not barred by anything here.',
                $prepared->workspaceId(),
            ));

            return self::SUCCESS;
        }

        $this->newLine();

        foreach ($hold->describe() as $label => $value) {
            $this->components->twoColumnDetail(
                ucfirst(str_replace('_', ' ', (string) $label)),
                (string) $value,
            );
        }

        foreach ($hold->notes as $note) {
            $this->components->twoColumnDetail('Also recorded', $note);
        }

        $this->newLine();

        if (! $this->option('release')) {
            $this->components->warn(
                'This workspace is barred from starting a server or submitting a prompt. Nothing has been removed: '
                    .'the container, the checkout and the native session state are exactly as they were, because they '
                    .'are the evidence. '.($hold->concernsCredential()
                        ? 'Replace the repository credential with "factory:repository:credentials" and revoke the old '
                            .'one on GitHub before releasing this with --release. What was left in the container stays '
                            .'there until the workspace itself is released.'
                        : 'Establish what is in that container before releasing this with --release; to end the '
                            .'container itself, release the workspace.')
            );

            return self::FAILURE;
        }

        return $this->release($holds, $prepared);
    }

    /** Release the hold, on an operator's explicit say-so. */
    private function release(ExecutionHolds $holds, PreparedWorkspace $prepared): int
    {
        try {
            $released = $holds->release($prepared);
        } catch (OpenCodeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Released the execution hold on workspace [%s]. Engineering work may be started in it again. Nothing '
                .'about the container was verified by releasing it — that was your assertion, not a check.',
            $released->workspaceId,
        ));

        return self::SUCCESS;
    }
}
