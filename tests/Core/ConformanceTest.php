<?php

declare(strict_types=1);

namespace GetSkipper\Tests\Core;

use GetSkipper\Core\Client\SheetsClient;
use GetSkipper\Core\Config\SkipperConfig;
use GetSkipper\Core\Credentials\Base64Credentials;
use GetSkipper\Core\Resolver\SkipperResolver;
use GetSkipper\Core\TestId\TestIdHelper;
use GetSkipper\Core\Writer\SheetsWriter;
use Google\Service\Sheets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs conformance/cases.json, shared by every Skipper port (master copy: get-skipper/skipper). */
final class ConformanceTest extends TestCase
{
    /** @var array<string, string[][]> tab name => rows, header included */
    private array $tabs = [];
    private bool $apiDown = false;
    /** @var int[] */
    private array $deleted = [];
    /** @var string[] */
    private array $appended = [];
    private string $cwd;
    private string $dir;
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        foreach (['SKIPPER_CACHE_TTL', 'SKIPPER_FAIL_OPEN', 'SKIPPER_SYNC_ALLOW_DELETE'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
        $this->cwd = (string) getcwd();
        $this->dir = sys_get_temp_dir() . '/skipper-conformance-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        chdir($this->dir);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        @unlink($this->dir . '/.skipper-cache.json');
        rmdir($this->dir);
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    private static function cases(string $section): iterable
    {
        $json = (string) file_get_contents(__DIR__ . '/../../conformance/cases.json');
        foreach (json_decode($json, true, 512, \JSON_THROW_ON_ERROR)[$section] as $i => $case) {
            yield "{$section} {$i} " . ($case['name'] ?? $case['cell'] ?? $case['input']) => [$case];
        }
    }

    public static function normalizeCases(): iterable
    {
        return self::cases('normalize');
    }

    public static function dateCases(): iterable
    {
        return self::cases('dates');
    }

    public static function mergeCases(): iterable
    {
        return self::cases('merge');
    }

    public static function fallbackCases(): iterable
    {
        return self::cases('fallback');
    }

    public static function syncCases(): iterable
    {
        return self::cases('sync');
    }

    #[DataProvider('normalizeCases')]
    public function testNormalize(array $case): void
    {
        self::assertSame($case['expected'], TestIdHelper::normalize($case['input']));
    }

    #[DataProvider('dateCases')]
    public function testDates(array $case): void
    {
        $this->tabs = ['primary' => self::rows([['a > t', $case['cell']]])];

        $entry = $this->client($this->config())->fetchAll()->entries[0];

        self::assertSame($case['expected'], self::iso($entry->disabledUntil));
    }

    #[DataProvider('mergeCases')]
    public function testMerge(array $case): void
    {
        $this->tabs = ['primary' => self::rows($case['primary'])];
        $references = [];
        foreach ($case['references'] as $i => $rows) {
            $this->tabs["ref{$i}"] = self::rows($rows);
            $references[] = "ref{$i}";
        }

        $got = [];
        foreach ($this->client($this->config(references: $references))->fetchAll()->entries as $entry) {
            $got[TestIdHelper::normalize($entry->testId)] = self::iso($entry->disabledUntil);
        }

        self::assertEquals($case['expected'], $got);
    }

    #[DataProvider('fallbackCases')]
    public function testFallback(array $case): void
    {
        $this->tabs = ['primary' => self::rows([['a > t', '2999-01-01']])];
        $this->tabs['other'] = $this->tabs['primary'];
        putenv('SKIPPER_CACHE_TTL=300');
        putenv('SKIPPER_FAIL_OPEN=' . ($case['failOpen'] ? 'true' : 'false'));
        if ($case['cache'] !== 'none') {
            $seed = $this->config($case['cache'] === 'other-config' ? 'other' : 'primary');
            (new SkipperResolver($seed, $this->client($seed)))->initialize();
            if ($case['cache'] === 'expired') {
                $data = json_decode((string) file_get_contents('.skipper-cache.json'), true);
                file_put_contents('.skipper-cache.json', json_encode(['ts' => 0] + $data));
            }
        }

        $this->apiDown = $case['fetch'] === 'error';
        $resolver = new SkipperResolver($this->config(), $this->client($this->config()));
        if ($case['source'] === 'error') {
            $this->expectExceptionMessage('API down');
        }

        self::assertSame($case['source'], $resolver->initialize());
        self::assertSame($case['enabled'], $resolver->isTestEnabled('a > t'));
    }

    #[DataProvider('syncCases')]
    public function testSync(array $case): void
    {
        $blank = static fn (string $id): array => [$id, ''];
        $this->tabs = [
            'primary' => self::rows(array_map($blank, $case['primary'])),
            'reference' => self::rows(array_map($blank, $case['reference'])),
        ];
        putenv('SKIPPER_SYNC_ALLOW_DELETE=' . ($case['allowDelete'] ? 'true' : 'false'));
        $config = $this->config(references: ['reference']);

        (new SheetsWriter($config, $this->client($config)))->sync($case['discovered']);

        self::assertSame($case['deletedRows'], $this->deleted);
        self::assertSame($case['appended'], $this->appended);
    }

    /** @param string[] $references */
    private function config(string $sheetName = 'primary', array $references = []): SkipperConfig
    {
        return new SkipperConfig(
            spreadsheetId: 'sheet-id',
            credentials: new Base64Credentials(''),
            sheetName: $sheetName,
            referenceSheets: $references,
        );
    }

    /** The real client over a fake Google service. */
    private function client(SkipperConfig $config): SheetsClient
    {
        $spreadsheets = $this->createStub(Sheets\Resource\Spreadsheets::class);
        $spreadsheets->method('get')->willReturnCallback(function (): Sheets\Spreadsheet {
            if ($this->apiDown) {
                throw new \RuntimeException('API down');
            }
            $sheets = [];
            foreach (array_keys($this->tabs) as $id => $title) {
                $sheets[] = ['properties' => ['title' => $title, 'sheetId' => $id]];
            }

            return new Sheets\Spreadsheet(['sheets' => $sheets]);
        });
        $spreadsheets->method('batchUpdate')->willReturnCallback(function (string $id, Sheets\BatchUpdateSpreadsheetRequest $body) {
            foreach ($body->getRequests() as $request) {
                $this->deleted[] = (int) $request->getDeleteDimension()->getRange()->getStartIndex();
            }

            return new Sheets\BatchUpdateSpreadsheetResponse();
        });
        $values = $this->createStub(Sheets\Resource\SpreadsheetsValues::class);
        $values->method('get')->willReturnCallback(
            fn (string $id, string $range): Sheets\ValueRange => new Sheets\ValueRange(['values' => $this->tabs[$range]]),
        );
        $values->method('append')->willReturnCallback(function (string $id, string $range, Sheets\ValueRange $body) {
            foreach ($body->getValues() as $row) {
                $this->appended[] = $row[0];
            }

            return new Sheets\AppendValuesResponse();
        });
        $service = new Sheets();
        $service->spreadsheets = $spreadsheets;
        $service->spreadsheets_values = $values;

        return new class ($config, $service) extends SheetsClient {
            public function __construct(SkipperConfig $config, private readonly Sheets $service)
            {
                parent::__construct($config);
            }

            protected function buildSheetsService(): Sheets
            {
                return $this->service;
            }
        };
    }

    /**
     * @param string[][] $data
     * @return string[][]
     */
    private static function rows(array $data): array
    {
        return [['testId', 'disabledUntil'], ...$data];
    }

    private static function iso(?\DateTimeImmutable $value): ?string
    {
        return $value?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
