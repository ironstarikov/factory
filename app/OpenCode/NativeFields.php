<?php

namespace App\OpenCode;

/**
 * The one way a value gets out of something native and into evidence.
 *
 * Native events and native records quote prompts, reasoning, tool arguments,
 * tool output, file patches and whatever a provider put in an error body —
 * including, measured, a rejected API key. So nothing is copied and then
 * redacted: a caller names the fields that may be kept and the shape each must
 * have, and everything else is never looked at.
 *
 * The shape matters as much as the name. A tool name is chosen by a model and
 * a finish reason by a provider, so an allowlisted field still has to *be* an
 * identifier, a count, an amount, a timestamp or a flag. One that is not is
 * withheld, and its name is reported so that its absence is not mistaken for
 * the runtime having said nothing.
 */
final class NativeFields
{
    /** Never the message or the response body: providers quote credentials in both. */
    public const ERROR = [
        'error' => ['error.type', 'name'],
        'error_status' => ['error.status', 'integer'],
    ];

    public const USAGE = [
        'tokens_input' => ['tokens.input', 'integer'],
        'tokens_output' => ['tokens.output', 'integer'],
        'tokens_reasoning' => ['tokens.reasoning', 'integer'],
        'tokens_cache_read' => ['tokens.cache.read', 'integer'],
        'tokens_cache_write' => ['tokens.cache.write', 'integer'],
        'cost' => ['cost', 'amount'],
    ];

    public const SELECTION = [
        'agent' => ['agent', 'name'],
        'model' => ['model.id', 'name'],
        'provider' => ['model.providerID', 'name'],
        'variant' => ['model.variant', 'name'],
    ];

    /**
     * Every named field that is present and is what it has to be.
     *
     * @param  array<mixed>  $from
     * @param  array<string, array{0: string, 1: string}>  $fields  Kept field => [path, required shape].
     * @param  array<int, string>  $secrets  Values that may never be kept, whatever field they turn up in.
     * @param  array<int, string>  $withheld  Gains the name of every field that was present and refused.
     * @return array<string, bool|float|int|string>
     */
    public static function keep(array $from, array $fields, array $secrets, array &$withheld): array
    {
        $kept = [];

        foreach ($fields as $name => [$path, $shape]) {
            $value = data_get($from, $path);

            if ($value === null) {
                continue;
            }

            if (self::hasShape($value, $shape) && ! self::carriesSecret($value, $secrets)) {
                $kept[$name] = $value;
            } else {
                $withheld[] = $name;
            }
        }

        return $kept;
    }

    private static function hasShape(mixed $value, string $shape): bool
    {
        return match ($shape) {
            'session' => is_string($value) && preg_match('/^ses_[A-Za-z0-9]{1,96}$/D', $value) === 1,
            'id' => is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:|-]{0,127}$/D', $value) === 1,
            'name' => is_string($value) && preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,127}$#D', $value) === 1,
            'integer' => is_int($value),
            'count' => is_int($value) && $value >= 0,
            'amount' => is_int($value) || (is_float($value) && is_finite($value)),
            'flag' => is_bool($value),
            default => false,
        };
    }

    /** @param  array<int, string>  $secrets */
    private static function carriesSecret(mixed $value, array $secrets): bool
    {
        if (is_string($value)) {
            foreach ($secrets as $secret) {
                if ($secret !== '' && str_contains($value, $secret)) {
                    return true;
                }
            }
        }

        return false;
    }
}
