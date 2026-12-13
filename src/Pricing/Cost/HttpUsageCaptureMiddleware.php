<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Pricing\Cost;

use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Recovers the provider's billed cost (OpenRouter `usage.cost`) that laravel/ai
 * discards. 2.0: a Guzzle HANDLER middleware (`Http::globalMiddleware`), so it sees
 * the request and can stay out of everything that is not a provider response:
 *
 *  - only requests to the configured `pricing.actual_cost.hosts` (exact host or a
 *    subdomain of it) are inspected — every other HTTP call of the app is untouched;
 *  - never streaming: requests sent with Guzzle's `stream` option, `text/event-stream`
 *    responses and non-seekable bodies are passed through unread, so an SSE stream
 *    is never consumed or buffered;
 *  - only JSON bodies are read; ONLY the usage/cost block + response id are kept,
 *    never message content. The body is rewound for downstream readers.
 */
class HttpUsageCaptureMiddleware
{
    /**
     * @param  Closure():RawResponseCapture  $capture  resolved per response (request-scoped, Octane-safe)
     * @param  array<int,string>  $hosts
     * @return callable(callable): callable
     */
    public static function handler(Closure $capture, bool $storeRaw, array $hosts): callable
    {
        return static function (callable $handler) use ($capture, $storeRaw, $hosts): callable {
            return static function (RequestInterface $request, array $options) use ($handler, $capture, $storeRaw, $hosts) {
                $promise = $handler($request, $options);

                if (! self::hostMatches($request->getUri()->getHost(), $hosts) || ! empty($options['stream'])) {
                    return $promise;
                }

                return $promise->then(static fn (ResponseInterface $response) => self::capture($response, $capture(), $storeRaw));
            };
        };
    }

    /** @param array<int,string> $hosts */
    public static function hostMatches(string $host, array $hosts): bool
    {
        $host = strtolower($host);

        foreach ($hosts as $allowed) {
            $allowed = strtolower(trim((string) $allowed));
            if ($allowed !== '' && ($host === $allowed || str_ends_with($host, '.'.$allowed))) {
                return true;
            }
        }

        return false;
    }

    /** Inspect one provider response; always returns a response with an intact body. */
    public static function capture(ResponseInterface $response, RawResponseCapture $capture, bool $storeRaw = false): ResponseInterface
    {
        try {
            $type = strtolower($response->getHeaderLine('Content-Type'));
            $body = $response->getBody();

            if (! str_contains($type, 'json') || str_contains($type, 'event-stream') || ! $body->isSeekable()) {
                return $response;
            }

            $contents = (string) $body;
            $body->rewind();

            $data = json_decode($contents, true);
            $usage = is_array($data) ? ($data['usage'] ?? null) : null;

            if (is_array($usage) && isset($usage['cost']) && is_numeric($usage['cost'])) {
                $promptDetails = $usage['prompt_tokens_details'] ?? [];
                $completionDetails = $usage['completion_tokens_details'] ?? [];

                $capture->push(array_filter([
                    'id' => $data['id'] ?? null,
                    'cost' => (float) $usage['cost'],
                    'currency' => 'credits',
                    'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                    'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                    'cached_tokens' => (int) ($promptDetails['cached_tokens'] ?? 0),
                    'reasoning_tokens' => (int) ($completionDetails['reasoning_tokens'] ?? 0),
                    'usage_raw' => $storeRaw ? $usage : null,
                ], static fn ($v) => $v !== null));
            }
        } catch (Throwable) {
            // Capture is best-effort; never break the HTTP pipeline.
        }

        return $response;
    }
}
