/**
 * Maintenance REST helpers (helix/v1/maintenance/*).
 */
import { request } from '../../app';

const enc = ( v ) => encodeURIComponent( String( v ) );

export const mntApi = {
	summary: () => request( '/maintenance/summary' ),
	cleanupIndex: () => request( '/maintenance/cleanup' ),
	preview: ( id, refresh = false ) =>
		request( '/maintenance/cleanup/' + enc( id ), {
			query: refresh ? { refresh: 1 } : {},
		} ),
	run: ( id ) =>
		request( '/maintenance/cleanup/' + enc( id ) + '/run', {
			method: 'POST',
			data: { confirm: id },
		} ),
	tick: ( jobId ) =>
		request( '/jobs/' + enc( jobId ) + '/tick', { method: 'POST' } ),
	job: ( jobId ) => request( '/jobs/' + enc( jobId ) ),
	cancel: ( jobId ) =>
		request( '/jobs/' + enc( jobId ) + '/cancel', { method: 'POST' } ),
	runs: () => request( '/maintenance/runs' ),
	backups: () => request( '/maintenance/backups' ),
	deleteBackup: ( id ) =>
		request( '/maintenance/backups/' + enc( id ), {
			method: 'POST',
			headers: { 'X-HTTP-Method-Override': 'DELETE' },
		} ),
	tables: ( query ) => request( '/maintenance/tables', { query } ),
	optimize: ( table ) =>
		request( '/maintenance/tables/optimize', {
			method: 'POST',
			data: { table },
		} ),
	hardening: ( probe = false ) =>
		request( '/maintenance/hardening', {
			query: probe ? { probe: 1 } : {},
		} ),
	setRule: ( id, enabled ) =>
		request( '/maintenance/hardening/' + enc( id ), {
			method: 'POST',
			data: { enabled },
		} ),
	revertAll: () =>
		request( '/maintenance/hardening/revert', { method: 'POST' } ),
	loginSettings: ( data ) =>
		request( '/maintenance/hardening/login-settings', {
			method: 'POST',
			data,
		} ),
	lockouts: ( query ) => request( '/maintenance/lockouts', { query } ),
	unlock: ( id = 0 ) =>
		request( '/maintenance/lockouts/unlock', {
			method: 'POST',
			data: { id },
		} ),
};

export default mntApi;
