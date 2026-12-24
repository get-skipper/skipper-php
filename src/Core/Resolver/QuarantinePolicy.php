<?php

declare(strict_types=1);

namespace GetSkipper\Core\Resolver;

use GetSkipper\Core\Logger;

/** SKIPPER_STALE_DAYS and SKIPPER_MAX_QUARANTINE_DAYS. */
final class QuarantinePolicy
{
    /** A positive whole number from the environment, or null when unset or invalid. */
    public static function daysFromEnv(string $name): ?int
    {
        $raw = (string) getenv($name);
        if ($raw === '') {
            return null;
        }
        if (\ctype_digit($raw) && (int) $raw > 0) {
            return (int) $raw;
        }
        Logger::alert("[skipper] {$name} must be a positive whole number; ignoring \"{$raw}\".");

        return null;
    }

    /**
     * Warns about dates further ahead than SKIPPER_MAX_QUARANTINE_DAYS, or throws when
     * SKIPPER_MAX_QUARANTINE_FAIL is "true".
     *
     * @param array<string, string|null> $entries testId => instant the test is enabled again
     */
    public static function checkMaxQuarantine(array $entries, ?\DateTimeImmutable $now = null): void
    {
        $limit = self::daysFromEnv('SKIPPER_MAX_QUARANTINE_DAYS');
        if ($limit === null) {
            return;
        }

        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $today = intdiv($now->getTimestamp(), 86400);
        // The stored instant is midnight after the last disabled day.
        $tooLong = array_keys(array_filter(
            $entries,
            static fn (?string $iso): bool => $iso !== null
                && intdiv((new \DateTimeImmutable($iso))->getTimestamp(), 86400) - 1 - $today > $limit,
        ));
        if ($tooLong === []) {
            return;
        }

        $message = sprintf(
            '[skipper] %d test(s) disabled for more than %d days (SKIPPER_MAX_QUARANTINE_DAYS): %s',
            \count($tooLong),
            $limit,
            implode(', ', $tooLong),
        );
        if (getenv('SKIPPER_MAX_QUARANTINE_FAIL') === 'true') {
            throw new \RuntimeException($message);
        }
        Logger::alert($message);
    }
}
