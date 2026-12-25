/**
 * Dashboard card (span 1): protection status, blocked requests per day, failed sign-ins.
 */
import { __, sprintf, _n } from '@wordpress/i18n';
import { Card, CardHeader, Button, Badge, Skeleton, ErrorState } from '../../components';
import { useApi, request, formatNumber } from '../../app';
import DailyBars from './DailyBars';

export function protectionState( s ) {
	if ( ! s ) {
		return null;
	}
	if ( s.disabled ) {
		return { tone: 'warning', label: __( 'Paused by constant', 'helix' ) };
	}
	const cfg = s.settings || {};
	const on = [ cfg.firewall, cfg.login_limit, cfg.twofa, cfg.captcha_login ].filter( Boolean ).length;
	if ( ! on ) {
		return { tone: 'neutral', label: __( 'Off', 'helix' ) };
	}
	if ( on < 3 ) {
		return { tone: 'info', label: __( 'Partly on', 'helix' ) };
	}
	return { tone: 'success', label: __( 'On', 'helix' ) };
}

export default function ShieldCard() {
	const { data, error, loading, refetch } = useApi( () => request( '/shield/summary' ), [] );
	const state = protectionState( data );

	let body;
	if ( error && ! data ) {
		body = <ErrorState error={ error } onRetry={ refetch } compact />;
	} else if ( loading && ! data ) {
		body = (
			<div className="hlx-f-shield__card-skeleton">
				<Skeleton width="45%" height={ 28 } />
				<Skeleton height={ 56 } />
				<Skeleton lines={ 2 } />
			</div>
		);
	} else {
		const st = data.stats || {};
		const cfg = data.settings || {};
		const week = ( data.daily || [] ).slice( -7 );
		const blocked7 = week.reduce( ( s, d ) => s + d.blocked, 0 );
		const nothingOn = ! cfg.firewall && ! cfg.login_limit && ! cfg.twofa;
		body = nothingOn && ! st.failed_24h ? (
			<div className="hlx-f-shield__card-empty">
				<p className="hlx-f-shield__muted">
					{ __( 'A firewall, sign-in limits and two-factor sign-in, all switched off until you choose. Start in log-only mode to see what would be blocked.', 'helix' ) }
				</p>
				<Button variant="secondary" size="sm" icon="shield" to="/shield">
					{ __( 'Set up Shield', 'helix' ) }
				</Button>
			</div>
		) : (
			<>
				<div className="hlx-f-shield__card-hero">
					<span className="hlx-f-shield__card-big">{ formatNumber( blocked7 ) }</span>
					<span className="hlx-f-shield__muted">{ _n( 'request blocked in 7 days', 'requests blocked in 7 days', blocked7, 'helix' ) }</span>
				</div>
				<DailyBars days={ week } compact caption={ __( 'Blocked and logged requests, last 7 days', 'helix' ) } />
				<ul className="hlx-f-shield__card-list">
					<li>
						<span>{ __( 'Failed sign-ins (24 h)', 'helix' ) }</span>
						<strong>{ formatNumber( st.failed_24h || 0 ) }</strong>
					</li>
					<li>
						<span>{ __( 'Active lockouts', 'helix' ) }</span>
						<strong>{ formatNumber( st.lockouts_active || 0 ) }</strong>
					</li>
					<li>
						<span>{ __( 'Admins without two-factor', 'helix' ) }</span>
						<strong className={ data.twofa && data.twofa.admins_without ? 'is-warn' : '' }>
							{ data.twofa
								? sprintf( /* translators: 1: without, 2: total */ __( '%1$d of %2$d', 'helix' ), data.twofa.admins_without, data.twofa.admins_total )
								: '—' }
						</strong>
					</li>
				</ul>
			</>
		);
	}

	return (
		<Card className="hlx-f-shield hlx-f-shield__card">
			<CardHeader
				title={ __( 'Shield', 'helix' ) }
				icon="shield"
				actions={
					<>
						{ state ? <Badge tone={ state.tone } size="sm">{ state.label }</Badge> : null }
						<Button variant="ghost" size="sm" to="/shield" iconRight="arrow-right">
							{ __( 'Open', 'helix' ) }
						</Button>
					</>
				}
			/>
			{ body }
		</Card>
	);
}
