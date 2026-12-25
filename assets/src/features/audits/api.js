/**
 * REST calls for the audits feature (helix/v1/audits/*).
 */
import { request } from '../../app/api';

const n = ( v ) => encodeURIComponent( String( parseInt( v, 10 ) || 0 ) );

const auditsApi = {
	overview: () => request( '/audits/overview' ),

	a11yTargets: () => request( '/audits/a11y/targets' ),
	a11yStart: ( urls, viewport = 'desktop' ) =>
		request( '/audits/a11y/runs', {
			method: 'POST',
			data: { urls, viewport },
		} ),
	a11yRun: ( id ) => request( `/audits/a11y/runs/${ n( id ) }` ),
	a11ySave: ( id, data ) =>
		request( `/audits/a11y/runs/${ n( id ) }/pages`, {
			method: 'POST',
			data,
		} ),
	a11yFinish: ( id ) =>
		request( `/audits/a11y/runs/${ n( id ) }/finish`, { method: 'POST' } ),
	a11yPages: ( query ) => request( '/audits/a11y/pages', { query } ),
	a11yPage: ( id ) => request( `/audits/a11y/pages/${ n( id ) }` ),

	seoStart: ( limit ) =>
		request( '/audits/seo/runs', { method: 'POST', data: { limit } } ),
	seoRun: ( id ) => request( `/audits/seo/runs/${ n( id ) }` ),
	seoStep: ( id ) =>
		request( `/audits/seo/runs/${ n( id ) }/step`, { method: 'POST' } ),
	seoCancel: ( id ) =>
		request( `/audits/seo/runs/${ n( id ) }/cancel`, { method: 'POST' } ),
	seoPages: ( query ) => request( '/audits/seo/pages', { query } ),
	setWeekly: ( on ) =>
		request( '/features/audits', {
			method: 'POST',
			data: { settings: { seo_weekly: !! on } },
		} ),
	seoPage: ( id ) => request( `/audits/seo/pages/${ n( id ) }` ),
};

export default auditsApi;
