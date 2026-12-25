/**
 * Timeline: activity + Helix events + PHP errors, merged by time, with
 * "What changed before this?" (heuristic ranking, labelled as estimated).
 */
import { useEffect, useState, useCallback } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	Button,
	SegmentedControl,
	RelativeTime,
	EmptyState,
	ErrorState,
	Icon,
	Badge,
	SeverityBadge,
	Skeleton,
	Callout,
} from '../../components';
import { errorMessage, setParams } from '../../app';
import { useShell } from '../../app/shell';
import { su, CATEGORY_ICONS, actionLabel, detailText } from './shared';

const SOURCES = [
	{ value: '', label: __( 'Everything', 'helix' ) },
	{ value: 'activity', label: __( 'Changes', 'helix' ) },
	{ value: 'event', label: __( 'Helix events', 'helix' ) },
	{ value: 'error', label: __( 'Errors', 'helix' ) },
];

const SOURCE_LABEL = {
	activity: __( 'Change', 'helix' ),
	event: __( 'Helix', 'helix' ),
	error: __( 'PHP error', 'helix' ),
};

function entryTitle( it ) {
	if ( it.source === 'activity' ) {
		return actionLabel( it.type ) + ( it.title ? ': ' + it.title : '' );
	}
	return it.title || it.type;
}

function dayLabel( iso ) {
	const d = new Date( iso );
	const today = new Date();
	const y = new Date();
	y.setDate( today.getDate() - 1 );
	if ( d.toDateString() === today.toDateString() ) {
		return __( 'Today', 'helix' );
	}
	if ( d.toDateString() === y.toDateString() ) {
		return __( 'Yesterday', 'helix' );
	}
	return d.toLocaleDateString( undefined, {
		weekday: 'long',
		month: 'short',
		day: 'numeric',
		year: d.getFullYear() === today.getFullYear() ? undefined : 'numeric',
	} );
}

const LIKELIHOOD = {
	likely: { tone: 'orange', label: __( 'Likely related', 'helix' ) },
	possible: { tone: 'warning', label: __( 'Possibly related', 'helix' ) },
	unlikely: { tone: 'neutral', label: __( 'Unlikely', 'helix' ) },
};

function BeforePanel( { entry } ) {
	const [ state, setState ] = useState( { loading: true } );
	const load = useCallback( () => {
		setState( { loading: true } );
		su.before( entry.source, entry.id ).then(
			( data ) => setState( { data } ),
			( error ) => setState( { error } )
		);
	}, [ entry.source, entry.id ] );
	useEffect( load, [ load ] );
	if ( state.loading ) {
		return (
			<div className="hlx-f-safe-updates hlx-f-safe-updates__before">
				<Skeleton lines={ 5 } />
			</div>
		);
	}
	if ( state.error ) {
		return <ErrorState error={ state.error } onRetry={ load } />;
	}
	const items = state.data.items || [];
	return (
		<div className="hlx-f-safe-updates hlx-f-safe-updates__before">
			<Callout tone="neutral" title={ __( 'How this is ranked', 'helix' ) }>
				{ state.data.method }
			</Callout>
			{ items.length ? (
				<ol className="hlx-f-safe-updates__ranked">
					{ items.map( ( r, i ) => {
						const c = r.change;
						const l = LIKELIHOOD[ r.likelihood ] || LIKELIHOOD.unlikely;
						return (
							<li key={ c.key } className="hlx-f-safe-updates__ranked-item">
								<span className="hlx-f-safe-updates__rank" aria-hidden="true">
									{ i + 1 }
								</span>
								<div className="hlx-f-safe-updates__ranked-body">
									<div className="hlx-f-safe-updates__ranked-head">
										<Icon name={ CATEGORY_ICONS[ c.kind ] || 'circle-dot' } size={ 16 } />
										<strong>{ entryTitle( c ) }</strong>
										<Badge tone={ l.tone } size="sm">
											{ l.label }
										</Badge>
									</div>
									<div className="hlx-f-safe-updates__ranked-meta">
										<RelativeTime date={ c.at } />
										{ c.user_name ? <span>{ c.user_name }</span> : null }
										{ detailText( c ) ? <span>{ detailText( c ) }</span> : null }
									</div>
									<ul className="hlx-f-safe-updates__reasons">
										{ r.reasons.map( ( reason ) => (
											<li key={ reason }>{ reason }</li>
										) ) }
									</ul>
								</div>
							</li>
						);
					} ) }
				</ol>
			) : (
				<EmptyState
					compact
					title={ __( 'No recorded changes before this', 'helix' ) }
					description={ sprintf(
						/* translators: %d: hours */
						__( 'Nothing was changed through WordPress in the %d hours before. Look at the host (PHP version, server config) or traffic instead.', 'helix' ),
						state.data.window_hours
					) }
					action={ <Button to="/activity">{ __( 'Open activity log', 'helix' ) }</Button> }
				/>
			) }
		</div>
	);
}

function Entry( { it, onBefore } ) {
	const icon = CATEGORY_ICONS[ it.kind ] || 'circle-dot';
	const isProblem = it.source === 'error' || [ 'critical', 'high', 'medium' ].includes( it.severity );
	return (
		<li className={ `hlx-f-safe-updates__entry is-${ it.source } is-sev-${ it.severity }` }>
			<span className="hlx-f-safe-updates__entry-icon" aria-hidden="true">
				<Icon name={ icon } size={ 16 } />
			</span>
			<div className="hlx-f-safe-updates__entry-body">
				<div className="hlx-f-safe-updates__entry-title">
					<span className="hlx-f-safe-updates__entry-text">{ entryTitle( it ) }</span>
					{ it.count > 1 ? (
						<Badge tone="neutral" size="sm">
							{ '×' + it.count }
						</Badge>
					) : null }
				</div>
				<div className="hlx-f-safe-updates__entry-meta">
					<RelativeTime date={ it.at } />
					<span>{ SOURCE_LABEL[ it.source ] }</span>
					{ it.user_name ? <span>{ it.user_name }</span> : null }
					{ detailText( it ) ? <span>{ detailText( it ) }</span> : null }
				</div>
			</div>
			<div className="hlx-f-safe-updates__entry-side">
				{ it.severity !== 'info' ? <SeverityBadge severity={ it.severity } size="sm" /> : null }
				<Button
					size="sm"
					variant={ isProblem ? 'secondary' : 'ghost' }
					icon="search"
					onClick={ () => onBefore( it ) }
				>
					{ __( 'What changed before this?', 'helix' ) }
				</Button>
			</div>
		</li>
	);
}

export default function TimelinePage( { params = {} } ) {
	const shell = useShell();
	const sources = params.sources || '';
	const [ state, setState ] = useState( { items: [], next: null, loading: true, error: null } );
	const [ more, setMore ] = useState( false );

	const load = useCallback( () => {
		setState( { items: [], next: null, loading: true, error: null } );
		su.timeline( { sources, per_page: 40 } ).then(
			( d ) => setState( { items: d.items, next: d.next, loading: false, error: null } ),
			( error ) => setState( { items: [], next: null, loading: false, error } )
		);
	}, [ sources ] );

	useEffect( load, [ load ] );
	useEffect( () => {
		shell.setPageTitle( __( 'Timeline', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const loadMore = async () => {
		setMore( true );
		try {
			const d = await su.timeline( { sources, per_page: 40, before: state.next } );
			setState( ( s ) => ( { ...s, items: s.items.concat( d.items ), next: d.next } ) );
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		}
		setMore( false );
	};

	const onBefore = ( it ) =>
		shell.openDrawer( {
			title: __( 'What changed before this?', 'helix' ),
			subtitle: entryTitle( it ),
			content: <BeforePanel entry={ it } />,
			width: 560,
		} );

	// Group by local day.
	const groups = [];
	state.items.forEach( ( it ) => {
		const label = dayLabel( it.at );
		const last = groups[ groups.length - 1 ];
		if ( last && last.label === label ) {
			last.items.push( it );
		} else {
			groups.push( { label, items: [ it ] } );
		}
	} );

	return (
		<div className="hlx-f-safe-updates">
			<PageHeader
				title={ __( 'Timeline', 'helix' ) }
				description={ __( 'Changes, scans, score changes, vulnerabilities and PHP errors in one stream. Pick any entry to see what changed shortly before it.', 'helix' ) }
				actions={
					<Button variant="secondary" icon="list" to="/activity">
						{ __( 'Activity log', 'helix' ) }
					</Button>
				}
			/>
			<Card>
				<div className="hlx-f-safe-updates__toolbar">
					<SegmentedControl
						label={ __( 'Show', 'helix' ) }
						options={ SOURCES }
						value={ sources }
						onChange={ ( v ) => setParams( { sources: v || undefined } ) }
						size="sm"
					/>
				</div>
				{ state.error ? (
					<ErrorState error={ state.error } onRetry={ load } />
				) : null }
				{ state.loading ? (
					<ul className="hlx-f-safe-updates__entries" aria-busy="true" aria-label={ __( 'Loading timeline', 'helix' ) }>
						{ [ 0, 1, 2, 3, 4, 5 ].map( ( i ) => (
							<li key={ i } className="hlx-f-safe-updates__entry">
								<Skeleton circle width={ 28 } height={ 28 } />
								<div className="hlx-f-safe-updates__entry-body">
									<Skeleton width="55%" height={ 14 } />
									<Skeleton width="30%" height={ 12 } />
								</div>
							</li>
						) ) }
					</ul>
				) : null }
				{ ! state.loading && ! state.error && ! state.items.length ? (
					<EmptyState
						title={ __( 'The timeline is empty', 'helix' ) }
						description={ __( 'Run a scan or make a change (update a plugin, edit a setting) and it will show up here.', 'helix' ) }
						action={ <Button variant="primary" to="scan">{ __( 'Run a scan', 'helix' ) }</Button> }
					/>
				) : null }
				{ groups.map( ( g ) => (
					<section key={ g.label } className="hlx-f-safe-updates__day" aria-label={ g.label }>
						<h2 className="hlx-f-safe-updates__day-label">{ g.label }</h2>
						<ul className="hlx-f-safe-updates__entries">
							{ g.items.map( ( it ) => (
								<Entry key={ it.key } it={ it } onBefore={ onBefore } />
							) ) }
						</ul>
					</section>
				) ) }
				{ state.next ? (
					<div className="hlx-f-safe-updates__more">
						<Button variant="secondary" loading={ more } onClick={ loadMore }>
							{ __( 'Load older entries', 'helix' ) }
						</Button>
					</div>
				) : null }
			</Card>
		</div>
	);
}
