<?php

namespace App\Qualification;

use Illuminate\Http\Client\RequestException;
use RuntimeException;
use Throwable;

/**
 * The AI provider refused the prompt because the input exceeds its context
 * window.
 *
 * This is a technical qualification failure, never a denial: nothing about the
 * request was judged, only that this model could not be shown it. It is also
 * permanent for an unchanged request — a retry sends the same prompt to the
 * same model — so the job fails immediately instead of burning its attempts.
 *
 * Detection is the provider's own explicit answer, read from the error it
 * returned. The Factory counts no tokens, models no context window and
 * shortens no prompt; accepting a payload at intake was never a promise that
 * every configured model can process it.
 */
class InputTooLargeException extends RuntimeException
{
    /**
     * Error codes with which providers name this condition outright.
     *
     * @var array<int, string>
     */
    private const CODES = [
        'context_length_exceeded',
        'string_above_max_length',
        'max_tokens_exceeded',
        'request_too_large',
    ];

    /**
     * Phrases providers use when they report it in prose instead of a code.
     *
     * @var array<int, string>
     */
    private const PHRASES = [
        'context length',
        'context window',
        'prompt is too long',
        'input is too long',
        'too many tokens',
        'maximum number of tokens',
        'maximum context',
    ];

    public static function forProvider(string $provider, ?Throwable $previous = null): self
    {
        return new self(
            sprintf(
                'AI provider [%s] rejected the qualification prompt because the request and its '
                .'context exceed the model\'s supported input size.',
                $provider,
            ),
            previous: $previous,
        );
    }

    /**
     * Whether the provider explicitly reported an input-size error.
     *
     * Only a 4xx the provider attributed to the size of the input counts. A
     * timeout, a rate limit or an outage says nothing about input size and must
     * stay retryable, so anything unrecognised is left alone.
     */
    public static function describes(Throwable $exception): bool
    {
        if (! $exception instanceof RequestException || $exception->response === null) {
            return false;
        }

        if (! in_array($exception->response->status(), [400, 413], strict: true)) {
            return false;
        }

        $error = $exception->response->json('error') ?? [];

        if (is_array($error) && in_array($error['code'] ?? null, self::CODES, strict: true)) {
            return true;
        }

        $message = strtolower((string) (is_array($error) ? ($error['message'] ?? '') : $error));

        foreach (self::PHRASES as $phrase) {
            if (str_contains($message, $phrase)) {
                return true;
            }
        }

        return false;
    }
}
