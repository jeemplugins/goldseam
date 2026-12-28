# Goldseam – Developer Notes

For developers: architecture, REST API, hooks, tests and release build. The site owner guide is [README.md](README.md); the full manual is at https://jeemplugins.com/goldseam.

## Features

### Issues (error monitoring)

- PHP warnings, notices, fatal errors and uncaught exceptions, captured from the moment the plugin file loads. Handlers are chained, never replaced; `@` is respected.
- Fatal errors are recorded even under WP-CLI, where core's fatal handler exits early (`wp_php_error_message` filter).
- Browser errors (`error`, `unhandledrejection`) from an inline script, with optional consent gating (WP Consent API, `statistics`) and sampling.
- Grouping: fingerprint = sha1(type, component, top 6 in-app frames as `file:function`, no line numbers), so line shifts after an update do not split an issue. Without frames, the normalised message.
- Ownership: each frame is attributed to a plugin, mu-plugin, theme, drop-in or core; the issue records `slug@version` as its release.
- Resolved issues reopen as regressions; ignored issues stay ignored. Up to 20 sample events per issue.
- Limits: 30 distinct events per request and 300 PHP events a minute per site. Browser reports have a separate allowance: 60 a minute per site, 20 a minute per visitor (IPv6 visitors count per /64), 64 KB per request and 1,000 stored issues.
- Privacy: no IPs, cookies or form values; query keys only; role only for users. `Redactor` masks query values, URL credentials and email addresses in messages, and quoted secrets in source lines.
- Daily clean-up of issues older than the retention setting (default 30 days).

### Code Health (theme scanner)

- Scans the active theme and, for child themes, the parent theme.
- PHP: syntax (PHP-Parser, for the server's PHP version), WordPress Coding Standards (PHPCS + WordPressCS, WordPress-Extra plus selected sniffs), and Goldseam's own rules.
- CSS and JavaScript: syntax plus a curated subset of the WordPress standards, in pure PHP.
- Batched scans (about 8 seconds per request), per-file result cache keyed by content hash.
- Findings grouped by rule, with severity, category, fix type, code snippets, ignore-with-reason, CSV export.
- Site Health test and WP-CLI commands.
- No shell calls, no Node.js, no external requests.

## Goldseam's own rules

| Rule | Severity | Detects |
| --- | --- | --- |
| `Goldseam.PHP.SyntaxError` | critical | Parse errors for the host PHP version |
| `Goldseam.PHP.RemovedFunction` | critical | `create_function()`, `each()`, `mysql_*` and others removed from the host PHP version |
| `Goldseam.PHP.DeprecatedPhpFunction` | medium | `utf8_encode()`, `strftime()` and others deprecated in current PHP |
| `Goldseam.Security.DynamicInclude` | critical | `include`/`require`, `get_template_part()`, `locate_template()`, `load_template()` fed by request data |
| `Goldseam.Security.UnserializeInput` | critical | `unserialize()` / `maybe_unserialize()` fed by request data |
| `Goldseam.Security.EncodedEval` | critical | `eval()`, `assert()` or `create_function()` running decoded text |
| `Goldseam.Security.AjaxPublicWrite` | critical | `wp_ajax_nopriv_` / `admin_post_nopriv_` handler making privileged writes without a capability check |
| `Goldseam.Security.AjaxNoCapability` | high | Logged-in handler writing data without `current_user_can()` |
| `Goldseam.Security.AjaxNoNonce` | high | Handler writing data without a nonce check |
| `Goldseam.Security.ReflectedInput` | high | `echo`, `print`, `printf` of request data without an escaping call |
| `Goldseam.Structure.LongFunction` | low | Functions over 150 lines |
| `Goldseam.CSS.*` | low–medium | Syntax error, duplicate property, obsolete vendor prefix, hex format, space indentation, `!important` overuse, `@import`, empty rule |
| `Goldseam.JS.*` | low–high | Syntax error, `innerHTML`/`outerHTML`/`insertAdjacentHTML`/`document.write`, jQuery `.html()`, `eval`/`new Function`/string timers, `==`/`!=`, `console`, `debugger`, space indentation |

Request-data tracking is intra-function: direct superglobals plus one level of variable copying. Values passed through `sanitize_key()`, `basename()`, `absint()` and similar are treated as clean for paths; `esc_*()`, `wp_kses*()` and sanitizers are clean for output.

## Architecture

```
goldseam.php                 Bootstrap, constants, class autoloader
config/theme-ruleset.xml       PHPCS ruleset used to scan themes
includes/
  class-plugin.php             Hooks, capability (filter: goldseam_capability)
  class-installer.php          Tables: scans, findings, cache, ignores
  class-libraries.php          Lazy loading of vendor libraries, conflict detection
  class-theme-inventory.php    File list, skip rules, theme ownership
  class-file-guard.php         realpath() confinement to theme roots
  class-file-context.php       One file under scan, shared PHP syntax tree
  class-scanner.php            Queue, batches, cache, finding rows, pruning
  class-rule-catalog.php       Rule code -> title, severity, category, fix type, explanation; score
  class-findings-store.php     Grouping, totals, locations, ignores, export
  class-rest-controller.php    REST routes under goldseam/v1
  class-admin-page.php         Goldseam menu: Issues and Code Health shells and assets
  class-site-health.php        Site Health direct test
  class-cli-command.php        wp goldseam scan|report
  engines/                     Php_Syntax, Php_Rules, Phpcs, Css, Js engines
assets/admin.js, admin.css     Admin screen (no build step; wp-api-fetch, wp-i18n)
```

### Things to know before changing the engines

- **Library load order matters.** PHP-Parser's `Lexer` must load before PHPCS's `Util/Tokens.php`. Both backfill newer PHP token constants; PHP-Parser requires integer IDs and throws on PHPCS's string placeholders. `Libraries::load()` does this.
- **Libraries load only during scans**, with Composer's loader prepended. If another plugin has already loaded a different copy of PHPCS, PHP-Parser, PHP-CSS-Parser or Peast in the same request, the scan stops with a clear message instead of running on the wrong version.
- **`Generic.PHP.Syntax` is excluded** from the ruleset because it shells out to `php -l`.
- **The scanned theme is untrusted input.** PHPCS runs with `--ignore-annotations` (themes cannot hide findings or change sniff properties with comments), only the bundled ruleset is used, and no PHPCS report class is invoked (avoiding the VCS blame reports' shell calls). WordPressCS must stay at 3.4.1 or later and PHPCS at 3.13.6 or later for their 2026 security fixes.
- **Crash recovery.** `goldseam_current_{scan}` holds the file being analysed. If a batch dies, the next batch (or a new scan) skips that file and lists it in `engine_errors`.
- **Cache key** = plugin version + library versions + ruleset hash + engine file mtimes + PHP version + theme settings + file content hash.

## Monitoring code

```
includes/monitor/
  class-monitor.php            Starts capture at load, flushes once at shutdown
  class-error-handler.php      PHP error, exception and shutdown handlers (chained)
  class-event-builder.php      PHP error or Throwable -> event (frames, title, culprit)
  class-event-buffer.php       Per-request de-duplication with counts
  class-fingerprint.php        Grouping key
  class-component-resolver.php File path -> plugin / theme / core
  class-context.php            Request, environment, releases, source lines
  class-rate-limiter.php       Fixed-window limiter
  class-redactor.php           Masks personal data and credentials before storage
  class-issue-store.php        Issues and sample events; filters; purge
  class-issues-api.php         REST routes behind the Issues screen
  class-browser-script.php     Prints assets/browser.js inline
  class-browser-ingest.php     POST endpoint for browser reports
  class-browser-event.php      Browser payload -> event; user-agent parsing
  class-settings.php           goldseam_monitor option
```

Set `GOLDSEAM_DISABLE_MONITOR` to `true` in wp-config.php to turn PHP capture off. Browser capture has its own setting.

## REST API

All routes require `Plugin::capability()` (`manage_options`, or `manage_network_themes` on multisite) and the standard `wp_rest` nonce.

| Method | Route | Purpose |
| --- | --- | --- |
| GET | `/goldseam/v1/status` | Theme, environment, latest scan totals, running scan |
| POST | `/goldseam/v1/scans` | Start a scan (or return the running one) |
| POST | `/goldseam/v1/scans/{id}/step` | Process the next batch |
| GET | `/goldseam/v1/scans/{id}/groups` | Findings grouped by rule |
| GET | `/goldseam/v1/scans/{id}/locations?group=` | Locations for one rule group (max 500) |
| GET | `/goldseam/v1/scans/{id}/export` | All findings, for CSV |
| GET | `/goldseam/v1/findings/{id}/source` | 13 lines of source around a finding |
| POST / DELETE | `/goldseam/v1/ignores` | Ignore (with reason) / reopen by fingerprint |
| GET | `/goldseam/v1/issues` | Issues; filters `status`, `level`, `source`, `component`, `search`, `page` (50 a page) |
| GET | `/goldseam/v1/issues/summary` | Counts by status and level, open issues by cause, settings |
| GET | `/goldseam/v1/issues/{id}` | One issue with its sample events |
| POST | `/goldseam/v1/issues/status` | `ids[]` (max 200) and `status`: `unresolved`, `resolved` or `ignored` |
| POST | `/goldseam/v1/issues/settings` | `browser_errors`, `require_consent`, `include_deprecated`, `browser_sample` (0–1), `retention_days` (1–365) |
| POST | `/goldseam/v1/browser` | Public. Browser error reports; same-site only, rate-limited, 404 when browser errors are off |

## Hooks

- `goldseam_capability` (filter): capability required to use the plugin.
- `goldseam_scan_complete` (action): fires with the scan id when a scan completes.
- `goldseam_daily` (cron action): daily clean-up of old issues.

## Development

Dependencies come from Composer:

```bash
composer install --no-dev
```

Check the plugin's own code against the WordPress Coding Standards (config in `phpcs.xml.dist`):

```bash
V=$PWD/vendor
vendor/bin/phpcs --runtime-set installed_paths "$V/wp-coding-standards/wpcs,$V/phpcsstandards/phpcsutils,$V/phpcsstandards/phpcsextra"
```

Tests (PHPUnit 9.6; the integration suite needs a WordPress install):

```bash
phpunit --testsuite unit                                   # no WordPress needed
GOLDSEAM_WP_LOAD=/path/to/wp-load.php GOLDSEAM_WP_CLI="wp" sh tests/run-integration.sh
node --test tests/js/browser.test.js                       # browser script
```

GitHub Actions (`.github/workflows/ci.yml`) runs the PHP syntax check on PHP 7.4 to 8.4, the unit tests on PHP 7.4 and 8.3, PHPCS and the browser-script tests on every push and pull request to `main`.

```bash
GOLDSEAM_E2E_SITE=http://localhost:8080 node tests/e2e/issues.e2e.js   # Issues screen; needs a running site, Chrome and puppeteer-core
```

For a release zip, leave out `tests/`, `phpunit.xml`, `phpcs.xml.dist` and `composer.*`, and remove from `vendor/`: test, docs and example folders, `bin/`, test fixtures (`*.inc`, `*.fixed`), dot files, and `dealerdirect/` (a Composer build plugin, not used at runtime). Keep every LICENSE file.

## Bundled libraries

| Library | Version | License |
| --- | --- | --- |
| PHP_CodeSniffer | 3.13.6 | BSD-3-Clause |
| WordPress Coding Standards | 3.4.1 | MIT |
| PHPCSUtils / PHPCSExtra | 1.2.3 / 1.5.1 | LGPL-3.0-or-later |
| PHP-Parser | 5.9.0 | BSD-3-Clause |
| PHP-CSS-Parser | 9.5.0 | MIT |
| Peast | 1.18.1 | BSD-3-Clause |

## Roadmap

Monitoring, each phase gated: performance timing and release health; cron and uptime checks (the first optional cloud feature); Sentry and OpenTelemetry export; AI explanations that cite their evidence; masked, consent-gated session replay and profiling.

Code Health: snapshots and backups (code, plugin list, settings); formatting fixes with a guarded write, syntax check and automatic rollback; reviewed security fixes, child-theme handling and design suggestions.

## Changelog

### 0.2.1

- Security: visitors' browser reports have their own rate limit and storage limit, so they can't crowd out PHP errors or fill the database.
- Security: names sent in browser reports are never used to look up files.
- Privacy: query-string values, credentials in web addresses, and email addresses are removed from error messages, and quoted secrets are hidden in source lines.
- Fixed: a theme file that crashes the server no longer blocks every scan. It is skipped and listed under Scan details.
- Fixed: a theme folder PHP can't read no longer stops the scan.
- Fixed: browser issues show the page the visitor was on.
- Fixed: ignored findings could come back after a new scan.
- Fixed: browser errors are recorded in the admin area when it has a different address from the site.

### 0.2.0
- Renamed from Mendwright to Goldseam (slug, text domain, namespace, tables, REST namespace, options).
- Error monitoring: PHP and browser errors grouped into issues, Issues screen, settings, daily clean-up.
- Top-level Goldseam menu with Issues and Code Health.

### 0.1.0
- First release: read-only scanner for PHP, CSS and JavaScript in the active theme.
