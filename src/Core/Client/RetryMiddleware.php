<?php

declare(strict_types=1);

namespace GetSkipper\Core\Client;

use GetSkipper\Core\Logger;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Guzzle middleware that retries Sheets reads on quota and transient server errors.
 * Only GET is retried: repeating an append or a row deletion could corrupt the sheet.
 */
final class RetryMiddleware
{
    private const ATTEMPTS = 4;
    private const STATUSES = [429, 500, 502, 503, 504];

    public static function create(int $baseMs = 500): callable
    {
        return Middleware::retry(
            static fn (int $retries, RequestInterface $request, ?ResponseInterface $response = null): bool
                => $retries < self::ATTEMPTS - 1
                    && $request->getMethod() === 'GET'
                    && $response !== null
                    && \in_array($response->getStatusCode(), self::STATUSES, true),
            static function (int $retry, ?ResponseInterface $response = null) use ($baseMs): int {
                // Guzzle counts retries from 1 here.
                $delay = self::delayMs($retry - 1, $response?->getHeaderLine('Retry-After') ?? '', $baseMs);
                Logger::log(\sprintf(
                    '[skipper] Sheets API returned %d; retry %d/%d in %dms',
                    $response?->getStatusCode() ?? 0,
                    $retry,
                    self::ATTEMPTS - 1,
                    $delay,
                ));

                return $delay;
            },
        );
    }

    /** Wait before retry number $retry (from 0): Retry-After, else 0.5s, 1s, 2s plus jitter. */
    public static function delayMs(int $retry, string $retryAfter, int $baseMs = 500): int
    {
        // shortcut: only the delta-seconds form of Retry-After; the date form falls back to backoff.
        if (\ctype_digit($retryAfter) && (int) $retryAfter > 0) {
            return min((int) $retryAfter, 60) * 1000;
        }
        $base = $baseMs * 2 ** $retry;

        return $base + random_int(0, $base);
    }
}
