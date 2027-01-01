=== Helix ===
Contributors: mtaha-builds
Tags: site health, diagnostics, security, performance, accessibility
Requires at least: 6.2
Tested up to: 6.5
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Site care for WordPress: diagnostics, a health grade, security, performance, SEO, accessibility and maintenance in one read-only-by-default dashboard.

== Description ==

Helix inspects your site, explains what it finds in plain language, gives it a grade you can track and helps you fix things safely.

Helix is read-only by default. A scan never changes your site. Tools that do change something — cleanup, hardening, safe updates, backup restores, staging copies, push-to-live, malware repair and quarantine, SEO redirects, and file edits — show a preview, make a backup or reversible copy where possible, and can be undone. Helix never sends site data to an AI service.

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

= Optional site-care toolkit =

* Backups and restore, with support for local storage and configured remote storage providers.
* Hub-based uptime monitoring: one paired Helix site can monitor the availability of other paired sites at configured intervals.
* Optional UptimeRobot integration and SMS notifications through your own Twilio account.
* Shield: application-level firewall with log-only mode, login protection, two-factor authentication and CAPTCHA.
* Malware scanning that checks WordPress and plugin files against official copies and looks for known malicious patterns in files and the database. Suspicious files can be quarantined or restored from official sources.
* Staging site tools and speed optimisation tools.
* PageSpeed history and visual checks.
* Team roles, billing and client portal tools. Helix does not process payments; you configure your own payment provider or payment link.
* Google Search Console integration, redirects and schema tools.
* Accessibility fixes, a writing helper, support desk and cookie consent tools.

These features are optional. Review their settings and effects before enabling them.

= WordPress.com and other managed hosts =

Helix detects WordPress.com (Atomic). Checks for things the host manages become informational, XML-RPC is never offered for disabling while Jetpack is active, and loopback requests bypass the edge cache. Nothing is loaded on public pages unless Web Vitals is turned on.

= WP-CLI =

`wp helix scan`, `wp helix score`, `wp helix issues`, `wp helix report`, `wp helix snapshot`, `wp helix vulnerabilities` and `wp helix hub list|add|remove|refresh|code`.

Helix is free and open source. All features included in the project are available to everyone without subscriptions, licence keys, paid feature restrictions, usage quotas or time-limited trials.

It started as WP Support Snapshot by Muhammad Taha.

== Installation ==

1. Upload the `helix` folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin.
2. Activate Helix on the Plugins screen.
3. Open Helix in the admin menu and run the first scan.

== Frequently Asked Questions ==

= Does a scan change my site? =

No. Scans are read-only. The features that *do* change your site are cleanup, hardening, safe updates, backups restore, staging copies, push-to-live, malware repair and quarantine, SEO redirects, and any tool that edits files. Each one runs only when you confirm, makes a backup or reversible copy where possible, and can be undone. Helix will never change anything during an automatic scan.

= Will Helix slow my site down? =

Not on public pages: nothing is loaded there unless you turn on Web Vitals. In wp-admin, Helix loads its scripts only on its own pages. Scans and crawls run as throttled background jobs.

= Does Helix use AI? =

No external AI. Ask Helix, the client summary and the content signals are built-in rules that run on your server.

= Is it a firewall or a malware scanner? =

Yes. The optional Shield feature provides an application-level firewall with a log-only mode, login protection, two-factor authentication and CAPTCHA. The malware scanner checks WordPress and plugin files against official copies and looks for known malicious patterns in files and the database. It can quarantine suspicious files or restore files from official sources, with reversible actions. Malware detection is pattern-based and cannot guarantee that a site is free of malware. These protections are optional and should be reviewed before activation.

= Can Helix monitor whether my site is online? =

Yes. The optional Hub-based uptime monitoring feature allows one Helix site to check the availability of other paired Helix sites. Monitoring can run at configured intervals. You can also connect UptimeRobot and configure SMS notifications through your own Twilio account. A site cannot independently report its own complete outage, so monitoring should run from another site or external service.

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

Helix contacts external services only when the relevant feature is enabled or requested:

* WordPress.org (api.wordpress.org, downloads.wordpress.org): core version information, checksums and plugin directory status. Used during scans only when External checks is enabled. Privacy: https://wordpress.org/about/privacy/
* WPVulnerability.net: vulnerability information for installed software. Plugin and theme slugs and version numbers may be sent. Used only when External checks is enabled. Privacy: https://www.wpvulnerability.net/
* Google PageSpeed Insights: page performance analysis, when you request an analysis. Privacy: https://policies.google.com/privacy
* Google Search Console: search performance and indexing information, after you connect your Google account and request the data. Privacy: https://policies.google.com/privacy
* UptimeRobot: optional uptime monitoring, when configured with your API key. Privacy: https://uptimerobot.com/privacyPolicy/
* Twilio: optional SMS notifications, when configured with your Twilio account credentials and sender number. Privacy: https://www.twilio.com/legal/privacy
* S3-compatible storage providers (including AWS S3, Backblaze B2, Wasabi, Cloudflare R2, DigitalOcean Spaces and MinIO): optional remote backup storage, when configured. The provider's own privacy policy applies.
* FTP/FTPS servers: optional remote backup transfers, only to servers you configure.
* Webhook endpoints you add (such as Slack, Microsoft Teams or Discord): event notifications, only for webhooks you configure. Provider terms: https://slack.com/terms-of-service ; https://www.microsoft.com/servicesagreement ; https://discord.com/terms
* External websites linked from your content: contacted only when you run the broken-link checker.
* Your other Helix sites: Hub summaries, only after you pair sites and use Hub features.

The information transmitted depends on the feature and your configuration. Third-party providers process information under their own privacy policies and terms.

Helix does not send site data to an external AI service.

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
* Optional site-care toolkit: backups and restore, uptime monitoring, Shield firewall and two-factor sign-in, malware scanning, staging, speed tools, PageSpeed history and visual checks, team roles, billing and client portal, Search Console, redirects and schema, accessibility fixes, writing helper, support desk and cookie consent.
* WordPress.com (Atomic) aware.
* WP-CLI commands.

== Upgrade Notice ==

= 2.0.0 =
Helix replaces WP Support Snapshot. Deactivate the old plugin after installing Helix.

== Source Code and Build Instructions ==

Helix is fully GPL-licensed. The complete, unminified source — including the
source for everything under /build — is published at:

https://github.com/mtaha-builds/helix

To rebuild the minified assets shipped in /build and /includes/Features/PerformanceLab/rum.js
from a clean checkout:

1. Install Node.js 20 LTS and PHP 7.4+ with Composer.
2. `npm install`
3. `composer install --no-dev`
4. `npm run build`

`npm run build` runs webpack with the configuration in `webpack.config.js` and
writes the production assets into `/build`. The RUM collector script
(`includes/Features/PerformanceLab/rum.js`) is built from the same tree; its
unminified source lives at `assets/performance-lab/rum.src.js` in the
repository above, and the build step minifies it into place.

Third-party JavaScript libraries are loaded from the WordPress core script
registry (`wp-element`, `wp-components`, `wp-i18n`, `wp-api-fetch`, etc.) and
are not bundled.
