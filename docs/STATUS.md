# Helix 2.0.0: build status

Status of the integrated build on 2026-12-23, checked on the local test site (WordPress 7.2,
PHP 8.2, MariaDB 10.4, XAMPP). This was a light smoke test only, not a full QA pass.

## What was checked

| Check | Result |
| --- | --- |
| `npm run build` | Compiles with no errors |
| `php -l` on every PHP file (except vendor and node_modules) | No syntax errors |
| Deactivate and reactivate `helix/helix.php` | No output, no errors. 35 `wp_hlx_*` tables are present and no feature reported an error |
| Full scan (all 22 modules: 15 core, 7 from features) | Completes in about 50 s locally: 216 checks and 39 open issues across 6 pillars. Accessibility has no findings until an a11y audit has been run |
| Knowledge base | 363 entries. Every check of every module has a fix guide |
| Rating | `GET rating` returns the grade and pillars (B, 85 locally) |
| REST (147 routes) | Every GET route without parameters returns 200 for an admin and 401 for a logged-out user. Public routes reject bad input: RUM ingest returns 404 while it is turned off, the badge SVG returns 404 for a bad token, and the hub-child routes return 401 for a forged signature |
| Admin UI at 1440 px (34 routes) | Zero console errors, zero failed Helix requests, no horizontal scroll. Unknown paths show the 404 page |
| Dark mode | Overview, Rating, Vulnerabilities, Agency and Issues checked |
| Shell | Ctrl/Cmd+K palette lists every page plus feature commands. The bell lists notifications. The Ask Helix drawer answers from site data |
| Public home page | Nothing from Helix is loaded (no `helix` or `hlx` in the HTML) |

## Features

| Feature (id) | Tier | Pages (`admin.php?page=helix&p=…`) | Status |
| --- | --- | --- | --- |
| Core (overview, scan, issues, security, performance, database, snapshots, reports, monitoring, settings) | core | WordPress submenu pages | Working. The deeper pages were re-themed, not rebuilt |
| Site rating (`site-rating`) | core | `/rating`, `/rating/:pillar` | Working. Score card on the Overview |
| Ask Helix (`assistant`) | core | `/guides`, `/client-summary`, global drawer | Working. Uses only built-in rules and site data, with no external AI |
| Vulnerabilities (`vulnerabilities`) | core | `/vulnerabilities`, `/integrity` | Working. WPVulnerability.net is used only when `external_checks` is on |
| Safe updates (`safe-updates`) | core | `/updates`, `/activity`, `/timeline` | Working (the plugin path was tested end to end) |
| Audits (`audits`) | core | `/accessibility`, `/seo` | Working. The a11y audit runs axe-core in the admin's browser tab |
| Content (`content-intel`) | core | `/content`, `/content/:id` | Working |
| Links (`links`) | core | `/links` | Working |
| Maintenance (`maintenance`) | core | `/cleanup`, `/hardening` | Working. Cleanup shows a preview and makes a backup first. Hardening rules can be undone |
| Performance lab (`performance-lab`) | early access | `/profiler`, `/vitals` | Working. Real-visitor Web Vitals are off by default |
| Agency (`agency`) | early access | `/agency`, `/reports-builder`, `/integrations`, `/schedules` | Working. Webhooks were tested only against local endpoints |
| Hub (`hub`) | early access | `/hub` | Working. Only tested by pairing the site with itself on localhost |

Sidebar groups: Overview (Overview, Site rating, Issues) · Monitor · Improve · Protect · Agency ·
System.

## Changes in this pass

- New `pillar` filter on `GET helix/v1/issues`, and an "Area" select on the Issues page that is synced to `?pillar=`.
- The WordPress submenu and the router fallback labels now match the page titles in sentence case (Overview, Run diagnostics, Issues, Security, Snapshots, Reports, Monitoring).
- Hidden tooltips no longer take up layout space. One near the right edge was causing a horizontal scrollbar on the Overview at 1440 px.
- Added fix guides `audits.a11y` and `audits.seo`.

## Known limitations

- The blank lines at the start of every response on the local site come from the old **WP Support Snapshot** plugin (`wp-support-snapshot-main`), not from Helix. Eight of its files have a blank line before `<?php`. Deactivate that plugin once Helix replaces it.
- The Overview shows two different scores: the Helix Score (a grade from open issues) and the Diagnostics ring (the share of checks passed in the last scan). This is correct but can confuse readers, so the labels should be clarified.
- The Issues table is wider than the content area at 1440 px. It scrolls inside its container and the last column is partly hidden.
- Several features have no settings panel on the Settings page: vulnerabilities, safe-updates, audits and site-rating. Their settings can only be changed through `POST helix/v1/features/<id>`.
- Rolling back an update restores files only, not database changes. The confirm dialog says so.
- Per-plugin load time ("before plugins loaded") cannot be split per plugin from inside a feature.
- Answers and guides are in English only. A French translation is not written yet.
- The client summary is saved in the browser (localStorage) only.
- On local XAMPP, loopback requests take about 2–3 s each, so link checks and SEO crawls are slow. They run as background jobs that can be resumed.
- The PDF export has no logo image (the core PdfWriter cannot embed images). The HTML export does show the logo.
- Not tested: the WP-CLI commands (WP-CLI is not installed here), real Slack/Teams/Discord endpoints, the theme update path, cross-host Hub pairing, screen widths of 782–1280 px, and Firefox/Edge.
- `uninstall.php` does not remove the `uploads/helix-backups/` or `uploads/helix-update-backups/` folders.

## WordPress.com (Atomic) notes

- Helix detects WordPress.com through `IS_ATOMIC`, `WPCOMSH_VERSION`, `ATOMIC_SITE_ID` and `IS_WPCOM` (filter `helix_is_wpcom`). On WordPress.com, checks for things the host manages become informational with a note: core updates, PHP/server, caching, SSL and file integrity.
- XML-RPC is never offered for disabling while Jetpack is active. The hardening rule is blocked and the reason is shown.
- The login limiter is unavailable on WordPress.com (the host already protects logins at the edge) and on sites behind proxies that hide visitor IPs.
- Loopback requests add a random `hlx_nc` query argument and `Cache-Control: no-cache` to get past the edge cache. A 401/403 from host protection is reported as "could not test".
- Public pages: Helix loads nothing unless real-visitor Web Vitals (performance-lab) is turned on. Then it loads one small, sampled, async script.
- Helix writes only to its own `wp_hlx_*` tables, its `helix_*` options, transients and cron hooks, and `wp-content/uploads/helix-*`. Safe-updates rollback moves folders with `rename()`. If that fails on the host's filesystem, Helix stops and keeps the current version.
- External calls (wordpress.org checksums and plugin data, WPVulnerability.net) happen only when the `external_checks` setting is on.
