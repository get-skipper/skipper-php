<?php

declare(strict_types=1);

namespace GetSkipper\Core\Resolver;

use GetSkipper\Core\Client\SheetsClient;
use GetSkipper\Core\Config\SkipperConfig;
use GetSkipper\Core\Credentials\Base64Credentials;
use GetSkipper\Core\SkipperMode;
use GetSkipper\Core\TestId\TestIdHelper;

/**
 * SkipperResolver is the primary interface used by framework integrations.
 *
 * Lifecycle:
 * 1. Call initialize() once before tests run (in globalSetup / before hook).
 * 2. Call isTestEnabled($testId) per test to decide whether to skip.
 * 3. Call toArray() to serialize the cache for cross-process sharing.
 * 4. In worker processes, use SkipperResolver::fromArray() to rehydrate.
 */
final class SkipperResolver
{
    /**
     * Normalized testId => disabledUntil ISO-8601 string, or null (= no date = enabled).
     *
     * @var array<string, string|null>
     */
    private array $cache = [];
    public const SOURCE_API = 'api';
    public const SOURCE_CACHE = 'cache';
    public const SOURCE_FAIL_OPEN = 'fail-open';

    private bool $initialized = false;
    private ?string $source = null;
    /** @var array<string, array<string, string>> normalized testId => optional columns */
    private array $details = [];
    private readonly SheetsClient $client;

    public function __construct(
        private readonly SkipperConfig $config,
        ?SheetsClient $client = null,
    ) {
        $this->client = $client ?? new SheetsClient($config);
    }

    /**
     * Fetches the spreadsheet and populates the in-memory cache.
     * Must be called once before isTestEnabled().
     *
     * On API failure:
     * - Uses the on-disk fallback cache if within SKIPPER_CACHE_TTL seconds (default: 300).
     * - If no valid cache exists and SKIPPER_FAIL_OPEN is not "false", runs all tests
     *   instead of crashing (fail-open is the default).
     * - If SKIPPER_FAIL_OPEN=false, the exception is rethrown.
     *
     * @return self::SOURCE_* where the entries came from; only SOURCE_API means the sheet was fetched
     */
    public function initialize(): string
    {
        $cacheFile = '.skipper-cache.json';
        $ttl = (int)(getenv('SKIPPER_CACHE_TTL') ?: 300);
        $failOpen = getenv('SKIPPER_FAIL_OPEN') !== 'false';

        try {
            $result = $this->client->fetchAll();
            $this->cache = [];
            $this->details = [];
            $this->source = self::SOURCE_API;

            foreach ($result->entries as $entry) {
                $key = TestIdHelper::normalize($entry->testId);
                $this->cache[$key] = $entry->disabledUntil?->format(\DateTimeInterface::ATOM);
                $extra = array_filter(['owner' => $entry->owner, 'issue' => $entry->issue, 'reason' => $entry->reason]);
                if ($extra !== []) {
                    $this->details[$key] = $extra;
                }
            }

            file_put_contents($cacheFile, json_encode(['key' => $this->cacheKey(), 'ts' => time(), 'rows' => $this->cache, 'details' => $this->details], \JSON_THROW_ON_ERROR));
            $this->initialized = true;
        } catch (\Exception $e) {
            $cached = $this->tryReadCache($cacheFile, $ttl);
            if ($cached !== null) {
                self::warn('API failed, using cache (' . $cached['ageSeconds'] . 's old): ' . $e->getMessage());
                $this->cache = $cached['rows'];
                $this->details = $cached['details'];
                $this->initialized = true;
                $this->source = self::SOURCE_CACHE;
            } elseif ($failOpen) {
                self::warn('API failed, no cache — running all tests (fail-open): ' . $e->getMessage());
                $this->cache = [];
                $this->details = [];
                $this->initialized = true;
                $this->source = self::SOURCE_FAIL_OPEN;
            } else {
                throw $e;
            }
        }

        // Outside the try: a policy failure must not turn into a cache or fail-open fallback.
        QuarantinePolicy::checkMaxQuarantine($this->cache);

        return $this->source;
    }

    /** Where the skip list came from (self::SOURCE_*), or null in a rehydrated resolver. */
    public function getSource(): ?string
    {
        return $this->source;
    }

    /** @return array<string, string> the optional columns of a test */
    public function getDetails(string $testId): array
    {
        return $this->details[TestIdHelper::normalize($testId)] ?? [];
    }

    /** Identifies the data source (spreadsheet, sheet, reference sheets) of a cache file. */
    private function cacheKey(): string
    {
        return json_encode(
            [$this->config->spreadsheetId, $this->config->sheetName, $this->config->referenceSheets],
            \JSON_THROW_ON_ERROR
        );
    }

    /** Always printed (not only with SKIPPER_DEBUG) and to stderr, not error_log: it changes which tests run. */
    private static function warn(string $message): void
    {
        file_put_contents('php://stderr', '[skipper] ' . $message . \PHP_EOL);
    }

    /**
     * Reads the on-disk fallback cache and returns rows + age if within TTL.
     *
     * @return array{rows: array<string, string|null>, details: array<string, array<string, string>>, ageSeconds: int}|null
     */
    private function tryReadCache(string $cacheFile, int $ttl): ?array
    {
        if (!file_exists($cacheFile)) {
            return null;
        }

        $raw = file_get_contents($cacheFile);
        if ($raw === false) {
            return null;
        }

        try {
            $data = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!isset($data['ts'], $data['rows']) || !is_int($data['ts']) || !is_array($data['rows'])) {
            return null;
        }

        // A cache written for another spreadsheet/sheet configuration, or by a version
        // without a key, must not be used.
        if (($data['key'] ?? null) !== $this->cacheKey()) {
            return null;
        }

        $ageSeconds = time() - $data['ts'];
        if ($ageSeconds > $ttl) {
            return null;
        }

        return ['rows' => $data['rows'], 'details' => $data['details'] ?? [], 'ageSeconds' => $ageSeconds];
    }

    /**
     * Returns true if the test should run.
     *
     * Logic:
     * - Not in spreadsheet → true (opt-out model: unknown tests run by default)
     * - disabledUntil is null or in the past → true
     * - disabledUntil is in the future → false
     */
    public function isTestEnabled(string $testId): bool
    {
        if (!$this->initialized) {
            throw new \LogicException(
                '[skipper] SkipperResolver::initialize() must be called before isTestEnabled(). '
                . 'Did you forget to configure the extension?'
            );
        }

        $normalized = TestIdHelper::normalize($testId);

        if (!array_key_exists($normalized, $this->cache)) {
            return true;
        }

        $iso = $this->cache[$normalized];
        if ($iso === null) {
            return true;
        }

        $until = new \DateTimeImmutable($iso);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now >= $until;
    }

    /**
     * Returns the ISO-8601 disabledUntil string for a test (for use in skip messages).
     */
    public function getDisabledUntil(string $testId): ?string
    {
        $normalized = TestIdHelper::normalize($testId);
        return $this->cache[$normalized] ?? null;
    }

    /**
     * Serializes the cache for cross-process sharing (e.g. main process → workers).
     * Dates are stored as ISO-8601 strings; null means no date (enabled).
     *
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return $this->cache;
    }

    /**
     * Rehydrates a resolver from a serialized cache.
     * Used in worker processes that cannot call initialize() again.
     *
     * @param array<string, string|null> $data
     */
    public static function fromArray(array $data): self
    {
        // Dummy config — the client is never invoked after fromArray()
        $dummy = new SkipperConfig('', new Base64Credentials(''));
        $resolver = new self($dummy);
        $resolver->cache = $data;
        $resolver->initialized = true;
        return $resolver;
    }

    public function getMode(): SkipperMode
    {
        return SkipperMode::fromEnv();
    }
}
