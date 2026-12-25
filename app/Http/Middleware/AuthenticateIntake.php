<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared-secret authentication for the intake endpoint.
 *
 * The application ships no user-facing authentication, so intake uses a
 * single static bearer token from configuration. It fails closed: an
 * unconfigured token disables the endpoint instead of opening it.
 */
class AuthenticateIntake
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('factory.intake.token');

        if (! is_string($expected) || $expected === '') {
            return response()->json([
                'message' => 'Factory intake is not configured. Set FACTORY_INTAKE_TOKEN.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $presented = $request->bearerToken();

        if (! is_string($presented) || ! hash_equals($expected, $presented)) {
            return response()->json(['message' => 'Unauthenticated.'], Response::HTTP_UNAUTHORIZED);
        }

        return $next($request);
    }
}
