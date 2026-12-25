<?php
/**
 * Fix guides for uptime findings and causes.
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

defined( 'ABSPATH' ) || exit;

/**
 * Codes: uptime.<check> for findings, uptime.cause.<cause> for incident causes.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		$cron_doc = array( __( 'WordPress: Hooking WP-Cron into the system task scheduler', 'helix' ), 'https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/' );
		$ssl_doc  = array( __( 'Let\'s Encrypt: how it works', 'helix' ), 'https://letsencrypt.org/how-it-works/' );
		return array(
			'uptime.down'               => array(
				'title'   => __( 'Bring a site that is down back online', 'helix' ),
				'summary' => __( 'The monitor failed several checks in a row, so the site is treated as down for visitors.', 'helix' ),
				'why'     => __( 'Every minute down loses visitors, orders and search trust. Search engines that hit errors for long periods lower rankings.', 'helix' ),
				'steps'   => array(
					__( 'Open the site in a private browser window. If it loads, the outage may be over or limited to some regions; use "Check now" in Uptime.', 'helix' ),
					__( 'Read the cause on the incident: domain, connection, timeout, server error, certificate or missing text. Each has its own guide below.', 'helix' ),
					__( 'Server errors (500, 502, 503): check the host\'s status page and the PHP error log. A plugin update just before the incident is the usual suspect; Helix Safe updates can roll it back.', 'helix' ),
					__( 'Timeouts and refused connections: the server is overloaded or stopped. Contact the host with the incident start time.', 'helix' ),
					__( 'When it is back, Helix closes the incident and sends a recovery alert if you asked for one.', 'helix' ),
				),
				'docs'    => array( array( __( 'WordPress: Common errors', 'helix' ), 'https://wordpress.org/documentation/article/common-wordpress-errors/' ) ),
				'effort'  => 'hour',
				'impact'  => 'high',
				'pillar'  => 'reliability',
			),
			'uptime.ssl'                => array(
				'title'   => __( 'Renew an SSL certificate before it expires', 'helix' ),
				'summary' => __( 'The site\'s HTTPS certificate expires soon (or has expired).', 'helix' ),
				'why'     => __( 'Browsers block sites with expired certificates behind a full-page warning. Most visitors leave and forms stop working.', 'helix' ),
				'steps'   => array(
					__( 'Find who issued the certificate (shown on the monitor). Let\'s Encrypt certificates last 90 days and are renewed by the host automatically.', 'helix' ),
					__( 'If renewal is automatic but the date is close, the renewal is failing: common reasons are DNS pointing elsewhere, a CDN in front of the site, or a blocked /.well-known/acme-challenge/ path.', 'helix' ),
					__( 'Renew or reissue the certificate in the hosting panel, or ask the host to do it.', 'helix' ),
					__( 'Use "Check now" in Uptime to confirm the new expiry date.', 'helix' ),
				),
				'docs'    => array( $ssl_doc ),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'reliability',
			),
			'uptime.slow'               => array(
				'title'   => __( 'Speed up a slow first response', 'helix' ),
				'summary' => __( 'The home page takes longer than your threshold to answer, measured from the monitoring server.', 'helix' ),
				'why'     => __( 'Slow first responses delay everything else on the page and are an early sign of an overloaded server.', 'helix' ),
				'steps'   => array(
					__( 'Compare with the response-time chart: a sudden jump often lines up with a plugin update or a traffic spike.', 'helix' ),
					__( 'Make sure page caching works for logged-out visitors (the host\'s cache or a caching plugin).', 'helix' ),
					__( 'Run Performance lab on that site to see which plugin costs the most time.', 'helix' ),
					__( 'If it stays slow with caching on, the hosting plan may be too small.', 'helix' ),
				),
				'docs'    => array( array( __( 'web.dev: Time to First Byte', 'helix' ), 'https://web.dev/articles/ttfb' ) ),
				'effort'  => 'hour',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'uptime.heartbeat'          => array(
				'title'   => __( 'Keep scheduled tasks (WP-Cron) running', 'helix' ),
				'summary' => __( 'The site records a heartbeat every 5 minutes from WP-Cron. The heartbeat stopped or keeps pausing.', 'helix' ),
				'why'     => __( 'Scheduled posts, backups, update checks, emails from plugins and Helix monitoring all depend on WP-Cron.', 'helix' ),
				'steps'   => array(
					__( 'If wp-config.php sets DISABLE_WP_CRON, a server cron job must call wp-cron.php. Ask the host whether it is set up.', 'helix' ),
					__( 'On low-traffic sites WP-Cron only runs when someone visits. A real server cron job every 5 minutes fixes the gaps.', 'helix' ),
					__( 'Check Tools > Site Health for "scheduled event has failed" messages.', 'helix' ),
					__( 'Long gaps that match an outage elsewhere usually mean the whole site was down.', 'helix' ),
				),
				'snippet'      => "*/5 * * * * curl -s https://example.com/wp-cron.php?doing_wp_cron > /dev/null 2>&1",
				'snippet_lang' => 'bash',
				'docs'    => array( $cron_doc ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'uptime.cause.dns'          => array(
				'title'   => __( 'Domain does not resolve', 'helix' ),
				'summary' => __( 'The domain name has no address, so no browser can find the server.', 'helix' ),
				'why'     => __( 'Usually an expired domain, changed name servers or a deleted DNS record.', 'helix' ),
				'steps'   => array(
					__( 'Check the domain registration has not expired (registrar account).', 'helix' ),
					__( 'Check the name servers and the A / AAAA or CNAME record point at the host.', 'helix' ),
					__( 'DNS changes can take up to a few hours to spread.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'reliability',
			),
			'uptime.cause.timeout'      => array(
				'title'   => __( 'Site did not answer in time', 'helix' ),
				'summary' => __( 'The server accepted the connection or was unreachable, but no answer arrived before the timeout.', 'helix' ),
				'why'     => __( 'Overloaded servers, long-running PHP, or a firewall dropping traffic.', 'helix' ),
				'steps'   => array(
					__( 'Look for traffic spikes or bots in the host\'s access logs.', 'helix' ),
					__( 'Check that page caching is on.', 'helix' ),
					__( 'Ask the host whether the server hit its CPU or memory limits at the incident time.', 'helix' ),
				),
				'effort'  => 'hour',
				'impact'  => 'high',
				'pillar'  => 'reliability',
			),
			'uptime.cause.connect'      => array(
				'title'   => __( 'Connection refused', 'helix' ),
				'summary' => __( 'Nothing accepted the connection on the web port.', 'helix' ),
				'why'     => __( 'The web server is stopped, restarting, or a firewall rejects the monitor.', 'helix' ),
				'steps'   => array(
					__( 'Contact the host with the incident start time.', 'helix' ),
					__( 'If only the monitor is refused, allow its IP address in the server firewall.', 'helix' ),
				),
				'effort'  => 'hour',
				'impact'  => 'high',
				'pillar'  => 'reliability',
			),
			'uptime.cause.http_5xx'     => array(
				'title'   => __( 'Server error (5xx)', 'helix' ),
				'summary' => __( 'The server answered with an error code such as 500, 502, 503 or 504.', 'helix' ),
				'why'     => __( '500 is usually a PHP fatal error, 502/504 a crashed or slow PHP worker, 503 maintenance or overload.', 'helix' ),
				'steps'   => array(
					__( 'Read the PHP error log (Helix Errors on that site shows it).', 'helix' ),
					__( 'If an update ran just before, roll it back with Safe updates.', 'helix' ),
					__( 'A leftover .maintenance file in the WordPress folder keeps the site in maintenance mode: delete it.', 'helix' ),
				),
				'effort'  => 'hour',
				'impact'  => 'high',
				'pillar'  => 'reliability',
			),
			'uptime.cause.http_4xx'     => array(
				'title'   => __( 'Page not found or refused (4xx)', 'helix' ),
				'summary' => __( 'The monitored address answered 404, 410 or another client error.', 'helix' ),
				'why'     => __( 'The page moved, permalinks broke, or the monitor watches the wrong address.', 'helix' ),
				'steps'   => array(
					__( 'Open the address in a browser.', 'helix' ),
					__( 'If permalinks broke, re-save Settings > Permalinks.', 'helix' ),
					__( 'If the address changed on purpose, edit the monitor.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'uptime.cause.ssl'          => array(
				'title'   => __( 'Certificate problem', 'helix' ),
				'summary' => __( 'The HTTPS connection failed: expired, self-signed or wrong-name certificate.', 'helix' ),
				'why'     => __( 'Browsers refuse the same connection, so visitors see a security warning.', 'helix' ),
				'steps'   => array(
					__( 'Check the certificate details on the monitor (issuer and expiry).', 'helix' ),
					__( 'Reissue the certificate for the exact domain, including or excluding www as the site uses it.', 'helix' ),
				),
				'docs'    => array( $ssl_doc ),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'reliability',
			),
			'uptime.cause.keyword'      => array(
				'title'   => __( 'Expected text missing or unwanted text found', 'helix' ),
				'summary' => __( 'The page loaded, but its content did not match the keyword rule on the monitor.', 'helix' ),
				'why'     => __( 'Catches "white screens", database errors shown with a 200 status, hacked pages and maintenance screens that a status code alone misses.', 'helix' ),
				'steps'   => array(
					__( 'Open the page and look for the text.', 'helix' ),
					__( '"Error establishing a database connection" means the database is down or the credentials changed.', 'helix' ),
					__( 'If the text changed on purpose, update the keyword on the monitor.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'uptime.cause.blocked'      => array(
				'title'   => __( 'Site answered, but blocked the check', 'helix' ),
				'summary' => __( 'The server replied 401, 403 or 429 to the monitor. Helix counts this as up because the server is alive.', 'helix' ),
				'why'     => __( 'Firewalls and bot protection sometimes block monitoring requests. The site may still be fine for people.', 'helix' ),
				'steps'   => array(
					__( 'Allow the user agent "Helix uptime monitor" or the hub server\'s IP in the firewall.', 'helix' ),
					__( 'Or monitor a public page that is not behind a login.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'reliability',
			),
			'uptime.robot'              => array(
				'title'   => __( 'Connect UptimeRobot', 'helix' ),
				'summary' => __( 'Use your own UptimeRobot account to watch a site from outside when you do not run a Helix hub.', 'helix' ),
				'why'     => __( 'A site cannot report its own outage. An outside service can, and Helix shows its history next to everything else.', 'helix' ),
				'steps'   => array(
					__( 'In UptimeRobot: Integrations & API > Main API key (read-write lets Helix create monitors; read-only is enough to show them).', 'helix' ),
					__( 'In Helix: Uptime > Integrations, paste the key and save. It is stored encrypted and never shown again.', 'helix' ),
					__( 'Helix reads monitors every 5 minutes. Only the API key and the monitored address are sent to UptimeRobot.', 'helix' ),
				),
				'docs'    => array( array( __( 'UptimeRobot API documentation', 'helix' ), 'https://uptimerobot.com/api/' ) ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'uptime.sms'                => array(
				'title'   => __( 'Send SMS alerts with Twilio', 'helix' ),
				'summary' => __( 'Down and recovery alerts by text message through your own Twilio account.', 'helix' ),
				'why'     => __( 'Text messages reach you when email is not checked. Helix sends at most 10 per hour to protect your Twilio balance.', 'helix' ),
				'steps'   => array(
					__( 'In the Twilio Console copy the Account SID and Auth Token, and buy or verify a sender number.', 'helix' ),
					__( 'In Helix: Uptime > Alerts, add them and the numbers to text in international format (+15551234567).', 'helix' ),
					__( 'Use "Send test SMS" once to confirm.', 'helix' ),
				),
				'docs'    => array( array( __( 'Twilio: Send an SMS', 'helix' ), 'https://www.twilio.com/docs/messaging/quickstart' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'reliability',
			),
		);
	}
}
