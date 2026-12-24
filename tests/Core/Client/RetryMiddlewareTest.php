<?php

declare(strict_types=1);

namespace GetSkipper\Tests\Core\Client;

use GetSkipper\Core\Client\RetryMiddleware;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class RetryMiddlewareTest extends TestCase
{
    public function testDelayHonoursRetryAfterElseBacksOff(): void
    {
        self::assertSame(2000, RetryMiddleware::delayMs(0, '2'));
        self::assertSame(60000, RetryMiddleware::delayMs(0, '3600'));
        $backoff = RetryMiddleware::delayMs(2, 'soon');
        self::assertGreaterThanOrEqual(2000, $backoff);
        self::assertLessThanOrEqual(4000, $backoff);
    }

    public function testRetriesReadsOnlyOnTransientStatuses(): void
    {
        foreach ([
            ['GET', [429, 429, 200], 200, 0],
            ['GET', [503, 503, 503, 503, 200], 503, 1],
            ['GET', [403, 200], 403, 1],
            ['POST', [429, 200], 429, 1],
        ] as [$method, $statuses, $expected, $unused]) {
            $mock = new MockHandler(array_map(static fn (int $s) => new Response($s), $statuses));
            $stack = HandlerStack::create($mock);
            $stack->push(RetryMiddleware::create(0));
            $client = new Client(['handler' => $stack, 'http_errors' => false]);

            self::assertSame($expected, $client->request($method, 'http://sheets.test/')->getStatusCode(), $method);
            self::assertCount($unused, $mock, $method);
        }
    }
}
