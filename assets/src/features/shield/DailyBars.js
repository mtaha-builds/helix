/**
 * Blocked / logged requests per day as stacked bars, with a data table alternative.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button } from '../../components';
import { formatNumber } from '../../app';

function dayLabel( iso, opts = { weekday: 'short' } ) {
	const d = new Date( iso + 'T00:00:00Z' );
	return d.toLocaleDateString( undefined, { timeZone: 'UTC', ...opts } );
}

export default function DailyBars( { days = [], compact = false, caption } ) {
	const [ table, setTable ] = useState( false );
	const max = Math.max( 1, ...days.map( ( d ) => d.blocked + d.logged ) );
	const total = days.reduce( ( s, d ) => s + d.blocked + d.logged, 0 );
	const label = caption || __( 'Firewall matches per day (UTC)', 'helix' );
	return (
		<div className={ 'hlx-f-shield__bars' + ( compact ? ' is-compact' : '' ) }>
			{ table ? (
				<table className="hlx-f-shield__bars-table">
					<caption className="screen-reader-text">{ label }</caption>
					<thead>
						<tr>
							<th scope="col">{ __( 'Day', 'helix' ) }</th>
							<th scope="col">{ __( 'Blocked', 'helix' ) }</th>
							<th scope="col">{ __( 'Logged', 'helix' ) }</th>
							<th scope="col">{ __( 'Failed sign-ins', 'helix' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ days.map( ( d ) => (
							<tr key={ d.date }>
								<th scope="row">{ dayLabel( d.date, { month: 'short', day: 'numeric' } ) }</th>
								<td>{ formatNumber( d.blocked ) }</td>
								<td>{ formatNumber( d.logged ) }</td>
								<td>{ formatNumber( d.failed_logins ) }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) : (
				<div
					className="hlx-f-shield__bars-plot"
					role="img"
					aria-label={ sprintf( /* translators: 1: chart name, 2: total */ __( '%1$s: %2$s matches in total.', 'helix' ), label, formatNumber( total ) ) }
				>
					{ days.map( ( d ) => {
						const sum = d.blocked + d.logged;
						return (
							<div
								key={ d.date }
								className="hlx-f-shield__bar"
								title={ sprintf( /* translators: 1: day, 2: blocked, 3: logged */ __( '%1$s: %2$s blocked, %3$s logged', 'helix' ), dayLabel( d.date, { month: 'short', day: 'numeric' } ), formatNumber( d.blocked ), formatNumber( d.logged ) ) }
							>
								<span className="hlx-f-shield__bar-track" aria-hidden="true">
									<span className="hlx-f-shield__bar-logged" style={ { height: ( ( sum / max ) * 100 ).toFixed( 1 ) + '%' } } />
									<span className="hlx-f-shield__bar-blocked" style={ { height: ( ( d.blocked / max ) * 100 ).toFixed( 1 ) + '%' } } />
								</span>
								{ ! compact ? <span className="hlx-f-shield__bar-day" aria-hidden="true">{ dayLabel( d.date ).slice( 0, 2 ) }</span> : null }
							</div>
						);
					} ) }
				</div>
			) }
			<div className="hlx-f-shield__bars-foot">
				<span className="hlx-f-shield__legend">
					<span className="hlx-f-shield__swatch is-blocked" aria-hidden="true" />
					{ __( 'Blocked', 'helix' ) }
					<span className="hlx-f-shield__swatch is-logged" aria-hidden="true" />
					{ __( 'Logged only', 'helix' ) }
				</span>
				{ ! compact ? (
					<Button variant="ghost" size="sm" onClick={ () => setTable( ! table ) } aria-pressed={ table }>
						{ table ? __( 'Show chart', 'helix' ) : __( 'Show as table', 'helix' ) }
					</Button>
				) : null }
			</div>
		</div>
	);
}
