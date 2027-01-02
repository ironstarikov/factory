<?php

namespace App\OpenCode;

/**
 * What an engineering agent said about its own work, when it was asked to.
 *
 * A claim and not a fact: nothing here was established by the Factory except
 * which message it came from. What the content has to look like is for whoever
 * asked. It is never logged or dumped, because a model wrote it.
 */
final readonly class InvocationConclusion
{
    /** No final message of this invocation's own was established. */
    public const NOT_ATTRIBUTABLE = 'conclusion_not_attributable';

    /** The runtime did not answer for it. */
    public const NOT_READ = 'conclusion_not_read';

    public const MISSING = 'conclusion_missing';

    /** More than one, so nothing says which was meant. */
    public const AMBIGUOUS = 'conclusion_ambiguous';

    public const MALFORMED = 'conclusion_malformed';

    public const TOO_LARGE = 'conclusion_too_large';

    /** It quoted a credential the server had been given. */
    public const WITHHELD = 'conclusion_withheld';

    private function __construct(
        /** The JSON object it reported, or null when there is none to rely on. @var array<string, mixed>|null */
        public ?array $content,
        /** Why there is none, as one of the constants above. */
        public ?string $unavailable,
        /**
         * How many shell commands the runtime recorded as having exited zero,
         * in the whole invocation. Observed, and not which commands they were.
         */
        public int $commandsSucceeded,
    ) {}

    /** @param  array<string, mixed>  $content */
    public static function reported(array $content, int $commandsSucceeded = 0): self
    {
        return new self($content, null, $commandsSucceeded);
    }

    public static function unavailable(string $because, int $commandsSucceeded = 0): self
    {
        return new self(null, $because, $commandsSucceeded);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['state' => $this->unavailable ?? 'reported', 'commands_succeeded' => $this->commandsSucceeded];
    }
}
