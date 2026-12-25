/**
 * Keyword watchlist: daily average position from Search Console, change over
 * 7 days, best position, a sparkline per keyword and a chart in a drawer.
 */
import { useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import { Card, CardHeader, Button, Textarea, Input, DataTable, EmptyState, ErrorState, Badge, Sparkline, TrendChart, Callout, Stack, Drawer, KeyValue } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { fmtPos, fmtInt, displayUrl } from './util';

function Change( { value } ) {
	if ( value === null || value === undefined || ! value ) {
		return <span className="hlx-f-seo-suite__muted">—</span>;
	}
	const up = value > 0;
	return (
		<Badge tone={ up ? 'success' : 'danger' } icon={ up ? 'arrow-up' : 'arrow-down' } size="sm">
			{ Math.abs( value ).toFixed( 1 ) }
			<span className="screen-reader-text">{ up ? __( 'positions better', 'helix' ) : __( 'positions worse', 'helix' ) }</span>
		</Badge>
	);
}

function History( { kw, onClose } ) {
	const hist = ( kw && kw.history ) || [];
	const max = Math.max( 10, Math.ceil( Math.max( ...hist.map( ( h ) => h.position ), 1 ) / 5 ) * 5 );
	return (
		<Drawer open={ !! kw } onClose={ onClose } width={ 640 } title={ kw ? kw.keyword : '' } subtitle={ __( 'Search Console average position per day (lower is better)', 'helix' ) } className="hlx-f-seo-suite">
			{ kw ? (
				<Stack gap={ 4 }>
					<KeyValue items={ [
						{ label: __( 'Latest', 'helix' ), value: fmtPos( kw.last_position ) + ( kw.last_date ? ' · ' + kw.last_date : '' ) },
						{ label: __( 'A week earlier', 'helix' ), value: fmtPos( kw.prev_position ) },
						{ label: __( 'Best in 90 days', 'helix' ), value: fmtPos( kw.best_position ) },
						{ label: __( 'Clicks (90 days)', 'helix' ), value: fmtInt( hist.reduce( ( a, h ) => a + h.clicks, 0 ) ) },
						{ label: __( 'Target page', 'helix' ), value: kw.target_url ? displayUrl( kw.target_url ) : __( 'Any page', 'helix' ) },
					] } />
					{ hist.length ? (
						<TrendChart
							data={ hist.map( ( h ) => ( { label: h.day, value: h.position } ) ) }
							min={ 0 }
							max={ max }
							yTicks={ [ 0, max / 4, max / 2, ( 3 * max ) / 4, max ] }
							valueLabel={ __( 'Average position', 'helix' ) }
							xLabel={ __( 'Day', 'helix' ) }
							caption={ __( 'Average position by day', 'helix' ) }
							formatValue={ ( v ) => Number( v ).toFixed( 1 ) }
						/>
					) : (
						<EmptyState compact title={ __( 'No days with impressions yet', 'helix' ) } description={ __( 'Google only reports a position on days when the site appeared for this exact search.', 'helix' ) } />
					) }
				</Stack>
			) : null }
		</Drawer>
	);
}

export default function Keywords( { summary } ) {
	const shell = useShell();
	const list = useApi( () => request( '/seo-suite/keywords' ), [] );
	const [ text, setText ] = useState( '' );
	const [ target, setTarget ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ selected, setSelected ] = useState( [] );
	const [ open, setOpen ] = useState( null );
	const rows = ( list.data && list.data.items ) || [];

	const add = () => {
		const keywords = text.split( /\n|,/ ).map( ( s ) => s.trim() ).filter( Boolean );
		if ( ! keywords.length ) {
			return;
		}
		setBusy( true );
		request( '/seo-suite/keywords', { method: 'POST', data: { keywords, target } } )
			.then( ( r ) => {
				list.setData( { ...list.data, items: r.items } );
				setText( '' );
				shell.toast.success( sprintf( /* translators: %d: count */ _n( '%d keyword added. Positions appear after the next sync.', '%d keywords added. Positions appear after the next sync.', r.added, 'helix' ), r.added ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	const remove = async () => {
		if ( ! ( await shell.confirm( { title: __( 'Remove keywords?', 'helix' ), message: __( 'Their position history is deleted too.', 'helix' ), confirmLabel: __( 'Remove', 'helix' ), danger: true } ) ) ) {
			return;
		}
		request( '/seo-suite/keywords/delete', { method: 'POST', data: { ids: selected } } ).then( ( r ) => {
			list.setData( { ...list.data, items: r.items } );
			setSelected( [] );
		} );
	};

	const columns = [
		{ key: 'keyword', label: __( 'Keyword', 'helix' ), primary: true, sortable: true, render: ( r ) => <span><strong>{ r.keyword }</strong>{ r.target_url ? <span className="hlx-f-seo-suite__sub">{ displayUrl( r.target_url ) }</span> : null }</span> },
		{ key: 'last_position', label: __( 'Position', 'helix' ), numeric: true, sortable: true, sortValue: ( r ) => r.last_position || 999, render: ( r ) => fmtPos( r.last_position ) },
		{ key: 'change', label: __( '7-day change', 'helix' ), numeric: true, sortable: true, sortValue: ( r ) => r.change || 0, render: ( r ) => <Change value={ r.change } /> },
		{ key: 'best_position', label: __( 'Best', 'helix' ), numeric: true, sortable: true, render: ( r ) => fmtPos( r.best_position ) },
		{ key: 'trend', label: __( 'Last 90 days', 'helix' ), render: ( r ) => ( r.history.length > 1 ? <Sparkline data={ r.history.map( ( h ) => -h.position ) } width={ 120 } height={ 28 } label={ sprintf( /* translators: %s: keyword */ __( 'Position trend for %s (higher line is better)', 'helix' ), r.keyword ) } /> : <span className="hlx-f-seo-suite__muted">—</span> ) },
	];

	return (
		<div className="hlx-f-seo-suite__stack">
			<Callout tone="info" title={ __( 'Positions come from Search Console', 'helix' ) }>
				{ __( 'Each value is Google\'s average position for that exact search on that day, across every visitor and location. It is not a live search-results check, and it is about three days behind.', 'helix' ) }
			</Callout>
			{ ! summary.gsc.connected ? <Callout tone="warning" title={ __( 'Search Console is not connected', 'helix' ) }>{ __( 'You can build the watchlist now; positions load after you connect and sync.', 'helix' ) }</Callout> : null }
			<Card>
				<CardHeader title={ __( 'Add keywords', 'helix' ) } subtitle={ sprintf( /* translators: %d: max */ __( 'One per line, up to %d in total. Alerts fire when a keyword moves by the number of positions set in Settings.', 'helix' ), ( list.data && list.data.max ) || 200 ) } icon="plus" />
				<div className="hlx-f-seo-suite__form">
					<Textarea label={ __( 'Keywords', 'helix' ) } rows={ 3 } value={ text } onChange={ setText } />
					<Input label={ __( 'Only for this page (optional)', 'helix' ) } type="url" value={ target } onChange={ setTarget } help={ __( 'Leave empty to track the position of any page on the site.', 'helix' ) } />
				</div>
				<Stack direction="row" justify="flex-end"><Button variant="primary" loading={ busy } disabled={ busy || ! text.trim() } onClick={ add }>{ __( 'Add to watchlist', 'helix' ) }</Button></Stack>
			</Card>
			<Card>
				<CardHeader title={ __( 'Watchlist', 'helix' ) } actions={ selected.length ? <Button variant="danger" size="sm" icon="trash" onClick={ remove }>{ sprintf( /* translators: %d: count */ __( 'Remove %d', 'helix' ), selected.length ) }</Button> : null } />
				{ list.error ? <ErrorState error={ list.error } onRetry={ list.refetch } /> : (
					<DataTable
						caption={ __( 'Tracked keywords', 'helix' ) }
						columns={ columns }
						rows={ rows }
						rowKey={ ( r ) => r.id }
						loading={ list.loading && ! list.data }
						selectable
						selected={ selected }
						onSelect={ setSelected }
						onRowClick={ setOpen }
						rowLabel={ ( r ) => r.keyword }
						defaultSort={ { key: 'last_position', order: 'asc' } }
						perPage={ 50 }
						empty={ <EmptyState compact title={ __( 'No keywords yet', 'helix' ) } description={ __( 'Add the searches that matter most to the business, such as your main products or services and your brand name.', 'helix' ) } /> }
					/>
				) }
			</Card>
			<History kw={ open } onClose={ () => setOpen( null ) } />
		</div>
	);
}
