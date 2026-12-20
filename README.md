# M2 Health Check v1.0.6.1

> Formerly **M2 Performance Review Tool**. Same open source project and the same `review` command, with a name that fits what it checks: performance, security, configuration, codebase and operational health. See [Compatibility & Migration](#-compatibility--migration).

<div align="center">

![M2 Health Check](https://img.shields.io/badge/Magento%202-Health%20Check-orange?style=for-the-badge&logo=magento)

[![PHP Version](https://img.shields.io/badge/PHP-%3E%3D%208.1-8892BF?style=flat-square&logo=php)](https://php.net)
[![Magento](https://img.shields.io/badge/Magento-2.4.x-EC6E34?style=flat-square)](https://business.adobe.com/products/magento/magento-commerce.html)
[![License](https://img.shields.io/badge/License-GPL%20v3-blue?style=flat-square)](LICENSE)
[![GitHub Release](https://img.shields.io/github/v/release/PiotrSiejczuk/m2-health-check?style=flat-square)](https://github.com/PiotrSiejczuk/m2-health-check/releases)
[![Downloads](https://img.shields.io/github/downloads/PiotrSiejczuk/m2-health-check/total?style=flat-square)](https://github.com/PiotrSiejczuk/m2-health-check/releases)
[![GitHub Stars](https://img.shields.io/github/stars/PiotrSiejczuk/m2-health-check?style=flat-square)](https://github.com/PiotrSiejczuk/m2-health-check/stargazers)

### 📊 Tool Statistics

<table>
<tr>
<td align="center">
<strong>17</strong><br/>
Analyzers
</td>
<td align="center">
<strong>170+</strong><br/>
Finding Rules
</td>
<td align="center">
<strong>5</strong><br/>
Fix Generators
</td>
<td align="center">
<strong>5</strong><br/>
Export Formats
</td>
<td align="center">
<strong>7</strong><br/>
MCP Tools
</td>
<td align="center">
<strong>100%</strong><br/>
Open Source
</td>
</tr>
</table>

### 🎯 Performance Impact

![Issues Detected](https://img.shields.io/badge/Avg%20Issues%20Found-48-yellow?style=flat-square)
![Critical Issues](https://img.shields.io/badge/Critical%20Issues-~14-red?style=flat-square)
![Performance Gain](https://img.shields.io/badge/Avg%20Performance%20Gain-25--40%25-green?style=flat-square)
![Code Coverage](https://img.shields.io/badge/Code%20Areas%20Covered-17-blue?style=flat-square)

</div>

---

A health check for Magento 2 (performance, security, configuration and operational checks) with optimization guidance for Magento 2 and Adobe Commerce installations with automated fix generation, intelligent CDN/theme detection, CI/CD regression gates and an MCP server for AI coding agents.

## 🆕 What's New

> **v1.0.6 - M2 Health Check:** the tool is renamed from *M2 Performance Review Tool* because it checks far more than performance. Nothing breaks: `m2-performance.phar`, `bin/m2-performance.php`, the `review` command, exit codes, export keys and default file names stay as they are, and every release ships the same build under both PHAR names. New: an opt-in release lifecycle check against magento.watch (`lifecycle:check`, `review --with-lifecycle`). See [Compatibility & Migration](#-compatibility--migration) and the [CHANGELOG](CHANGELOG.md).
>
> **v1.0.5 - security release:** the tool now looks for the weaknesses behind recent internet-facing incidents: key, certificate and dump files under the web root, secrets committed to version control or stored in plain text in `config.php`, enabled development/test modules, controllers that fetch a request-supplied URL, and payment sandbox or debug flags on a live store. Every finding carries a stable rule ID and an evidence class (`detected` / `heuristic`); reminders that inspect nothing moved out of the findings list (`--checklist`). Scores shift on first run, see [Security review](#-security-review) and [CHANGELOG](CHANGELOG.md).

### v1.0.4 and the 1.0.4.x fixes

> **v1.0.4.5:** the HTML report header shows the tool logo and the client's logo, taken from the store (theme or admin logo) or set with `--client-logo=<file>`. See [CHANGELOG](CHANGELOG.md).
>
> **v1.0.4.4:** `self-update` no longer reports "failed!" after a successful update. Updating from v1.0.4 - v1.0.4.3 still shows that message once (the old binary runs the update); check the result with `--version`. See [CHANGELOG](CHANGELOG.md).
>
> **v1.0.4.3:** file-permission checks are evaluated for the PHP-FPM user instead of the user running the tool (auto-detected, or set with `--php-user` / `"php_user"` in `.m2perf.json`). See [CHANGELOG](CHANGELOG.md).
>
> **v1.0.4.2:** fewer false positives (OPcache units, kernel minimums, `string|int` parameters, cache wrappers, lazy loading, CDN rate limiting with Fastly), cleaner terminal/HTML/CSV output and a PHP 8.1-safe build. See [CHANGELOG](CHANGELOG.md).
>
> **v1.0.4.1 hotfix:** fixes a crash on stores using Varnish as Full Page Cache (`caching_application=2`). All v1.0.4 users should upgrade (`self-update`).

- **🤖 MCP Server** - `mcp` command exposes analysis, findings, SARIF export and baselines to AI coding agents (Claude Code, Cursor, Copilot) over stdio
- **📉 Baselines & Regression Gates** - `baseline --save/--compare --fail-on-regression` and `review --compare-to` for CI/CD
- **🛡️ SARIF 2.1.0 Export** - findings straight into GitHub Code Scanning
- **📊 Interactive HTML Report** - filter, search, sort and expand findings in a single self-contained file
- **⚙️ `.m2perf.json` Configuration** - disable analyzers, define custom profiles, tune scoring weights, set a minimum score
- **🔍 StaticCodeAnalyzer** - N+1 loops, `cache->save()` without TTL, int-typed params on VARCHAR keys
- **🧭 Context Awareness** - Hyvä, Fastly, Valkey (2.4.8+), Adobe Commerce Cloud L2 cache and config precedence handled like Magento does
- **🩹 Reliability** - intermittent PHAR failures root-caused and fixed, safe fix scripts, one scoring model everywhere

[View Full Changelog →](CHANGELOG.md)

## 🏆 Why Use This Tool?

<table>
<tr>
<td>

### 🚀 Quick Wins
- **Fast Analysis**: Full scan in seconds, even on 150k+ file codebases
- **Actionable Results**: Automated fix scripts included
- **Priority-Based**: Focus on high-impact issues first

</td>
<td>

### 💡 Smart Detection
- **17 Specialized Analyzers**: Each targeting specific areas
- **170+ Finding Rules**: Configuration, code, infrastructure
- **File-Level Tracking**: Know exactly what to fix

</td>
</tr>
<tr>
<td>

### 🛡️ Production Ready
- **Non-Invasive**: Read-only analysis
- **Safe Scripts**: Quoted, reviewed-before-run fix scripts
- **CI/CD Friendly**: Exit codes, SARIF, baselines, `--continue-on-error`

</td>
<td>

### 📈 Measurable Impact
- **Weighted Scoring**: One score across CLI, HTML, baselines and MCP
- **Regression Detection**: Compare every release against a baseline
- **Export Reports**: Document improvements

</td>
</tr>
</table>

## 📦 Installation

### Option 1: Download Pre-built PHAR (Recommended)
```bash
# Download the release PHAR and its checksum
wget https://github.com/PiotrSiejczuk/m2-health-check/raw/v1.0.6.1/m2-health-check.phar
wget https://github.com/PiotrSiejczuk/m2-health-check/raw/v1.0.6.1/m2-health-check.phar.sha256

# Verify integrity (the checksum file also lists the legacy-named copy, which you did not download)
sha256sum -c --ignore-missing m2-health-check.phar.sha256

# Make executable and run from the Magento root
chmod +x m2-health-check.phar
./m2-health-check.phar review --magento-root=/var/www/magento2
```

Requirements: PHP 8.1+ CLI with `json`, `pdo`, `pdo_mysql` (optional: `redis`, `opcache`, `curl`).

### Option 2: Clone Repository
```bash
git clone https://github.com/PiotrSiejczuk/m2-health-check.git
cd m2-health-check
composer install
php bin/m2-health-check.php review --magento-root=/var/www/magento2

# Build your own PHAR
composer dump-autoload --optimize --no-dev
php -d phar.readonly=0 build-phar.php   # -> bin/m2-performance.phar and bin/m2-health-check.phar (+ .sha256 each)
```

## 🚀 Quick Start

`review` (alias of `m2:performance:analyze`) is the default command. The Magento root defaults to the current directory; use `--magento-root` to point elsewhere.

### Basic Analysis
```bash
# Comprehensive performance review
./m2-health-check.phar review --magento-root=/var/www/magento2

# Only high priority findings, with explanations
./m2-health-check.phar review --priority=high --verbose-explanation

# Generate fix scripts (always review before running)
./m2-health-check.phar review --generate-fix

# Non-interactive run on a developer machine (developer-mode aware)
./m2-health-check.phar review --allow-dev-mode -n

# File-permission checks for a given PHP-FPM user (default: auto-detected)
./m2-health-check.phar review --php-user=www-data
```

### Real-time Monitoring
```bash
# Cache metrics (Varnish + Redis/Valkey from env.php)
./m2-health-check.phar cache:monitor --magento-root=/var/www/magento2

# Re-run the analysis every 5 seconds
./m2-health-check.phar review --watch
```

### Self-Update
```bash
./m2-health-check.phar self-update --check   # Check only
./m2-health-check.phar self-update           # Update (SHA-256 verified)
./m2-health-check.phar self-update --rollback
```

Releases ship the PHAR under both names (`m2-health-check.phar`, `m2-performance.phar`) with one `.sha256` each as assets; a PHAR is updated in place with the asset of its own name. `self-update` verifies the checksum before installing and keeps the previous version as `m2-health-check.phar.backup` for `--rollback`.

## 🤖 MCP Server for AI Coding Agents

Run the analyzer suite as an [MCP](https://modelcontextprotocol.io) server over stdio:

```bash
# Claude Code
claude mcp add m2-health-check -- php /path/to/m2-health-check.phar mcp --magento-root=/var/www/magento2
```

| Tool | Purpose |
|------|---------|
| `run_analysis` | Run a profile (`basic`, `full`, `security`) or analyzer subset; returns score, grade, counts, timings |
| `list_analyzers` | Available analyzer identifiers and Adobe Commerce detection |
| `get_recommendations` | Findings from the last run, filterable by `min_priority`, `area`, `limit` |
| `export_sarif` | Write the last run as SARIF 2.1.0 |
| `save_baseline` / `compare_baseline` / `list_baselines` | Regression tracking from inside the agent loop |

Typical agent loop: `run_analysis` → `get_recommendations(min_priority=high)` → fix → `run_analysis` → `compare_baseline`.

## 🔍 Analyzers Overview

| Analyzer | Area id | Focus Area |
|----------|---------|------------|
| **ConfigurationAnalyzer** | `config` | Core Magento settings, cache backends, optimization flags |
| **CacheAnalyzer** | `cache` | FPC, block cache, Varnish, **Fastly CDN detection** |
| **DatabaseAnalyzer** | `database` | Slow queries, indexes, foreign keys, SKU mismatches |
| **ModulesAnalyzer** | `modules` | Disabled modules, problematic extensions, **enabled development/test modules** |
| **CodebaseAnalyzer** | `codebase` | Plugins, preferences, observers, codebase size |
| **StaticCodeAnalyzer** | `static-code` | N+1 patterns, cache writes without TTL, index-bypassing type mismatches, **controllers fetching a request-supplied URL** |
| **FrontendAnalyzer** | `frontend` | Bundling, lazy loading, SVGs, third-party scripts (**Hyvä-aware**) |
| **IndexersAnalyzer** | `indexers` | Indexer modes/state, search engine connectivity |
| **OpCacheAnalyzer** | `opcache` | OPcache sizing, JIT, realpath cache |
| **RedisEnhancedAnalyzer** | `redis` | Redis/**Valkey** sessions & cache, L2 cache, persistence, memory |
| **APIRateLimitingAnalyzer** | `api-security` | API security, rate limiting configuration |
| **SecurityChecklistAnalyzer** | `security` | Permissions, key/certificate/dump files under the docroot, secrets in version control and `config.php`, security headers, admin URL |
| **LayoutCacheAnalyzer** | `layout-cache` | `cacheable="false"` blocks, layout issues |
| **ServerUptimeAnalyzer** | `uptime` | System health, uptime |
| **HttpProtocolAnalyzer** | `protocol` | HTTP/2, HSTS, compression, keep-alive |
| **VarnishPerformanceAnalyzer** | `varnish` | Hit rates, ESI, grace mode (skipped when Fastly is detected) |
| **AdobeCommerceAnalyzer** | `commerce` | Adobe Commerce specific checks (EE / Cloud only) |

`--areas` accepts the ids above plus aliases: `caching` (cache, layout-cache, varnish), `security` (security, api-security), `codebase` (codebase, static-code), `indexing` (indexers), `static`.

## 📊 Performance Scoring System

One weighted model is used everywhere (CLI dashboard, HTML report, baselines, MCP):

1. **Penalty per finding**: High = 10, Medium = 4, Low = 1 (configurable in `.m2perf.json`)
2. **Score** = max(0, 100 - total penalty)
3. **Grade**: A+ (95+), A (90+), B (80+), C (70+), D (60+), F (<60)

Heuristic findings (see [Security review](#-security-review)) cost half (`scoring.heuristic_weight`, default 0.5). Checklist reminders carry no penalty because they are not findings.

> Large estates with many findings saturate at 0 / F. For trend tracking, rely on baseline comparisons (introduced vs resolved issues) - see the [Roadmap](ROADMAP.md) for the planned non-saturating score.

## 🛠️ Automated Fix Generation

`--generate-fix` writes reviewable bash scripts into the current directory:

| Script | Covers |
|--------|--------|
| `fix_magento_config_<ts>.sh` | `bin/magento config:set` commands extracted from findings |
| `fix_system_config_<ts>.sh` | OPcache ini tuning (root), web server config checks |
| `fix_database_issues_<ts>.sh` | Targeted reindex of reported indexers |
| `fix_frontend_performance_<ts>.sh` | Minify/bundling settings (Luma), manual guidance otherwise |
| `fix_varnish_config_<ts>.sh` | Varnish checks (never generated when Fastly is detected) |

`--generate-config` writes only the Magento configuration script.

```bash
./m2-health-check.phar review --generate-fix
less fix_system_config_*.sh   # always review first
sudo bash fix_system_config_*.sh
```

## 📤 Export Formats

One format per run; files are written as `m2_performance_report_<timestamp>.<ext>`.

```bash
./m2-health-check.phar review --export=json      # Full metadata for automation
./m2-health-check.phar review --export=html      # Interactive report for stakeholders
./m2-health-check.phar review --export=csv       # Spreadsheet analysis
./m2-health-check.phar review --export=markdown  # Documentation
./m2-health-check.phar review --export=sarif     # GitHub Code Scanning
```

The HTML report header shows the tool logo and, on the right, the client's logo ("Prepared for"). By default that is the logo the storefront shows on the default store view: a custom theme's `header/logo.phtml` that hard-codes a theme image wins, then the admin logo (Content > Design > Configuration, `design/header/logo_src`), then the theme's `logo_file` layout argument. Logos of stock themes (Magento/*, Hyva/*) are skipped. The image is embedded, so the report stays a single offline file.

```bash
./m2-health-check.phar review --export=html --client-logo=./client-logo.svg  # svg, png, jpg, gif or webp, up to 1 MB
./m2-health-check.phar review --export=html --client-logo=none               # no client logo
```

## 🎯 Analysis Profiles

```bash
./m2-health-check.phar review --profile=basic     # config, cache, redis, opcache, uptime, varnish
./m2-health-check.phar review --profile=full      # all analyzers (default)
./m2-health-check.phar review --profile=security  # security, api-security, modules, static-code (security rules only), uptime
./m2-health-check.phar review --areas=cache,database,redis   # explicit subset
./m2-health-check.phar review --profile=pre-release --config=.m2perf.json   # custom profile
```

## ⚙️ Configuration File (`.m2perf.json`)

Auto-discovered in the Magento root or current directory, or passed with `--config`:

```json
{
  "analyzers": { "disabled": ["uptime"] },
  "profiles": { "pre-release": ["config", "cache", "redis", "database", "static-code"] },
  "scoring": { "high_weight": 10, "medium_weight": 4, "low_weight": 1, "heuristic_weight": 0.5 },
  "thresholds": { "min_score": 70 },
  "php_user": "www-data",
  "docroot": "/var/www/magento2/pub"
}
```

`php_user` is the account PHP-FPM runs as; file-permission checks are evaluated for it (same as `--php-user`). Without it the tool reads it from running php-fpm workers or the pool configuration. If neither works and the tool runs as root, the permission checks are skipped rather than reporting root's view.

`docroot` is the directory the web server serves (same as `--docroot`). Without it the tool reads a nginx/Apache virtual host that references the Magento root; if none is readable it assumes `pub/`, and checks that depend on the assumption are reported as checklist items instead of findings.

## 🛡️ Security review

```bash
./m2-health-check.phar review --profile=security                     # security rules only
./m2-health-check.phar review --profile=security --docroot=/var/www/magento2/pub
./m2-health-check.phar review --profile=security --deep              # no scan limits (large trees)
./m2-health-check.phar review --profile=security --checklist         # also list the reminders
```

| Rule | What it reports | Evidence |
|------|-----------------|----------|
| `SEC-PUB-KEYFILE` | key (`.key`, `.p12`, `.pfx`, `.ppk`), certificate and PEM files inside the docroot; High when a private-key header is found | detected / heuristic |
| *Remove backup files from public directory* | database dumps, `.bak` and `.env` files anywhere in the docroot, archives at its top level | detected |
| `SEC-FILES-ABOVE-DOCROOT-UNVERIFIED` | `composer.json`, `.git` and similar sit above a verified docroot and are not reported; when the docroot is only assumed to be `pub/`, they become this checklist reminder | checklist |
| `SEC-VCS-SECRETS` | `app/etc/env.php`, `auth.json`, `.env`, `*.pem` or `*.key` tracked by git (content is never read) | detected |
| `SEC-CFG-PLAINTEXT` | secret-looking keys (`password`, `secret`, `api_key`, `token`, `private_key`, `access_key`) stored in plain text in `config.php`; values are never printed | heuristic |
| `SEC-MOD-DEV-ENABLED` | enabled test, fixture, mock, debug or demo modules; High when they expose a frontend route or an anonymous web API route | detected |
| `SEC-CTRL-URLFETCH` / `SEC-CTRL-CURL-REDIRECT` | controllers (`app/code` and vendor, excluding `magento/` and admin) that pass request input to `curl`, `file_get_contents`, a SOAP or HTTP client; Medium when a guard is visible | heuristic |
| `CFG-SANDBOX-LIVE` | payment sandbox, test-mode or debug flags on a store in production mode (`config` area: part of `--profile=full`, or add it with `--areas=security,modules,static-code,config`) | detected |

**Evidence classes.** `detected` means a file, config value or database row proves the finding. `heuristic` means a pattern matched and a human must confirm it (labelled in every export, half score weight, never put into fix scripts). `checklist` means nothing was inspected: these reminders are no longer findings, so they do not affect the score, exports, baselines or SARIF; `--checklist` prints them in the terminal.

**Rule IDs.** Every finding has a `rule_id` in the JSON, CSV, Markdown, HTML and SARIF exports. Baselines are keyed by rule ID: a new affected file for an existing rule counts as introduced, fewer files does not count as a regression. Baselines saved by earlier versions still compare on area and title.

**Scan limits.** The public-tree scan stops at 50,000 entries, 5 seconds or depth 5 (`SEC-PUB-SCAN-INCOMPLETE`, Low, when it did); `--deep` lifts the limits and also scans `pub/static`. Symlinks are not followed.

**Gate a vendor upgrade.** Run the security rules before and after `composer update` and fail on anything new:

```bash
./m2-health-check.phar baseline --save=before-upgrade --profile=security
composer update
./m2-health-check.phar baseline --compare=before-upgrade --profile=security --fail-on-regression
./m2-health-check.phar review --profile=security --export=sarif   # details of what changed
```

A newly enabled test module, a new controller that fetches a request-supplied URL or a new key file in the docroot then shows up as an introduced finding and fails the gate.

## 🕰️ Release lifecycle (opt-in, uses the network)

Is the installed Magento release still supported, and does its patch level have open security bulletins? The tool asks the public [magento.watch](https://magento.watch/api) API. It is the only feature that makes a request, so it never runs by default.

```bash
./m2-health-check.phar lifecycle:check --magento-root=/var/www/magento2          # text
./m2-health-check.phar lifecycle:check --magento-root=/var/www/magento2 --format=json
./m2-health-check.phar lifecycle:check --offline                                  # cached answer only
./m2-health-check.phar review --with-lifecycle                                    # adds lifecycle findings to a review
```

| Status | Meaning | `lifecycle:check` exit code |
|--------|---------|-----------------------------|
| `SUPPORTED` | supported line, no open bulletins listed | 0 |
| `OUTDATED_PATCH` | supported line, but this patch level has open bulletins (`LIFECYCLE-OPEN-BULLETINS`) | 1 |
| `EOL` | end of life (`LIFECYCLE-EOL`) | 1 |
| `UNKNOWN` | version not detected or not tracked | 2 |
| `UNAVAILABLE` | network, rate limit or unexpected response | 2 |

- The exact version and distribution (Open Source, Adobe Commerce, Mage-OS) come from `composer.lock`, or `vendor/composer/installed.json`, not from a Composer constraint. No `env.php` or database is needed.
- **A failed lookup is never a healthy result.** `UNKNOWN` and `UNAVAILABLE` are checklist reminders: no score, no export, no baseline entry, but the status line is always printed and the command exits 2.
- Only the distribution and the version are sent, to `https://magento.watch` (fixed host, HTTPS only, no redirects, 5 s timeout, 1 MB cap, response validated field by field). The host also sees the IP address of the machine that runs the tool, so on a production server prefer `--offline` with a cache filled from another machine.
- **magento.watch being slow, down or unreachable never blocks the tool.** The check is off by default, waits at most 5 seconds, and any failure (timeout, DNS, HTTP error, malformed answer, unexpected exception) becomes an `UNAVAILABLE` reminder; the rest of the review runs and its exit code is unchanged.
- Answers are cached for 24 hours in `var/m2-performance/lifecycle` (fallback `~/.m2-performance/lifecycle`); `--offline` uses the cache only. The cache keeps the raw answer and validates it again on every read. A cache directory or file that is a symlink, belongs to another user or is dated in the future is ignored, because `var/` is writable by the web user.
- `review --watch` does not run the lifecycle check (use `lifecycle:check`).
- "Supported line" is not "secure patch level", so the two are reported separately. The newest release of a line is a pointer, not a verified safe target. The tool never applies patches.
- Data: magento.watch (CC BY 4.0); patch and CVE texts keep their own licences. No endorsement or partnership is implied.

## 🔄 Compatibility & Migration

M2 Health Check was **M2 Performance Review Tool** (repository `m2-performance-review`). The old names keep working:

| Surface | Now | Still works |
|---------|-----|-------------|
| Product name | M2 Health Check | - |
| PHAR | `m2-health-check.phar` | `m2-performance.phar` (identical bytes, published with every release) |
| Source entry point | `bin/m2-health-check.php` | `bin/m2-performance.php` |
| Commands, options, exit codes | unchanged (`review`, `baseline`, `self-update`, ...) | - |
| Export keys, default file names | unchanged (`m2_performance_report_<timestamp>.<ext>`) | - |
| Baselines | unchanged (`var/m2-performance/baselines`) | - |
| SARIF tool name, MCP server name | unchanged | - |
| Self-update | each PHAR updates itself in place, with the release asset of its own name | installs of 1.0.5 and older keep updating `m2-performance.phar` |
| Repository | `github.com/PiotrSiejczuk/m2-health-check` | the old URL redirects (web, git, releases); the old name must never be reused for another repository |

- **One visible change:** `--version` and the banner print "M2 Health Check". Scripts that match the old text should match the version number instead.
- **Compatibility window:** the legacy names stay for at least two minor releases and 12 months, whichever is longer. Removal would be announced first; keeping them longer is cheap.
- **Not renamed on purpose:** the Composer package (`piotrsiejczuk/m2-performance-review`), the PHP namespace and the `M2PERFORMANCE_DEBUG` variable. They are not user-facing interfaces and renaming them would only break things.
- **Switching names:** nothing to do. To move a script to the new name, replace `m2-performance.phar` with `m2-health-check.phar`; the two files are the same program.

## 🔁 Baselines & CI/CD Integration

```bash
# Capture the state before a release
./m2-health-check.phar baseline --save=pre-release-2.4.8

# Compare later runs; exit 1 on regression or when score < thresholds.min_score
./m2-health-check.phar baseline --compare=pre-release-2.4.8 --fail-on-regression

# Same comparison inside a normal review
./m2-health-check.phar review --compare-to=pre-release-2.4.8

./m2-health-check.phar baseline --list
```

Baselines are stored in `<magento-root>/var/m2-performance/baselines` (fallback `~/.m2-performance/baselines`). They record the profile and analysis mode; comparing a developer-aware run with a production-focused baseline prints a mismatch warning (use `--allow-dev-mode` on both sides for like-for-like).

```yaml
# GitHub Actions example
- name: Magento performance review
  run: |
    php m2-health-check.phar review -n --continue-on-error --export=sarif
    php m2-health-check.phar baseline -n --compare=main --fail-on-regression
- name: Upload SARIF
  uses: github/codeql-action/upload-sarif@v3
  with:
    sarif_file: .
```

## ⏱️ Benchmark

```bash
./m2-health-check.phar benchmark --url=https://store.example.com \
  --scenarios=homepage,search,cache,database --export=bench.json --format=json
```

Scenarios: `homepage`, `category`, `product`, `search`, `api`, `admin`, `cache`, `database`. The URL defaults to the store's configured base URL. Unreachable or non-2xx/3xx pages are reported as failed, not as fast.

## 🧰 Other Commands

```bash
./m2-health-check.phar generate infra -o infra.tf          # Terraform/Ansible/Docker templates
./m2-health-check.phar generate report -o report.html      # Standalone interactive report
./m2-health-check.phar generate recommendations            # Action plan (AI with --ai-key / OPENAI_API_KEY, rule-based otherwise)
./m2-health-check.phar monitor --port=8080                 # Web dashboard - source install with ReactPHP only
```

## 🐳 Docker Usage

Run the PHAR inside the container that already runs Magento's PHP (it needs `pdo_mysql` and network access to MySQL/Redis):

```bash
# Copy into the PHP container and run from the Magento root
docker cp m2-health-check.phar <php-container>:/var/www/html/
docker exec -it <php-container> php m2-health-check.phar review --magento-root=/var/www/html

# docker compose / markshust/docker-magento style wrappers
docker compose exec phpfpm php m2-health-check.phar review -n --allow-dev-mode
```

An official image is on the [Roadmap](ROADMAP.md).

## 🔧 Advanced Features

### Developer Mode Awareness
In developer mode the tool asks whether to run a developer-mode aware analysis (or use `--allow-dev-mode` / `-n`):
- Skips production-only optimizations in dev mode
- Provides environment-specific suggestions
- `MAGE_MODE` environment variable overrides `env.php`, exactly like Magento

### Resilient Runs
`--continue-on-error` turns a failing analyzer (e.g. Redis or MySQL unreachable) into a finding instead of aborting the run.

### Execution Notes
- `--async` is reserved: analyzers currently run sequentially (parallel execution is on the roadmap).
- Update checks run at most once a day, only in interactive sessions (never in CI, pipes or MCP).

## 📈 Performance Metrics

### Typical Issues Found
- **Configuration**: 10-15 suboptimal settings
- **Caching**: 3-5 cache configuration issues
- **Database**: 5-10 index/query problems
- **Frontend**: 8-12 optimization opportunities
- **Security**: 2-4 security recommendations

### Expected Improvements
After implementing recommended fixes:
- **Page Load Time**: 20-35% reduction
- **Server Response Time**: 15-25% improvement
- **Database Query Time**: 30-40% optimization
- **Cache Hit Rate**: 10-20% increase

## 🧪 Testing & Compatibility

### Tested Environments
- **PHP**: 8.1 - 8.4
- **Magento / Adobe Commerce**: 2.4.x, validated on 2.4.8 (Cloud & on-premise layouts)
- **Themes**: Luma, Hyvä (incl. Hyvä Checkout)
- **Cache**: Redis 6.x/7.x, Valkey (2.4.8+), L2 `RemoteSynchronizedCache`, Varnish 6.x/7.x, **Fastly CDN**
- **Search**: OpenSearch, Elasticsearch
- **OS**: Ubuntu 20.04/22.04/24.04, RHEL 8/9, macOS, Docker / WSL2

## 🤝 Contributing

We welcome contributions! Areas of focus:

1. **New Analyzers**: GraphQL, PWA, B2B modules
2. **Cloud Platforms**: AWS, GCP, Azure specific checks
3. **Fix Generators**: Additional automated fixes
4. **Integrations**: Monitoring tools, APM services

Open an issue or pull request on GitHub.

## 📚 Documentation

- [Changelog](CHANGELOG.md) - Detailed version history
- [Roadmap](ROADMAP.md) - Future development plans
- [Project Structure](PROJECT_STRUCTURE.md) - Code layout and extension points

## 📄 License

GPL v3 License - see [LICENSE](LICENSE) file for details.

## 🙏 Acknowledgments

- Magento/Adobe Commerce Community
- Contributors and testers
- Performance optimization experts who provided feedback

## 📧 Contact & Support

- **GitHub Issues**: Bug reports and feature requests
- **Email**: piotr.siejczuk@gmail.com
- **LinkedIn**: [Piotr Siejczuk](https://www.linkedin.com/in/piotrsiejczuk/)

---

<div align="center">

**Made with ❤️ for the Magento Community**

If you find this tool helpful, please ⭐ star the repository!

</div>
