# Stethoscope — product requirements

Stethoscope is a complete WordPress diagnostics, bug-detection, security-audit, performance and
support-reporting plugin. It is a full rebuild of "WP Support Snapshot" by Muhammad Taha
(GPL-3.0). Audience: developers, agencies, support teams, site owners.

Two responsibilities:
1. **Diagnostics** — inspect the installation; find errors, bugs, configuration problems,
   performance bottlenecks and potential security risks.
2. **Support reporting** — organise findings into numbered, structured snapshots that can be
   reviewed, compared, downloaded and shared securely.

## Non-negotiable principles

- WordPress coding standards; secure, maintainable, object-oriented PHP (7.4+); WordPress APIs.
- `$wpdb->prepare()` for every dynamic query; validate, sanitise, escape everything.
- Capability check on every admin action and REST route; nonces on every state change.
- **Read-only by default.** Never deactivate plugins/themes, delete records/files/events/media,
  repair/optimise tables, or change settings automatically.
- Never claim an unverified condition is a confirmed vulnerability. Distinguish confirmed error /
  potential risk / warning / informational. Every finding carries a **confidence**:
  `confirmed` (directly verified), `likely` (strong evidence), `possible` (needs manual
  investigation), `informational` (observation only).
- Where a check cannot run reliably, report it as `skip` / `na` with a limitation note. Never
  present an empty log as proof the site is bug-free. Never claim Lighthouse / Core Web Vitals
  scores. Never claim complete malware protection.
- No expensive scans on normal page loads. Scans run in resumable batches; the admin UI never
  freezes. WP-Cron is not treated as a real-time scheduler.
- Optional integrations (WooCommerce, SMTP plugins…) are `na` when absent, not failures.
- Multisite compatible. Pagination for large data sets. Indexed queries.
- No unnecessary dependencies. No external transmission of site data without explicit consent.
  (Fetching public reference data such as core checksums or plugin info, which WordPress core
  itself does, is allowed and can be switched off in Settings → "External reference checks".)
- Never collect, display or store passwords, password hashes, cookies, session tokens, API keys,
  DB passwords, salts, SMTP passwords, private keys, Authorization headers.
- Redact sensitive values before storing or exporting — including values embedded inside error
  messages, URLs, configuration values and log entries. Avoid absolute server paths (show paths
  relative to the WordPress root).
- Accessibility: keyboard operable, screen-reader labels, visible focus, sufficient contrast,
  severity never communicated by colour alone, `prefers-reduced-motion` respected.

## Dashboard (must "wow")

Website overview: site name, URL, WordPress version, PHP version, active theme, active plugin
count, server environment, last snapshot date, last scan, current health status.

Summary cards: Overall health · Critical issues · Errors · Warnings · Security · Performance ·
Updates · Passed checks.

15 diagnostic categories, each with status, issue count, last scan date and "View findings":
WordPress core · Server & PHP · Plugins · Themes · Database · Security · Performance ·
Errors & logs · Files & permissions · Cron & scheduled tasks · REST API & integrations ·
Media & storage · Email & communication · Site configuration · Compatibility & dependencies.

Admin menu: Dashboard · Run Diagnostics · Issues & Errors · Security Audit · Performance ·
Database · Snapshot History · Reports & Exports · Monitoring & Alerts · Settings.

User can: start a full scan, start a category scan, view current issues, filter by severity,
search by issue ID, open issue details, mark resolved / false positive / other statuses, compare
snapshots, export a report, configure monitoring. Progress indicator shows completed, failed and
skipped checks. Each module runs independently.

## Diagnostic modules (each independent)

### 1. WordPress core (`core`)
Version; outdated?; core update available; installation paths (relative); Site URL vs Home URL
consistency; HTTPS; multisite; WP_DEBUG / WP_DEBUG_DISPLAY / WP_DEBUG_LOG / SCRIPT_DEBUG /
SAVEQUERIES (debug display on production = finding); automatic update configuration; WP memory
limits (WP_MEMORY_LIMIT, WP_MAX_MEMORY_LIMIT); max execution time; max upload size; permalinks;
REST API availability; XML-RPC; WP-Cron configuration; important constants (DISALLOW_FILE_EDIT,
DISALLOW_FILE_MODS, WP_ENVIRONMENT_TYPE, FORCE_SSL_ADMIN, WP_CACHE, WP_POST_REVISIONS,
EMPTY_TRASH_DAYS, CONCATENATE_SCRIPTS…). Also run WordPress Site Health *direct* tests and map
their results (good → pass, recommended → low/medium, critical → high). Never change settings.

### 2. PHP & server (`server`)
PHP version (supported/EOL), SAPI, memory_limit, max_execution_time, max_input_time,
max_input_vars, upload_max_filesize, post_max_size, OPcache status, extensions, disabled
functions, error_reporting/display_errors/log_errors, timezone, php.ini location (admin view only,
redacted in exports). Required extensions: mysqli, curl, json, mbstring, openssl, zip, gd or
imagick, xml, fileinfo, sodium (where available). Server software (Apache/Nginx/LiteSpeed/other),
OS family, DB server version, disk space (where exposed), temp dir availability, writable dirs,
SSL certificate availability + expiry (where reliably testable; skip on local). Findings:
unsupported PHP, missing extension, low memory, upload restrictions, OPcache off, low disk,
temp dir unavailable, config mismatch (e.g. upload_max_filesize > post_max_size).

### 3. Plugins (`plugins`)
Inventory per plugin: name, slug, version, author, active/inactive, network-active, update
available + new version, directory, Requires PHP, Requires at least, Tested up to, last updated
(wp.org, optional), must-use plugins and drop-ins. Health: inactive plugins, updates available,
missing files (active entry with no file), cannot be loaded, missing dependencies (Requires
Plugins), invalid headers, incompatible PHP/WP requirements, paused by recovery mode, plugins
producing PHP errors (from the error log), closed/abandoned on wp.org (optional, external),
suspiciously outdated. **Conflict detection with evidence only**: fatal errors / "Cannot redeclare"
/ "Cannot declare class … already in use" referencing two plugin directories, conflicting
dependency versions, duplicate or conflicting script/style registrations (e.g. the same library
loaded twice by different plugins in the front-end HTML). Label uncertain results "potential
conflict" with confidence possible/likely. Never deactivate.

### 4. Themes (`themes`)
Active theme name/version, stylesheet + template, parent availability, child configuration,
missing template files (style.css, index.php / templates/index.html), missing theme assets
referenced in the front-end, update availability (do not treat custom themes without wp.org
updates as outdated), PHP requirement, dependencies, theme.json validity, theme-generated PHP
errors, deprecated function usage (from log), text domain, translation files, number of
installed inactive themes.

### 5. Errors & bug detection (`errors`) — core feature
Sources: WP_DEBUG_LOG file, PHP error_log, existing debug logs, recovery-mode paused extensions,
optional runtime capture of future errors (opt-in), optional browser JS error capture for
logged-in administrators (opt-in). Categories: fatal, parse, warning, notice, deprecated,
database error, JavaScript, AJAX, REST, cron, plugin, theme. Each finding: unique ID, type,
message (redacted), file (relative), line, first/last occurrence, frequency, related plugin or
theme, severity, status, suggested resolution. **Group identical errors** (one issue per stable
fingerprint with occurrence count, first/last seen, latest message). Read large logs in chunks
from the end (configurable maximum). State the limitation that not every error is visible.

### 6. Database (`database`)
Connection status, server version, charset, collation, table count, table sizes, total size,
prefix, engines, missing expected WordPress tables, autoloaded options total size + largest
options, excessively large option values, expired transients, orphaned postmeta / commentmeta /
termmeta / term relationships (candidates), overhead (data_free), unusually large tables
(postmeta, options), tables without primary key, missing core indexes where identifiable, slow
query info only if a query-monitoring source exists. **Read-only**, no cleanup actions in v2.0.

### 7. Security (`security`) and 8. Files & permissions (`files`)
Security configuration: HTTPS, SSL cert, debug display on production, file editing enabled,
directory listing exposure (uploads), XML-RPC availability, REST API exposure (users endpoint
enumeration), application passwords, user registration + default role (registration open with
an elevated default role = high), default "admin" username, login protection plugin presence,
DB prefix `wp_` (low-confidence info only), security headers (CSP, HSTS, X-Content-Type-Options,
X-Frame-Options or frame-ancestors, Referrer-Policy, Permissions-Policy — severity by real
impact, never critical just for a missing header). Users: administrator count, excessive
privileges, admins with no recent login where reliable data exists, duplicate accounts
(same email local-part patterns are *possible* only), suspicious registration bursts.
Files: wp-config.php, .htaccess, wp-content, uploads, plugin/theme dirs — unexpectedly writable,
publicly accessible sensitive files (debug.log, .env, .git, wp-config backups, readme.html,
install.php…) tested with loopback requests to the site itself, insecure permissions, missing
critical files. Do not declare a file vulnerable just because it is writable by PHP.
Core integrity: compare core files against official checksums (api.wordpress.org) — modified,
missing, unexpected files in wp-admin / wp-includes. Malware *indicators*: PHP files in uploads,
obfuscated code patterns (eval(base64_decode…), gzinflate, str_rot13+eval, long encoded blobs,
preg_replace /e, assert on request data), unexpected executables, suspicious recent
modifications, unexpected admin users. Indicators are confidence `possible`/`likely`, never
"infected".

### 9. Performance (`performance`)
Server side: PHP memory usage, execution time, DB query count/time where measurable, DB
round-trip latency, object cache (persistent?), page cache (headers / drop-ins / known plugins),
OPcache, cron workload, autoload size, heavy tables. Front end (loopback fetch of the home page,
and optionally one more URL): response time (TTFB + total), HTML size, number of scripts /
styles / images, large local CSS/JS/images, unoptimised image formats, images missing
width/height, render-blocking scripts in <head>, compression (gzip/br), browser cache headers,
font loading (Google Fonts, font-display), external domains (fonts, analytics, maps, APIs,
third-party scripts, video embeds) with counts. Clear statement: server-side measurement, not a
Lighthouse score.

### 10. Cron (`cron`)
Events: hook, next run, recurrence, schedule, related plugin (by callback source), args count.
Findings: missed events (overdue), excessive number of events, duplicate events, very frequent
schedules, events with no registered callback (confidence possible — callbacks may register
lazily), DISABLE_WP_CRON without a real server cron (unknowable → info), ALTERNATE_WP_CRON,
wp-cron.php loopback reachability. Never delete events.

### 11. REST API & integrations (`rest`)
REST availability (loopback /wp-json/), authenticated request works, common endpoints, route
inventory by namespace, admin-ajax loopback, external API connectivity (api.wordpress.org when
external checks allowed) with timing, timeouts, authentication failures where observable,
WooCommerce REST if WooCommerce active (else na), webhooks where discoverable.

### 12. Media & storage (`media`)
Upload dir availability + writability, attachments whose files are missing (batched), large
media files, unsupported/unusual file types, image dimensions/metadata missing, possible
orphaned files (sampled; possible), disk usage of uploads (estimated, time-boxed), free disk
space. Never delete media.

### 13. Email (`email`)
wp_mail configuration (pre_wp_mail / phpmailer_init hooks, SMTP plugin detected or not),
email-related plugins, sender address (wp_mail_from) and domain vs site domain, admin email
validity, SPF/DMARC records for the sender domain (DNS, only when external checks allowed and not
local). Manual test email only: admin triggers it and types the destination address. Never send
email during a scan.

### 14. Site configuration (`config`)
Search engine visibility (discouraged on production = high), permalink structure, timezone
(named vs UTC offset), site language, admin email, membership/registration + default role,
comment settings that commonly cause spam, default category, front page settings, Site/Home URL
mismatch, uploads path overrides.

### 15. Compatibility & dependencies (`compat`)
Plugins/themes Requires PHP / Requires at least vs the running versions, "Tested up to" older
than the current WP major, unmet "Requires Plugins", PHP version vs WordPress recommendation,
MySQL/MariaDB version vs WordPress recommendation, required PHP extensions for detected
plugins (e.g. WooCommerce), deprecated PHP features hit in the log.

## Issues: severity, numbering, lifecycle

Severity: `critical` (serious failure or high-confidence severe security issue), `high`,
`medium`, `low`, `info`. Statuses: `new`, `open`, `investigating`, `resolved`, `reopened`,
`ignored`, `false_positive`, `accepted_risk`.

Numbers (permanent, concurrency-safe, never reused, never from COUNT(*)):
STH-SNP-000001 snapshots · STH-ERR errors · STH-SEC security · STH-PRF performance ·
STH-CMP compatibility · STH-DB database · STH-BUG bugs · STH-REC recommendations.

Each issue: number, fingerprint, title, description, category, severity, confidence, evidence,
recommendation, first detected, last detected, occurrence count, detection count, status,
related snapshots. A recurring issue updates its existing record (stable fingerprint from
normalised message, category, source, relative file location — never timestamps). A resolved
issue seen again becomes `reopened`. Ignored / false_positive / accepted_risk stay as set.

Recommendations answer: what was detected, why it matters, what could be affected, how to
resolve (current value, suggested value, where it is configured, whether hosting access is
needed), priority, developer intervention required?

## Snapshots and reports

Snapshot types: full, core, security, performance, database, errors, custom (selected modules).
Contents: A website information · B health summary (status, total/passed/failed checks, counts
per severity) · C technical environment · D findings · E recommendations · F scan limitations
(unavailable / skipped / not applicable checks).

History: list, trend, compare two snapshots → new, resolved, reopened issues, severity changes,
plugin/theme/core/PHP version changes, environment changes, score change.

Exports: **PDF, JSON, CSV (issue list), plain text**. Professional formatting, snapshot ID,
generation date, summary, findings, severity, recommendations, limitations. Redacted.
Downloads only for authorised users with nonce; optional share links with random, hashed,
expiring tokens (off by default, revocable). Never predictable public URLs; files outside the
web root or in a protected, randomly named directory; retention controls; deletion.

## Monitoring (optional, off by default)

Daily health check, weekly full scan, critical error monitoring, update monitoring, security
monitoring, disk space threshold, database growth, cron monitoring. Email notifications with
throttling and de-duplication (one alert per fingerprint per window; re-alert when a resolved
issue reappears or severity rises). Configurable recipients, frequency, minimum severity.
Notification history. No real-time promises.

## Testing

Syntax checks, coding standards (PHPCS + WPCS), unit tests (redactor, fingerprint, log parser,
numbering, severity/score, comparison, PDF writer), integration (activation, tables, full scan,
module scan, grouping, numbering, snapshot, compare, exports, access control, nonces), security
tests (SQLi, XSS, CSRF, path traversal, unauthorised access, insecure downloads, data leakage),
browser tests (console errors, axe accessibility, responsive), performance on large data.
