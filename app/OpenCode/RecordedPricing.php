<?php

namespace App\OpenCode;

/**
 * The prices that were in force when an invocation began, and nothing newer.
 *
 * Written into the invocation's configuration snapshot from the approved
 * document, and read back from there. The configuration of today is never
 * consulted, so editing a price changes what the next invocation costs and not
 * what the last one did.
 *
 * ## What is kept of a price
 *
 * Named numbers, one at a time. A rate the administrator left out stays out,
 * because the runtime quietly charges nothing for it and an absent price is
 * not a free one. A price with anything in it that the runtime does not act on
 * is marked as not supported rather than read as though that part were not
 * there.
 *
 * ## What the runtime supports
 *
 * Established from the pinned 2.7.0: a flat price, and prices that replace it
 * above a context size. A variant changes the request and has no price of its
 * own. Amounts are US dollars per million tokens; the native document has
 * nowhere to say anything else.
 */
final readonly class RecordedPricing
{
    public const CURRENCY = 'USD';

    public const PER_TOKENS = 1_000_000;

    /** Every model declared in the snapshot has its price there, or that it had none. */
    public const ALL_MODELS = 'all_declared_models';

    /** An invocation from before that: only the model it was asked to use. */
    public const SELECTED_MODEL = 'selected_model_only';

    public const NOT_RECORDED = 'not_recorded';

    /** @param  array<string, mixed>  $snapshot */
    private function __construct(private array $snapshot) {}

    /** @param  array<string, mixed>|null  $snapshot */
    public static function of(?array $snapshot): self
    {
        return new self($snapshot ?? []);
    }

    /**
     * What a snapshot keeps.
     *
     * @return array<string, mixed>
     */
    public static function declaredIn(NativeConfiguration $approved): array
    {
        $models = [];

        foreach ((array) $approved->document()['providers'] as $provider => $definition) {
            foreach (is_array($definition['models'] ?? null) ? $definition['models'] : [] as $model => $declared) {
                $models[$provider][$model] = self::read(is_array($declared) ? $declared : []);
            }
        }

        $override = fn (string $agent): ?array => self::reference($approved->modelForAgent($agent));

        return [
            'currency' => self::CURRENCY,
            'per_tokens' => self::PER_TOKENS,
            'models' => $models,
            // The runtime's own operations, which are no agent's steps. Null is
            // that it uses whatever the session it is working on uses.
            'internal_models' => [
                'title' => $override('title') ?? self::reference($approved->smallModel()),
                'compaction' => $override('compaction'),
            ],
        ];
    }

    public function coverage(): string
    {
        return match (true) {
            isset($this->snapshot['pricing']['models']) => self::ALL_MODELS,
            is_array($this->snapshot['model'] ?? null) => self::SELECTED_MODEL,
            default => self::NOT_RECORDED,
        };
    }

    public function currency(): string
    {
        return $this->snapshot['pricing']['currency'] ?? self::CURRENCY;
    }

    public function perTokens(): int
    {
        return $this->snapshot['pricing']['per_tokens'] ?? self::PER_TOKENS;
    }

    /**
     * What one model charged, or in one word why that is not known.
     *
     * @return array<int, array<string, mixed>>|string
     */
    public function ratesFor(string $provider, string $model, ?string $variant = null): array|string
    {
        $selection = $this->snapshot['selection'] ?? [];
        $recorded = match (true) {
            $this->coverage() === self::ALL_MODELS => $this->snapshot['pricing']['models'][$provider][$model] ?? null,
            $this->coverage() === self::SELECTED_MODEL
                && ($selection['provider'] ?? null) === $provider && ($selection['model'] ?? null) === $model
                && $this->snapshot['model'] !== [] => self::read($this->snapshot['model']),
            default => null,
        };

        return match (true) {
            $recorded === null => 'pricing_not_recorded',
            ! $recorded['supported'], $variant !== null && in_array($variant, $recorded['priced_variants'] ?? [], true) => 'pricing_not_supported',
            $recorded['cost'] === [] => 'pricing_not_declared',
            default => $recorded['cost'],
        };
    }

    /**
     * The model the configuration gave one of the runtime's own operations.
     *
     * @return array{provider: string, model: string, variant: string|null}|string|null A word for why it is not
     *                                                                                  known, or null for the session's own.
     */
    public function internalModel(string $operation): array|string|null
    {
        if (isset($this->snapshot['pricing'])) {
            return $this->snapshot['pricing']['internal_models'][$operation] ?? null;
        }

        // An older snapshot names the small model, and an agent that could
        // have overridden it without saying what it was given.
        if ($this->snapshot === [] || isset($this->snapshot['agents'][$operation])) {
            return 'model_not_established';
        }

        return $operation === 'title' ? self::reference($this->snapshot['small_model'] ?? null) : null;
    }

    /**
     * One model's price, as an ordered list of rates.
     *
     * @param  array<string, mixed>  $declared
     * @return array{cost: array<int, array<string, mixed>>, supported: bool, priced_variants?: array<int, string>}
     */
    private static function read(array $declared): array
    {
        $cost = $declared['cost'] ?? [];
        $supported = is_array($cost);
        $rates = [];

        foreach (! $supported || $cost === [] ? [] : (array_is_list($cost) ? $cost : [$cost]) as $entry) {
            $rate = self::rate($entry);
            $supported = $supported && $rate !== null;
            $rates[] = $rate;
        }

        $variants = [];

        foreach (is_array($declared['variants'] ?? null) ? $declared['variants'] : [] as $variant) {
            if (isset($variant['cost'], $variant['id'])) {
                $variants[] = (string) $variant['id'];
            }
        }

        return ['cost' => $supported ? $rates : [], 'supported' => $supported]
            + ($variants === [] ? [] : ['priced_variants' => $variants]);
    }

    /** @return array<string, mixed>|null */
    private static function rate(mixed $entry): ?array
    {
        $price = fn (mixed $value): bool => (is_int($value) || is_float($value)) && is_finite($value) && $value >= 0;

        if (! is_array($entry)
            || array_diff_key($entry, ['input' => 0, 'output' => 0, 'cache' => 0, 'tier' => 0]) !== []
            || ! $price($entry['input'] ?? null) || ! $price($entry['output'] ?? null)) {
            return null;
        }

        $rate = ['input' => $entry['input'], 'output' => $entry['output']];
        $cache = $entry['cache'] ?? [];
        $tier = $entry['tier'] ?? null;

        if (! is_array($cache) || array_diff_key($cache, ['read' => 0, 'write' => 0]) !== []
            || array_filter($cache, fn (mixed $value): bool => ! $price($value)) !== []) {
            return null;
        }

        if ($tier !== null) {
            if (! is_array($tier) || ($tier['type'] ?? null) !== 'context' || ! is_int($tier['size'] ?? null) || count($tier) !== 2) {
                return null;
            }

            $rate['tier'] = ['type' => 'context', 'size' => $tier['size']];
        }

        return $rate + ($cache === [] ? [] : ['cache' => $cache]);
    }

    /** @return array{provider: string, model: string, variant: string|null}|null */
    private static function reference(?string $reference): ?array
    {
        if ($reference === null || preg_match('~^([^/]+)/([^#]+)(?:#(.+))?$~D', $reference, $parts) !== 1) {
            return null;
        }

        return ['provider' => $parts[1], 'model' => $parts[2], 'variant' => $parts[3] ?? null];
    }
}
