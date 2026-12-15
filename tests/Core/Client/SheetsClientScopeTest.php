<?php

declare(strict_types=1);

namespace GetSkipper\Tests\Core\Client;

use GetSkipper\Core\Client\SheetsClient;
use GetSkipper\Core\Config\SkipperConfig;
use GetSkipper\Core\Credentials\Base64Credentials;
use GetSkipper\Core\Writer\SheetsWriter;
use Google\Service\Sheets as SheetsService;
use PHPUnit\Framework\TestCase;

final class SheetsClientScopeTest extends TestCase
{
    private string|false $savedMode;

    protected function setUp(): void
    {
        $this->savedMode = getenv('SKIPPER_MODE');
        putenv('SKIPPER_MODE');
    }

    protected function tearDown(): void
    {
        putenv($this->savedMode === false ? 'SKIPPER_MODE' : 'SKIPPER_MODE=' . $this->savedMode);
    }

    private function config(): SkipperConfig
    {
        return new SkipperConfig('spreadsheet-id', new Base64Credentials(''));
    }

    public function testReadOnlyByDefault(): void
    {
        self::assertSame(SheetsService::SPREADSHEETS_READONLY, (new SheetsClient($this->config()))->scope());
    }

    public function testFullScopeInSyncMode(): void
    {
        putenv('SKIPPER_MODE=sync');
        self::assertSame(SheetsService::SPREADSHEETS, (new SheetsClient($this->config()))->scope());
    }

    public function testWriterAlwaysUsesFullScope(): void
    {
        $prop = new \ReflectionProperty(SheetsWriter::class, 'client');
        $client = $prop->getValue(new SheetsWriter($this->config()));
        self::assertSame(SheetsService::SPREADSHEETS, $client->scope());
    }
}
