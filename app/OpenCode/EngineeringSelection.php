<?php

namespace App\OpenCode;

/**
 * One authorised choice of primary agent, model and model variant.
 *
 * ## Authorisation comes from the administrator's document, never from the runtime
 *
 * This is the whole point of the class. A running OpenCode server resolves a
 * provider's **entire catalogue**: the readiness milestone measured declaring
 * `deepseek` and watching `deepseek-flash` and `deepseek-v4-pro` appear in
 * `GET /api/model` beside the two models the Factory had configured. A
 * selection validated against the runtime's answer would therefore let an
 * invocation reach any model the provider happens to sell, at any price, with
 * no administrative act of any kind — which is precisely the thing a provider
 * catalogue must not be allowed to do.
 *
 * So a selection is checked against `NativeConfiguration` — the
 * administrator-owned document the Factory validated on the host and installed
 * at the system location — and against nothing else. A model is authorised
 * because an administrator wrote it down, with its price and its capabilities,
 * in a file no repository can modify. A variant is authorised the same way. A
 * primary agent is authorised because the document declares it in `primary`
 * mode.
 *
 * The mandatory policies are consulted too, because they are part of what the
 * administrator wrote and because OpenCode evaluates them last-match-wins: a
 * document that declares a provider and then denies `provider.use` on it has
 * declared a provider nothing may use, and a selection that ignored the policy
 * list would authorise a model the runtime itself will refuse.
 *
 * ## It carries no credential, no endpoint and no price
 *
 * A selection names what to use. What that costs, where it is reached and
 * which key authenticates it are the configuration's business and stay there —
 * the server already holds them, in its own process, and nothing is served by
 * copying them into a value object that gets printed.
 *
 * ## It is not a strategy, and it chooses nothing
 *
 * There is no default primary agent here, no fallback model and no automatic
 * substitution. An agent is named by the caller; a model is either named by
 * the caller or is the one the administrator configured **for that agent** —
 * and when neither exists the selection is refused rather than quietly
 * resolved to something plausible. Choosing on an operator's behalf is how an
 * invocation ends up running on a model nobody selected.
 */
final readonly class EngineeringSelection
{
    private function __construct(
        /** The primary agent, declared in `primary` mode by the administrator. */
        public string $agent,
        /** The provider the selected model belongs to. */
        public string $provider,
        /** The model, as the provider's own id. */
        public string $model,
        /** The model variant, when one was selected. */
        public ?string $variant,
        /** Whether the model was named by the caller rather than inherited from the agent. */
        public bool $explicitModel,
    ) {}

    /**
     * Authorise one selection against the administrator-owned configuration.
     *
     * @param  NativeConfiguration  $approved  The validated administrator document, and the only authority here.
     * @param  string  $agent  A primary agent the document declares.
     * @param  string|null  $model  A model reference — `provider/model` or `provider/model#variant` — or null to
     *                              inherit the one the document configures for that agent.
     * @param  string|null  $variant  A variant id, when it is not written into the reference itself.
     *
     * @throws OpenCodeException
     */
    public static function authorise(
        NativeConfiguration $approved,
        string $agent,
        ?string $model = null,
        ?string $variant = null,
    ): self {
        $agent = trim($agent);

        if ($agent === '' || ! in_array($agent, $approved->agentIdsInMode('primary'), true)) {
            throw OpenCodeException::unknownPrimaryAgent($agent, $approved->agentIdsInMode('primary'));
        }

        $requested = $model === null ? null : trim($model);
        $explicit = $requested !== null && $requested !== '';

        $reference = $explicit
            ? $requested
            : ($approved->modelForAgent($agent) ?? $approved->defaultModel());

        if (! is_string($reference) || trim($reference) === '') {
            throw OpenCodeException::unauthorisedModel(
                '(none)',
                'no model was named and the approved configuration declares none for this agent or as its default',
            );
        }

        [$provider, $remainder] = array_pad(explode('/', trim($reference), 2), 2, null);
        [$name, $embedded] = array_pad(explode('#', (string) $remainder, 2), 2, null);

        $provider = (string) $provider;
        $name = (string) $name;

        if ($provider === '' || $name === '') {
            throw OpenCodeException::unauthorisedModel(
                $reference,
                'a model reference is written "provider/model", optionally followed by "#variant", and this is not',
            );
        }

        $variant = self::reconcileVariant($reference, $embedded, $variant);

        // The administrator's providers, and nothing a runtime discovered.
        if (! in_array($provider, $approved->providerIds(), true)) {
            throw OpenCodeException::unauthorisedModel($reference, sprintf(
                'the approved configuration declares no provider [%s]; it declares %s',
                $provider,
                self::list($approved->providerIds()),
            ));
        }

        $declared = $approved->modelsFor($provider);

        if (! array_key_exists($name, $declared)) {
            throw OpenCodeException::unauthorisedModel($reference, sprintf(
                'the approved configuration declares no model [%s] for provider [%s]; it declares %s. A model the '
                    .'running runtime resolved from the provider\'s own catalogue is not an authorised model',
                $name,
                $provider,
                self::list(array_keys($declared)),
            ));
        }

        if ($variant !== null && ! in_array($variant, $declared[$name], true)) {
            throw OpenCodeException::unauthorisedModelVariant($reference, $variant, $declared[$name]);
        }

        // Last-match-wins, exactly as the runtime evaluates it: a provider the
        // mandatory policies deny is a provider nothing may select, whatever
        // else the document says about it.
        if (! $approved->policies()->allows('provider.use', $provider)) {
            throw OpenCodeException::unauthorisedModel($reference, sprintf(
                'the approved configuration\'s own mandatory policies do not allow "provider.use" on [%s], and '
                    .'OpenCode evaluates those last-match-wins, so the running runtime would refuse it too',
                $provider,
            ));
        }

        return new self(
            agent: $agent,
            provider: $provider,
            model: $name,
            variant: $variant,
            explicitModel: $explicit,
        );
    }

    /**
     * One variant, from the two places it may be written, or a refusal when
     * they disagree.
     *
     * `deepseek/deepseek-reasoner#high` and `--variant=high` mean the same
     * thing and are both accepted. `…#high` with `--variant=low` means two
     * different things, and resolving it silently — by precedence, by
     * recency, by anything — is how an invocation runs at a reasoning effort
     * nobody asked for.
     *
     * @throws OpenCodeException
     */
    private static function reconcileVariant(string $reference, ?string $embedded, ?string $named): ?string
    {
        $embedded = $embedded === null ? null : trim($embedded);
        $named = $named === null ? null : trim($named);

        $embedded = $embedded === '' ? null : $embedded;
        $named = $named === '' ? null : $named;

        if ($embedded !== null && $named !== null && $embedded !== $named) {
            throw OpenCodeException::conflictingModelVariant($reference, $embedded, $named);
        }

        return $embedded ?? $named;
    }

    /** The model reference without its variant: `provider/model`. */
    public function reference(): string
    {
        return $this->provider.'/'.$this->model;
    }

    /** The model reference as an administrator writes it, variant included. */
    public function qualified(): string
    {
        return $this->variant === null ? $this->reference() : $this->reference().'#'.$this->variant;
    }

    /**
     * The native model reference, in the shape OpenCode's own API requires.
     *
     * `Model.Ref` is `{"id", "providerID"}` — **not** `modelID`, despite
     * `modelID` appearing in the model objects the runtime hands back. The
     * feasibility study established that empirically and it is not negotiable
     * here.
     *
     * @return array<string, string>
     */
    public function nativeModel(): array
    {
        $reference = ['providerID' => $this->provider, 'id' => $this->model];

        if ($this->variant !== null) {
            $reference['variant'] = $this->variant;
        }

        return $reference;
    }

    /**
     * Whether this selection's provider is one the administrator has declared
     * to be simulated, and therefore costs nothing to invoke.
     *
     * Read by the administrative commands. It is deliberately not read by the
     * invocation itself: the boundary belongs on the hand-operated command, not
     * on the component the Factory's own execution will eventually call.
     *
     * @param  array<int, string>  $simulated
     */
    public function simulated(array $simulated): bool
    {
        return in_array($this->provider, $simulated, true);
    }

    /**
     * Whether the administrator has authorised this selection's provider for
     * real engineering work, which may cost money.
     *
     * A separate declaration from being simulated, and it widens nothing else:
     * the provider, model and variant were already authorised against the
     * approved document before this can be asked.
     *
     * @param  array<int, string>  $authorised
     */
    public function authorisedForRealWork(array $authorised): bool
    {
        return in_array($this->provider, $authorised, true);
    }

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'agent' => $this->agent,
            'provider' => $this->provider,
            'model' => $this->model,
            'variant' => $this->variant ?? 'none',
            'reference' => $this->qualified(),
            'model_source' => $this->explicitModel ? 'selected explicitly' : 'the agent\'s configured model',
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }

    /** @param array<int, string> $values */
    private static function list(array $values): string
    {
        return $values === [] ? 'none' : implode(', ', $values);
    }
}
