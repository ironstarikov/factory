<?php

namespace App\Console\Commands;

use App\Models\EngineeringInvocation;
use App\Models\FactoryRequest;
use Illuminate\Console\Command;

/**
 * Show one Factory Request's engineering invocations, and deliberately abandon
 * one that was interrupted.
 *
 * A request may have several invocations, and each keeps its own account of
 * what was asked, what ran and what was left behind. This prints them newest
 * first, and says plainly which of them — if any — is still holding the
 * workspace.
 *
 * **Abandoning is a human decision, and there is no automatic alternative.**
 * An invocation whose Factory process never came back holds its workspace for
 * ever, by design: it may have left an engineering agent running in a
 * container, and the Factory has no way to know. Abandoning records that a
 * person has looked, releases the workspace, and changes nothing else — every
 * outcome column stays exactly as the interrupted process left it, including
 * empty. Nothing is resumed, retried or redispatched by it, and nothing ever
 * will be: a resubmitted instruction is an engineering agent doing the work
 * twice, with real file changes no retry can take back.
 *
 * It refuses to abandon an invocation whose owning process is still alive on
 * this host. That is not a Factory that was interrupted; it is a Factory that
 * is working.
 */
class ShowEngineeringInvocations extends Command
{
    protected $signature = 'factory:opencode:invocations
        {request : The Factory Request identifier}
        {--abandon= : Abandon the named unresolved invocation, having established what is in its container}
        {--because= : Why it is being abandoned, recorded on the invocation}';

    protected $description = 'List a Factory Request\'s engineering invocations, or abandon an interrupted one';

    public function handle(): int
    {
        $id = (string) $this->argument('request');

        $request = FactoryRequest::query()->whereKey($id)->first();

        if ($request === null) {
            $this->components->error(sprintf('No Factory Request [%s] exists.', $id));

            return self::FAILURE;
        }

        if ((string) $this->option('abandon') !== '') {
            return $this->abandon($request, (string) $this->option('abandon'));
        }

        /** @var array<int, EngineeringInvocation> $invocations */
        $invocations = $request->engineeringInvocations()->get()->all();

        if ($invocations === []) {
            $this->components->info(sprintf(
                'Request [%s] has no engineering invocations. Nothing has been installed, started or submitted on '
                    .'its behalf by this part of the Factory.',
                $id,
            ));

            return self::SUCCESS;
        }

        foreach ($invocations as $invocation) {
            $this->newLine();

            foreach ($invocation->describe() as $label => $value) {
                $this->components->twoColumnDetail(
                    ucfirst(str_replace('_', ' ', (string) $label)),
                    match (true) {
                        is_bool($value) => $value ? 'yes' : 'no',
                        is_array($value) => $value === [] ? 'none' : implode(', ', array_map('strval', $value)),
                        default => (string) ($value ?? 'none'),
                    },
                );
            }

            foreach ($invocation->notes ?? [] as $note) {
                $this->components->twoColumnDetail('Note', (string) $note);
            }

            if (! $invocation->isResolved()) {
                $this->newLine();
                $this->components->error(sprintf(
                    'Invocation %s is UNRESOLVED and holds workspace [%s]: %s. No further engineering invocation is '
                        .'permitted in that workspace until it is resolved.',
                    $invocation->getKey(),
                    (string) $invocation->workspace_id,
                    $invocation->refusal(),
                ));
            }
        }

        $this->newLine();
        $this->components->info(sprintf(
            'Request [%s] has %d engineering invocation(s). A durable invocation is an account of what was asked and '
                .'what ran; it says nothing about whether the engineering objective was achieved.',
            $id,
            count($invocations),
        ));

        return self::SUCCESS;
    }

    /** Record that a human has resolved an interrupted invocation. */
    private function abandon(FactoryRequest $request, string $invocationId): int
    {
        /** @var EngineeringInvocation|null $invocation */
        $invocation = $request->engineeringInvocations()->whereKey($invocationId)->first();

        if ($invocation === null) {
            $this->components->error(sprintf(
                'Request [%s] has no engineering invocation [%s]. Nothing was changed.',
                $request->getKey(),
                $invocationId,
            ));

            return self::FAILURE;
        }

        if ($invocation->isResolved()) {
            $this->components->info(sprintf(
                'Invocation %s is already resolved ("%s") and holds no workspace. Nothing was changed.',
                $invocationId,
                $invocation->state->value,
            ));

            return self::SUCCESS;
        }

        if ($invocation->ownerAlive() === true) {
            $this->components->error(sprintf(
                'Invocation %s is being performed by a live Factory process right now: %s. That is not an '
                    .'interrupted invocation and it was not abandoned — abandoning it would release the workspace '
                    .'from underneath a process that is still working in it.',
                $invocationId,
                $invocation->refusal(),
            ));

            return self::FAILURE;
        }

        $because = (string) $this->option('because');

        $abandoned = $invocation->abandon(sprintf(
            'abandoned by an operator on %s, having established what was in the container%s. It reached "%s"; '
                .'nothing was resumed, retried or redispatched.',
            (string) gethostname(),
            $because === '' ? '' : ': '.$because,
            $invocation->state->value,
        ));

        if (! $abandoned) {
            $this->components->error(sprintf(
                'Invocation %s was not abandoned: it no longer holds its workspace, so somebody else resolved it '
                    .'first. Nothing was changed.',
                $invocationId,
            ));

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Invocation %s is abandoned and workspace [%s] is released for a further engineering invocation. Its '
                .'outcomes are exactly as the interrupted process left them, and nothing it may have started was '
                .'stopped by this: the container, the checkout and the native session state are untouched.',
            $invocationId,
            (string) $invocation->workspace_id,
        ));

        if ($invocation->held) {
            $this->components->warn(
                'That workspace is also HELD, which is a separate statement about the container and is not released '
                    .'by this. Use "factory:opencode:hold <request> --release" once it has been dealt with.'
            );
        }

        return self::SUCCESS;
    }
}
