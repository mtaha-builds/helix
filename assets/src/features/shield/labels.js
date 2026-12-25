/**
 * Shield labels: rules, kinds, actions and modes (plain English, sentence case).
 */
import { __ } from '@wordpress/i18n';

export const RULES = [
	{
		id: 'sqli',
		label: __( 'SQL injection', 'helix' ),
		help: __( 'Database commands hidden in links and forms, such as UNION SELECT or SLEEP(5).', 'helix' ),
		trustsEditors: true,
	},
	{
		id: 'xss',
		label: __( 'Cross-site scripting', 'helix' ),
		help: __( 'Script tags and event handlers sent in links and forms to run code in visitors’ browsers.', 'helix' ),
		trustsEditors: true,
	},
	{
		id: 'traversal',
		label: __( 'Path traversal and file inclusion', 'helix' ),
		help: __( 'Attempts to reach files such as wp-config.php or /etc/passwd with ../ or php:// addresses.', 'helix' ),
		trustsEditors: true,
	},
	{
		id: 'object',
		label: __( 'PHP object injection', 'helix' ),
		help: __( 'Serialized PHP objects in requests or cookies, used to abuse vulnerable plugins.', 'helix' ),
		trustsEditors: true,
	},
	{
		id: 'uploads',
		label: __( 'Uploads that could run as code', 'helix' ),
		help: __( 'Files named .php, .phtml, .phar and similar, or images with PHP code inside.', 'helix' ),
		trustsEditors: true,
	},
	{
		id: 'bots',
		label: __( 'Attack tools', 'helix' ),
		help: __( 'Requests from scanners such as sqlmap, WPScan, Nikto and Nuclei. Search engines are not affected.', 'helix' ),
	},
	{
		id: 'multicall',
		label: __( 'XML-RPC multicall abuse', 'helix' ),
		help: __( 'Hundreds of password guesses packed into one XML-RPC request. Normal Jetpack traffic does not look like this, but check the log before switching to Block.', 'helix' ),
	},
	{
		id: 'enum',
		label: __( 'Username discovery', 'helix' ),
		help: __( 'Logged-out visitors listing usernames through ?author=1 or /wp-json/wp/v2/users.', 'helix' ),
	},
	{
		id: 'blocklist',
		label: __( 'Block list', 'helix' ),
		help: __( 'Addresses and ranges you list below.', 'helix' ),
	},
];

export const RULE_LABEL = RULES.reduce( ( m, r ) => ( { ...m, [ r.id ]: r.label } ), {
	rate_xmlrpc: __( 'XML-RPC rate limit', 'helix' ),
	rate_rest: __( 'REST API rate limit', 'helix' ),
	rate_404: __( '404 rate limit', 'helix' ),
	password: __( 'Password', 'helix' ),
	xmlrpc: __( 'XML-RPC sign-in', 'helix' ),
	totp: __( 'Authenticator code', 'helix' ),
	backup: __( 'Backup code', 'helix' ),
	setup: __( 'Two-factor set up', 'helix' ),
	new_device: __( 'New device', 'helix' ),
	login: __( 'Sign-in form', 'helix' ),
	register: __( 'Registration form', 'helix' ),
	lostpassword: __( 'Lost password form', 'helix' ),
	settings: __( 'Settings', 'helix' ),
	recovery: __( 'Recovery link', 'helix' ),
	loader: __( 'Early loader', 'helix' ),
	manual: __( 'Manual release', 'helix' ),
	code: __( 'Two-factor code', 'helix' ),
	enabled: __( 'Two-factor on', 'helix' ),
	disabled: __( 'Two-factor off', 'helix' ),
	reset: __( 'Two-factor reset', 'helix' ),
	backup_codes: __( 'Backup codes', 'helix' ),
} );

export const RATES = [
	{
		id: 'xmlrpc',
		label: __( 'XML-RPC', 'helix' ),
		help: __( 'Requests to xmlrpc.php per minute from one address. If Jetpack is connected (always on WordPress.com), run this in Log only for a week first: Jetpack’s servers talk to the site over XML-RPC and can be busy during syncs.', 'helix' ),
	},
	{
		id: 'rest',
		label: __( 'REST API (logged out)', 'helix' ),
		help: __( 'Requests to /wp-json/ per minute from one logged-out address.', 'helix' ),
	},
	{
		id: '404',
		label: __( 'Page not found (404)', 'helix' ),
		help: __( 'Missing pages per minute from one logged-out address; scanners hit hundreds.', 'helix' ),
	},
];

export const MODES = [
	{ value: 'off', label: __( 'Off', 'helix' ) },
	{ value: 'log', label: __( 'Log only', 'helix' ) },
	{ value: 'block', label: __( 'Block', 'helix' ) },
];

export const KINDS = {
	firewall: { label: __( 'Firewall', 'helix' ), icon: 'shield' },
	rate: { label: __( 'Rate limit', 'helix' ), icon: 'timer' },
	login: { label: __( 'Sign-in', 'helix' ), icon: 'log-in' },
	lockout: { label: __( 'Lockout', 'helix' ), icon: 'lock' },
	twofa: { label: __( 'Two-factor', 'helix' ), icon: 'key' },
	captcha: { label: __( 'CAPTCHA', 'helix' ), icon: 'fingerprint' },
	admin: { label: __( 'Admin change', 'helix' ), icon: 'settings' },
};

export const ACTIONS = {
	blocked: { label: __( 'Blocked', 'helix' ), tone: 'danger', icon: 'x-circle' },
	logged: { label: __( 'Logged', 'helix' ), tone: 'warning', icon: 'eye' },
	failed: { label: __( 'Failed', 'helix' ), tone: 'orange', icon: 'alert-triangle' },
	success: { label: __( 'Succeeded', 'helix' ), tone: 'success', icon: 'check-circle' },
	locked: { label: __( 'Locked out', 'helix' ), tone: 'danger', icon: 'lock' },
	released: { label: __( 'Released', 'helix' ), tone: 'neutral', icon: 'unlock' },
	changed: { label: __( 'Changed', 'helix' ), tone: 'info', icon: 'pencil' },
};

export const IP_SOURCES = [
	{ value: 'auto', label: __( 'Automatic (recommended)', 'helix' ) },
	{ value: 'remote_addr', label: __( 'Direct connection only (REMOTE_ADDR)', 'helix' ) },
	{ value: 'x_forwarded_for', label: 'X-Forwarded-For' },
	{ value: 'x_real_ip', label: 'X-Real-IP' },
	{ value: 'cf_connecting_ip', label: 'CF-Connecting-IP (Cloudflare)' },
	{ value: 'true_client_ip', label: 'True-Client-IP' },
];

export function ruleLabel( id ) {
	return RULE_LABEL[ id ] || id || '—';
}
