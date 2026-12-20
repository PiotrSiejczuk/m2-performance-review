# Changelog

All notable changes to M2 Health Check (formerly the Magento 2 Performance Review Tool) will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.6.1] - 2026-12-20

Branding follow-up to 1.0.6. No behaviour change.

### Changed
- **HTML report logo** - the header logo now reads M2 | HEALTH CHECK (and its accessible title says "M2 Health Check"). It still
  showed "PERFORMANCE REVIEW" in 1.0.6. The mark itself and the small-screen icon are unchanged.
- **HTML report footers** - "M2 Health Check" is a link to the project repository (a fixed URL, `rel="noopener noreferrer"`;
  nothing is requested until it is clicked, so reports still work offline). Same for the `generate` command's HTML page.
- Doc titles in `ROADMAP.md`, `PROJECT_STRUCTURE.md` and the `CHANGELOG.md` intro use the new name.

### Fixed
- Lifecycle bulletin lines said "1 CVEs"; they now say "1 CVE".

## [1.0.6] - 2026-12-19

**M2 Health Check** (formerly M2 Performance Review Tool): a compatible rename, and an opt-in release lifecycle check.

### Added
- **New name and entry points** (#35, #36) - `bin/m2-health-check.php` and `m2-health-check.phar`. Both names run the same code:
  the entry points are thin wrappers around `bin/bootstrap.php`, and the release publishes one build as two byte-identical
  PHARs, each with its own `.sha256`. The PHAR maps a fixed internal alias, so it does not depend on its file name.
- **Release lifecycle check against magento.watch** (#39), opt-in: `lifecycle:check` (text or `--format=json`, `--offline`) and
  `review --with-lifecycle`. The exact version and distribution (Open Source, Adobe Commerce, Mage-OS) come from `composer.lock`
  or `vendor/composer/installed.json`. Statuses `SUPPORTED`, `OUTDATED_PATCH`, `EOL`, `UNKNOWN`, `UNAVAILABLE`; findings
  `LIFECYCLE-EOL` (High) and `LIFECYCLE-OPEN-BULLETINS` (High with a critical bulletin, else Medium). `lifecycle:check` exits
  0 supported, 1 end of life or open bulletins, 2 not assessed. A failed lookup is a checklist reminder and exit 2, never a
  healthy result, and any failure or unexpected exception is contained, so a slow or unreachable magento.watch can not block
  or fail a review. Only distribution and version are sent, to a fixed host (HTTPS, no redirects, 5 s, 1 MB cap); every field
  that is printed is validated, so a hostile answer, cache file or `composer.lock` cannot inject terminal escape sequences or
  console markup. Answers are cached 24 hours; the cache stores the raw answer and re-validates it on read, and ignores
  symlinks, files owned by another user and future-dated files (the store's `var/` is writable by the web user), and is
  written atomically.
- **Compatibility regression suite** (#38) - old and new entry points must give the same `--version` output, findings, default
  report file names, exit codes and baseline behaviour; updater asset selection is tested against single-PHAR and dual-PHAR
  release layouts, including the order that clients before 1.0.6 depend on.

### Changed
- **Visible branding** (#35): banner, application name, `--help`, HTML/Markdown report titles and `self-update` messages say
  M2 Health Check. `--version` now prints `M2 Health Check <version>`: scripts that match the old text should match the number.
- **`self-update`** (#37) updates a PHAR in place with the release asset that carries its own name (`m2-performance.phar`
  stays `m2-performance.phar`), falls back to the first PHAR of the release, and picks the matching checksum asset.
  Installs of 1.0.5 and older keep working: both `.sha256` files list both PHAR names (same bytes, same hash), so every
  PHAR and checksum pairing an old client can make verifies, whatever order GitHub lists the assets in.
- `composer.json`: description, keywords and URLs; `bin` pointed at a file that did not exist and now lists the two entry points.

### Not changed on purpose
- The `review` command and its options, exit codes, JSON/CSV keys, default export file names (`m2_performance_report_*`),
  `var/m2-performance/baselines`, the SARIF tool name, the MCP server name, `M2PERFORMANCE_DEBUG`, the `M2Performance\`
  namespace, the Composer package name and all scoring.
- The updater still queries the repository under its current URL. The repository is renamed to `m2-health-check` after this
  release; GitHub redirects the old path before and after, so this is the one URL that is safe in a release published before
  the rename.

### Technical Improvements
- Validation: 94 fixture cases on PHP 8.4 (sources and PHAR under both names) and PHP 8.1; every new fixture was shown to fail
  when its fix is removed. The built PHAR was run with magento.watch blackholed (gives up after 5 s, UNAVAILABLE, review exit
  code unchanged) and with no network at all. The checksum parser of the published 1.0.4.5 and 1.0.5 clients was run against
  the new manifests for all four PHAR and checksum pairings. `lifecycle:check` was run against the live API.
- An independent review of the diff led to these fixes before release: a `security.status` of `unknown` is now `UNKNOWN` and
  not an open-bulletins finding, inconsistent answers are `UNAVAILABLE`, `review --with-lifecycle` no longer hides a mistyped
  `--areas`, and `curl_close()` (a no-op since PHP 8.0, deprecated in 8.5) is gone.

## [1.0.5] - 2026-12-18

Security release: new checks for the weaknesses behind recent internet-facing incidents, and findings that say
how sure they are.

### Added
- **Rule IDs and evidence classes** (#23) - every finding has a stable `rule_id` (explicit, from `check_id`
  metadata, or `m2perf.<area>.<title>` as in earlier SARIF output) and an evidence class: `detected` (a file, config
  value or row proves it), `heuristic` (pattern match, a human must confirm) or `checklist` (nothing was inspected).
  Shown in the terminal, JSON, CSV, Markdown, HTML and SARIF (`properties.evidence`, lower precision for
  heuristics, `security` tag).
- **Checklist tier** (#24) - reminders that inspect nothing are no longer findings: `SEC-API-OAUTH-REVIEW`,
  `SEC-API-USER-RESTRICTIONS`, `SEC-SSL-VERIFY`, `SEC-HEADERS-UNVERIFIED` (security headers when no web server
  config was readable), `PROTO-WEBSERVER-UNDETECTED`, `PROTO-NGINX-CONFIG-UNREADABLE`,
  `PROTO-APACHE-CONFIG-UNREADABLE`. They do not affect the score, exports, baselines, SARIF or fix scripts;
  `review --checklist` prints them in the terminal.
- **Docroot-aware exposure checks** (#25) - `--docroot`, `docroot` in `.m2perf.json`, else a readable nginx/Apache
  virtual host, else `pub/` (assumed). Files above a verified docroot are not reported; with an assumed docroot they
  become the `SEC-FILES-ABOVE-DOCROOT-UNVERIFIED` checklist item. Files inside the docroot stay High.
- **Key, certificate and dump files under the docroot** (#28) - `SEC-PUB-KEYFILE` (High with a private-key header or a
  `.key/.p12/.pfx/.ppk` extension), database dumps, `.bak` and `.env` files, archives at the top level.
  Bounded scan (50,000 entries, 5 s, depth 5; `SEC-PUB-SCAN-INCOMPLETE` when reached); `--deep` lifts the limits.
  Symlinks are not followed; file content is never printed.
- **Secrets in version control and plain text** (#29) - `SEC-VCS-SECRETS` (High: `env.php`, `auth.json`, `.env`,
  `*.pem`, `*.key` tracked by git) and `SEC-CFG-PLAINTEXT` (Medium, heuristic: secret-looking keys in `config.php`
  that are neither encrypted nor environment references; values never printed).
- **Enabled development and test modules** (#26) - `SEC-MOD-DEV-ENABLED`: High when the module exposes a frontend
  route or an anonymous web API route, Medium otherwise, Low for Magento core modules.
- **Controllers fetching a request-supplied URL** (#27) - `SEC-CTRL-URLFETCH` and `SEC-CTRL-CURL-REDIRECT`, a
  token-based scan of `app/code` and vendor controllers (excluding `magento/`, admin and test code) that follows
  request input into `curl`, `file_get_contents`, `fopen`, SOAP and HTTP clients. A visible guard (allow-list,
  host check, URL validation) lowers the finding to Medium. Heuristic.
- **Payment sandbox and debug flags on a live store** (#30) - `CFG-SANDBOX-LIVE` (Medium, Low on staging-like hosts).
  It belongs to the `config` area, so it runs in the `full` profile; `--profile=security` does not include it.
- **`review --checklist`, `--docroot`, `--deep`** and the same `--docroot` / `--deep` on `baseline`.
- **CI** (#32) - GitHub Actions: lint and fixture suite on PHP 8.1 and 8.4, PHAR build with a checksum and smoke test.
- **Documentation** (#31) - README section "Security review" with the rule list and a recipe that gates a vendor
  upgrade with `baseline`.

### Changed
- **Scores shift.** Checklist items no longer count, heuristic findings cost half (`scoring.heuristic_weight`,
  default 0.5). Expect a different score on the first run of v1.0.5; save a new baseline.
- **Baselines are keyed by rule ID.** A new affected file for an existing rule is reported as introduced; fewer files
  is not a regression. Baselines from earlier versions have no rule IDs and are compared on area and title.
- **`--profile=security`** now runs `security`, `api-security`, `modules`, `static-code` and `uptime`; `modules` and
  `static-code` emit only their security rules in that profile.
- The four `StaticCodeAnalyzer` performance rules are marked heuristic and have explicit rule IDs (`PERF-N1-BATCH`,
  `PERF-N1-REPO`, `PERF-CACHE-NOTTL`, `PERF-TYPE-IDX`); their SARIF rule IDs change accordingly.
- "Remove development modules" (disabled modules) is Low, with corrected wording.
- "Add security headers" (High) is reported only when a web server configuration was readable.
- Heuristic findings are skipped by `--generate-fix`.
- JSON export, MCP and baselines share one serialisation (`AnalysisRunner::toArray()`); CSV gains Rule ID and
  Evidence columns.

### Removed
- Unused `SecurityCommandGenerator` (#33).

### Technical Improvements
- Validation: 52 synthetic-store cases (`tests/run-fixtures.php`, no dependencies) run against the sources and the
  PHAR on PHP 8.4 and 8.1, covering every new rule with a positive and a negative case, docroot resolution, scoring,
  SARIF and baseline compatibility. Three deliberate breaks of the code (checklist tier, fixed-host guard, docroot
  logic) were each caught by the suite.
- A run on a real store removed three false positives in the URL-fetch scan before release (`php://input`
  reads, redirect targets, `setUri` on non-HTTP objects); regression cases added.

## [1.0.4.5] - 2026-12-12

HTML report branding and client logo.

### Added
- **HTML report branding** - the report header shows the M2 Performance Review logo (inline SVG, so the report
  stays offline; light and dark theme; icon-only mark below 480 px) and the client's logo on the right.
- **`--client-logo=<file>`** for `review --export=html`: svg, png, jpg, gif or webp up to 1 MB, embedded as a
  data URI; `none` omits it. Without the option the storefront logo of the default store view is used, resolved
  like Magento renders it: a custom theme's `header/logo.phtml` that hard-codes a theme image, then the admin logo
  (`design/header/logo_src`, store -> website -> default, file in `pub/media/logo/`), then the theme's `logo_file`
  layout argument. Stock theme logos (Magento/*, Hyva/*) are never used. The CLI prints which logo was used.

### Technical Improvements
- Validation: auto-detection on a Hyvä store with a custom child theme (its template logo wins over the admin logo,
  as on the storefront); each fallback (admin logo, layout `logo_file`, composer-installed theme, no logo) on a
  fixture theme; missing, unsupported, fake and oversized files reported without stopping the export; PHP 8.1
  without a database; header checked at 390 px and 1280 px in light and dark mode.

## [1.0.4.4] - 2026-12-11

Self-update fix for v1.0.4.x.

### Fixed
- **`self-update` reported "failed!" after a successful update** - on Linux and macOS the new PHAR was installed,
  then the command tried to delete the download it had just moved into place (`unlink(/tmp/m2-performance-<id>.phar):
  No such file or directory`), printed `failed!` and exited with code 1. The success message, the update-check
  timestamp and the changelog output were skipped. Present since v1.0.4; `--check` and `--rollback` were not affected.
  - Updating from v1.0.4 - v1.0.4.3 still shows the message once, because the old binary performs the update. The
    update itself succeeds: confirm with `./m2-performance.phar --version`.

### Technical Improvements
- Release assets: the v1.0.4.1 - v1.0.4.4 releases ship `m2-performance.phar` and `m2-performance.phar.sha256`, so
  `self-update` downloads the release asset and verifies its checksum (the raw tagged file remains the fallback).
- Validation: a real update from a fixed build to the published release, followed by `--rollback`, on PHP 8.1 and
  8.4 - exit code 0, success message shown, backup kept for rollback, no temporary files left behind.

## [1.0.4.3] - 2026-12-11

Permission-check fix for v1.0.4.x. The security checklist now evaluates file permissions for the account
PHP-FPM runs as, not for the user running the tool.

### Fixed
- **File-permission checks evaluated the CLI user instead of PHP-FPM**
  ([#8](https://github.com/PiotrSiejczuk/m2-performance-review/issues/8)) - writability of `app/etc/env.php`,
  `var/`, `generated/`, `pub/static/`, `pub/media/` and the writable-directory scan used `is_writable()`, which
  answers for whoever runs the tool. Run as root or as the deploy user, the tool reported directories as writable
  that PHP-FPM cannot write, flagged `env.php` as too permissive and missed the directories PHP-FPM really cannot
  write. The checks now run for the PHP-FPM user: `--php-user`, `"php_user"` in `.m2perf.json`, otherwise
  detected from running php-fpm workers or the pool configuration. Owner, group membership and mode bits are
  evaluated, plus POSIX ACLs (named users, groups, mask) for the five critical paths when `getfacl` is installed.
  When the user cannot be determined and the CLI runs as root, the checks are skipped with a Low finding instead
  of reporting root's view. Findings name the user and how it was found and show the mode; exports carry
  `php_user`, `php_group` and `path` metadata, and the writable-directory finding lists the directories.

### Added
- `--php-user=<user>` option for `review` and `baseline`, and the `"php_user"` key in `.m2perf.json`.

### Technical Improvements
- Validation: the reported setup reproduced on PHP 8.1 (CLI as root, PHP-FPM as a restricted user, code owned
  by a deploy user). v1.0.4.2 reported 2 false findings there and missed 4; v1.0.4.3 reports exactly the 4 paths
  PHP-FPM cannot write. Covered: `--php-user`, `.m2perf.json`, pool configuration, running workers, CLI-user
  fallback, root without a known PHP-FPM user, group membership, POSIX ACL with and without a restricting mask.
  A full review of a real store in Developer and Production mode returns the same findings as v1.0.4.2 (only
  the permission wording changes), with 0 PHP warnings.

## [1.0.4.2] - 2026-12-11

Signal-quality patch for v1.0.4.x. Removes false positives found by running the tool against a real
Adobe Commerce 2.4.8 codebase (Hyvä, Fastly, ~157k PHP files) in Production and Developer mode, and fixes
report formatting. On that store the full review went from 42 to 37 findings (5 false positives removed)
and the OPcache finding from 15 to the 5 genuine deviations.

### Fixed
- **OPcache configuration check** - values from `opcache_get_configuration()` are now compared in php.ini
  units: booleans (`current=` vs `0`), `memory_consumption` in bytes vs MB, `max_wasted_percentage` as a
  fraction, `optimization_level` decimal vs hex (`2147401727` equals `0x7FFEBFFF`) and `opcache.jit=disable`
  vs `off`. `jit_buffer_size` is skipped while the JIT is off.
- **Kernel parameters** - `net.core.somaxconn` and `net.core.netdev_max_backlog` are treated as minimums
  (a higher value such as `4096` is no longer reported against `1024`); the tab-separated
  `ip_local_port_range` value no longer breaks table alignment.
- **Static code: index-bypass check** - `string|int $sku` union parameters are no longer flagged (the string
  branch keeps the index usable); `int $sku` and `?int $sourceCode` still are.
- **Static code: cache TTL check** - `->save()` on a property typed as a project class (a cache wrapper that
  sets its own TTL) is no longer flagged; Magento cache APIs and receivers of unknown type are still checked.
- **Lazy-loading recommendations removed** ([#7](https://github.com/PiotrSiejczuk/m2-performance-review/issues/7)) -
  "Enable native lazy loading for images" and "Enable Page Builder lazy loading" read
  `cms/pagebuilder/lazy_loading`, a path Magento does not define, so they fired on every store. Magento 2.4.x
  catalog templates and Hyvä already render `loading="lazy"`.
- **CDN rate limiting** - no longer recommends Cloudflare when Fastly is detected.
- **Terminal table** - the "Full list ... available with --export" hint is printed once per finding (was
  twice); two hints showed a literal `%d` instead of the file count; no blank-line run in
  "Remove disabled modules".
- **HTML report** - metadata lists render as lists and unicode stays readable (was raw JSON with `\u2192`).
- **CSV export** - emoji stripped from title, details and explanation so spreadsheet tools show clean text
  ([#16](https://github.com/PiotrSiejczuk/m2-performance-review/issues/16)).
- **Markdown export** - file extension is now `.md` (was `.markdown`).

### Technical Improvements
- Build: `composer.json` pins `config.platform.php` to `8.1.0`. There is no lock file, so a build on PHP 8.4
  resolved `symfony/string` 7.x (requires PHP 8.2+), which would have broken the PHAR on PHP 8.1. The PHAR now
  also bundles `symfony/process`, a declared dependency that was missing from previous archives.
- Validation: every command in Developer and Production mode (31 cases each, including a Varnish / non-Fastly
  fixture store and an MCP session), fixture controls proving both static-code checks still report true
  positives, 20 generated fix scripts `bash -n` and ShellCheck clean, PHAR smoke-tested on PHP 8.1 and 8.4.

## [1.0.4.1] - 2026-11-22

Hotfix release for v1.0.4. Upgrade recommended for every store that uses Varnish as Full Page Cache.

### Fixed
- **Crash on stores with Varnish as Full Page Cache** - `review`, `baseline` and MCP `run_analysis` aborted with
  `ArgumentCountError: Too few arguments to function CacheAnalyzer::checkCacheWarmer()` whenever
  `system/full_page_cache/caching_application` resolved to `2` (Varnish). `--continue-on-error` runs reported the
  analyzer as failed instead. The cache-warmer check now receives the configured backend and runs as intended.
  - Regression vs the v1.0.3 download: the published v1.0.3 PHAR had been built from older sources than the
    tagged v1.0.3 code; v1.0.4 was the first PHAR built from the refactored `CacheAnalyzer` that carried the bug.
- Generated Varnish fix script: VCL backup filename is now quoted (ShellCheck SC2046).

### Technical Improvements
- Validation matrix extended with a Varnish / Luma (non-Fastly, non-Hyvä) store in Developer and Production mode.
- Version scheme note: `1.0.4.1` is a four-part hotfix version; `self-update` and the update check compare it
  correctly (`1.0.4` < `1.0.4.1` < `1.0.5`).

## [1.0.4] - 2026-11-21

Feature release plus a full validation pass of every command and export in Magento Developer
and Production mode (Adobe Commerce 2.4.8, PHP 8.4, Hyvä, Fastly, Valkey).

### Added
- **MCP server mode** (`mcp`) - JSON-RPC 2.0 over stdio for AI coding agents (Claude Code, Cursor, Copilot).
  Tools: `run_analysis`, `list_analyzers`, `get_recommendations`, `export_sarif`, `save_baseline`,
  `compare_baseline`, `list_baselines`. Diagnostics go to stderr; stdout stays protocol-clean.
- **Baselines & regression detection** (`baseline --save | --list | --compare`) with
  `--fail-on-regression` CI gate and `review --compare-to=<name>`. Baselines record profile and
  analysis mode (production-focused vs developer-aware) and warn on like-for-unlike comparisons.
- **SARIF 2.1.0 export** (`--export=sarif`) for GitHub Code Scanning.
- **Interactive single-file HTML report** - filter chips, search, sort, expandable findings, target store URL.
- **Tool configuration file** `.m2perf.json` (auto-discovered in Magento root / CWD, or `--config`):
  disabled analyzers, custom profiles, scoring weights, `thresholds.min_score` (enforced by
  `baseline --compare --fail-on-regression`).
- **StaticCodeAnalyzer** - N+1 patterns (per-item repository `get()` / loads in loops),
  `cache->save()` without TTL, int-typed parameters on VARCHAR-keyed concepts (index bypass risk).
- **StoreContext** - one-time detection of Hyvä / Hyvä Checkout, Fastly, Magento mode and the target
  store base URL, shared by analyzers, reports and the dashboard ("Target store: ...").
- **AnalysisRunner** - single orchestration path for `review`, `baseline` and `mcp`.
- **SafeExec** - timeouts around external commands (`find`, `sysctl`, `varnishstat`, DB probes).
- `--continue-on-error` - a failing analyzer is reported as a finding instead of aborting the run.
- `baseline --allow-dev-mode`, `cache:monitor --magento-root`, benchmark scenario validation.
- `build-phar.php` writes PHAR metadata (version, build date) and `m2-performance.phar.sha256`.

### Changed
- `review` now runs through `AnalysisRunner`: `--config` (disabled analyzers, custom profiles, weights),
  `--continue-on-error` and developer-mode awareness behave identically in CLI, baselines and MCP.
- **One scoring model everywhere** - the CLI dashboard, HTML report, baselines and MCP all use the
  weighted High=10 / Medium=4 / Low=1 penalty (configurable). Previously the dashboard used a different
  formula, so the same run showed different scores.
- `--areas` also accepts analyzer identifiers (e.g. `uptime`, `layout-cache`) and fails with exit code 2
  and the list of valid values when nothing matches (previously: silent "Perfect Score").
- Frontend checks are Hyvä-aware (no Luma minify/merge/bundle advice on Hyvä); Varnish checks are skipped
  when Fastly is detected; Varnish fix scripts are not generated for Fastly stores.
- Configuration precedence now matches Magento: `CONFIG__DEFAULT__*` env vars > `env.php` > `config.php` >
  database (the database used to win, reporting values that file/env overrides had replaced).
- Background update check removed; the daily check runs synchronously (3 s timeout) only in interactive
  sessions - never in CI, pipes, `-n` runs or MCP.
- `self-update`: version taken from the binary itself, SHA-256 verification against the published checksum,
  fallback to the tagged raw PHAR when a release has no PHAR asset, safe replace on Windows.
- `--async` is documented as reserved: execution is sequential until real parallelism lands.

### Fixed
- **Intermittent `Command "mcp" is not defined` / PHP parse errors inside the PHAR** - the forked background
  update check shared the PHAR file descriptor with the parent (~1 in 6 runs failed). Root-caused and removed.
- **Generated system fix script wrote `opcache.max_accelerated_files=0`** (PHP clamps 0 to the 200-file
  minimum - a severe regression on a 100k+ file codebase) and wrote `validate_timestamps=0` on
  developer-mode machines. Now uses the next OPcache prime covering the detected file count, emits the
  ini block once, never disables timestamp validation in developer mode, and leaves development tuning manual. The analyzer's
  "set to 0 for automatic" advice is corrected as well.
- Fix scripts: titles/values are single-quoted (a title containing `"` or `$` broke or expanded in bash),
  the generic frontend fallback no longer deletes `pub/static/_cache` for unrelated findings,
  indexer fixes reindex only the reported indexers, `nginx -t`/`apachectl` checks work under `set -e`.
- `self-update --check` reported "No PHAR file found in latest release" and treated the running version as
  `unknown` (which would have *downgraded* newer builds).
- Redis/Valkey: Magento 2.4.8 `Valkey` cache backend and the Adobe Commerce Cloud L2
  `RemoteSynchronizedCache` (Redis remote tier) were reported as "Configure Redis for cache storage" (High).
  Redis probes now use the configured host/port instead of `127.0.0.1:6379`.
- Adobe Commerce not detected for `magento/product-enterprise-edition` / `magento/magento-cloud-metapackage`
  installs (the Commerce analyzer never ran).
- Search engine check failed when the hostname contains a scheme (`http://...`), and read the database value
  instead of the `env.php` override.
- Target store URL now resolves `CONFIG__DEFAULT__WEB__SECURE__BASE_URL` and `host:port` DB hosts.
- `--watch` showed empty results on every refresh (new collector never reached the analyzers).
- `review --compare-to` reported a false REGRESSION in developer mode (developer-aware run vs
  production-focused baseline).
- `--export=<unsupported>` exited 0; it now exits 1 and lists supported formats.
- Non-TTY runs printed `TERM environment variable not set` (shelled out to `clear`); screen clearing is
  now TTY-only.
- Result table borders rendered with wrong corner characters (Symfony `setCrossingChars` argument order).
- Async progress bar showed a literal `%message%` placeholder; in non-ANSI output (CI logs, pipes) the
  progress bar printed one line per step and glued its last line to the results table - plain output
  now prints a single "Running N analyzers..." line.
- `benchmark`: `--url` and `--scenarios` were ignored (always `http://localhost`, all scenarios), failed
  requests were averaged as 0 ms and reported as "good", cache/database results rendered as empty tables,
  Redis benchmark ignored the configured endpoint, `<e>` style tags printed literally.
- `cache:monitor` ignored the Magento root (used CWD) and printed an empty screen when nothing was reachable;
  it now also reads the cache backend endpoint and no longer fatals when phpredis is not installed.
- `generate recommendations` claimed "AI-powered" output without an API key (now states rule-based fallback).
- PHP 8.4 deprecation: implicitly nullable parameter in `EnvironmentLoader`.
- `GenerateCommand` / `MonitoringServer` crashes on legacy `getMessage()` / `getDetail()` / `getAll()` calls.

### Removed
- `AsyncCheckRunner` (sequential placeholder that bypassed `--continue-on-error` and timings).
- Legacy static HTML export in the review command (superseded by the interactive report).

## [1.0.3] - 2025-11-24

### Added
- **Enhanced Fastly CDN Detection** - Multi-method detection system:
  - Composer.json package scanning
  - env.php configuration checking
  - HTTP header analysis (X-Served-By, X-Cache, Via headers)
  - Module configuration validation
  - Automatic adaptation of caching recommendations based on CDN type
- **Intelligent Caching Recommendations** - Context-aware suggestions:
  - Automatically detects Fastly vs Varnish setups
  - Provides CDN-specific optimization paths
  - Skips irrelevant recommendations based on detected infrastructure
- **Enhanced Configuration Loading** - More reliable configuration detection:
  - Uses EnhancedConfigLoader for better config precedence handling
  - Improved fallback mechanisms for missing configurations

### Changed
- **Refactored VarnishCommandGenerator** - Complete rewrite for better maintainability:
  - Modular command generation architecture
  - Dynamic script generation instead of hardcoded VCL snippets
  - Better error handling and status checking
  - More flexible command composition
- **Improved CacheAnalyzer** - Better separation of concerns:
  - Separated Fastly and Varnish detection logic
  - More granular recommendation generation
  - Cleaner code organization
- Increased total checks from 60+ to 65+
- Improved detection accuracy for edge caching solutions

### Fixed
- False positive Varnish recommendations when Fastly is present
- VarnishCommandGenerator script generation issues
- Configuration detection edge cases
- Redundant caching recommendations for CDN users

### Technical Improvements
- Better separation between CDN and on-premise caching logic
- More robust HTTP header parsing for CDN detection
- Improved code modularity in command generators
- Enhanced error handling in configuration detection

## [1.0.2] - 2025-07-24

### Added
- **VarnishPerformanceAnalyzer** - Comprehensive Varnish cache analysis including:
  - Cache hit/bypass rate detection
  - ESI (Edge Side Includes) implementation validation
  - Grace mode configuration checks
  - Session cleanup detection for anonymous users
  - VCL configuration analysis
  - X-Magento-Vary cookie behavior validation
- **Self-Update Feature** - Built-in update mechanism similar to n98-magerun2:
  - Automatic daily update checks
  - Update notifications in main command output
  - Support for stable/beta/dev channels
  - Rollback capability
  - Behind-proxy support
- **CacheMonitorCommand** - Real-time cache performance monitoring
- **Enhanced OpCacheAnalyzer** - PHP 8.3 JIT optimization detection:
  - JIT compilation status and configuration
  - Optimal JIT settings for eCommerce workloads (opcache.jit=1205)
  - JIT buffer size recommendations
  - Enhanced realpath cache settings for PHP 8.3
- **Enhanced RedisEnhancedAnalyzer** - L2 cache architecture detection:
  - Two-tier caching (Redis + local file system)
  - RAM disk usage detection for local cache
  - Compression settings optimization
- **CacheMetricsService** - Backend service for cache performance metrics
- **VarnishCommandGenerator** - Automated Varnish fix script generation
- **UpdateChecker** - Background update checking service

### Changed
- Increased total analyzers from 14 to 15
- Increased total checks from 50+ to 60+
- Increased fix generators from 4 to 5
- Updated code coverage areas from 12 to 13
- Enhanced error handling in Application.php for missing commands
- Improved PHAR building process for better compatibility

### Fixed
- PHAR execution compatibility issues
- Command registration error handling
- Export functionality when using `--export` without format

## [1.0.1] - 2025-07-21

### Added
- **Advanced Frontend Head Analysis** - Database-level scanning for heavy CSS/JS in head configuration across all scopes (Global, Website, Store)
- **Elasticsearch/OpenSearch Configuration Validator** - Validates critical settings to prevent DevOps misconfigurations:
  - `index.max_result_window` validation
  - `index.mapping.total_fields.limit` checks
  - `indices.query.bool.max_clause_count` verification
- **Improved Search Engine Detection** - Better OpenSearch detection with multiple fallback mechanisms:
  - Multiple configuration path checks
  - env.php fallback detection
  - API-based engine type verification
- **Enhanced HTML Export** - Fixed format specifier issues for reliable report generation

### Fixed
- PHAR execution issues on CentOS/RHEL systems - proper shebang line handling
- HTML export "Unknown format specifier" error when CSS contains semicolons
- OpenSearch detection when using non-standard configuration paths
- Configuration drift detection for search engines

### Changed
- Improved error handling and fallback mechanisms across all analyzers
- Enhanced developer mode awareness prompts
- Better handling of missing configuration files

## [1.0.0] - 2025-07-20

### Added
- Initial release with 14 specialized analyzers:
  - **ConfigurationAnalyzer** - Reviews 50+ critical Magento settings
  - **CacheAnalyzer** - Full page cache and block cache analysis
  - **DatabaseAnalyzer** - Slow queries, indexes, SKU mismatches
  - **FrontendAnalyzer** - Bundle sizes, HTTP/2 optimization, Core Web Vitals
  - **SecurityChecklistAnalyzer** - File permissions, exposed files, security headers
  - **CodebaseAnalyzer** - Large files, code quality issues
  - **ModulesAnalyzer** - Disabled modules, problematic extensions
  - **LayoutCacheAnalyzer** - Detects cacheable="false" issues
  - **HttpProtocolAnalyzer** - HTTP/2, HSTS, compression
  - **APIRateLimitingAnalyzer** - API security configuration
  - **OpCacheAnalyzer** - PHP OPcache optimization
  - **RedisEnhancedAnalyzer** - Redis configuration and performance
  - **ServerUptimeAnalyzer** - System health monitoring
  - **IndexersAnalyzer** - Indexer configuration and search engine setup
- **Automated Fix Generation** - Generates executable shell scripts:
  - Magento configuration commands
  - System optimization scripts
  - Database optimization queries
  - Frontend cleanup helpers
- **Multiple Export Formats**:
  - JSON with full metadata
  - CSV for spreadsheet analysis
  - HTML with styled reports
  - Markdown for documentation
- **Developer Mode Awareness** - Adjusts recommendations based on environment
- **Performance Scoring System** - Letter grades (A+ to F) with numerical scores
- **Async Execution Mode** - Parallel analyzer execution for faster results
- **Watch Mode** - Continuous monitoring with 5-second refresh
- **Profile Support** - Basic, Full, and Security analysis profiles

### Technical Features
- File-level tracking for all issues
- Priority-based recommendations (High/Medium/Low)
- Detailed explanations for each issue
- Industry benchmark comparisons
- Real-time performance dashboard
- System resource monitoring

## Version Numbering

This project uses Semantic Versioning:
- **Major version (1.x.x)**: Incompatible API changes
- **Minor version (x.1.x)**: New functionality in a backwards compatible manner
- **Patch version (x.x.1)**: Backwards compatible bug fixes

## Unreleased

### Planned for Future Releases
- CloudInfrastructureAnalyzer for Adobe Commerce Cloud
- GraphQLAnalyzer for headless implementations
- MessageQueueAnalyzer for RabbitMQ/MySQL queues
- DeploymentAnalyzer for CI/CD pipeline validation
- IntegrationAnalyzer for third-party services
- B2B-specific performance analysis
- PWA/Headless commerce optimization
- AI-driven recommendations
- Multi-store performance comparison
- Historical performance tracking