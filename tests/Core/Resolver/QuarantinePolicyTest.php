<?php

declare(strict_types=1);

namespace GetSkipper\Tests\Core\Resolver;

use GetSkipper\Core\Client\SheetsClient;
use GetSkipper\Core\Resolver\QuarantinePolicy;
use GetSkipper\Core\Resolver\SkipperResolver;
use GetSkipper\PHPUnit\Report\QuarantineReportGenerator;
use PHPUnit\Framework\TestCase;

final class QuarantinePolicyTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        foreach (['STALE_DAYS', 'MAX_QUARANTINE_DAYS', 'MAX_QUARANTINE_FAIL'] as $name) {
            $this->env[$name] = getenv("SKIPPER_{$name}");
            putenv("SKIPPER_{$name}");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? "SKIPPER_{$name}" : "SKIPPER_{$name}={$value}");
        }
    }

    /** The instant a test disabled through today + $days runs again. */
    private static function enabledAt(int $days): string
    {
        return gmdate(\DateTimeInterface::ATOM, (intdiv(time(), 86400) + $days + 1) * 86400);
    }

    public function testReportListsExpiredTodayAndStale(): void
    {
        $resolver = SkipperResolver::fromArray([
            'a' => self::enabledAt(2),
            'today' => self::enabledAt(-1),
            'recent' => self::enabledAt(-31),
            'old' => self::enabledAt(-32),
        ]);
        self::assertSame([], (new QuarantineReportGenerator($resolver))->generate()['stale']);

        putenv('SKIPPER_STALE_DAYS=30');
        $report = (new QuarantineReportGenerator($resolver))->generate();

        self::assertNull($report['source']);
        self::assertSame([['testId' => 'a', 'disabledUntil' => gmdate('Y-m-d', time() + 2 * 86400)]], $report['tests']);
        self::assertSame(['today'], $report['expiredToday']);
        self::assertSame(['old'], $report['stale']);
    }

    public function testMaxQuarantineWarnsOrFails(): void
    {
        $entries = ['ok' => self::enabledAt(10), 'long' => self::enabledAt(11), 'none' => null];
        putenv('SKIPPER_MAX_QUARANTINE_FAIL=true');
        QuarantinePolicy::checkMaxQuarantine($entries); // no limit set

        putenv('SKIPPER_MAX_QUARANTINE_DAYS=10');
        $this->expectExceptionMessageMatches('/1 test\(s\).*: long$/');
        QuarantinePolicy::checkMaxQuarantine($entries);
    }

    public function testOptionalColumns(): void
    {
        $header = ['testId', 'owner', 'why'];
        $entries = SheetsClient::parseEntries(
            'sheet',
            [$header, ['a', ' ann ', 'flaky'], ['b']],
            $header,
            0,
            'disabledUntil',
            ['owner' => 'owner', 'issue' => 'issue', 'reason' => 'why'],
        );

        self::assertSame(['ann', null, 'flaky'], [$entries[0]->owner, $entries[0]->issue, $entries[0]->reason]);
        self::assertNull($entries[1]->owner);
    }
}
