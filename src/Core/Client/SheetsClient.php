<?php

declare(strict_types=1);

namespace GetSkipper\Core\Client;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\HandlerStack;
use GetSkipper\Core\Config\SkipperConfig;
use GetSkipper\Core\Logger;
use GetSkipper\Core\Model\TestEntry;
use GetSkipper\Core\SkipperMode;
use GetSkipper\Core\Resolver\DisabledUntilParser;
use GetSkipper\Core\TestId\TestIdHelper;
use Google\Client as GoogleClient;
use Google\Service\Sheets as SheetsService;

class SheetsClient
{
    public function __construct(
        private readonly SkipperConfig $config,
        // null = follow SKIPPER_MODE: the write scope is requested only in sync mode.
        private readonly ?bool $writable = null,
    ) {
    }

    public function scope(): string
    {
        $writable = $this->writable ?? (SkipperMode::fromEnv() === SkipperMode::Sync);

        return $writable ? SheetsService::SPREADSHEETS : SheetsService::SPREADSHEETS_READONLY;
    }

    protected function buildSheetsService(): SheetsService
    {
        $client = new GoogleClient();
        $stack = HandlerStack::create();
        $stack->push(RetryMiddleware::create());
        // Same options as the library's default client, plus the retry handler.
        $client->setHttpClient(new HttpClient([
            'base_uri' => $client->getConfig('base_path'),
            'http_errors' => false,
            'handler' => $stack,
        ]));

        // A pre-issued token (e.g. GitHub OIDC + Workload Identity Federation) replaces the
        // service-account key; it carries its own scope.
        $token = (string) getenv('SKIPPER_ACCESS_TOKEN');
        if ($token !== '') {
            $client->setAccessToken(['access_token' => $token, 'expires_in' => 3600, 'created' => time()]);

            return new SheetsService($client);
        }

        $client->setScopes([$this->scope()]);
        $client->setAuthConfig($this->config->credentials->resolve());

        return new SheetsService($client);
    }

    /**
     * Fetches the primary sheet and all reference sheets in a single API session.
     *
     * Returns:
     * - `primary`: the primary sheet's full result (for writer use)
     * - `entries`: merged test entries from all sheets (for resolver use)
     * - `service`: the authenticated Sheets service (reuse for write operations)
     *
     * Deduplication: when the same testId appears in multiple sheets, the most
     * restrictive (latest) disabledUntil wins.
     */
    public function fetchAll(): FetchAllResult
    {
        $service = $this->buildSheetsService();
        $spreadsheetId = $this->config->spreadsheetId;

        // Get spreadsheet metadata to resolve sheet names → IDs
        $spreadsheet = $service->spreadsheets->get($spreadsheetId);
        $allSheetMeta = $spreadsheet->getSheets();

        /** @var array<string, int> $sheetIdByName */
        $sheetIdByName = [];
        foreach ($allSheetMeta as $sheet) {
            $props = $sheet->getProperties();
            $sheetIdByName[$props->getTitle()] = (int) $props->getSheetId();
        }

        $primaryName = $this->config->sheetName
            ?? ($allSheetMeta[0]?->getProperties()?->getTitle() ?? 'Sheet1');

        if (!isset($sheetIdByName[$primaryName])) {
            throw new \RuntimeException(
                "[skipper] Sheet \"{$primaryName}\" not found in spreadsheet."
            );
        }

        $primary = $this->fetchSheet($service, $primaryName, $sheetIdByName[$primaryName]);

        $referenceEntries = [];
        foreach ($this->config->referenceSheets as $refName) {
            if (!isset($sheetIdByName[$refName])) {
                Logger::warn("[skipper] Reference sheet \"{$refName}\" not found — skipping.");
                continue;
            }
            $result = $this->fetchSheet($service, $refName, $sheetIdByName[$refName]);
            array_push($referenceEntries, ...$result->entries);
        }

        // Merge: most restrictive (latest) disabledUntil wins
        /** @var array<string, TestEntry> $merged */
        $merged = [];
        foreach ([...$primary->entries, ...$referenceEntries] as $entry) {
            $key = TestIdHelper::normalize($entry->testId);
            $existing = $merged[$key] ?? null;

            if ($existing === null) {
                $merged[$key] = $entry;
            } elseif ($entry->disabledUntil !== null) {
                if ($existing->disabledUntil === null || $entry->disabledUntil > $existing->disabledUntil) {
                    $merged[$key] = $entry;
                }
            }
        }

        return new FetchAllResult($primary, array_values($merged), $service);
    }

    /**
     * Turns the data rows (header in row 0) into entries. A row with a malformed disabledUntil
     * is kept as enabled and reported with an always-printed warning, so one bad cell cannot
     * disable the whole skip list.
     *
     * @param string[][] $rawRows
     * @param string[]   $header
     * @param array{owner?: string, issue?: string, reason?: string} $columns names of the optional columns
     * @return TestEntry[]
     */
    public static function parseEntries(string $sheetName, array $rawRows, array $header, int $testIdIdx, string $disabledUntilCol = 'disabledUntil', array $columns = ['owner' => 'owner', 'issue' => 'issue', 'reason' => 'reason']): array
    {
        $disabledUntilIdx = array_search($disabledUntilCol, $header, true);
        $notesIdx = array_search('notes', $header, true);

        $entries = [];
        for ($i = 1, $count = count($rawRows); $i < $count; $i++) {
            $row = $rawRows[$i];
            $testId = trim((string) ($row[$testIdIdx] ?? ''));
            if ($testId === '') {
                continue;
            }

            $rawDate = ($disabledUntilIdx !== false && isset($row[$disabledUntilIdx]) && $row[$disabledUntilIdx] !== '')
                ? (string) $row[$disabledUntilIdx]
                : null;
            try {
                $disabledUntil = DisabledUntilParser::parse($rawDate, $i + 1);
            } catch (\InvalidArgumentException $e) {
                Logger::alert($e->getMessage() . " (sheet \"{$sheetName}\"): the test \"{$testId}\" is not quarantined.");
                $disabledUntil = null;
            }

            $notes = ($notesIdx !== false && isset($row[$notesIdx])) ? (string) $row[$notesIdx] : null;
            $extra = [];
            foreach ($columns as $field => $name) {
                $idx = array_search($name, $header, true);
                $value = $idx === false ? '' : trim((string) ($row[$idx] ?? ''));
                $extra[$field] = $value === '' ? null : $value;
            }
            $entries[] = new TestEntry($testId, $disabledUntil, $notes, ...$extra);
        }

        return $entries;
    }

    private function fetchSheet(SheetsService $service, string $sheetName, int $sheetId): SheetFetchResult
    {
        $spreadsheetId = $this->config->spreadsheetId;
        $testIdCol = $this->config->testIdColumn;
        $disabledUntilCol = $this->config->disabledUntilColumn;

        $response = $service->spreadsheets_values->get($spreadsheetId, $sheetName);
        /** @var string[][] $rawRows */
        $rawRows = $response->getValues() ?? [];

        if (empty($rawRows)) {
            return new SheetFetchResult($sheetName, $sheetId, [], [], []);
        }

        $header = array_map(fn ($h) => trim((string) $h), $rawRows[0]);
        $testIdIdx = array_search($testIdCol, $header, true);

        if ($testIdIdx === false) {
            throw new \RuntimeException(
                "[skipper] Column \"{$testIdCol}\" not found in sheet \"{$sheetName}\". "
                . 'Found: ' . implode(', ', $header)
            );
        }

        $entries = self::parseEntries($sheetName, $rawRows, $header, $testIdIdx, $disabledUntilCol, [
            'owner' => $this->config->ownerColumn,
            'issue' => $this->config->issueColumn,
            'reason' => $this->config->reasonColumn,
        ]);

        return new SheetFetchResult($sheetName, $sheetId, $rawRows, $header, $entries);
    }
}
