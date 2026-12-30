<?php

namespace App\OpenCode;

/**
 * The ordered native policy list of one OpenCode 2 system configuration.
 *
 * It exists because of one measured fact: OpenCode evaluates permission and
 * policy rules **last-match-wins, with no specificity rule**. The feasibility
 * study found a trailing `"*": "allow"` silently defeating an earlier
 * `"gh *": "ask"`, and a repository-supplied policy lifting a deny that had
 * been delivered through an environment variable. So "is this denied?" cannot
 * be answered by looking for a deny rule — it can only be answered by
 * evaluating the whole list in order, which is what this does.
 *
 * It is not a permission language. The vocabulary is OpenCode's own
 * (`provider.use`, `mcp.use`, `plugin.use`, `integration.connect`, `tool.use`,
 * with `*`/`?` wildcards over resources) and nothing here invents an action, a
 * resource syntax or an effect. The Factory evaluates the administrator's
 * rules the way the runtime does so that it can refuse a configuration whose
 * ordering does not say what its author meant.
 */
final readonly class PolicyRules
{
    /** @param array<int, array{action: string, resource: string, effect: string}> $rules */
    public function __construct(private array $rules) {}

    /**
     * The rules of one configuration document, in document order.
     *
     * Anything that is not a usable rule is kept out rather than guessed at;
     * validation refuses such a document before one of these is relied upon.
     */
    public static function fromDocument(array $document): self
    {
        $rules = [];

        foreach ((array) ($document['policies'] ?? []) as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $action = $rule['action'] ?? null;
            $resource = $rule['resource'] ?? null;
            $effect = $rule['effect'] ?? null;

            if (is_string($action) && is_string($resource) && is_string($effect)) {
                $rules[] = ['action' => $action, 'resource' => $resource, 'effect' => $effect];
            }
        }

        return new self($rules);
    }

    /**
     * The effect the runtime would apply to one action on one resource, or
     * null when no rule matches it at all.
     *
     * Last match wins. Earlier rules do not override later ones however much
     * more specific they are.
     */
    public function effectFor(string $action, string $resource): ?string
    {
        $effect = null;

        foreach ($this->rules as $rule) {
            if (self::matches($rule['action'], $action) && self::matches($rule['resource'], $resource)) {
                $effect = $rule['effect'];
            }
        }

        return $effect;
    }

    /** Whether the runtime would deny one action on one resource. */
    public function denies(string $action, string $resource): bool
    {
        return $this->effectFor($action, $resource) === 'deny';
    }

    /** Whether the runtime would allow one action on one resource. */
    public function allows(string $action, string $resource): bool
    {
        return $this->effectFor($action, $resource) === 'allow';
    }

    /** @return array<int, array{action: string, resource: string, effect: string}> */
    public function all(): array
    {
        return $this->rules;
    }

    public function count(): int
    {
        return count($this->rules);
    }

    /**
     * Whether one OpenCode rule pattern matches one concrete value.
     *
     * "*" and "?" are the wildcards OpenCode's own rules use. Matched with a
     * regular expression built from the quoted pattern rather than with
     * fnmatch(), which is not available on every platform and which treats "/"
     * specially — resources here are "shell:git push origin HEAD" and
     * "external_directory:/etc", where a path separator is an ordinary
     * character.
     */
    public static function matches(string $pattern, string $value): bool
    {
        $expression = str_replace(['\*', '\?'], ['.*', '.'], preg_quote($pattern, '#'));

        return preg_match('#^'.$expression.'$#s', $value) === 1;
    }

    /**
     * The effect one ordered map of native permission rules resolves to.
     *
     * The same semantics, for the agent-level `permission` object, whose rules
     * are written as `{"pattern": "effect"}` in document order. This is the
     * footgun the study found the hard way, and the Factory checks for it.
     *
     * @param  array<string, mixed>  $rules
     */
    public static function effectOfRules(array $rules, string $value): ?string
    {
        $effect = null;

        foreach ($rules as $pattern => $decision) {
            if (is_string($decision) && self::matches((string) $pattern, $value)) {
                $effect = $decision;
            }
        }

        return $effect;
    }
}
