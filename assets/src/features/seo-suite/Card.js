/**
 * Dashboard card: Search Console clicks (28 days), open 404s, redirect loops.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, Link, Skeleton, ErrorState, Icon } from '../../components';
import { useApi, request } from '../../app';
import { fmtInt, delta } from './util';

export default function SeoSuiteCard() {
	const { data, error, refetch } = useApi( () => request( '/seo-suite/summary' ), [] );
	let body;
	if ( error ) {
		body = <ErrorState error={ error } onRetry={ refetch } compact />;
	} else if ( ! data ) {
		body = <Skeleton lines={ 3 } />;
	} else {
		const t = data.totals[ '28' ] || {};
		const d = delta( t.clicks, t.prev_clicks );
		body = (
			<ul className="hlx-f-seo-suite__card-list">
				<li>
					<Link to="/seo-suite" params={ { tab: 'search' } } className="hlx-f-seo-suite__card-row">
						<span><Icon name="search" size={ 16 } /> { __( 'Search clicks, 28 days', 'helix' ) }</span>
						<span className="hlx-f-seo-suite__card-value">{ data.gsc.connected ? fmtInt( t.clicks ) + ( d.text ? ' (' + d.text + ')' : '' ) : __( 'Not connected', 'helix' ) }</span>
					</Link>
				</li>
				<li>
					<Link to="/seo-suite" params={ { tab: 'notfound' } } className="hlx-f-seo-suite__card-row">
						<span><Icon name="link-broken" size={ 16 } /> { __( 'Open 404s', 'helix' ) }</span>
						<span className="hlx-f-seo-suite__card-value">{ data.output.log_404 ? fmtInt( data.log404.open ) : __( 'Log off', 'helix' ) }</span>
					</Link>
				</li>
				<li>
					<Link to="/seo-suite" params={ { tab: 'redirects' } } className="hlx-f-seo-suite__card-row">
						<span><Icon name="arrow-right" size={ 16 } /> { __( 'Redirects', 'helix' ) }</span>
						<span className="hlx-f-seo-suite__card-value">{ data.loops ? sprintf( /* translators: %d: loops */ __( '%d in a loop', 'helix' ), data.loops ) : fmtInt( data.redirects.enabled ) + ' ' + ( data.output.redirects ? __( 'on', 'helix' ) : __( 'off', 'helix' ) ) }</span>
					</Link>
				</li>
			</ul>
		);
	}
	return (
		<Card className="hlx-f-seo-suite hlx-f-seo-suite__card">
			<CardHeader title={ __( 'Search and redirects', 'helix' ) } icon="search" actions={ <Button size="sm" variant="ghost" to="/seo-suite">{ __( 'Open', 'helix' ) }</Button> } />
			{ body }
		</Card>
	);
}
