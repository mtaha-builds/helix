/**
 * Real-user Web Vitals settings. Used in the Web Vitals drawer and on the Helix settings page.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Toggle, Select, Callout, Skeleton, ErrorState } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';

const SAMPLES = [ 1, 5, 10, 25, 50, 100 ].map( ( n ) => ( {
	value: String( n ),
	/* translators: %d: percent */
	label: sprintf( __( '%d%% of visits', 'helix' ), n ),
} ) );

export default function Settings( { onSaved } ) {
	const shell = useShell();
	const overview = useApi( () => request( '/performance-lab/overview' ), [] );
	const [ draft, setDraft ] = useState( null );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		if ( overview.data && ! draft ) {
			const s = overview.data.settings;
			setDraft( { rum_enabled: !! s.rum_enabled, rum_sample: String( s.rum_sample ) } );
		}
	}, [ overview.data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( overview.error && ! overview.data ) {
		return <ErrorState error={ overview.error } onRetry={ overview.refetch } />;
	}
	if ( ! draft ) {
		return <Skeleton lines={ 5 } />;
	}
	const saved = overview.data.settings;
	const dirty = draft.rum_enabled !== !! saved.rum_enabled || draft.rum_sample !== String( saved.rum_sample );
	const host = overview.data.host || {};

	const save = () => {
		setSaving( true );
		request( '/performance-lab/settings', {
			method: 'POST',
			data: { rum_enabled: draft.rum_enabled, rum_sample: parseInt( draft.rum_sample, 10 ) },
		} )
			.then( ( next ) => {
				overview.setData( { ...overview.data, settings: next } );
				shell.toast.success(
					next.rum_enabled ? __( 'Real-user Web Vitals are on.', 'helix' ) : __( 'Real-user Web Vitals are off.', 'helix' )
				);
				if ( onSaved ) {
					onSaved( next );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};

	return (
		<div className="hlx-f-performance-lab hlx-f-performance-lab__settings">
			<Toggle
				label={ __( 'Collect Web Vitals from real visitors', 'helix' ) }
				help={ __( 'Adds a small inline script (under 2 KB) to public pages for logged-out visitors. Off by default.', 'helix' ) }
				checked={ draft.rum_enabled }
				onChange={ ( v ) => setDraft( { ...draft, rum_enabled: v } ) }
			/>
			<Select
				label={ __( 'Sample rate', 'helix' ) }
				value={ draft.rum_sample }
				onChange={ ( v ) => setDraft( { ...draft, rum_sample: v } ) }
				options={ SAMPLES }
			/>
			<Callout tone="neutral" title={ __( 'What is collected', 'helix' ) }>
				<ul className="hlx-f-performance-lab__caveats">
					<li>{ __( 'Page path without the query string, page template, device class (mobile, tablet, desktop) and connection type.', 'helix' ) }</li>
					<li>{ __( 'Five timings: LCP, INP, CLS, FCP and TTFB. INP is approximated from the slowest interactions seen.', 'helix' ) }</li>
					<li>{ __( 'No cookies are set, and no IP address or user agent is stored. Raw samples are deleted after 7 days; daily summaries are kept.', 'helix' ) }</li>
					<li>{ __( 'Beacons are size-capped and rate-limited per page. The script has no per-visitor values, so it works with full-page caching.', 'helix' ) }</li>
				</ul>
			</Callout>
			{ host.wpcom ? (
				<p className="hlx-muted hlx-f-performance-lab__fine">
					{ __( 'On WordPress.com, cached pages pick up the change once the edge cache refreshes.', 'helix' ) }
				</p>
			) : null }
			<div className="hlx-f-performance-lab__actions">
				<Button variant="primary" loading={ saving } disabled={ ! dirty || saving } onClick={ save }>
					{ __( 'Save', 'helix' ) }
				</Button>
			</div>
		</div>
	);
}
