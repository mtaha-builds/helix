<p align="center"><img src="docs/banner.svg" alt="Helix — Site care for WordPress" width="880"></p>

<p align="center">
<img alt="WordPress 6.2+" src="https://img.shields.io/badge/WordPress-6.2%2B-3c444c">
<img alt="PHP 7.4+" src="https://img.shields.io/badge/PHP-7.4%2B-3c444c">
<img alt="License GPL-3.0-or-later" src="https://img.shields.io/badge/license-GPL--3.0--or--later-3c444c">
<img alt="Free and open source" src="https://img.shields.io/badge/Free%20and%20open%20source-0e7c86">
</p>

**Helix is site care for WordPress.** It inspects a site, explains what it finds in plain language,
gives it a grade you can track, and helps you fix things safely. Diagnostics, security,
performance, SEO, accessibility, content and maintenance live in one dashboard inside wp-admin.

Helix is **read-only by default**. A scan never changes your site. Tools that do change something
(cleanup, hardening, safe updates) always show a preview, make a backup first and can be undone.
External services are used only for the checks listed under [Privacy and data](#privacy-and-data),
and Helix never sends site data to an AI service.

> Helix started as **WP Support Snapshot** by Muhammad Taha. Version 2.0 is a full rebuild.

<p align="center"><img src="docs/screenshots/overview-light.png" alt="Helix Overview page with the Helix Score, pillar grades and open issues" width="880"></p>

---

## Contents

- [Features](#features)
- [How the Helix Score works](#how-the-helix-score-works)
- [Privacy and data](#privacy-and-data)
- [Managed hosting (WordPress.com)](#managed-hosting-wordpresscom)
- [Requirements](#requirements)
- [Installation](#installation)
- [WP-CLI](#wp-cli)
- [Hub setup](#hub-setup)
- [FAQ](#faq)
- [Roadmap](#roadmap)
- [Contributing](#contributing)
- [License](#license)
- [Credits](#credits)

## Features

Every finding belongs to one of seven pillars: **security, performance, reliability, SEO,
accessibility, content and maintenance**. Each one is a numbered issue (for example
`HLX-SEC-000123`) with evidence, a severity, a confidence level and a fix guide.

### Overview and diagnostics

- **Overview** with the Helix Score, a grade per pillar, the newest open issues and recent activity.
- **Full scan** across 22 modules (15 core modules plus 7 added by features): WordPress core,
  server and PHP, plugins, themes, database, security, performance, errors and logs, files and
  permissions, cron, REST API, media, email and more. About 200 checks on a typical site.
- **Issues** table with filters synced to the URL, sorting, sticky headers and a detail drawer with
  the evidence, the fix guide and copyable IDs.
- **Snapshots** of every scan that you can compare and export (PDF, HTML, JSON, CSV, text).
- **Command palette** (Ctrl/⌘ K) for every page and action. Light and dark themes, full keyboard
  navigation.

| | |
| --- | --- |
| <img src="docs/screenshots/issues-drawer.png" alt="Issues table with the detail drawer open"> | <img src="docs/screenshots/command-palette.png" alt="Command palette"> |
| <img src="docs/screenshots/overview-dark.png" alt="Overview in dark mode"> | <img src="docs/screenshots/site-rating.png" alt="Site rating page with pillar scores"> |

### Site rating

A letter grade (A+ to F) and a 0–100 score for the site and for each pillar, a daily history, a
"what would raise my grade" list ranked by impact, and an optional embeddable badge. See
[How the Helix Score works](#how-the-helix-score-works).

### Security

- Configuration checks: HTTPS, file editor, user enumeration, directory listing, security headers,
  application passwords, administrators, executable files in uploads.
- **Vulnerabilities**: installed core, plugin and theme versions matched against the public
  WPVulnerability.net database (only when external checks are on).
- **File integrity**: core files compared with the official WordPress.org checksums, and a
  file-change watch for plugins and themes.
- **Hardening**: safe rules you can apply one at a time, each with an explanation and an undo.
  Rules that do not fit the host (for example disabling XML-RPC while Jetpack is active) are
  blocked, and the reason is shown.

| | |
| --- | --- |
| <img src="docs/screenshots/vulnerabilities.png" alt="Vulnerabilities page"> | <img src="docs/screenshots/hardening.png" alt="Hardening rules"> |

### Performance

- Server-side measurements: query count and time, object cache, OPcache, autoload size, cron load,
  and a loopback of the home page (response time, compression, caching, assets, render-blocking
  scripts, images, fonts, third parties). This is not a Lighthouse score.
- **Profiler** *(early access)*: an estimated per-plugin cost profile, measured with loopback
  requests.
- **Web Vitals** *(early access)*: optional real-visitor LCP, INP and CLS, sampled (10% of page
  views by default) and aggregated. Off by default.

| | |
| --- | --- |
| <img src="docs/screenshots/profiler.png" alt="Plugin cost profiler"> | <img src="docs/screenshots/vitals.png" alt="Web Vitals"> |

### Reliability and maintenance

- **Safe updates**: update a plugin with a backup first, a health check afterwards and a one-click
  rollback (files only; the confirm dialog says so). Every change is logged in the **Timeline**.
- **Cleanup**: revisions, transients, spam, orphaned meta and more, with a preview and a backup.
- **Errors and logs** grouped by fingerprint, with the plugin or theme responsible. Runtime PHP
  and admin JavaScript error capture are optional and off by default.
- **Monitoring**: scheduled scans and alert emails with a minimum severity and throttling.

| | |
| --- | --- |
| <img src="docs/screenshots/safe-updates.png" alt="Safe updates"> | <img src="docs/screenshots/timeline.png" alt="Timeline of changes"> |

### SEO, accessibility and content

- **SEO audit**: an on-site crawl for titles, descriptions, headings, canonical tags, indexability,
  structured data and redirects. Helix reports problems; it does not edit your content.
- **Accessibility audit**: axe-core runs in your own browser tab on the pages you pick, and the
  results are mapped to WCAG 2.2 criteria. No overlay and no automatic "fixes": fixes belong in
  the theme and content.
- **Content intelligence**: readability, thin and near-duplicate content, stale posts, placeholder
  text and missing alt text, with a detail view per post. Signals such as "possibly
  machine-written" are on-site heuristics and are labelled as estimates.
- **Links**: broken internal and external links, found by a resumable background job.

| | |
| --- | --- |
| <img src="docs/screenshots/content-detail.png" alt="Content intelligence detail for one post"> | <img src="docs/screenshots/seo.png" alt="SEO audit"> |

### Ask Helix

A question box and fix guides that answer from your own site data and the built-in knowledge base
(more than 360 entries, one for every check). It uses fixed rules, not a language model, and it
sends nothing off the site. It can also draft a plain-language client summary.

<img src="docs/screenshots/ask-helix.png" alt="Ask Helix drawer answering a question about site speed" width="880">

### Agency tools *(early access)*

- **Report builder**: client reports (PDF or HTML) with the sections you choose, on a schedule.
- **White label** and **client mode**: replace the Helix branding, or limit what a client sees.
- **Integrations**: webhooks to Slack, Microsoft Teams, Discord or any URL, for the events you
  choose.
- **Hub**: one of your Helix sites shows the grade, open issues and updates of your other Helix
  sites. It runs on a site you own, not on a vendor cloud.

| | |
| --- | --- |
| <img src="docs/screenshots/hub.png" alt="Hub with connected sites"> | <img src="docs/screenshots/report-preview.png" alt="Client report preview"> |

### Site care toolkit *(new in 2.0, early access)*

Every tool below that changes the site, the login, caching or files, or sends data to another
service, starts switched off and can be switched off again at any time.

- **Backups and restore**: scheduled database and file backups, kept on the site or copied to your
  own S3-compatible storage (AWS S3, Backblaze B2, Wasabi, Cloudflare R2, DigitalOcean Spaces,
  MinIO) or FTP/FTPS. A restore takes a safety backup first.
- **Uptime**: a Helix Hub site checks your other sites every 1, 5 or 15 minutes (status, response
  time, keyword, SSL expiry). Optional UptimeRobot link and SMS through your own Twilio account.
- **Shield**: an application firewall (log-only mode first), login limits, two-factor sign-in with
  an authenticator app and backup codes, and a CAPTCHA that uses no outside service. A recovery
  link and the `HELIX_DISABLE_SHIELD` constant mean an admin can never be locked out.
- **Malware scan**: compares WordPress and plugin files with the official copies and looks for
  known malicious patterns in files and the database. Files can be restored from the official copy
  or quarantined, and both can be undone. The scan is pattern-based, so a clean result is not a
  guarantee.
- **Staging site**: copy the site to a staging copy, then push all of it or chosen parts back, with
  a backup first.
- **Speed toolkit**: page cache, minify, defer and delay scripts, lazy loading, image compression
  and WebP, CDN address rewriting and resource hints. Each option can be previewed first.
- **Speed tests and visual check**: Google PageSpeed Insights history for chosen pages, and
  before/after screenshots with a highlighted difference.
- **Team, billing and client portal**: Helix roles with permissions per area, clients, plans and
  invoices (Helix never takes payments; you can add your own payment link), and a private
  read-only portal link for each client.
- **Search and redirects**: Google Search Console data with your own Google Cloud app, a keyword
  watchlist, a redirect manager with a 404 log, a schema (JSON-LD) editor and a title and
  description editor. These step aside when an SEO plugin already handles them.
- **Accessibility fixes**: fixes you switch on one by one (skip link, focus outline, labels and
  more) and an alt text editor where you approve every suggestion. Not an overlay toolbar.
- **Writing helper**: built-in suggestions for meta descriptions, titles and readability. No AI
  service is used.
- **Support desk**: tickets with priorities, response-time targets and breach warnings, sent to
  your agency's channels.
- **Cookie consent**: a cookie scanner, a consent banner that holds back tracking scripts until a
  visitor agrees, consent records and a cookie table for your privacy policy. These tools help
  with privacy rules but do not make a site compliant on their own.

**On WordPress.com** the host already provides page caching, a CDN, image compression, daily
backups with restore, staging sites and brute-force protection. There Helix keeps its own versions
of those switched off and says why: no page cache, CDN rewrite, bulk image compression, full-file
or database restore, staging copy or file writes outside uploads. Sign-ins with a WordPress.com
account skip the Helix two-factor step, and support ticket attachments are not available.

## How the Helix Score works

The formula is fixed. It is also shown on the Site rating page under "How is this calculated?".

1. Every open issue costs points: **severity weight × confidence**.
   Severity: critical 25, high 12, medium 5, low 1, info 0.
   Confidence: confirmed 1, likely 0.8, possible 0.5, informational 0.
2. A pillar's score is **100 × e^(−points ÷ 50)**, rounded. Each extra issue costs a little less
   than the one before, and the score never goes below zero.
3. Features that report a 0–100 metric for a pillar (for example Web Vitals or the accessibility
   audit) count for **30%** of that pillar's score.
4. The **Helix Score** is the weighted average of the pillars that were actually measured:
   security 1.5, reliability 1.25, performance 1, maintenance 1, SEO 0.75, accessibility 0.75,
   content 0.5. A pillar with no data is left out instead of counting as perfect.
5. Grades: A+ from 97, A from 90, B from 80, C from 70, D from 60, otherwise F.

The score is only as good as the scan behind it. Use it to set priorities; it is not a
certificate.

## Privacy and data

**What Helix stores.** Helix stores its operational data on your own WordPress installation, primarily in `{prefix}hlx_*` database tables and `helix_*` options:

- Scan results, issues, snapshots, rating history, audit results, notifications and the timeline of changes.
- Backups created before updates or cleanup, stored in `wp-content/uploads/helix-*` (with access-denial rules for Apache and IIS to help prevent direct web access).
- If Web Vitals is enabled: aggregated timings per page and device type. No IP addresses or user agents are intentionally stored in these aggregated records. Raw samples are rolled up and purged periodically.
- Log excerpts and exports are redacted: passwords, keys and tokens are masked, and email addresses are redacted by default.

**External services.** Helix may contact third-party services or external destinations when you enable or use features that require them.

| Service | Used for | When | How to turn it off |
| --- | --- | --- | --- |
| api.wordpress.org, downloads.wordpress.org | Core version information, core and plugin checksums, plugin directory status | During a scan, while **External checks** is enabled | Settings › External checks |
| WPVulnerability.net | Known vulnerabilities for installed software versions (plugin and theme slugs and version numbers may be sent) | During a scan, while **External checks** is enabled | Settings › External checks |
| Sites your content links to | Checking whether external links still work | Only when you run an external link check | Don't run the link check, or limit it to internal links |
| Google PageSpeed Insights | Page performance analysis | When you request a PageSpeed analysis | Disable or stop using the integration |
| Google Search Console | Search performance and indexing information | After connecting Google and requesting Search Console data | Disconnect the Google account |
| UptimeRobot | Optional uptime monitoring | When you configure and use the integration | Disable or remove the integration |
| Twilio | Optional SMS notifications | When you configure and use SMS notifications | Disable SMS notifications or remove the configuration |
| S3-compatible storage providers | Uploading backups to remote storage | When you configure and run remote backups | Remove the remote storage configuration |
| FTP/FTPS servers | Transferring backups to a configured server | When you configure and run remote backups | Remove the FTP/FTPS configuration |
| Webhook URLs you add | Event notifications to Slack, Teams, Discord or your own endpoint | Only for webhook events you configure | Remove the webhook |
| Your other Helix sites | Hub summaries, signed with a per-site key | Only after you pair sites and use Hub features | Remove or unpair the site from the Hub |

Third-party services may receive information required to perform the requested feature. The information transmitted depends on the integration and your configuration. Each provider handles information under its own privacy policy and terms.

Helix **does not send site data to an external AI service** for Ask Helix, client summaries or content signals. These features use built-in rules and knowledge that run on your server.

When you uninstall Helix, its data is removed only if **Delete data on uninstall** is enabled in Settings. Otherwise, stored data may remain in your database and uploads directory.
## Managed hosting (WordPress.com)

Helix is built to run on managed hosts such as WordPress.com Business (Atomic):

- It detects WordPress.com (`IS_ATOMIC`, `WPCOMSH_VERSION`, `ATOMIC_SITE_ID`, `IS_WPCOM`, or the
  filter `helix_is_wpcom`). Checks for things the host manages (core updates, PHP and server,
  caching, SSL, file integrity) become informational, with a note.
- It never suggests disabling XML-RPC while Jetpack is active.
- The login limiter is not offered where the host already protects logins.
- Loopback requests add a random query argument and `Cache-Control: no-cache` to get past the edge
  cache. A 401 or 403 from the host's protection is reported as "could not test", not as a
  failure.
- Public pages: Helix loads nothing unless real-visitor Web Vitals is on. Then it loads one small,
  sampled, async script.
- Background work runs as WP-Cron jobs with a budget of about 20 seconds per step, and can resume
  where it stopped.
- Helix writes only to its own tables, options, transients, cron hooks and
  `wp-content/uploads/helix-*`. If a rollback cannot move folders on the host's file system, Helix
  stops and keeps the current version.

## Requirements

- WordPress 6.2 or later (tested up to 7.2)
- PHP 7.4 or later
- MySQL 5.7+ or MariaDB 10.3+
- An administrator account. Helix adds its own capability, `helix_manage`, to administrators when
  it is activated.

## Installation

**From a release zip**

1. Download `helix-2.0.0.zip`.
2. In wp-admin go to **Plugins › Add New › Upload Plugin**, choose the zip and activate **Helix**.
3. Open **Helix** in the admin menu and run the first scan.

**From source**

```bash
git clone https://github.com/mtaha-builds/helix.git
cd helix
npm ci
npm run build
```

Put the folder in `wp-content/plugins/helix` and activate **Helix**. The compiled admin app in
`build/` is committed, so a checkout also works without Node. `composer install` is only needed
for the development tools (PHPCS, PHPUnit).

## WP-CLI

```bash
wp helix scan [--modules=<list>] [--type=<type>]
wp helix score [--format=json]
wp helix issues [--severity=<list>] [--status=<list>] [--per-page=<n>] [--format=<format>]
wp helix report [--format=pdf|html|md] [--period=30d] [--sections=<list>] [--output=<file>]
wp helix snapshot [<id>] [--format=<format>]
wp helix vulnerabilities [--format=<format>]

# Hub
wp helix hub code [--label=<label>]    # on a child site: create a pairing code
wp helix hub add <code> [--name=<name>] # on the hub: connect a child site
wp helix hub list
wp helix hub refresh [<id>...]
wp helix hub remove <id>...
```

## Hub setup

1. Install Helix on the site that will be your hub and on every site you want to watch.
2. On each child site, open **Hub** and create a pairing code (or run `wp helix hub code`). Codes
   start with `HLX1.`.
3. On the hub, open **Hub › Add site** and paste the code (or run `wp helix hub add <code>`).
4. The hub stores a key for each site and fetches signed summaries (grade, open issues, available
   updates) on a schedule. Requests with a bad signature are rejected.
5. To disconnect a site, remove it on the hub. Its key stops working at once.

## FAQ

**Does a scan change my site?**
No. Scans are read-only. Only cleanup, hardening and safe updates change anything, and only after
you confirm a preview. Each one makes a backup first and can be undone.

**Will Helix slow my site down?**
Not on public pages: nothing is loaded there unless you turn on Web Vitals. In wp-admin, Helix
loads its scripts only on its own pages. Scans and crawls run as throttled background jobs.

**Does Helix use AI?**
No external AI. Ask Helix, the client summary and the content signals are built-in rules that run
on your server. Words such as "possible" and "estimated" say how sure a finding is.

**Does Helix include a firewall and malware scanner?**
Yes. The optional Shield feature provides an application-level firewall with a log-only mode, login protection, two-factor authentication and CAPTCHA. The malware scanner checks WordPress and plugin files against official copies and looks for known malicious patterns in files and the database. It can quarantine suspicious files or restore files from official sources, with reversible actions. Malware detection is pattern-based and cannot guarantee that a site is free of malware. These protections are optional and should be reviewed before activation.

**Can Helix monitor whether my site is online?**
Yes. The optional Hub-based uptime monitoring feature allows one Helix site to check the availability of other paired Helix sites. Monitoring can run at configured intervals. You can also connect UptimeRobot and configure SMS notifications through your own Twilio account. A site cannot independently report its own complete outage, so monitoring should run from another site or external service.

**Does it work on multisite?**
Helix runs per site. Network-wide features are not available yet.

**What happens when I uninstall it?**
By default your data is kept. Turn on **Delete data on uninstall** in Settings to remove the
`hlx_*` tables and `helix_*` options as well.

## Roadmap

Helix is free and open source. All features included in the project are available to everyone without subscriptions, licence keys, paid feature restrictions, usage quotas or time-limited trials.

Development continues openly, and the roadmap reflects planned improvements rather than paid feature tiers.

Planned work:
- French translation of the interface and the fix guides
- A settings panel for every feature
- Screenshot comparison after updates
- Database rollback for safe updates
- Network (multisite) support

## Contributing

Issues and pull requests are welcome.

- PHP follows the WordPress Coding Standards: `composer install`, then `vendor/bin/phpcs`.
- JavaScript lives in `assets/src`: `npm run lint:js`, then `npm run build`.
- Each feature is self-contained in `includes/Features/<Name>/` and `assets/src/features/<id>/`.
  See `docs/HELIX.md` for the extension contract and `docs/ARCHITECTURE.md` for the overall design.
- Keep everything compatible with PHP 7.4 and WordPress 6.2.

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).

## Credits

Created by Muhammad Taha (https://github.com/mtaha-builds).

Helix started as **WP Support Snapshot** and was rebuilt as Helix 2.0.
