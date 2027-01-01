<?php

namespace App\OpenCode;

/**
 * A credential-free description of what one engineering invocation ran under.
 *
 * Kept on the durable invocation record so that a later milestone can ask what
 * an invocation cost, and against what, long after the container has been
 * released and the installed configuration is gone. It is deliberately the
 * *inputs* to that question and never an answer to it: there is no token
 * count, no price calculation and no total anywhere in here.
 *
 * ## It is an allowlist, not a redaction
 *
 * The obvious implementation — copy the installed configuration document and
 * strip the secrets — is the wrong one, and the reason is that it fails
 * silently. The native document carries `providers.<id>.settings.apiKey` as a
 * `{env:NAME}` reference and `providers.<id>.env` as a list of variable names;
 * neither is a secret today, and a future configuration key that *is* one
 * would be copied through by a redaction nobody thought to update.
 *
 * So nothing is copied. Every field here is named individually and read out of
 * the validated configuration one at a time, which means a new native
 * configuration key cannot reach this snapshot by default — only by somebody
 * adding a line below. A credential cannot be in it because there is no path
 * by which one could get in.
 *
 * ## What is kept, and why each of them
 *
 * - **The runtime's identity** — version, the digest of the executable inside
 *   the container, the digest of the installed configuration and the
 *   fingerprint covering it together with the isolation settings it was
 *   delivered with. Two invocations that cost differently on the same model
 *   are explained by these or they are not explained.
 * - **The selection, resolved** — the agent, the provider, the model, the
 *   variant, and whether the model was named explicitly or inherited.
 * - **The selected model's own declared prices, limits and variants**, exactly
 *   as the administrator wrote them. Prices are a property of the
 *   administrator's document at the time of the invocation and change when it
 *   is edited; reconciling a six-week-old invocation against today's price
 *   list would be reconciling it against a number nobody charged.
 * - **Every declared model's price**, in {@see RecordedPricing}, because a
 *   subagent, a title or a compaction runs on a model the selection does not
 *   name, and what those cost is most of what an invocation costs.
 * - **The providers and agents that were reachable**, and the endpoint the
 *   selected provider was pointed at. A run against a simulated endpoint and a
 *   run against a paid one are not comparable, and the endpoint is what says
 *   which this was.
 */
final readonly class InvocationSnapshot
{
    /**
     * @param  array<string, mixed>  $selection  The authorised selection, resolved.
     * @param  array<string, mixed>  $model  The selected model's declared prices, limits and variants.
     * @param  array<int, string>  $providers  Every provider the approved configuration declares.
     * @param  array<string, string>  $agents  Every declared agent, by id, with its mode.
     * @param  array<string, mixed>  $pricing  Every declared model's price, and the models the runtime's own operations use.
     */
    private function __construct(
        public string $version,
        public string $executableSha256,
        public string $configurationDigest,
        public string $configurationFingerprint,
        public array $selection,
        public array $model,
        public array $providers,
        public array $agents,
        public string $defaultModel,
        public string $smallModel,
        public ?string $endpoint,
        public array $pricing,
    ) {}

    /**
     * Assemble one, from the configuration that was installed and the
     * selection that was authorised.
     *
     * @param  RuntimeConfiguration  $configured  What the container actually has installed.
     * @param  NativeConfiguration  $approved  The administrator's validated document.
     */
    public static function of(
        RuntimeConfiguration $configured,
        NativeConfiguration $approved,
        EngineeringSelection $selection,
    ): self {
        return new self(
            version: $configured->version,
            executableSha256: $configured->executableSha256,
            configurationDigest: $configured->configurationDigest,
            configurationFingerprint: $configured->fingerprint,
            selection: [
                'agent' => $selection->agent,
                'provider' => $selection->provider,
                'model' => $selection->model,
                'variant' => $selection->variant,
                'reference' => $selection->qualified(),
                'explicit_model' => $selection->explicitModel,
            ],
            model: self::declaredModel($approved, $selection),
            providers: $approved->providerIds(),
            agents: self::declaredAgents($approved),
            defaultModel: $approved->defaultModel(),
            smallModel: $approved->smallModel(),
            endpoint: $approved->endpointFor($selection->provider),
            pricing: RecordedPricing::declaredIn($approved),
        );
    }

    /**
     * The selected model's declared economics, read one key at a time.
     *
     * `cost` and `limit` are the administrator's own numbers for that model,
     * in the native document's own shape, and they are carried verbatim
     * because the milestone that reconciles an invocation against the
     * runtime's books will need the prices that were in force when it ran. No
     * arithmetic is done on them here and none should be.
     *
     * @return array<string, mixed>
     */
    private static function declaredModel(NativeConfiguration $approved, EngineeringSelection $selection): array
    {
        $declared = $approved->document()['providers'][$selection->provider]['models'][$selection->model] ?? null;

        if (! is_array($declared)) {
            return [];
        }

        return [
            'name' => is_string($declared['name'] ?? null) ? $declared['name'] : null,
            'cost' => is_array($declared['cost'] ?? null) ? $declared['cost'] : null,
            'limit' => is_array($declared['limit'] ?? null) ? $declared['limit'] : null,
            'variants' => $approved->modelsFor($selection->provider)[$selection->model] ?? [],
        ];
    }

    /**
     * Every declared agent and the mode it was declared in.
     *
     * The modes matter because a subagent is where delegation goes, and an
     * invocation's cost is overwhelmingly its descendants' — the study
     * measured a root session's own row reporting about a fiftieth of what the
     * invocation actually spent.
     *
     * @return array<string, string>
     */
    private static function declaredAgents(NativeConfiguration $approved): array
    {
        $agents = [];

        foreach ($approved->agentIds() as $id) {
            $agents[$id] = in_array($id, $approved->agentIdsInMode('primary'), true) ? 'primary' : 'subagent';
        }

        return $agents;
    }

    /**
     * The snapshot as it is stored, and as an operator may be shown it.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'executable_sha256' => $this->executableSha256,
            'configuration_digest' => $this->configurationDigest,
            'configuration_fingerprint' => $this->configurationFingerprint,
            'selection' => $this->selection,
            'model' => $this->model,
            'providers' => $this->providers,
            'agents' => $this->agents,
            'default_model' => $this->defaultModel,
            'small_model' => $this->smallModel,
            'endpoint' => $this->endpoint,
            'pricing' => $this->pricing,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->toArray();
    }
}
