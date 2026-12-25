/**
 * Settings for Search and redirects. Rendered as a tab (with the page summary)
 * and on the Helix settings page (loads the summary itself). Every switch that
 * changes the front end is off by default and fully reversible.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Toggle, Select, Button, Stack, Callout, Skeleton, ErrorState, RelativeTime, Badge } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { conflictText } from './util';

const KEYS = [ 'redirects_enabled', 'redirect_hits', 'log_404', 'log_404_bots', 'log_404_days', 'log_404_max', 'schema_output', 'meta_output', 'override_conflicts', 'gsc_daily_sync', 'rank_alert_delta', 'losing_clicks_ratio' ];

function Form( { summary, onSaved } ) {
	const shell = useShell();
	const [ draft, setDraft ] = useState( () => KEYS.reduce( ( a, k ) => ( { ...a, [ k ]: summary.settings[ k ] } ), {} ) );
	const [ busy, setBusy ] = useState( false );
	const set = ( k ) => ( v ) => setDraft( { ...draft, [ k ]: v } );
	const conflict = summary.conflicts.seo;
	const wpcom = summary.host.wpcom;
	const num = ( v ) => parseInt( v, 10 );

	const save = () => {
		setBusy( true );
		request( '/seo-suite/settings', { method: 'POST', data: { ...draft, log_404_days: num( draft.log_404_days ), log_404_max: num( draft.log_404_max ), rank_alert_delta: num( draft.rank_alert_delta ), losing_clicks_ratio: num( draft.losing_clicks_ratio ) } } )
			.then( ( next ) => {
				shell.toast.success( __( 'Settings saved.', 'helix' ) );
				if ( onSaved ) {
					onSaved( next );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<div className="hlx-f-seo-suite__stack hlx-f-seo-suite__settings">
			<Card>
				<CardHeader title={ __( 'Redirects and 404 log', 'helix' ) } icon="arrow-right" />
				<Toggle label={ __( 'Run redirects', 'helix' ) } checked={ !! draft.redirects_enabled } onChange={ set( 'redirects_enabled' ) } help={ __( 'Checks each front-end page request against your rules very early, from a cached list. Never runs in wp-admin, the REST API, login or cron. Switch off to stop every rule at once; the rules are kept.', 'helix' ) } />
				<Toggle label={ __( 'Count hits', 'helix' ) } checked={ !! draft.redirect_hits } onChange={ set( 'redirect_hits' ) } help={ __( 'One small database update each time a rule is used.', 'helix' ) } />
				<Toggle label={ __( 'Record 404s', 'helix' ) } checked={ !! draft.log_404 } onChange={ set( 'log_404' ) } help={ __( 'One small database write per missing page, grouped by address. No IP addresses.', 'helix' ) } />
				<Toggle label={ __( 'Also record bots', 'helix' ) } checked={ !! draft.log_404_bots } onChange={ set( 'log_404_bots' ) } disabled={ ! draft.log_404 } help={ __( 'Off keeps the log to what people actually request.', 'helix' ) } />
				<div className="hlx-f-seo-suite__form">
					<Select label={ __( 'Keep 404 entries for', 'helix' ) } value={ String( draft.log_404_days ) } onChange={ set( 'log_404_days' ) } options={ [ 30, 60, 90, 180, 365 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: days */ __( '%d days', 'helix' ), n ) } ) ) } />
					<Select label={ __( 'At most', 'helix' ) } value={ String( draft.log_404_max ) } onChange={ set( 'log_404_max' ) } options={ [ 1000, 5000, 20000, 50000 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %s: rows */ __( '%s addresses', 'helix' ), n.toLocaleString() ) } ) ) } />
				</div>
				{ summary.conflicts.redirects.length ? <Callout tone="warning" title={ __( 'Another redirect manager is active', 'helix' ) }>{ summary.conflicts.redirects.map( ( p ) => p.name ).join( ', ' ) }</Callout> : null }
				<p className="hlx-f-seo-suite__muted">{ __( 'Emergency switch: define( \'HELIX_DISABLE_SEO_SUITE_FRONTEND\', true ); in wp-config.php stops redirects and logging without opening wp-admin.', 'helix' ) }</p>
			</Card>
			<Card>
				<CardHeader title={ __( 'Structured data and meta tags', 'helix' ) } icon="code" />
				{ conflict ? <Callout tone="info" title={ sprintf( /* translators: %s: plugin */ __( '%s detected', 'helix' ), conflict.name ) }>{ conflictText( conflict ) }</Callout> : null }
				<Toggle label={ __( 'Print structured data (JSON-LD)', 'helix' ) } checked={ !! draft.schema_output } onChange={ set( 'schema_output' ) } help={ __( 'Adds one script tag in the page head with your templates and page items. Items with errors are skipped.', 'helix' ) } />
				<Toggle label={ __( 'Print titles and descriptions', 'helix' ) } checked={ !! draft.meta_output } onChange={ set( 'meta_output' ) } help={ __( 'Replaces the page title where you set one and adds a meta description and basic Open Graph tags on posts and pages.', 'helix' ) } />
				{ conflict ? <Toggle label={ sprintf( /* translators: %s: plugin */ __( 'Print them even though %s is active', 'helix' ), conflict.name ) } checked={ !! draft.override_conflicts } onChange={ set( 'override_conflicts' ) } help={ __( 'Not recommended: pages would carry two sets of tags. Switch the same feature off in the other plugin first.', 'helix' ) } /> : null }
				{ wpcom ? <p className="hlx-f-seo-suite__muted">{ __( 'On WordPress.com, cached pages pick up changes within a few minutes.', 'helix' ) }</p> : null }
			</Card>
			<Card>
				<CardHeader title={ __( 'Search Console and keywords', 'helix' ) } icon="search" />
				<Toggle label={ __( 'Sync every day', 'helix' ) } checked={ !! draft.gsc_daily_sync } onChange={ set( 'gsc_daily_sync' ) } disabled={ ! summary.gsc.connected } help={ summary.next_sync ? <>{ __( 'Next sync', 'helix' ) } <RelativeTime date={ summary.next_sync } /></> : __( 'Runs once a day with WP-Cron, in the background. Requires a connection.', 'helix' ) } />
				<div className="hlx-f-seo-suite__form">
					<Select label={ __( 'Alert when a keyword moves by', 'helix' ) } value={ String( draft.rank_alert_delta ) } onChange={ set( 'rank_alert_delta' ) } options={ [ 2, 3, 5, 10 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: positions */ __( '%d positions or more', 'helix' ), n ) } ) ) } help={ __( 'Week over week. Drops create a notification in the Helix bell (no email).', 'helix' ) } />
					<Select label={ __( 'Report pages that lost', 'helix' ) } value={ String( draft.losing_clicks_ratio ) } onChange={ set( 'losing_clicks_ratio' ) } options={ [ 20, 30, 50 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: percent */ __( '%d%% of clicks or more', 'helix' ), n ) } ) ) } help={ __( 'Only pages with at least 20 clicks in the earlier period.', 'helix' ) } />
				</div>
			</Card>
			<Stack direction="row" justify="flex-end" gap={ 2 } align="center">
				{ summary.output.redirects ? <Badge tone="success" size="sm">{ __( 'Redirects running', 'helix' ) }</Badge> : null }
				<Button variant="primary" loading={ busy } disabled={ busy } onClick={ save }>{ __( 'Save settings', 'helix' ) }</Button>
			</Stack>
		</div>
	);
}

export default function SeoSuiteSettings( { summary, setSummary } ) {
	const own = useApi( () => ( summary ? Promise.resolve( null ) : request( '/seo-suite/summary' ) ), [] );
	const data = summary || own.data;
	if ( ! summary && own.error ) {
		return <ErrorState error={ own.error } onRetry={ own.refetch } />;
	}
	if ( ! data ) {
		return <Skeleton lines={ 8 } />;
	}
	return <Form summary={ data } onSaved={ ( next ) => ( setSummary ? setSummary( next ) : own.setData( next ) ) } />;
}
