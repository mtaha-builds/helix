/**
 * Labels and small helpers shared by the safe-updates pages.
 */
import { __, sprintf } from '@wordpress/i18n';
import { request } from '../../app';

export const su = {
	summary: () => request( '/safe-updates/summary' ),
	activity: ( query ) => request( '/safe-updates/activity', { query } ),
	facets: () => request( '/safe-updates/activity/facets' ),
	exportCsv: ( query ) => request( '/safe-updates/activity/export', { query } ),
	timeline: ( query ) => request( '/safe-updates/timeline', { query } ),
	before: ( source, id ) =>
		request( '/safe-updates/timeline/before', { query: { source, id } } ),
	updates: () => request( '/safe-updates/updates' ),
	refresh: () => request( '/safe-updates/updates/refresh', { method: 'POST' } ),
	runs: ( query ) => request( '/safe-updates/runs', { query } ),
	start: ( kind, target ) =>
		request( '/safe-updates/runs', {
			method: 'POST',
			data: { kind, target, confirm: true },
		} ),
	step: ( id ) =>
		request( `/safe-updates/runs/${ parseInt( id, 10 ) }/step`, { method: 'POST' } ),
	rollback: ( id ) =>
		request( `/safe-updates/runs/${ parseInt( id, 10 ) }/rollback`, {
			method: 'POST',
			data: { confirm: true },
		} ),
};

export const CATEGORY_LABELS = {
	auth: __( 'Logins', 'helix' ),
	plugin: __( 'Plugins', 'helix' ),
	theme: __( 'Themes', 'helix' ),
	core: __( 'WordPress core', 'helix' ),
	user: __( 'Users', 'helix' ),
	option: __( 'Settings', 'helix' ),
	content: __( 'Content', 'helix' ),
	helix: __( 'Helix', 'helix' ),
};

export const CATEGORY_ICONS = {
	auth: 'key',
	plugin: 'plug',
	theme: 'palette',
	core: 'wordpress',
	user: 'user',
	option: 'sliders',
	content: 'file',
	helix: 'helix',
	scan: 'scan',
	score: 'trend',
	vulnerability: 'shield',
	files: 'folder',
	error: 'alert-octagon',
	update: 'package',
	uptime: 'pulse',
};

const ACTIONS = {
	'auth.login': __( 'Logged in', 'helix' ),
	'auth.failed': __( 'Failed login', 'helix' ),
	'plugin.activated': __( 'Plugin activated', 'helix' ),
	'plugin.deactivated': __( 'Plugin deactivated', 'helix' ),
	'plugin.installed': __( 'Plugin installed', 'helix' ),
	'plugin.updated': __( 'Plugin updated', 'helix' ),
	'plugin.deleted': __( 'Plugin deleted', 'helix' ),
	'plugin.rolled_back': __( 'Plugin rolled back', 'helix' ),
	'theme.installed': __( 'Theme installed', 'helix' ),
	'theme.updated': __( 'Theme updated', 'helix' ),
	'theme.switched': __( 'Theme switched', 'helix' ),
	'theme.deleted': __( 'Theme deleted', 'helix' ),
	'theme.rolled_back': __( 'Theme rolled back', 'helix' ),
	'core.updated': __( 'WordPress updated', 'helix' ),
	'user.created': __( 'User created', 'helix' ),
	'user.deleted': __( 'User deleted', 'helix' ),
	'user.role_changed': __( 'Role changed', 'helix' ),
	'option.changed': __( 'Setting changed', 'helix' ),
	'content.published': __( 'Published', 'helix' ),
	'content.unpublished': __( 'Unpublished', 'helix' ),
	'content.trashed': __( 'Moved to trash', 'helix' ),
	'content.deleted': __( 'Deleted permanently', 'helix' ),
};

export function actionLabel( action ) {
	if ( ACTIONS[ action ] ) {
		return ACTIONS[ action ];
	}
	if ( String( action ).indexOf( 'helix.' ) === 0 ) {
		return __( 'Helix change', 'helix' );
	}
	const s = String( action || '' ).replace( /[._-]+/g, ' ' ).trim();
	return s.charAt( 0 ).toUpperCase() + s.slice( 1 );
}

/** One-line human description of an activity entry's details. */
export function detailText( row ) {
	const d = row.details || row.data || {};
	const type = row.action || row.type;
	if ( type === 'auth.failed' ) {
		const who =
			d.account === 'existing'
				? __( 'existing account', 'helix' )
				: __( 'unknown username', 'helix' );
		return row.count > 1
			? sprintf(
					/* translators: 1: attempts, 2: account kind */
					__( '%1$d attempts within an hour (%2$s)', 'helix' ),
					row.count,
					who
			  )
			: who;
	}
	if ( type === 'option.changed' ) {
		return sprintf(
			/* translators: 1: old value, 2: new value */
			__( '"%1$s" → "%2$s"', 'helix' ),
			d.from === '' ? __( '(empty)', 'helix' ) : d.from,
			d.to === '' ? __( '(empty)', 'helix' ) : d.to
		);
	}
	if ( type === 'user.role_changed' ) {
		/* translators: 1: old role, 2: new role */
		return sprintf( __( '%1$s → %2$s', 'helix' ), d.from, d.to );
	}
	if ( type === 'theme.switched' && d.from ) {
		/* translators: %s: previous theme */
		return sprintf( __( 'from %s', 'helix' ), d.from );
	}
	if ( d.version ) {
		/* translators: %s: version */
		return sprintf( __( 'version %s', 'helix' ), d.version );
	}
	if ( d.post_type ) {
		return d.post_type;
	}
	if ( d.role ) {
		return d.role;
	}
	return '';
}

export function downloadText( filename, text, mime = 'text/csv' ) {
	const blob = new window.Blob( [ text ], { type: mime + ';charset=utf-8' } );
	const url = window.URL.createObjectURL( blob );
	const a = document.createElement( 'a' );
	a.href = url;
	a.download = filename;
	document.body.appendChild( a );
	a.click();
	a.remove();
	window.setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
}

export const RISK = {
	low: { tone: 'success', label: __( 'Low risk', 'helix' ) },
	medium: { tone: 'warning', label: __( 'Medium risk', 'helix' ) },
	high: { tone: 'orange', label: __( 'Higher risk', 'helix' ) },
	blocked: { tone: 'danger', label: __( 'Cannot update', 'helix' ) },
};

export const VERDICT = {
	healthy: { tone: 'success', label: __( 'Healthy', 'helix' ), icon: 'check-circle' },
	degraded: { tone: 'warning', label: __( 'Check the site', 'helix' ), icon: 'alert-triangle' },
	broken: { tone: 'danger', label: __( 'Problems found', 'helix' ), icon: 'alert-octagon' },
};
