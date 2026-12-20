# M2 Health Check - Roadmap

## Current Status: v1.0.6.1
v1.0.6.1: report header logo and footer link, CVE plural. v1.0.6 M2 Health Check: compatible rename (same build under `m2-health-check.phar` and `m2-performance.phar`), opt-in release lifecycle check (magento.watch).

v1.0.5 security release (rule IDs and evidence classes, checklist tier, docroot-aware exposure checks, key/dump/secret/dev-module/URL-fetch/sandbox checks, CI and a fixture suite).

v1.0.4 feature release (v1.0.4.1 hotfix: Varnish full page cache crash; v1.0.4.2: false-positive and output fixes; v1.0.4.3: file permissions checked as the PHP-FPM user; v1.0.4.4: self-update exit status; v1.0.4.5: HTML report branding and client logo): MCP server, baselines & regression gates, SARIF export, interactive HTML report,
`.m2perf.json` configuration, StaticCodeAnalyzer, Hyvä / Fastly / Valkey / Adobe Commerce Cloud awareness,
plus a full validation pass of every command in Developer and Production mode.

---

## Potential Roadmap Flow

Phases are ordered by dependency, not by calendar. Each phase ends with a **gate**: continue, pivot or kill
the remaining scope based on evidence (usage signal, false-positive rate, maintenance cost).

```
Phase 0  Release hygiene & trust      ->  v1.0.5 (CI, fixtures), v1.0.6 (rest)
Phase 1  Signal quality               ->  v1.1
Phase 2  Execution & runtime          ->  v1.2
Phase 3  Ecosystem & AI integration   ->  v2.0
```

### Phase 0 - Release Hygiene & Trust (v1.0.5 / v1.0.6) - prerequisite for everything else
Done in v1.0.5: GitHub Actions CI (lint, fixture suite on PHP 8.1 / 8.4, PHAR build and smoke test), a dependency-free fixture suite, removal of the unused `SecurityCommandGenerator`. The rest moves to v1.0.6.

Without automated builds and tests every analyzer change risks silent regressions (the 1.0.4 validation
pass found 20+ defects that only manual end-to-end runs revealed).

- **CI pipeline (GitHub Actions)**: lint, fixture suite and PHAR build on every PR - done in v1.0.5; PHPStan and PHPUnit remain
- **Release automation**: build and attach `m2-performance.phar` + `m2-performance.phar.sha256` from CI on tag
  (attached by hand for v1.0.4.1 onwards; self-update prefers release assets and verifies SHA-256)
- **Unit test suite**: AnalysisRunner, BaselineManager, StoreContext, EnhancedConfigLoader precedence,
  fix-script generators (bash `-n` + shellcheck on generated output)
- **Fixture Magento roots**: Luma/on-prem + Varnish, Hyvä + Fastly, Adobe Commerce Cloud (L2 cache), Valkey 2.4.8
  (the v1.0.4 Varnish crash slipped through because only a Fastly store was in the matrix)
- **End-to-end smoke matrix**: every command x Developer/Production mode (the 1.0.4 manual matrix, automated),
  including a real `self-update` + `--rollback` (the "failed!" exit status fixed in v1.0.4.4 shipped because only
  `--check` was exercised)
- **Cleanup**: retire remaining legacy paths (static HTML generator in `generate`, duplicated update-check logic)

**Gate:** CI green on all fixture stacks; zero known false positives on the "clean" fixture.

### Phase 1 - Signal Quality (v1.1)
Make every finding trustworthy and every score meaningful.

- **Informational tier**: positive detections ("Fastly detected", "Hyvä detected") stop counting as issues,
  stop landing in fix scripts and SARIF
- **Score v2 (non-saturating)**: per-area capped penalties so large estates do not flatten at 0 / F;
  keeps trend value for baselines
- **Stable rule IDs** per finding - done in v1.0.5 (still to do: explicit IDs for the remaining analyzers; most findings use the derived `m2perf.<area>.<title>` form)
- **SARIF locations**: real file/line anchors only (module-name "files" and config findings mapped to
  `app/etc/config.php` / `env.php` regions instead of placeholder URIs)
- **Fix scripts**: locate the loaded OPcache ini via `php --ini` instead of Debian `/etc/php/<ver>` paths
- **`review --fail-below=<score>`** exit code (today the gate lives in `baseline --fail-on-regression`)
- **Multiple export formats per run** (`--export=json,html,sarif`), input validation for `--priority`
- **Terminal UX**: wrapped table columns, compact mode for CI logs
- **False-positive sweep** across analyzers using the Phase 0 fixtures (e.g. config precedence,
  multi-website base URLs, Cloud-managed settings). Open sources found in the v1.0.4.2 real-store run:
  OPcache checks read the CLI SAPI instead of PHP-FPM; file-permission checks read the CLI user (#8 - fixed
  in v1.0.4.3); Nginx-based checks
  (rate limiting, HSTS, security headers) report "missing" when the web server runs in another container or
  behind a CDN; the sensitive-files check counts files outside the `pub/` docroot; generic checklist items
  (API user restrictions, OAuth review, SSL) are rated High

**Gate:** fewer than 5% findings dismissed as false positives in real-store runs; otherwise pivot to
fixing detection before adding new analyzers.

### Phase 2 - Execution & Runtime (v1.2)
- **Real parallel execution** for `--async` (isolated worker processes per analyzer; no `pcntl_fork`
  inside the PHAR - shared file descriptors corrupt archive reads)
- **Monitoring dashboard decision**: bundle ReactPHP into the PHAR or retire `monitor` in favour of
  `cache:monitor` + exports (kill/pivot gate on usage)
- **Benchmark realism**: URL discovery from sitemap / category tree instead of sample-data paths,
  authenticated REST scenario (integration token), percentile reporting
- **Synthetic load testing integration (k6)**: crawler-driven scenarios with results fed into the report
- **Machine-readable `cache:monitor`** output for dashboards

**Gate:** benchmark and load-test numbers reproducible within +/-10% across runs on the same stack.

### Phase 3 - Ecosystem & AI Integration (v2.0)
- **MCP expansion**: resources (latest report, baselines), prompts (guided remediation),
  fix-suggestion tool with write-guarded apply
- **APM correlation**: map findings to real transaction cost (New Relic / Datadog) to rank by impact
- **Plugin architecture** for custom analyzers and fix generators
- **Official Docker image** (ghcr.io) with `pdo_mysql`, `redis`, `opcache`
- **Cloud-provider checks**: AWS (ElastiCache, RDS, CloudFront), GCP, Azure, Kubernetes

**Gate:** external adoption signal (CI integrations, MCP installs, community analyzers) before investing
in a REST API / SaaS surface.

---

## Backlog - Exploratory (unscheduled)

- **Security compliance packs**: PCI DSS, GDPR, custom rule sets
- **Advanced analytics**: anomaly detection, capacity planning, cost optimization
- **Static analysis bridges**: PHPStan / Psalm rule packs for Magento performance anti-patterns
- **Git hooks** for pre-merge performance regression checks
- **Interactive help**: `explain --issue=<rule-id>` with impact estimates

---

## Completed Features

### v1.0.6
✅ **M2 Health Check** rebrand with legacy names kept (PHAR, source entry point, `review`, exit codes, export keys and file names), per-name self-update asset selection, compatibility test suite
✅ **Release lifecycle check** (`lifecycle:check`, `review --with-lifecycle`) against magento.watch: opt-in, exact installed version, never green on a failed lookup

### v1.0.5
✅ **Rule IDs and evidence classes** (`detected` / `heuristic` / `checklist`), checklist reminders out of the findings list, baselines keyed by rule ID
✅ **Docroot-aware exposure checks** (`--docroot`, vhost detection), key / certificate / dump files under the docroot, secrets in git and plain text in `config.php`
✅ **Enabled dev/test modules**, **controllers fetching a request-supplied URL**, **payment sandbox/debug flags on a live store**
✅ **CI** (fixtures on PHP 8.1 / 8.4, PHAR smoke test) and `tests/run-fixtures.php`; `SecurityCommandGenerator` removed

### v1.0.4.5
✅ **HTML report branding**: tool logo (light/dark, icon-only below 480 px) and client logo - `--client-logo=<file>|none`, by default the storefront logo of the default store view (custom theme template, admin logo, layout `logo_file`)

### v1.0.4.4
✅ **Self-update**: exit code 0 and success message after an update (reported "failed!" since v1.0.4); PHAR + checksum attached as release assets for v1.0.4.1 - v1.0.4.4

### v1.0.4.3
✅ **Signal quality**: file-permission checks evaluated for the PHP-FPM user (auto-detected, `--php-user`, `"php_user"`), POSIX ACL aware; skipped with a notice when running as root without a known PHP-FPM user (#8)

### v1.0.4.2
✅ **Signal quality**: 5 false-positive findings removed (42 to 37 on a real store) and noise cut in the OPcache and kernel checks (OPcache units, kernel minimums, `string|int` params, cache wrappers, lazy loading, Fastly-aware CDN rate limiting)
✅ **Output**: single export hint per finding, readable HTML metadata, emoji-free CSV, `.md` markdown export
✅ **Build**: dependencies resolved for PHP 8.1 (`config.platform.php`)

### v1.0.4.1
✅ **Hotfix**: Varnish full page cache crash; release PHAR built from the tagged source

### v1.0.4
✅ **MCP server** for AI coding agents (7 tools over stdio)
✅ **Baselines & regression detection** with CI gates and mode/profile mismatch warnings
✅ **SARIF 2.1.0 export** and **interactive HTML report**
✅ **Configuration file** (`.m2perf.json`): disabled analyzers, custom profiles, scoring weights, min score
✅ **Continue-on-error** execution (graceful degradation per analyzer)
✅ **StaticCodeAnalyzer** (N+1, cache writes without TTL, index-bypassing type mismatches)
✅ **Context awareness**: Hyvä, Fastly, Valkey, Adobe Commerce Cloud L2 cache, Magento config precedence
✅ **Unified scoring** across CLI, HTML, baselines and MCP
✅ **Safe self-update** (SHA-256 verification, no background fork)

### v1.0.3
✅ **Enhanced CDN Detection** - multi-method Fastly detection, CDN-aware recommendations
✅ **Improved Configuration Loading** - EnhancedConfigLoader with fallback mechanisms

---

## Community & Ecosystem Goals

### **Short Term (v1.1)**
- [ ] Contribution guidelines and developer documentation
- [ ] Integration with popular Magento agencies and hosting providers
- [ ] Performance optimization training materials

### **Medium Term (v1.2)**
- [ ] Magento Marketplace listing
- [ ] Conference presentations and workshops
- [ ] Case studies and success stories
- [ ] Partner program with hosting providers

### **Long Term (v2.0+)**
- [ ] Community plugin marketplace
- [ ] Deeper Adobe Commerce Cloud integration
- [ ] Certification program for Magento performance optimization

---

## Technical Debt & Maintenance

### **Ongoing Priorities**
- **Code Quality**: PSR-12, PHPStan, growing unit test coverage (Phase 0)
- **Documentation**: Keep README, examples and CHANGELOG current with every release
- **Performance**: Full analysis should stay under 5 seconds on a 150k-file codebase
- **Compatibility**: PHP 8.1+ and Magento 2.4.x
- **Security**: Regular dependency updates, checksummed releases

### **Breaking Changes Policy**
- Major versions (v2.x) may include breaking changes with a deprecation notice in the prior minor release
- Minor and patch versions (v1.x) maintain backward compatibility
- Configuration file format changes include migration notes

---

## Success Metrics

### **v1.0.5 Goals**
- CI pipeline green on every merge; releases ship PHAR + checksum assets
- URL-fetch scan false-positive rate re-measured on more real stores before it leaves the heuristic class
- Zero critical error reports from production usage

### **v1.1 Goals**
- Less than 5% false-positive rate on real-store runs
- Score v2 adopted by baselines without breaking existing comparisons

### **v1.2 Goals**
- Parallel execution at least 2x faster on the full profile
- Reproducible benchmark / load-test results

### **v2.0 Goals**
- Measurable MCP and CI/CD adoption
- First community-contributed analyzers

---

## Contributing

We welcome contributions! Priority areas for community involvement:

1. **New Analyzers**: GraphQL, PWA, B2B modules
2. **Cloud Provider Support**: Platform-specific optimizations
3. **Integration Development**: APIs, webhooks, and third-party tools
4. **Documentation**: Tutorials, best practices, and case studies
5. **Testing**: Real-world testing across different environments

Open an issue or pull request on GitHub.

---

## Feedback & Feature Requests

- **GitHub Issues**: Bug reports and feature requests
- **Discussions**: General questions and community discussions
- **Email**: piotr.siejczuk@gmail.com for enterprise features
- **Slack**: Join our community workspace for real-time discussions
