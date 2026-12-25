/**
 * Translated labels for every enumerated value the REST API returns.
 */
import { __ } from '@wordpress/i18n';

export const CATEGORIES = [
	{
		slug: 'core',
		label: __( 'WordPress core', 'helix' ),
		icon: 'wordpress',
		type: 'CMP',
		page: null,
	},
	{
		slug: 'server',
		label: __( 'Server & PHP', 'helix' ),
		icon: 'server',
		type: 'CMP',
		page: null,
	},
	{
		slug: 'plugins',
		label: __( 'Plugins', 'helix' ),
		icon: 'plug',
		type: 'CMP',
		page: null,
	},
	{
		slug: 'themes',
		label: __( 'Themes', 'helix' ),
		icon: 'palette',
		type: 'CMP',
		page: null,
	},
	{
		slug: 'database',
		label: __( 'Database', 'helix' ),
		icon: 'database',
		type: 'DB',
		page: 'database',
	},
	{
		slug: 'security',
		label: __( 'Security', 'helix' ),
		icon: 'shield',
		type: 'SEC',
		page: 'security',
	},
	{
		slug: 'performance',
		label: __( 'Performance', 'helix' ),
		icon: 'gauge',
		type: 'PRF',
		page: 'performance',
	},
	{
		slug: 'errors',
		label: __( 'Errors & logs', 'helix' ),
		icon: 'bug',
		type: 'ERR',
		page: null,
	},
	{
		slug: 'files',
		label: __( 'Files & permissions', 'helix' ),
		icon: 'folder',
		type: 'SEC',
		page: null,
	},
	{
		slug: 'cron',
		label: __( 'Cron & scheduled tasks', 'helix' ),
		icon: 'clock',
		type: 'BUG',
		page: null,
	},
	{
		slug: 'rest',
		label: __( 'REST API & integrations', 'helix' ),
		icon: 'api',
		type: 'BUG',
		page: null,
	},
	{
		slug: 'media',
		label: __( 'Media & storage', 'helix' ),
		icon: 'image',
		type: 'BUG',
		page: null,
	},
	{
		slug: 'email',
		label: __( 'Email & communication', 'helix' ),
		icon: 'mail',
		type: 'BUG',
		page: null,
	},
	{
		slug: 'config',
		label: __( 'Site configuration', 'helix' ),
		icon: 'sliders',
		type: 'REC',
		page: null,
	},
	{
		slug: 'compat',
		label: __( 'Compatibility & dependencies', 'helix' ),
		icon: 'puzzle',
		type: 'CMP',
		page: null,
	},
];

export const CATEGORY_MAP = CATEGORIES.reduce( ( map, c ) => {
	map[ c.slug ] = c;
	return map;
}, {} );

export function categoryLabel( slug ) {
	return CATEGORY_MAP[ slug ] ? CATEGORY_MAP[ slug ].label : slug || '';
}

export function categoryIcon( slug ) {
	return CATEGORY_MAP[ slug ] ? CATEGORY_MAP[ slug ].icon : 'grid';
}

/**
 * Severities, most severe first. `shape` is the icon used next to the text so
 * severity is never communicated by colour alone.
 */
export const SEVERITIES = [
	{
		value: 'critical',
		label: __( 'Critical', 'helix' ),
		shape: 'sev-critical',
	},
	{ value: 'high', label: __( 'High', 'helix' ), shape: 'sev-high' },
	{
		value: 'medium',
		label: __( 'Medium', 'helix' ),
		shape: 'sev-medium',
	},
	{ value: 'low', label: __( 'Low', 'helix' ), shape: 'sev-low' },
	{ value: 'info', label: __( 'Info', 'helix' ), shape: 'sev-info' },
];

export const SEVERITY_MAP = SEVERITIES.reduce( ( map, s ) => {
	map[ s.value ] = s;
	return map;
}, {} );

export const severityOrder = {
	critical: 0,
	high: 1,
	medium: 2,
	low: 3,
	info: 4,
};

export const ISSUE_STATUSES = [
	{
		value: 'new',
		label: __( 'New', 'helix' ),
		icon: 'circle-dot',
		tone: 'brand',
		open: true,
	},
	{
		value: 'open',
		label: __( 'Open', 'helix' ),
		icon: 'circle-dot',
		tone: 'warning',
		open: true,
	},
	{
		value: 'investigating',
		label: __( 'Investigating', 'helix' ),
		icon: 'search',
		tone: 'info',
		open: true,
	},
	{
		value: 'reopened',
		label: __( 'Reopened', 'helix' ),
		icon: 'refresh',
		tone: 'danger',
		open: true,
	},
	{
		value: 'resolved',
		label: __( 'Resolved', 'helix' ),
		icon: 'check-circle',
		tone: 'success',
		open: false,
	},
	{
		value: 'ignored',
		label: __( 'Ignored', 'helix' ),
		icon: 'eye-off',
		tone: 'neutral',
		open: false,
	},
	{
		value: 'false_positive',
		label: __( 'False positive', 'helix' ),
		icon: 'x-circle',
		tone: 'neutral',
		open: false,
	},
	{
		value: 'accepted_risk',
		label: __( 'Accepted risk', 'helix' ),
		icon: 'shield-check',
		tone: 'neutral',
		open: false,
	},
];

export const ISSUE_STATUS_MAP = ISSUE_STATUSES.reduce( ( map, s ) => {
	map[ s.value ] = s;
	return map;
}, {} );

export const OPEN_STATUSES = ISSUE_STATUSES.filter( ( s ) => s.open ).map(
	( s ) => s.value
);

export const HEALTH_STATUSES = {
	healthy: {
		label: __( 'Healthy', 'helix' ),
		icon: 'check-circle',
		tone: 'success',
	},
	attention: {
		label: __( 'Needs attention', 'helix' ),
		icon: 'alert-circle',
		tone: 'warning',
	},
	at_risk: {
		label: __( 'At risk', 'helix' ),
		icon: 'alert-triangle',
		tone: 'orange',
	},
	critical: {
		label: __( 'Critical', 'helix' ),
		icon: 'sev-critical',
		tone: 'danger',
	},
	unknown: {
		label: __( 'Not scanned', 'helix' ),
		icon: 'help-circle',
		tone: 'neutral',
	},
};

export const CONFIDENCES = [
	{
		value: 'confirmed',
		label: __( 'Confirmed', 'helix' ),
		bars: 4,
		description: __( 'Directly verified.', 'helix' ),
	},
	{
		value: 'likely',
		label: __( 'Likely', 'helix' ),
		bars: 3,
		description: __( 'Strong evidence.', 'helix' ),
	},
	{
		value: 'possible',
		label: __( 'Possible', 'helix' ),
		bars: 2,
		description: __( 'Needs manual investigation.', 'helix' ),
	},
	{
		value: 'informational',
		label: __( 'Informational', 'helix' ),
		bars: 1,
		description: __( 'Observation only.', 'helix' ),
	},
];

export const CONFIDENCE_MAP = CONFIDENCES.reduce( ( map, c ) => {
	map[ c.value ] = c;
	return map;
}, {} );

export const CHECK_STATUSES = {
	pass: {
		label: __( 'Passed', 'helix' ),
		icon: 'check-circle',
		tone: 'success',
	},
	warn: {
		label: __( 'Warning', 'helix' ),
		icon: 'alert-triangle',
		tone: 'warning',
	},
	fail: {
		label: __( 'Failed', 'helix' ),
		icon: 'x-circle',
		tone: 'danger',
	},
	info: { label: __( 'Info', 'helix' ), icon: 'info', tone: 'info' },
	skip: {
		label: __( 'Skipped', 'helix' ),
		icon: 'skip',
		tone: 'neutral',
	},
	na: {
		label: __( 'Not applicable', 'helix' ),
		icon: 'minus-circle',
		tone: 'neutral',
	},
	error: {
		label: __( 'Check error', 'helix' ),
		icon: 'alert-octagon',
		tone: 'danger',
	},
};

export const SCAN_STATUSES = {
	running: {
		label: __( 'Running', 'helix' ),
		icon: 'activity',
		tone: 'brand',
	},
	complete: {
		label: __( 'Complete', 'helix' ),
		icon: 'check-circle',
		tone: 'success',
	},
	failed: {
		label: __( 'Failed', 'helix' ),
		icon: 'x-circle',
		tone: 'danger',
	},
	cancelled: {
		label: __( 'Cancelled', 'helix' ),
		icon: 'stop',
		tone: 'neutral',
	},
	pending: {
		label: __( 'Waiting', 'helix' ),
		icon: 'clock',
		tone: 'neutral',
	},
	done: {
		label: __( 'Done', 'helix' ),
		icon: 'check-circle',
		tone: 'success',
	},
};

export const SNAPSHOT_TYPES = [
	{ value: 'full', label: __( 'Full scan (all categories)', 'helix' ) },
	{ value: 'core', label: __( 'Core & compatibility', 'helix' ) },
	{ value: 'security', label: __( 'Security', 'helix' ) },
	{ value: 'performance', label: __( 'Performance', 'helix' ) },
	{ value: 'database', label: __( 'Database', 'helix' ) },
	{ value: 'errors', label: __( 'Errors & logs', 'helix' ) },
	{ value: 'custom', label: __( 'Custom selection', 'helix' ) },
];

/** Modules preselected for each snapshot type. */
export const SNAPSHOT_TYPE_MODULES = {
	full: CATEGORIES.map( ( c ) => c.slug ),
	core: [ 'core', 'server', 'plugins', 'themes', 'config', 'compat' ],
	security: [ 'security', 'files' ],
	performance: [ 'performance', 'database', 'cron', 'media' ],
	database: [ 'database' ],
	errors: [ 'errors' ],
};

export const ISSUE_TYPES = {
	ERR: __( 'Error', 'helix' ),
	SEC: __( 'Security', 'helix' ),
	PRF: __( 'Performance', 'helix' ),
	CMP: __( 'Compatibility', 'helix' ),
	DB: __( 'Database', 'helix' ),
	BUG: __( 'Bug', 'helix' ),
	REC: __( 'Recommendation', 'helix' ),
};

export const ENVIRONMENTS = {
	local: { label: __( 'Local', 'helix' ), tone: 'info' },
	development: { label: __( 'Development', 'helix' ), tone: 'info' },
	staging: { label: __( 'Staging', 'helix' ), tone: 'warning' },
	production: { label: __( 'Production', 'helix' ), tone: 'success' },
};

export const SOURCE_TYPES = {
	core: __( 'WordPress core', 'helix' ),
	plugin: __( 'Plugin', 'helix' ),
	theme: __( 'Theme', 'helix' ),
	'mu-plugin': __( 'Must-use plugin', 'helix' ),
	dropin: __( 'Drop-in', 'helix' ),
	server: __( 'Server', 'helix' ),
	database: __( 'Database', 'helix' ),
	config: __( 'Configuration', 'helix' ),
	uploads: __( 'Uploads', 'helix' ),
	other: __( 'Other', 'helix' ),
};

const labels = {
	categories: CATEGORIES,
	categoryMap: CATEGORY_MAP,
	severities: SEVERITIES,
	severityMap: SEVERITY_MAP,
	statuses: ISSUE_STATUSES,
	statusMap: ISSUE_STATUS_MAP,
	health: HEALTH_STATUSES,
	confidences: CONFIDENCES,
	confidenceMap: CONFIDENCE_MAP,
	checkStatuses: CHECK_STATUSES,
	scanStatuses: SCAN_STATUSES,
	snapshotTypes: SNAPSHOT_TYPES,
	issueTypes: ISSUE_TYPES,
	environments: ENVIRONMENTS,
	sourceTypes: SOURCE_TYPES,
};

export default labels;
