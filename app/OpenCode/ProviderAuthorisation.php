<?php

namespace App\OpenCode;

/**
 * Whether an invocation could spend money the administrator did not authorise.
 *
 * It is asked about every provider the invocation could use, and not only the
 * selected one: subagents, the default model and the small model that writes
 * titles all run on providers of their own.
 *
 * Three declarations are kept apart. A provider in the approved document is
 * configured. One in "simulated_providers" is not real and costs nothing. One
 * in "authorised_providers" is real and may be paid. Only the last two permit
 * work, and neither limits what is spent.
 *
 * A provider is a name here. What a gateway behind it routes to, and what
 * repository code in the container does with credentials of its own, are not
 * visible to this.
 */
class ProviderAuthorisation
{
    public function __construct(private readonly OpenCodeConfiguration $configuration) {}

    /**
     * Refuse an invocation that could reach a provider that is neither simulated nor authorised.
     *
     * @return array<int, string> The real providers it could reach, all of them authorised.
     *
     * @throws OpenCodeException
     */
    public function require(EngineeringSelection $selection): array
    {
        $real = $this->realProvidersFor($selection);
        $authorised = $this->listed('authorised_providers');
        $unauthorised = array_values(array_diff($real, $authorised));

        if ($unauthorised !== []) {
            throw OpenCodeException::engineeringProviderNotAuthorised(
                $unauthorised, $selection->agent, $authorised, $this->listed('simulated_providers'),
            );
        }

        return $real;
    }

    /**
     * Refuse an invocation that could reach any real provider at all.
     *
     * @throws OpenCodeException
     */
    public function requireSimulated(EngineeringSelection $selection): void
    {
        $real = $this->realProvidersFor($selection);

        if ($real !== []) {
            throw OpenCodeException::engineeringNotSimulated($real, $this->listed('simulated_providers'));
        }
    }

    /**
     * @return array<int, string>
     *
     * @throws OpenCodeException
     */
    private function realProvidersFor(EngineeringSelection $selection): array
    {
        return array_values(array_diff(
            $this->configuration->approved()->providersUsableBy($selection->agent, $selection->provider),
            $this->listed('simulated_providers'),
        ));
    }

    /** @return array<int, string> */
    private function listed(string $setting): array
    {
        return array_values(array_map(strval(...), (array) config('factory.opencode.invocation.'.$setting)));
    }
}
