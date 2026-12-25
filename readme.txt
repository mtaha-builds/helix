=== Helix ===
Contributors: mtaha-builds
Tags: site health, diagnostics, security, performance, accessibility
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Site care for WordPress: diagnostics, a health grade, security, performance, SEO, accessibility and maintenance in one read-only-by-default dashboard.

== Description ==

Helix inspects your site, explains what it finds in plain language, gives it a grade you can track and helps you fix things safely.

Helix is read-only by default. A scan never changes your site. Tools that do change something (cleanup, hardening, safe updates) show a preview, make a backup first and can be undone. Helix never sends site data to an AI service.

Every finding belongs to one of seven pillars (security, performance, reliability, SEO, accessibility, content and maintenance) and becomes a numbered issue with evidence, a severity, a confidence level and a fix guide.

= Overview and diagnostics =

* Overview with the Helix Score, a grade per pillar, the newest issues and recent activity.
* Full scan across 22 modules: WordPress core, server and PHP, plugins, themes, database, security, performance, errors and logs, files, cron, REST API, media, email and more.
* Issues table with filters, sorting and a detail drawer with the fix guide.
* Snapshots you can compare and export (PDF, HTML, JSON, CSV, text).
* Command palette (Ctrl/Cmd K), light and dark themes, full keyboard navigation.

= Site rating =

* Grade A+ to F and a 0-100 score for the site and each pillar, with a daily history.
* A ranked list of the fixes that would raise the grade most. Optional embeddable badge.

= Security =

* Configuration checks, known vulnerabilities (WPVulnerability.net), core file integrity (WordPress.org checksums) and a file-change watch.
* Hardening rules you apply one at a time, each with an undo.

= Performance =

* Server-side measurements and a home page loopback (response time, compression, caching, assets, images, fonts, third parties).
* Early access: an estimated per-plugin cost profiler and optional real-visitor Web Vitals (sampled, aggregated, off by default).

= Reliability and maintenance =

* Safe updates with a backup, a health check and one-click rollback (files only).
* Cleanup with a preview and a backup. Timeline of every change.
* Errors and logs grouped by fingerprint. Scheduled scans and alert emails.

= SEO, accessibility and content =

* On-site SEO audit. Helix reports problems; it does not edit your content.
* Accessibility audit with axe-core in your own browser tab, mapped to WCAG 2.2. No overlay.
* Content intelligence: readability, thin and near-duplicate content, stale posts, placeholder text, missing alt text.
* Broken link checker as a resumable background job.

= Ask Helix =

Answers and fix guides from your own site data and a built-in knowledge base of more than 360 entries. It uses fixed rules, not a language model.

= Agency tools (early access) =

* Client reports (PDF or HTML), on a schedule.
* White label and client mode.
* Webhooks to Slack, Microsoft Teams, Discord or any URL.
* Hub: one of your own sites shows the grade, issues and updates of your other Helix sites.

= WordPress.com and other managed hosts =

Helix detects WordPress.com (Atomic). Checks for things the host manages become informational, XML-RPC is never offered for disabling while Jetpack is active, and loopback requests bypass the edge cache. Nothing is loaded on public pages unless Web Vitals is turned on.

= WP-CLI =

`wp helix scan`, `wp helix score`, `wp helix issues`, `wp helix report`, `wp helix snapshot`, `wp helix vulnerabilities` and `wp helix hub list|add|remove|refresh|code`.

Helix is free during early access. It started as WP Support Snapshot by Muhammad Taha.

== Installation ==

1. Upload the `helix` folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin.
2. Activate Helix on the Plugins screen.
3. Open Helix in the admin menu and run the first scan.

== Frequently Asked Questions ==

= Does a scan change my site? =

No. Scans are read-only. Only cleanup, hardening and safe updates change anything, and only after you confirm a preview. Each one makes a backup first and can be undone.

= Will Helix slow my site down? =

Not on public pages: nothing is loaded there unless you turn on Web Vitals. In wp-admin, Helix loads its scripts only on its own pages. Scans and crawls run as throttled background jobs.

= Does Helix use AI? =

No external AI. Ask Helix, the client summary and the content signals are built-in rules that run on your server.

= Is it a firewall or a malware scanner? =

No. Helix checks configuration, known vulnerabilities and file changes. It does not block traffic or remove malware.

= How is the Helix Score calculated? =

Every open issue costs points (severity weight times confidence). A pillar score is 100 x e^(-points / 50). The Helix Score is the weighted average of the measured pillars. The full formula is shown on the Site rating page.

= What happens when I uninstall it? =

Your data is kept unless you turn on "Delete data on uninstall" in Settings.

== Screenshots ==

1. Overview with the Helix Score and pillar grades.
2. Overview in dark mode.
3. Issues with the detail drawer.
4. Site rating.
5. Vulnerabilities.
6. Plugin cost profiler.
7. Web Vitals.
8. SEO audit.
9. Content intelligence detail.
10. Ask Helix.
11. Command palette.
12. Safe updates.
13. Timeline.
14. Hub.
15. Client report preview.
16. Hardening.

== Privacy ==

Helix stores its data in your own database ({prefix}hlx_* tables and helix_* options) and its backups in wp-content/uploads/helix-* folders. It does not store visitor IP addresses or user agents. Real-visitor Web Vitals is off by default; when it is on, timings are sampled, aggregated per page and device type, and raw samples are purged daily. Log excerpts and exports are redacted.

Helix does not send site data to any AI service.

== Third-party services ==

Helix uses the services below only for the features named. They can be turned off.

* WordPress.org (api.wordpress.org, downloads.wordpress.org): core version check, core and plugin checksums, plugin directory status. Used during scans while the "External checks" setting is on (default on). Terms: https://wordpress.org/about/privacy/
* WPVulnerability.net (www.wpvulnerability.net): known vulnerabilities for installed core, plugin and theme versions. Only slugs and version numbers are sent. Used during scans while "External checks" is on. Terms and about: https://www.wpvulnerability.net/
* Webhook endpoints you add (for example Slack, Microsoft Teams, Discord): event notifications, only for webhooks you create. Terms: https://slack.com/terms-of-service , https://www.microsoft.com/servicesagreement , https://discord.com/terms
* Sites linked from your content: the broken link check requests external URLs only when you run it.
* Your other Helix sites: Hub summaries, only after you pair sites.

== Changelog ==

= 2.0.0 =
* Rebuilt from the ground up as Helix (formerly WP Support Snapshot).
* New admin app with Overview, Issues, command palette, and light and dark themes.
* New: Helix Score and site rating with history and badge.
* New: vulnerabilities, file integrity, hardening with undo.
* New: safe updates with backup, health check and rollback; timeline.
* New: cleanup with preview and backup.
* New: SEO, accessibility and content audits; broken link checker.
* New: Ask Helix with built-in guides (no external AI).
* Early access: profiler, Web Vitals, agency reports, white label, webhooks, Hub.
* Early access site care toolkit (all off by default): backups and restore, uptime, Shield firewall and two-factor sign-in, malware scan, staging site, speed toolkit, PageSpeed history and visual check, team roles, billing and client portal, Search Console, redirects and schema, accessibility fixes, writing helper, support desk and cookie consent.
* WordPress.com (Atomic) aware.
* WP-CLI commands.

== Upgrade Notice ==

= 2.0.0 =
Helix replaces WP Support Snapshot. Deactivate the old plugin after installing Helix.
