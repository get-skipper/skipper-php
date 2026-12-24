# skipper-php

[![Tests](https://github.com/get-skipper/skipper-php/actions/workflows/tests.yml/badge.svg)](https://github.com/get-skipper/skipper-php/actions/workflows/tests.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/get-skipper/skipper-php.svg)](https://packagist.org/packages/get-skipper/skipper-php)
[![PHP](https://img.shields.io/packagist/php-v/get-skipper/skipper-php.svg)](https://packagist.org/packages/get-skipper/skipper-php)
[![License](https://img.shields.io/packagist/l/get-skipper/skipper-php.svg)](LICENSE)

Test-gating for PHP via Google Spreadsheet. Enable or disable tests without changing code — just update a date in a Google Sheet.

A PHP port of [get-skipper/skipper](https://github.com/get-skipper/skipper), supporting PHPUnit, Pest, Behat, Codeception, PHPSpec, and Kahlan.

---

## How it works

A Google Spreadsheet stores test IDs with optional `disabledUntil` dates:

| testId | disabledUntil | notes |
|--------|---------------|-------|
| `tests/Feature/AuthTest.php > AuthTest > testItCanLogin` | | |
| `tests/Feature/PaymentTest.php > PaymentTest > testCheckout` | `2099-12-31` | Flaky on CI |
| `features/auth.feature > Auth > User can log in` | `2026-06-01` | Under investigation |

- **Empty `disabledUntil`** → test runs normally
- **Past date** → test runs normally
- **Future date** → test is skipped automatically

Tests not listed in the spreadsheet **always run** (opt-out model).

---

## Installation

```bash
composer require get-skipper/skipper-php
```

Install your test framework if not already present:

```bash
# PHPUnit / Pest
composer require --dev phpunit/phpunit

# Behat
composer require --dev behat/behat

# Codeception
composer require --dev codeception/codeception

# PHPSpec
composer require --dev phpspec/phpspec

# Kahlan
composer require --dev kahlan/kahlan
```

---

## Google Sheets setup

1. Create a Google Spreadsheet with the following columns in row 1:
   - `testId`
   - `disabledUntil`
   - `notes` (optional)

2. Create a Google Cloud service account and download the JSON key file.

3. Share the spreadsheet with the service account's email address (`client_email` in the JSON).

4. Note the spreadsheet ID from the URL:
   `https://docs.google.com/spreadsheets/d/YOUR_SPREADSHEET_ID/edit`

---

## Credentials

Three formats are accepted for all integrations:

| Format | Parameter | Use case |
|--------|-----------|----------|
| File path | `credentialsFile: './service-account.json'` | Local development |
| Base64 string | `credentialsBase64: 'eyJ0eX...'` | CI/CD inline secret |
| Environment variable | `credentialsEnvVar: 'GOOGLE_CREDS_B64'` | CI/CD env var (base64) |

To encode your credentials file for CI:
```bash
base64 -i service-account.json
```

### Keyless CI (Workload Identity Federation)

A service-account key is a long-lived credential. In GitHub Actions you can avoid storing one: set up
[Workload Identity Federation](https://github.com/google-github-actions/auth#preferred-direct-workload-identity-federation),
let the service account be impersonated, and pass a short-lived token in `SKIPPER_ACCESS_TOKEN`.
When it is set it replaces the key; `credentialsEnvVar` may then point at an unset variable.

```yaml
permissions:
  contents: read
  id-token: write
steps:
  - id: auth
    uses: google-github-actions/auth@v2
    with:
      workload_identity_provider: projects/<number>/locations/global/workloadIdentityPools/<pool>/providers/<provider>
      service_account: <name>@<project>.iam.gserviceaccount.com
      token_format: access_token
      # .../auth/spreadsheets.readonly is enough for read-only runs
      access_token_scopes: https://www.googleapis.com/auth/spreadsheets
  - run: composer test
    env:
      SKIPPER_ACCESS_TOKEN: ${{ steps.auth.outputs.access_token }}
```

---

## Framework integrations

### PHPUnit (10 / 11 / 12)

Add to `phpunit.xml`:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php">

  <testsuites>
    <testsuite name="Tests">
      <directory>tests</directory>
    </testsuite>
  </testsuites>

  <extensions>
    <bootstrap class="GetSkipper\PHPUnit\SkipperExtension">
      <parameter name="spreadsheetId" value="YOUR_SPREADSHEET_ID"/>

      <!-- Choose one credentials option: -->
      <parameter name="credentialsFile" value="./service-account.json"/>
      <!-- <parameter name="credentialsBase64" value="eyJ0eXBlIjoic2VydmljZV9hY2NvdW50Ii4uLn0="/> -->
      <!-- <parameter name="credentialsEnvVar" value="GOOGLE_CREDS_B64"/> -->

      <parameter name="sheetName" value="MySheet"/>  <!-- optional -->
    </bootstrap>
  </extensions>

</phpunit>
```

**Test ID format:**
```
tests/Unit/AuthTest.php > AuthTest > testItCanLogin
tests/Unit/AuthTest.php > AuthTest > testWithDataProvider with data set "valid"
```

---

### Pest (v2 / v3)

Pest runs on top of PHPUnit — use the same `phpunit.xml` configuration above. The extension auto-detects Pest-generated classes (`P\` namespace prefix) and applies the correct ID format automatically.

**Test ID format:**
```
tests/Feature/auth.php > can login
tests/Feature/auth.php > Auth > can login      ← with describe() block
```

Tests with a dataset get the same ` with data set ...` suffix PHPUnit uses in its test names.

There is no Pest-native (`tests/Pest.php`) setup: register the PHPUnit extension in `phpunit.xml`.

---

### Behat (3.x)

Add to `behat.yml`:

```yaml
default:
  extensions:
    GetSkipper\Behat\SkipperExtension:
      spreadsheetId: 'YOUR_SPREADSHEET_ID'

      # Choose one credentials option:
      credentialsFile: './service-account.json'
      # credentialsBase64: 'eyJ0eXBlIjoic2VydmljZV9hY2NvdW50Ii4uLn0='
      # credentialsEnvVar: 'GOOGLE_CREDS_B64'

      sheetName: 'MySheet'  # optional

  suites:
    default:
      contexts:
        - GetSkipper\Behat\SkipperContext
        # Add your other contexts here
        - App\Context\FeatureContext
```

Disabled scenarios are marked as **Pending** (yellow).

**Test ID format:**
```
features/auth/login.feature > User authentication > User can log in
```

---

### Codeception (5.x)

Add to `codeception.yml`:

```yaml
extensions:
  enabled:
    - GetSkipper\Codeception\SkipperExtension

  config:
    GetSkipper\Codeception\SkipperExtension:
      spreadsheetId: 'YOUR_SPREADSHEET_ID'

      # Choose one credentials option:
      credentialsFile: './service-account.json'
      # credentialsBase64: 'eyJ0eXBlIjoic2VydmljZV9hY2NvdW50Ii4uLn0='
      # credentialsEnvVar: 'GOOGLE_CREDS_B64'

      sheetName: 'MySheet'  # optional
```

**Test ID format:**
```
tests/Acceptance/AuthCest.php > AuthCest > tryToLogin
tests/Unit/AuthTest.php > AuthTest > testItCanLogin
```

---

### PHPSpec (7 / 8)

Add to `phpspec.yml`:

```yaml
extensions:
  GetSkipper\PHPSpec\SkipperExtension:
    spreadsheetId: 'YOUR_SPREADSHEET_ID'

    # Choose one credentials option:
    credentialsFile: './service-account.json'
    # credentialsBase64: 'eyJ0eXBlIjoic2VydmljZV9hY2NvdW50Ii4uLn0='
    # credentialsEnvVar: 'GOOGLE_CREDS_B64'

    sheetName: 'MySheet'  # optional
```

Disabled specs are marked as **Skipped**.

**Test ID format:**
```
spec/Auth/LoginSpec.php > LoginSpec > it login with valid credentials
spec/Auth/LoginSpec.php > LoginSpec > it reject invalid passwords
```

---

### Kahlan (5.x / 6.x)

In `kahlan-config.php`:

```php
<?php
// kahlan-config.php

use GetSkipper\Core\Config\SkipperConfig;
use GetSkipper\Core\Credentials\Base64Credentials;
use GetSkipper\Core\Credentials\FileCredentials;
use GetSkipper\Kahlan\SkipperPlugin;

$config->beforeAll(function () {
    // Choose one credentials option:
    SkipperPlugin::setup(new SkipperConfig(
        spreadsheetId: 'YOUR_SPREADSHEET_ID',
        credentials: new FileCredentials('./service-account.json'),
        // credentials: new Base64Credentials('eyJ0eXBlIjoic2VydmljZV9hY2NvdW50Ii4uLn0='),
        // credentials: new Base64Credentials((string) getenv('GOOGLE_CREDS_B64')),
        sheetName: 'MySheet', // optional
    ));
});

// Check tests globally (all specs in all directories):
$config->scope()->beforeEach(function () {
    SkipperPlugin::checkTest($this);
});
```

**Test ID format:**
```
spec/Auth/LoginSpec.php > Auth > Login > can login with valid credentials
```

---

## Sync mode

In sync mode, the spreadsheet is automatically reconciled with your test suite:
- **New tests** are added as rows (with empty `disabledUntil`)
- **Removed tests** are deleted from the spreadsheet

Run sync from a single job: parallel jobs (matrix shards) can still race on the sheet, although Skipper re-reads it right before writing.

Enable with the `SKIPPER_MODE` environment variable:

```bash
# PHPUnit / Pest
SKIPPER_MODE=sync vendor/bin/phpunit

# Behat
SKIPPER_MODE=sync vendor/bin/behat

# Codeception
SKIPPER_MODE=sync vendor/bin/codecept run

# PHPSpec
SKIPPER_MODE=sync vendor/bin/phpspec run

# Kahlan
SKIPPER_MODE=sync vendor/bin/kahlan
```

> **Note:** Sync only writes to the primary sheet. Reference sheets are never modified.

### Sync via GitHub Actions

The bundled workflow (`.github/workflows/tests.yml`) includes a `sync` job that runs automatically after every push to `main`, once all tests have passed:

```yaml
sync:
  name: Sync spreadsheet
  needs: tests
  if: github.ref == 'refs/heads/main' && github.event_name == 'push'
  steps:
    - run: composer test
      env:
        SKIPPER_MODE: sync
        GOOGLE_CREDS_B64: ${{ secrets.GOOGLE_CREDS_B64 }}
```

This ensures the spreadsheet is always up to date with the current test suite on `main`. The sync job is skipped on pull requests and on branches other than `main`.

---

## Reference sheets

You can merge test entries from multiple sheets. When the same test ID appears in multiple sheets, the most restrictive (latest) `disabledUntil` wins.

Configure additional sheets with `referenceSheets`:

```xml
<!-- phpunit.xml -->
<parameter name="sheetName" value="Main"/>
<parameter name="referenceSheets" value='["SharedDisabled", "QA"]'/>
```

```yaml
# behat.yml / phpspec.yml / codeception.yml
sheetName: 'Main'
referenceSheets: ['SharedDisabled', 'QA']
```

---

## Quarantine report

The PHPUnit and Pest report (`skipper-report.json`) includes where the skip list came from
(`source`: `api`, `cache` or `fail-open`), the disabled tests (`tests`), those that run again from
today (`expiredToday`) and, when `SKIPPER_STALE_DAYS` is set, those expired longer than that
(`stale`).

Optional spreadsheet columns `owner`, `issue` and `reason` are listed per test; rename them with
`ownerColumn`, `issueColumn` and `reasonColumn` in `SkipperConfig`.

`SKIPPER_MAX_QUARANTINE_DAYS` warns when a date is further away than that many days; with
`SKIPPER_MAX_QUARANTINE_FAIL=true` loading the sheet fails instead. Both are off by default.

## Credential variables

Every Skipper port and [`doctor`](https://github.com/get-skipper/doctor) use the same names. Some integrations read them on their own; where configuration is written in code, pass these variables to it.

| Variable | Value |
|---|---|
| `SKIPPER_SPREADSHEET_ID` | Spreadsheet ID |
| `SKIPPER_CREDENTIALS_FILE` | Path to the service-account JSON file (local development) |
| `GOOGLE_CREDS_B64` | Base64-encoded service-account JSON (CI secrets) |
| `SKIPPER_ACCESS_TOKEN` | Pre-issued OAuth access token; replaces the service-account key |
| `SKIPPER_SHEET_NAME` | Sheet tab name |

## Environment variables

| Variable | Default | Description |
|----------|---------|-------------|
| `SKIPPER_MODE` | `read-only` | Set to `sync` to enable spreadsheet reconciliation |
| `SKIPPER_FAIL_OPEN` | `true` | On API failure with no valid cache, run all tests instead of crashing. Set to `false` to rethrow the exception |
| `SKIPPER_CACHE_TTL` | `300` | Seconds the on-disk fallback cache (`.skipper-cache.json`) remains valid after a successful fetch |
| `SKIPPER_SYNC_ALLOW_DELETE` | `false` | In sync mode, delete orphaned rows from the spreadsheet. When `false`, orphaned rows are only logged |
| `SKIPPER_CACHE_FILE` | _(auto)_ | Path to the resolver cache file (set by the main process for parallel workers) |
| `SKIPPER_DISCOVERED_DIR` | _(auto)_ | Directory for collecting discovered test IDs across workers |
| `SKIPPER_ACCESS_TOKEN` | _(unset)_ | Pre-issued OAuth access token (e.g. from Workload Identity Federation); replaces the service-account key |
| `SKIPPER_DEBUG` | _(unset)_ | Set to any non-empty value to enable verbose logging |

---

## Test ID format reference

| Framework | Format example |
|-----------|----------------|
| PHPUnit | `tests/Unit/AuthTest.php > AuthTest > testItCanLogin` |
| Pest | `tests/Feature/auth.php > Auth > can login` |
| Behat | `features/auth.feature > User authentication > User can log in` |
| Codeception | `tests/Acceptance/AuthCest.php > AuthCest > tryToLogin` |
| PHPSpec | `spec/Auth/LoginSpec.php > LoginSpec > it login with valid credentials` |
| Kahlan | `spec/Auth/LoginSpec.php > Auth > Login > can login` |

All test IDs are **case-insensitive** and **whitespace-collapsed** for comparison.

