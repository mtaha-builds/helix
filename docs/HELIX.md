# Helix — platform contract

Helix is site care for WordPress. This file is the **extension contract as implemented**. Every
feature builds against it; nothing here changes without updating this file.

- Plugin file `helix.php`, text domain `helix`, version `2.0.0`, WP 6.2+, PHP 7.4 (no `match`, `?->`,
  named args, union/mixed types, enums, readonly).
- Namespace `Helix\` (PSR-4 → `includes/`). Constants `HELIX_VERSION`, `HELIX_DB_VERSION` (3),
  `HELIX_FILE`, `HELIX_DIR`, `HELIX_URL`, `HELIX_PREFIX` (`HLX`).
- Tables `{$wpdb->prefix}hlx_*`; options / transients / cron hooks `helix_*`; capability
  `helix_manage`; REST namespace `helix/v1`; admin menu slug `helix`; JS `window.helixData`, mount
  `#helix-root`; CSS `.hlx-` (features `.hlx-f-<id>`); issue numbers `HLX-{TYPE}-%06d`.

## 1. Features (PHP)

A feature is a folder `includes/Features/<Studly>/` with `Feature.php` declaring
`class Helix\Features\<Studly>\Feature`. Folders that start with `_` are never loaded
(`includes/Features/_Example/` is the reference copy). Other classes of the feature live in the
same folder (`Helix\Features\<Studly>\Something` → `includes/Features/<Studly>/Something.php`).

```php
interface Helix\Features\Feature {
    public function id();                     // 'seo' (sanitize_key)
    public function title();
    public function tier();                   // 'core' | 'early-access'
    public function description();
    public function settings_defaults(): array; // 'enabled' => true is implied
    public function schema(): array;          // CREATE TABLE ... with {prefix} and {charset}
    public function register(): void;         // hooks; only called when enabled
    public function modules(): array;         // Helix\Diagnostics\Module instances
    public function knowledge(): array;       // code => KB entry
}
abstract class Helix\Features\BaseFeature implements Feature
    // defaults for everything but id()/title(), plus:
    settings(): array            // stored values merged with defaults (+ enabled)
    setting( $key, $fallback )
    update_settings( array ): array   // unknown keys dropped, values coerced to the default's type
    enabled(): bool
    table( $name ): string       // {$wpdb->prefix}hlx_<name>
```

`Helix\Features\FeatureRegistry` (booted from `Plugin::boot()` on `plugins_loaded`):

| Method | What |
| --- | --- |
| `all()` | discover + instantiate every feature (enabled or not) |
| `get( $id )`, `enabled()`, `is_enabled( $id )` | `features.<id>.enabled` (default true), filter `helix_feature_enabled( $enabled, $id )` |
| `boot()` | calls `register()` of enabled features; hooks `maybe_install` on `admin_init` |
| `maybe_install( $force )` | runs `dbDelta` when the md5 of all feature schemas (+DB version) changed (option `helix_features_schema`); also run on activation |
| `modules()` | merged into `ModuleRegistry::all()` → they join the main scan |
| `load_knowledge()` | lazy, merged into the Knowledge registry |
| `tables()` | feature table names (uninstall, multisite drop) |
| `describe( $with_settings )` | `[ id, title, tier, description, enabled, error, settings? ]` |
| `errors()` | features that threw (caught, logged with WP_DEBUG, skipped) |

Schema tokens: `{prefix}` = `$wpdb->prefix . 'hlx_'`, `{charset}` = `$wpdb->get_charset_collate()`.
Name feature tables `{prefix}<feature>_<thing>`. Use dbDelta format (two spaces before
`PRIMARY KEY  (id)`, one column per line).

Feature settings live in option `helix_features` (`id => array`) via
`Settings::feature( $id, $defaults )` / `Settings::update_feature( $id, $values, $defaults )`; action
`helix_feature_settings_updated( $id, $settings )`.

### Production rules for `register()`

Helix must also run safely on managed hosts such as **WordPress.com (Atomic)**. In `register()`:
register admin / REST / cron hooks only; nothing on public pages unless an opt-in setting is on
(then < 3 KB gzip, async, sampled). No writes outside your own `hlx_` tables, `helix_*` options and
`wp-content/uploads/helix-*`. Read-only by default; destructive actions need an explicit user click
and must be reversible or previewed. Use `Http::is_wpcom()` to make host-managed things informational.

## 2. Diagnostics, findings and pillars

`Helix\Diagnostics\Module` (abstract): `slug()` (= finding category), `label()`, `description()`,
`checks(): [ slug => title ]`, `run( $check, ScanContext $ctx ): CheckResult`. Helpers
`$this->result( $check )`, `$this->finding( $check, $severity, $title )`, `$this->unknown_check()`.
Add findings with `$result->finding( Finding )`.

`Finding` fluent API: `type()`, `pillar()`, `confidence()`, `description()`, `evidence()`,
`recommendation([what, why, impact, how, current, suggested, where, priority, developer_required,
hosting_access])`, `source()`, `fingerprint_parts()`, `occurrences()`, `check()`.

Severities: `critical | high | medium | low | info`. Confidence: `confirmed | likely | possible |
informational` — label heuristics honestly (`possible`, "estimated").

**Pillars** (`Helix\Diagnostics\Pillars::ALL`): `security, performance, reliability, seo,
accessibility, content, maintenance`. Every finding carries `pillar`:
explicit `->pillar()` wins, else `Pillars::CHECK['category.check']`, else `Pillars::CATEGORY`, else
the category itself if it is a pillar name, else `reliability`. Filter
`helix_finding_pillar( $pillar, $category, $check )`. Stored in `hlx_issues.pillar`, returned by
the issues REST API, `Pillars::labels()` is in `helixData.pillars`.

**Host adaptation** (`Helix\Diagnostics\HostAdapter::adapt()`, applied in `Finding::to_array()`):
on WordPress.com, host-managed checks (`HostAdapter::WPCOM_MANAGED`: core updates, PHP/server,
caching, SSL, file integrity, ...) become `severity: info`, `confidence: informational`,
`host_managed: true`, `original_severity` kept, with a note. XML-RPC is never recommended for
disabling while Jetpack is active (any host).

## 3. Knowledge

```php
Helix\Knowledge\Registry::add( $code, [
  'title', 'summary', 'why', 'steps' => [], 'snippet', 'snippet_lang',
  'docs' => [ [ label, url ] ], 'effort' => 'minutes|hour|day',
  'impact' => 'low|medium|high', 'pillar' => <pillar>,
] );
Registry::get( $code ); Registry::all();   // filter helix_knowledge
```
Codes: lowercase `[a-z0-9_.:-]`, convention `<feature>.<check>` (e.g. `seo.missing_title`). Prefer
returning entries from `Feature::knowledge()`.

## 4. Events, notifications, jobs

**Events** — `Helix\Core\Events::emit( $type, $severity, $title, array $data )` stores in
`hlx_activity` (redacted, capped at 5000 rows) and fires `do_action( 'helix_event', $event )` with
`[ id, type, severity, title, data, user_id, created_at ]`. Query `Events::query([type (prefix),
severity, since, page, per_page])`.

Event types emitted by core: `scan.started`, `scan.completed`, `scan.cancelled`, `issue.opened`,
`issue.status`, `settings.updated`, `feature.toggled`, `job.started`, `job.completed`, `job.failed`.
Features use `<feature>.<event>` (e.g. `uptime.down`, `audit.login`).

**Notifications (bell)** — `Helix\Core\Notifications::add([ type, severity, title, body, link,
user_id (0 = all managers), dedupe ])`: same dedupe key within 24 h is ignored, capped at 500, read
state per user. `for_user( $uid )` → `{ items, unread }`; `mark_read( $uid, $ids|null )`. Never sends
mail (email alerts are `Monitoring\NotificationManager`, off by default).

**Jobs** — resumable background work:
```php
Jobs::register( 'seo_crawl', function ( $cursor, array $args, float $deadline, array $row ) {
    // work until microtime( true ) >= $deadline
    return [ 'cursor' => $next, 'done' => false, 'progress' => 10, 'total' => 100,
             'message' => '', 'result' => null ];
} );                                    // in Feature::register()
$id = Jobs::start( 'seo_crawl', $args ); // one queued/running per type by default
Jobs::status( $id ); Jobs::cancel( $id ); Jobs::tick( $id, $budget );
```
Cron hook `helix_job_tick` runs a ~20 s pass every ~30 s (throttled); the UI can drive it faster
with `POST helix/v1/jobs/<id>/tick` (~8 s budget). A per-job transient lock prevents overlap.
Status shape: `{ id, type, status: queued|running|done|failed|cancelled, progress, total, percent,
message, result, started_at, updated_at, finished_at }`.

## 5. HTTP helpers

`Helix\Helpers\Http`:
- `Http::loopback( $path, $args )` — same-site request; adds a random `hlx_nc` query arg and
  `Cache-Control: no-cache` (bypasses WP.com / CDN edge caches), header `X-Helix-Scan: 1`. 401/403
  from host protection come back as `ok=false, code=401|403` — treat as "could not test", not as a
  site failure.
- `Http::external( $url, $args )` — only when setting `external_checks` is on (else
  `error: external_disabled`). Disclose every external call in the UI.
- `Http::is_local()`, `Http::is_wpcom()` (`IS_ATOMIC`, `WPCOMSH_VERSION`, `ATOMIC_SITE_ID`,
  `IS_WPCOM`; filter `helix_is_wpcom`).
- Result shape `{ ok, code, headers, body, time_ms, ttfb_ms, error }`.
- Scan modules keep using `new Http( $scan_id )` → `loopback_request()` / `remote()` (per-scan cache).

## 6. REST

Base classes: `Helix\Rest\RestController` (namespace, `permission()` = `helix_manage`,
`pagination_args()`, `list_response()`, `respond()` with `Cache-Control: no-store`) and, for
features, `Helix\Rest\Controller` with `route( $path, $methods, $callback, $args, $permission =
null )`, `ok( $data )`, `error( $code, $message, $status )`. Register from `Feature::register()`:
`add_action( 'rest_api_init', [ new MyController(), 'register_routes' ] );`

Conventions: every route has a real permission callback (`helix_manage`); only explicitly public,
validated, rate-limited ingest / hub-child routes may differ. Cookie auth needs the `wp_rest`
nonce (`helixData.nonce`). Lists return `{ items, total, page, per_page, pages }` + `X-WP-Total`.
Errors are `WP_Error` with `status`. Logged-out → 401, logged-in without cap → 403.

Platform routes (`Helix\Rest\PlatformController`):

| Route | |
| --- | --- |
| `GET features` | `{ items: [ { id, title, tier, description, enabled, error, settings } ] }` |
| `POST features/<id>` | body `{ enabled?, settings?: {} }` → the feature row; emits `feature.toggled` |
| `GET knowledge[?code=]` | `{ items }` or one entry (404 if unknown) |
| `GET notifications` | `{ items, unread }` |
| `POST notifications` / `POST notifications/read` | `{ ids?: int[], all?: bool }` → `{ marked, items, unread }` |
| `GET jobs/<id>` · `POST jobs/<id>/tick` · `POST jobs/<id>/cancel` | job status |
| `GET events` | `?type=&severity=&since=&page=&per_page=` → list |
| `GET / POST me/preferences` | `{ onboarding_done, theme: auto|light|dark, dismissed_tips[], density: comfortable|compact, pinned[], extra{} (≤ 8 KB) }`, partial POST; stored in `hlx_prefs` (never user meta) |

Existing core routes: overview, scans, modules, issues, settings, snapshots, reports, monitoring,
errors, tools (see docs/ARCHITECTURE.md).

## 7. Settings

`Helix\Core\Settings` (option `helix_settings`): `all()`, `get( $key )`, `set( $key, $value )`,
`update( array )`, `feature()`, `update_feature()`. Keys: `external_checks`, `capture_php_errors`,
`capture_js_errors`, `log_max_mb`, `retention_days`, `max_snapshots`, `share_links_enabled`,
`share_link_hours`, `redact_emails`, `monitoring_enabled`, `schedule_daily`, `schedule_weekly`,
`alert_emails`, `alert_min_severity`, `alert_throttle_hours`, `disk_threshold_mb`,
`db_growth_percent`, `delete_data_on_uninstall` (default **off**), `appearance` (auto|light|dark).
Action `helix_settings_updated`.

Uninstall: keeps data unless `delete_data_on_uninstall` is on; then drops every
`{prefix}hlx_*` table (core + features) and `helix_*` options/transients; always clears `helix_*` cron.

## 8. Shared filters

- `helix_pillar_metrics` — features add per-pillar metrics for the rating.
- `helix_report_sections` — features add report sections.
- `helix_component_vulnerabilities` — vulnerability data per component.
- `helix_modules`, `helix_knowledge`, `helix_feature_enabled`, `helix_feature_dirs`,
  `helix_finding_pillar`, `helix_is_wpcom`, `helix_white_label`.

## 9. Frontend boot data

`window.helixData = { restNamespace, restUrl, nonce, buildUrl, adminUrl, page, pages, siteName,
siteUrl, site{name,url}, user{id,name,avatar}, userId, version, appearance, features[{id,title,tier,
enabled}], whiteLabel{enabled,name,logo,accent}, host{wpcom,local}, pillars, settings, locale }`.
Enqueued only on Helix screens (`includes/Admin/Assets.php`, owned by Design). Frontend feature
contract (`assets/src/features/<id>/index.js`) is documented in `assets/src/features/README.md`.

## 10. Test harness

- PHP: `require '/path/to/wordpress/wp-load.php'; wp_set_current_user( 1 ); // an administrator`
  then `do_action( 'rest_api_init' ); rest_do_request( new WP_REST_Request( 'GET', '/helix/v1/...' ) );`.
  Always `add_filter( 'pre_wp_mail', '__return_false' );` first. Logged-out check: `wp_set_current_user( 0 )`.
- Browser: cookies from PHP `wp_generate_auth_cookie( 2, time() + 3600, 'logged_in' )` and
  `(..., 'auth')`, set `wordpress_logged_in_<COOKIEHASH>` and `wordpress_<COOKIEHASH>` (path `/`,
  domain `localhost`) in puppeteer (headless, no userDataDir, always close).
- Locks (shared machine): `until mkdir <scratchpad>/helix/locks/browser 2>/dev/null; do sleep 5; done`
  before a browser session, `.../locks/build` before webpack; `rmdir` when done; keep < 4 min.
- Temporary test features: create `includes/Features/<Name>/Feature.php`, call
  `FeatureRegistry::maybe_install()`, assert, then delete the folder, its table and its
  `helix_features` entry.
- Plugin junction: `wp-content/plugins/helix` → repo. Remove a junction only with
  `cmd //c rmdir "C:\path\to\junction"` (never `rm -rf`).
