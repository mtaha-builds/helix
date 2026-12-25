# Changelog

All notable changes to Helix are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/).

## [2.0.0] - 2026-12-23

Helix 2.0 is a full rebuild of WP Support Snapshot under a new name.

### Added

- New admin app (React, inside wp-admin): Overview, Issues with a detail drawer, command palette
  (Ctrl/⌘ K), notifications, light and dark themes, keyboard navigation.
- Feature system: each feature lives in its own folder, can be turned on or off, and adds its own
  checks, pages, settings and fix guides (`docs/HELIX.md`).
- Full scan across 22 modules with about 200 checks. Findings are grouped into seven pillars.
- Knowledge base with more than 360 fix guides, one for every check.
- Site rating: Helix Score, pillar grades, daily history, "raise my grade" actions, badge.
- Vulnerabilities (WPVulnerability.net), core file integrity and a file-change watch.
- Hardening rules with undo, aware of the host and of Jetpack.
- Safe updates with a backup, a health check and rollback (files only). Activity log and timeline.
- Cleanup with a preview and a backup.
- SEO audit (on-site crawl), accessibility audit (axe-core in the admin's browser, WCAG 2.2),
  content intelligence and a broken link checker. All run as resumable background jobs.
- Ask Helix: answers, guides and a client summary from site data and built-in rules. No external
  AI.
- Early access: per-plugin cost profiler, real-visitor Web Vitals (off by default), client report
  builder, scheduled reports, white label, client mode, webhooks (Slack, Teams, Discord, custom),
  Hub for watching several Helix sites from one of your own.
- Site care toolkit (early access, all off by default): backups and restore (local, S3-compatible,
  FTP/FTPS), uptime monitoring through Hub and UptimeRobot, Shield (firewall, login limits,
  two-factor sign-in, built-in CAPTCHA), malware scan with restore and quarantine, staging site,
  speed toolkit (page cache, minify, defer, lazy loading, image compression, WebP, CDN), PageSpeed
  Insights history and visual check, team roles, billing and client portal, Search Console,
  keyword watchlist, redirects and schema editor, accessibility fixes and alt text editor,
  built-in writing helper, support desk, cookie scanner and consent banner.
- WP-CLI: `wp helix scan|score|issues|report|snapshot|vulnerabilities` and
  `wp helix hub list|add|remove|refresh|code`.
- WordPress.com (Atomic) detection: host-managed checks become informational, loopbacks bypass the
  edge cache, host protections (401/403) are reported as "could not test".

### Changed

- Renamed from WP Support Snapshot (and the interim name Stethoscope) to Helix. New text domain
  `helix`, REST namespace `helix/v1`, capability `helix_manage`, tables `{prefix}hlx_*`.
- Requires WordPress 6.2 and PHP 7.4.

### Privacy

- No visitor IP addresses or user agents are stored.
- External checks (WordPress.org, WPVulnerability.net) can be turned off in Settings.
- Logs and exports are redacted.

### Known limitations

- Rolling back an update restores files only, not database changes.
- Some features have no settings panel yet; their settings can be changed through the REST API.
- The interface and guides are in English only.
- `uninstall.php` does not remove the `uploads/helix-backups/` and `uploads/helix-update-backups/`
  folders.

[2.0.0]: https://github.com/mtaha-builds/wp-support-snapshot/releases/tag/v2.0.0
