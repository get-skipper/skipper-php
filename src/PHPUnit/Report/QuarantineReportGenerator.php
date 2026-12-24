<?php

declare(strict_types=1);

namespace GetSkipper\PHPUnit\Report;

use GetSkipper\Core\Resolver\QuarantinePolicy;
use GetSkipper\Core\Resolver\SkipperResolver;

/**
 * Generates a quarantine debt report from the resolver's cache.
 */
final class QuarantineReportGenerator
{
    public function __construct(
        private readonly SkipperResolver $resolver,
        private readonly \DateTimeImmutable $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function generate(): array
    {
        $cache = $this->resolver->toArray();
        $suppressed = [];
        $expiringThisWeek = [];
        $quarantineDays = 0;
        $tests = [];
        $expiredToday = [];
        $stale = [];
        $staleDays = QuarantinePolicy::daysFromEnv('SKIPPER_STALE_DAYS');
        $today = intdiv($this->now->getTimestamp(), 86400);

        $weekFromNow = $this->now->modify('+7 days');

        foreach ($cache as $testId => $disabledUntil) {
            if ($disabledUntil === null) {
                continue;
            }

            $until = new \DateTimeImmutable($disabledUntil, new \DateTimeZone('UTC'));

            // Test is suppressed if disabledUntil is in the future
            if ($this->now >= $until) {
                // Days since the test was enabled again, 0 on the first day.
                $age = $today - intdiv($until->getTimestamp(), 86400);
                if ($age === 0) {
                    $expiredToday[] = $testId;
                }
                if ($staleDays !== null && $age > $staleDays) {
                    $stale[] = $testId;
                }
                continue;
            }

            $suppressed[] = $testId;
            $tests[] = [
                'testId' => $testId,
                'disabledUntil' => $until->modify('-1 day')->format('Y-m-d'),
                ...$this->resolver->getDetails((string) $testId),
            ];

            if ($until <= $weekFromNow) {
                $expiringThisWeek[] = [
                    'testId' => $testId,
                    'expiresAt' => $disabledUntil,
                ];
            }

            // Calculate days until the test is re-enabled
            $diff = $until->diff($this->now);
            $quarantineDays += (int) $diff->days;
        }

        return [
            'timestamp' => $this->now->format(\DateTimeInterface::ATOM),
            'summary' => [
                'suppressedCount' => count($suppressed),
                'expiringThisWeekCount' => count($expiringThisWeek),
                'reenabledCount' => 0,
                'quarantineDaysDebt' => $quarantineDays,
            ],
            'expiringThisWeek' => $expiringThisWeek,
            'source' => $this->resolver->getSource(),
            'tests' => $tests,
            'expiredToday' => $expiredToday,
            'stale' => $stale,
        ];
    }
}
