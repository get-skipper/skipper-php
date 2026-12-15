<?php

declare(strict_types=1);

namespace GetSkipper\Tests\Core\Client;

use GetSkipper\Core\Client\SheetsClient;
use PHPUnit\Framework\TestCase;

final class SheetsClientParseEntriesTest extends TestCase
{
    public function testMalformedDateKeepsRowEnabledAndValidRowsApply(): void
    {
        $header = ['testId', 'disabledUntil'];
        $rows = [
            $header,
            ['a > bad', 'not-a-date'],
            ['a > bad2', '2026-4-1'],
            ['a > good', '2999-01-01'],
        ];

        $entries = SheetsClient::parseEntries('Sheet1', $rows, $header, 0);

        self::assertCount(3, $entries);
        self::assertNull($entries[0]->disabledUntil);
        self::assertNull($entries[1]->disabledUntil);
        self::assertSame('2999-01-02', $entries[2]->disabledUntil?->format('Y-m-d'));
    }
}
