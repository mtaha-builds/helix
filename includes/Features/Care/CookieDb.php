<?php
/**
 * Built-in database of well-known cookies and tracker scripts.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

defined( 'ABSPATH' ) || exit;

/**
 * Patterns: exact name, a prefix ending in "*", or a pattern with "*" inside. Categories:
 * necessary, preferences, statistics, marketing. The site owner can override any entry
 * (option helix_care_cookie_overrides) before publishing the cookie table.
 */
final class CookieDb {

	/**
	 * Cookies: [ pattern, provider, category, purpose, duration ].
	 *
	 * @return array
	 */
	public static function cookies() {
		$n = 'necessary';
		$p = 'preferences';
		$s = 'statistics';
		$m = 'marketing';
		return array(
			// WordPress core.
			array( 'wordpress_logged_in_*', 'WordPress', $n, 'Keeps a signed-in user signed in.', 'Session or 14 days' ),
			array( 'wordpress_sec_*', 'WordPress', $n, 'Secure sign-in cookie for the dashboard.', 'Session or 14 days' ),
			array( 'wordpress_*', 'WordPress', $n, 'Sign-in cookie for the dashboard.', 'Session or 14 days' ),
			array( 'wordpress_test_cookie', 'WordPress', $n, 'Checks that the browser accepts cookies.', 'Session' ),
			array( 'wp-settings-*', 'WordPress', $p, 'Remembers dashboard layout choices for signed-in users.', '1 year' ),
			array( 'wp-settings-time-*', 'WordPress', $p, 'Time the dashboard settings were saved.', '1 year' ),
			array( 'wp_lang', 'WordPress', $n, 'Remembers the language chosen on the sign-in screen.', 'Session' ),
			array( 'comment_author_*', 'WordPress', $p, 'Remembers the name and email entered in a comment form.', '1 year' ),
			array( 'wp-postpass_*', 'WordPress', $n, 'Remembers the password of a protected post.', '10 days' ),
			array( 'wp_sharing_*', 'Jetpack', $n, 'Prevents duplicate share counts.', 'Session' ),
			array( 'helix_consent', 'Helix', $n, 'Stores the visitor\'s cookie choices.', 'Up to 6 months' ),
			// WooCommerce.
			array( 'woocommerce_cart_hash', 'WooCommerce', $n, 'Detects changes to the cart.', 'Session' ),
			array( 'woocommerce_items_in_cart', 'WooCommerce', $n, 'Knows whether the cart has items.', 'Session' ),
			array( 'wp_woocommerce_session_*', 'WooCommerce', $n, 'Links the visitor to their cart.', '2 days' ),
			array( 'woocommerce_recently_viewed', 'WooCommerce', $p, 'Powers the recently viewed products widget.', 'Session' ),
			array( 'store_notice*', 'WooCommerce', $p, 'Remembers that the store notice was closed.', 'Session' ),
			array( 'sbjs_*', 'WooCommerce (order attribution)', $s, 'Records how the visitor reached the store, for order attribution.', 'Session to 6 months' ),
			array( 'wc_cart_hash_*', 'WooCommerce', $n, 'Cart fragments cache key.', 'Session' ),
			array( 'tk_ai', 'WooCommerce / Jetpack', $s, 'Anonymous id for usage stats.', 'Session' ),
			// Jetpack / WordPress.com.
			array( 'tk_or', 'Jetpack', $s, 'Referrer tracking for WordPress.com stats.', '5 years' ),
			array( 'tk_r3d', 'Jetpack', $s, 'Referrer tracking for WordPress.com stats.', '3 days' ),
			array( 'tk_lr', 'Jetpack', $s, 'Last referrer for WordPress.com stats.', '1 year' ),
			array( 'tk_tc', 'Jetpack', $s, 'Connection referral for WordPress.com stats.', 'Session' ),
			array( 'tk_qs', 'Jetpack', $s, 'Query string tracking for WordPress.com stats.', '30 minutes' ),
			array( 'jetpackState', 'Jetpack', $n, 'Remembers Jetpack connection state for admins.', 'Session' ),
			array( 'jpp_math_pass', 'Jetpack', $n, 'Brute-force protection math check.', 'Session' ),
			array( 'akm_mobile', 'Jetpack', $p, 'Remembers the mobile theme choice.', '6 months' ),
			array( 'sso_*', 'WordPress.com', $n, 'Secure sign-on with WordPress.com.', 'Session' ),
			array( 'wpcom_*', 'WordPress.com', $n, 'WordPress.com hosting session.', 'Session' ),
			array( 'akismet_*', 'Akismet', $n, 'Spam protection for comments and forms.', 'Session' ),
			array( 'ak_bmsc', 'Akamai', $n, 'Bot protection on the CDN.', '2 hours' ),
			// Google Analytics / Tag Manager / Ads.
			array( '_ga', 'Google Analytics', $s, 'Tells visitors apart to count visits.', '2 years' ),
			array( '_ga_*', 'Google Analytics 4', $s, 'Keeps the session state for Google Analytics 4.', '2 years' ),
			array( '_gid', 'Google Analytics', $s, 'Tells visitors apart for 24 hours.', '24 hours' ),
			array( '_gat*', 'Google Analytics', $s, 'Throttles the request rate.', '1 minute' ),
			array( '__utma', 'Google Analytics (legacy)', $s, 'Tells visitors apart (Universal Analytics).', '2 years' ),
			array( '__utmb', 'Google Analytics (legacy)', $s, 'Session tracking (Universal Analytics).', '30 minutes' ),
			array( '__utmc', 'Google Analytics (legacy)', $s, 'Session tracking (Universal Analytics).', 'Session' ),
			array( '__utmt', 'Google Analytics (legacy)', $s, 'Throttles the request rate.', '10 minutes' ),
			array( '__utmz', 'Google Analytics (legacy)', $s, 'Traffic source of the visit.', '6 months' ),
			array( '_dc_gtm_*', 'Google Tag Manager', $s, 'Throttles Google Analytics requests from Tag Manager.', '1 minute' ),
			array( '_gcl_au', 'Google Ads', $m, 'Measures ad clicks that lead to conversions.', '3 months' ),
			array( '_gcl_aw', 'Google Ads', $m, 'Stores the ad click id.', '3 months' ),
			array( '_gcl_dc', 'Google Ads', $m, 'Stores the ad click id (Campaign Manager).', '3 months' ),
			array( '_gcl_*', 'Google Ads', $m, 'Conversion tracking.', '3 months' ),
			array( 'IDE', 'Google DoubleClick', $m, 'Shows and measures personalised ads.', '13 months' ),
			array( 'test_cookie', 'Google DoubleClick', $m, 'Checks whether the browser allows cookies.', '15 minutes' ),
			array( 'DSID', 'Google DoubleClick', $m, 'Links ad activity across devices.', '2 weeks' ),
			array( 'NID', 'Google', $m, 'Stores Google preferences and ad personalisation.', '6 months' ),
			array( '1P_JAR', 'Google', $m, 'Ad personalisation and statistics.', '1 month' ),
			array( 'AEC', 'Google', $n, 'Prevents fraudulent requests to Google.', '6 months' ),
			array( 'SOCS', 'Google', $p, 'Stores the visitor\'s Google cookie choices.', '13 months' ),
			array( 'CONSENT', 'Google', $p, 'Stores Google consent state.', '2 years' ),
			array( 'SID', 'Google', $m, 'Google account sign-in and ad personalisation.', '2 years' ),
			array( 'HSID', 'Google', $m, 'Google account security and ads.', '2 years' ),
			array( 'APISID', 'Google', $m, 'Personalises embedded Google services.', '2 years' ),
			array( 'SAPISID', 'Google', $m, 'Personalises embedded Google services.', '2 years' ),
			array( 'SSID', 'Google', $m, 'Personalises embedded Google services.', '2 years' ),
			array( '__Secure-*', 'Google', $m, 'Google sign-in and ad personalisation.', 'Up to 2 years' ),
			array( '_grecaptcha', 'Google reCAPTCHA', $n, 'Spam and bot protection on forms.', 'Persistent' ),
			// YouTube.
			array( 'YSC', 'YouTube', $m, 'Counts views of embedded YouTube videos.', 'Session' ),
			array( 'VISITOR_INFO1_LIVE', 'YouTube', $m, 'Estimates bandwidth and tracks embedded video use.', '6 months' ),
			array( 'VISITOR_PRIVACY_METADATA', 'YouTube', $m, 'Stores consent state for YouTube.', '6 months' ),
			array( 'PREF', 'YouTube', $p, 'Stores YouTube player preferences.', '8 months' ),
			array( 'yt-remote-*', 'YouTube', $m, 'Stores video player and casting preferences.', 'Session to persistent' ),
			array( 'LOGIN_INFO', 'YouTube', $m, 'YouTube sign-in state.', '2 years' ),
			// Vimeo and CDNs.
			array( 'vuid', 'Vimeo', $s, 'Counts views of embedded Vimeo videos.', '2 years' ),
			array( 'player', 'Vimeo', $p, 'Stores Vimeo player preferences.', '1 year' ),
			array( '__cf_bm', 'Cloudflare', $n, 'Bot protection on the CDN.', '30 minutes' ),
			array( 'cf_clearance', 'Cloudflare', $n, 'Proves a security challenge was passed.', '1 year' ),
			array( '_cfuvid', 'Cloudflare', $n, 'Rate limiting on the CDN.', 'Session' ),
			array( '__cflb', 'Cloudflare', $n, 'Load balancing.', '1 day' ),
			// Meta / Facebook.
			array( '_fbp', 'Meta Pixel', $m, 'Tracks visits for Facebook and Instagram ads.', '3 months' ),
			array( '_fbc', 'Meta Pixel', $m, 'Stores the last Facebook ad click.', '3 months' ),
			array( 'fr', 'Meta', $m, 'Delivers and measures Facebook ads.', '3 months' ),
			array( 'datr', 'Meta', $m, 'Identifies the browser for Facebook security and ads.', '2 years' ),
			array( 'sb', 'Meta', $m, 'Facebook browser identification.', '2 years' ),
			array( 'c_user', 'Meta', $m, 'Facebook sign-in.', '1 year' ),
			array( 'xs', 'Meta', $m, 'Facebook session.', '1 year' ),
			// Hotjar.
			array( '_hjSessionUser_*', 'Hotjar', $s, 'Keeps a Hotjar user id across visits.', '1 year' ),
			array( '_hjSession_*', 'Hotjar', $s, 'Keeps the current Hotjar session.', '30 minutes' ),
			array( '_hjid', 'Hotjar', $s, 'Hotjar user id.', '1 year' ),
			array( '_hjFirstSeen', 'Hotjar', $s, 'Marks a visitor\'s first session.', '30 minutes' ),
			array( '_hjIncludedInSessionSample*', 'Hotjar', $s, 'Whether the session is recorded.', '30 minutes' ),
			array( '_hjAbsoluteSessionInProgress', 'Hotjar', $s, 'Detects the first page view of a session.', '30 minutes' ),
			array( '_hjTLDTest', 'Hotjar', $s, 'Finds the right cookie domain.', 'Session' ),
			array( '_hj*', 'Hotjar', $s, 'Behaviour analytics and session recordings.', 'Up to 1 year' ),
			// Microsoft.
			array( '_clck', 'Microsoft Clarity', $s, 'Keeps a Clarity user id.', '1 year' ),
			array( '_clsk', 'Microsoft Clarity', $s, 'Joins page views into one Clarity session.', '1 day' ),
			array( 'CLID', 'Microsoft Clarity', $s, 'Identifies the first Clarity visit.', '1 year' ),
			array( 'MUID', 'Microsoft', $m, 'Identifies the browser for Microsoft ads and Clarity.', '13 months' ),
			array( 'SM', 'Microsoft Clarity', $s, 'Synchronises the Clarity id across Microsoft domains.', 'Session' ),
			array( '_uetsid', 'Microsoft Ads', $m, 'Bing Ads session tracking.', '1 day' ),
			array( '_uetvid', 'Microsoft Ads', $m, 'Bing Ads visitor tracking.', '13 months' ),
			array( 'ANONCHK', 'Microsoft', $m, 'Checks the Microsoft ads session.', '10 minutes' ),
			// LinkedIn.
			array( 'li_sugr', 'LinkedIn', $m, 'Browser identifier for LinkedIn ads.', '3 months' ),
			array( 'bcookie', 'LinkedIn', $m, 'Browser id for LinkedIn embeds and ads.', '1 year' ),
			array( 'lidc', 'LinkedIn', $m, 'Data centre selection for LinkedIn.', '1 day' ),
			array( 'UserMatchHistory', 'LinkedIn', $m, 'LinkedIn ad syncing.', '1 month' ),
			array( 'AnalyticsSyncHistory', 'LinkedIn', $m, 'LinkedIn analytics syncing.', '1 month' ),
			array( 'li_gc', 'LinkedIn', $p, 'Stores LinkedIn cookie consent.', '6 months' ),
			array( 'li_fat_id', 'LinkedIn', $m, 'Measures LinkedIn ad conversions.', '1 month' ),
			array( 'ln_or', 'LinkedIn', $s, 'LinkedIn Insight Tag sampling.', '1 day' ),
			array( '_li_ss', 'LinkedIn', $m, 'LinkedIn Insight Tag.', '1 month' ),
			// HubSpot.
			array( '__hstc', 'HubSpot', $m, 'Tracks visitors for HubSpot marketing.', '6 months' ),
			array( 'hubspotutk', 'HubSpot', $m, 'Identifies a visitor for HubSpot forms and contacts.', '6 months' ),
			array( '__hssc', 'HubSpot', $s, 'Keeps the HubSpot session.', '30 minutes' ),
			array( '__hssrc', 'HubSpot', $s, 'Detects a new HubSpot session.', 'Session' ),
			array( '__hs_opt_out', 'HubSpot', $p, 'Remembers a HubSpot privacy opt-out.', '6 months' ),
			array( '__hs_*', 'HubSpot', $p, 'HubSpot consent and settings.', 'Up to 6 months' ),
			array( 'messagesUtk', 'HubSpot', $p, 'Remembers HubSpot chat conversations.', '6 months' ),
			// TikTok, Pinterest, X, Snap, Reddit.
			array( '_ttp', 'TikTok Pixel', $m, 'Measures TikTok ad performance.', '13 months' ),
			array( 'ttcsid*', 'TikTok Pixel', $m, 'TikTok session tracking.', 'Session' ),
			array( '_tt_enable_cookie', 'TikTok Pixel', $m, 'Checks whether TikTok can set cookies.', '13 months' ),
			array( '_pin_unauth', 'Pinterest Tag', $m, 'Pinterest ad tracking.', '1 year' ),
			array( '_pinterest_*', 'Pinterest', $m, 'Pinterest session and ads.', 'Up to 1 year' ),
			array( '_epik', 'Pinterest Tag', $m, 'Pinterest ad click id.', '1 year' ),
			array( 'personalization_id', 'X (Twitter)', $m, 'X ad personalisation for embeds.', '2 years' ),
			array( 'guest_id*', 'X (Twitter)', $m, 'X visitor id for embeds and ads.', '2 years' ),
			array( 'muc_ads', 'X (Twitter)', $m, 'X ad measurement.', '2 years' ),
			array( '_twitter_sess', 'X (Twitter)', $n, 'X session for embeds.', 'Session' ),
			array( '_scid', 'Snap Pixel', $m, 'Snapchat ad tracking.', '13 months' ),
			array( '_sctr', 'Snap Pixel', $m, 'Snapchat ad tracking.', '1 year' ),
			array( '_rdt_uuid', 'Reddit Pixel', $m, 'Reddit ad tracking.', '3 months' ),
			// Payments.
			array( '__stripe_mid', 'Stripe', $n, 'Fraud prevention during payment.', '1 year' ),
			array( '__stripe_sid', 'Stripe', $n, 'Fraud prevention during payment.', '30 minutes' ),
			array( 'ts_c', 'PayPal', $n, 'PayPal fraud prevention.', '3 years' ),
			array( 'tsrce', 'PayPal', $n, 'PayPal checkout.', '3 days' ),
			array( 'x-pp-s', 'PayPal', $n, 'PayPal session.', 'Session' ),
			array( 'nsid', 'PayPal', $n, 'PayPal session.', 'Session' ),
			array( 'l7_az', 'PayPal', $n, 'PayPal load balancing.', '30 minutes' ),
			// Other analytics, testing and chat tools.
			array( '_pk_id.*', 'Matomo', $s, 'Matomo visitor id.', '13 months' ),
			array( '_pk_ses.*', 'Matomo', $s, 'Matomo session.', '30 minutes' ),
			array( '_pk_ref.*', 'Matomo', $s, 'Matomo referrer.', '6 months' ),
			array( 'MATOMO_SESSID', 'Matomo', $n, 'Matomo opt-out and admin session.', 'Session' ),
			array( 'ajs_anonymous_id', 'Segment', $s, 'Segment anonymous visitor id.', '1 year' ),
			array( 'ajs_user_id', 'Segment', $s, 'Segment user id.', '1 year' ),
			array( 'mp_*_mixpanel', 'Mixpanel', $s, 'Mixpanel visitor analytics.', '1 year' ),
			array( 'amplitude_id*', 'Amplitude', $s, 'Amplitude visitor analytics.', '10 years' ),
			array( 'intercom-id-*', 'Intercom', $p, 'Identifies the visitor for Intercom chat.', '9 months' ),
			array( 'intercom-session-*', 'Intercom', $p, 'Keeps the Intercom chat session.', '1 week' ),
			array( 'intercom-device-id-*', 'Intercom', $p, 'Identifies the device for Intercom chat.', '9 months' ),
			array( 'crisp-client*', 'Crisp', $p, 'Keeps the Crisp chat session.', '6 months' ),
			array( '__tawkuuid', 'Tawk.to', $p, 'Identifies the visitor for Tawk.to chat.', '6 months' ),
			array( 'TawkConnectionTime', 'Tawk.to', $p, 'Tawk.to chat connection.', 'Session' ),
			array( '_zlcmid', 'Zendesk Chat', $p, 'Zendesk chat id.', '1 year' ),
			array( '__zlcmid', 'Zendesk Chat', $p, 'Zendesk chat id.', '1 year' ),
			array( 'mailchimp_landing_site', 'Mailchimp for WooCommerce', $m, 'Attributes orders to Mailchimp campaigns.', '1 month' ),
			array( 'mailchimp.cart.*', 'Mailchimp for WooCommerce', $m, 'Abandoned cart emails.', '1 month' ),
			array( '_mkto_trk', 'Marketo', $m, 'Marketo visitor tracking.', '2 years' ),
			array( '_vwo_*', 'VWO', $s, 'A/B testing.', '1 year' ),
			array( '_vis_opt_*', 'VWO', $s, 'A/B testing.', '100 days' ),
			array( 'optimizelyEndUserId', 'Optimizely', $s, 'A/B testing visitor id.', '6 months' ),
			array( 'pll_language', 'Polylang', $p, 'Remembers the chosen language.', '1 year' ),
			array( 'wp-wpml_current_language', 'WPML', $p, 'Remembers the chosen language.', 'Session' ),
			array( '_icl_*', 'WPML', $p, 'Language redirection.', '1 day' ),
			array( 'PHPSESSID', 'PHP (plugin or theme)', $n, 'Keeps a server session for a plugin or theme.', 'Session' ),
			array( 'cookielawinfo-*', 'CookieYes', $n, 'Stores cookie choices of another consent plugin.', '1 year' ),
			array( 'cmplz_*', 'Complianz', $n, 'Stores cookie choices of another consent plugin.', '1 year' ),
			array( 'CookieConsent', 'Cookiebot', $n, 'Stores cookie choices of another consent plugin.', '1 year' ),
			array( 'euconsent-v2', 'IAB TCF', $m, 'IAB consent string for ad vendors.', '1 year' ),
		);
	}

	/**
	 * Tracker scripts and embeds: [ needle, provider, category, kind script|iframe|inline ].
	 *
	 * @return array
	 */
	public static function scripts() {
		return array(
			array( 'googletagmanager.com/gtag/js', 'Google Analytics / Ads (gtag)', 'statistics', 'script' ),
			array( 'googletagmanager.com/gtm.js', 'Google Tag Manager', 'statistics', 'script' ),
			array( 'google-analytics.com/analytics.js', 'Google Analytics (legacy)', 'statistics', 'script' ),
			array( 'google-analytics.com/ga.js', 'Google Analytics (legacy)', 'statistics', 'script' ),
			array( 'googleadservices.com', 'Google Ads', 'marketing', 'script' ),
			array( 'googlesyndication.com', 'Google AdSense', 'marketing', 'script' ),
			array( 'doubleclick.net', 'Google DoubleClick', 'marketing', 'script' ),
			array( 'connect.facebook.net', 'Meta Pixel / Facebook SDK', 'marketing', 'script' ),
			array( 'static.hotjar.com', 'Hotjar', 'statistics', 'script' ),
			array( 'script.hotjar.com', 'Hotjar', 'statistics', 'script' ),
			array( 'clarity.ms', 'Microsoft Clarity', 'statistics', 'script' ),
			array( 'bat.bing.com', 'Microsoft Ads', 'marketing', 'script' ),
			array( 'snap.licdn.com', 'LinkedIn Insight Tag', 'marketing', 'script' ),
			array( 'platform.linkedin.com', 'LinkedIn', 'marketing', 'script' ),
			array( 'js.hs-scripts.com', 'HubSpot', 'marketing', 'script' ),
			array( 'js.hs-analytics.net', 'HubSpot', 'marketing', 'script' ),
			array( 'js.hsforms.net', 'HubSpot forms', 'marketing', 'script' ),
			array( 'js.usemessages.com', 'HubSpot chat', 'preferences', 'script' ),
			array( 'analytics.tiktok.com', 'TikTok Pixel', 'marketing', 'script' ),
			array( 's.pinimg.com/ct', 'Pinterest Tag', 'marketing', 'script' ),
			array( 'static.ads-twitter.com', 'X (Twitter) ads', 'marketing', 'script' ),
			array( 'platform.twitter.com', 'X (Twitter) embeds', 'marketing', 'script' ),
			array( 'sc-static.net/scevent', 'Snap Pixel', 'marketing', 'script' ),
			array( 'redditstatic.com/ads', 'Reddit Pixel', 'marketing', 'script' ),
			array( 'cdn.segment.com', 'Segment', 'statistics', 'script' ),
			array( 'cdn.mxpnl.com', 'Mixpanel', 'statistics', 'script' ),
			array( 'cdn.amplitude.com', 'Amplitude', 'statistics', 'script' ),
			array( 'stats.wp.com', 'Jetpack Stats', 'statistics', 'script' ),
			array( 'pixel.wp.com', 'Jetpack Stats', 'statistics', 'script' ),
			array( 'widget.intercom.io', 'Intercom', 'preferences', 'script' ),
			array( 'embed.tawk.to', 'Tawk.to', 'preferences', 'script' ),
			array( 'client.crisp.chat', 'Crisp', 'preferences', 'script' ),
			array( 'matomo.js', 'Matomo', 'statistics', 'script' ),
			array( 'piwik.js', 'Matomo', 'statistics', 'script' ),
			array( 'maps.googleapis.com', 'Google Maps', 'marketing', 'script' ),
			array( 'js.stripe.com', 'Stripe', 'necessary', 'script' ),
			array( 'paypal.com/sdk', 'PayPal', 'necessary', 'script' ),
			array( 'google.com/recaptcha', 'Google reCAPTCHA', 'necessary', 'script' ),
			array( 'challenges.cloudflare.com/turnstile', 'Cloudflare Turnstile', 'necessary', 'script' ),
			array( 'youtube.com/embed', 'YouTube', 'marketing', 'iframe' ),
			array( 'youtube-nocookie.com/embed', 'YouTube (privacy-enhanced)', 'marketing', 'iframe' ),
			array( 'player.vimeo.com', 'Vimeo', 'statistics', 'iframe' ),
			array( 'google.com/maps/embed', 'Google Maps', 'marketing', 'iframe' ),
			// Inline code signatures.
			array( "gtag('config'", 'Google Analytics / Ads (gtag)', 'statistics', 'inline' ),
			array( 'gtag("config"', 'Google Analytics / Ads (gtag)', 'statistics', 'inline' ),
			array( 'fbq(', 'Meta Pixel', 'marketing', 'inline' ),
			array( '_hjSettings', 'Hotjar', 'statistics', 'inline' ),
			array( 'clarity.ms/tag', 'Microsoft Clarity', 'statistics', 'inline' ),
			array( '_linkedin_partner_id', 'LinkedIn Insight Tag', 'marketing', 'inline' ),
			array( 'ttq.load', 'TikTok Pixel', 'marketing', 'inline' ),
			array( 'pintrk(', 'Pinterest Tag', 'marketing', 'inline' ),
			array( 'twq(', 'X (Twitter) ads', 'marketing', 'inline' ),
			array( 'snaptr(', 'Snap Pixel', 'marketing', 'inline' ),
			array( "'GTM-", 'Google Tag Manager', 'statistics', 'inline' ),
			array( '"GTM-', 'Google Tag Manager', 'statistics', 'inline' ),
			array( '_paq.push', 'Matomo', 'statistics', 'inline' ),
		);
	}

	/**
	 * Match a cookie name. Overrides first, then exact names, then the longest prefix.
	 *
	 * @param string $name Cookie name.
	 * @return array|null { provider, category, purpose, duration, pattern }
	 */
	public static function match_cookie( $name ) {
		$name      = (string) $name;
		$overrides = function_exists( 'get_option' ) ? get_option( 'helix_care_cookie_overrides', array() ) : array();
		if ( is_array( $overrides ) && isset( $overrides[ $name ] ) && is_array( $overrides[ $name ] ) ) {
			return array_merge(
				array(
					'provider' => '',
					'category' => 'necessary',
					'purpose'  => '',
					'duration' => '',
					'pattern'  => $name,
				),
				$overrides[ $name ]
			);
		}
		$best     = null;
		$best_len = -1;
		foreach ( self::cookies() as $c ) {
			$pat = $c[0];
			$pos = strpos( $pat, '*' );
			if ( false === $pos ) {
				$ok  = $pat === $name;
				$len = 1000;
			} elseif ( strlen( $pat ) - 1 === $pos ) {
				$prefix = substr( $pat, 0, -1 );
				$ok     = '' !== $prefix && 0 === strpos( $name, $prefix );
				$len    = strlen( $prefix );
			} else {
				$re  = '/^' . str_replace( '\*', '.*', preg_quote( $pat, '/' ) ) . '$/';
				$ok  = (bool) preg_match( $re, $name );
				$len = strlen( $pat ) - 1;
			}
			if ( $ok && $len > $best_len ) {
				$best     = $c;
				$best_len = $len;
			}
		}
		if ( ! $best ) {
			return null;
		}
		return array(
			'provider' => $best[1],
			'category' => $best[2],
			'purpose'  => $best[3],
			'duration' => $best[4],
			'pattern'  => $best[0],
		);
	}

	/**
	 * Match a script/iframe src, or inline code.
	 *
	 * @param string $haystack Src URL or code.
	 * @param bool   $inline   Whether it is inline code.
	 * @return array|null { provider, category, kind, needle }
	 */
	public static function match_script( $haystack, $inline = false ) {
		$haystack = (string) $haystack;
		if ( '' === $haystack ) {
			return null;
		}
		foreach ( self::scripts() as $s ) {
			$is_inline_sig = 'inline' === $s[3];
			// Inline code can also load a known URL (e.g. the GTM or Hotjar loaders).
			if ( ! $inline && $is_inline_sig ) {
				continue;
			}
			if ( false !== stripos( $haystack, $s[0] ) ) {
				return array(
					'provider' => $s[1],
					'category' => $s[2],
					'kind'     => $s[3],
					'needle'   => $s[0],
				);
			}
		}
		return null;
	}

	/**
	 * Category labels.
	 *
	 * @return array
	 */
	public static function categories() {
		return array(
			'necessary'   => __( 'Necessary', 'helix' ),
			'preferences' => __( 'Preferences', 'helix' ),
			'statistics'  => __( 'Statistics', 'helix' ),
			'marketing'   => __( 'Marketing', 'helix' ),
			'unknown'     => __( 'Not yet classified', 'helix' ),
		);
	}
}
