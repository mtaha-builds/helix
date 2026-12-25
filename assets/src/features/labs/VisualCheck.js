/**
 * Visual check page: pick pages, take a baseline, take a new capture, compare and review
 * the differences side by side, with a slider, or as a highlighted difference image.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Callout,
	Card,
	CardHeader,
	Checkbox,
	DataTable,
	EmptyState,
	ErrorState,
	IconButton,
	PageHeader,
	ProgressBar,
	RelativeTime,
	SegmentedControl,
	Select,
	Skeleton,
	Stack,
} from '../../components';
import { errorMessage, formatBytes, useApi } from '../../app';
import { useShell } from '../../app/shell';
import { setParams } from '../../app/router';
import { api, compareCaptures, runCapture, widthsFor } from './visualApi';
import { VisualSettings } from './Settings';
import { shortPath } from './labels';

function widthLabel( w ) {
	return w >= 1000
		? sprintf( /* translators: %d: px */ __( 'Desktop %d px', 'helix' ), w )
		: sprintf( /* translators: %d: px */ __( 'Phone %d px', 'helix' ), w );
}

function changeTone( pct, alert ) {
	if ( pct >= alert * 5 ) {
		return 'danger';
	}
	return pct >= alert ? 'warning' : 'success';
}

function Slider( { before, after, label } ) {
	const [ pos, setPos ] = useState( 50 );
	return (
		<div className="hlx-f-labs__slider">
			<div className="hlx-f-labs__slider-stage">
				<img src={ after } alt={ __( 'After', 'helix' ) } loading="lazy" />
				<div className="hlx-f-labs__slider-top" style={ { clipPath: `inset(0 ${ 100 - pos }% 0 0)` } }>
					<img src={ before } alt={ __( 'Before', 'helix' ) } loading="lazy" />
				</div>
				<div className="hlx-f-labs__slider-line" style={ { left: pos + '%' } } aria-hidden="true" />
			</div>
			<input
				type="range"
				min="0"
				max="100"
				value={ pos }
				onChange={ ( e ) => setPos( Number( e.target.value ) ) }
				className="hlx-f-labs__slider-range"
				aria-label={ sprintf( /* translators: %s: page */ __( 'Before and after divider for %s', 'helix' ), label ) }
				aria-valuetext={ sprintf( /* translators: %d: percent */ __( '%d%% before', 'helix' ), pos ) }
			/>
		</div>
	);
}

function DiffCard( { diff, shots, alert } ) {
	const [ mode, setMode ] = useState( diff.diff_percent > 0 ? 'diff' : 'side' );
	const before = shots[ diff.base_shot ];
	const after = shots[ diff.new_shot ];
	const label = diff.path + ' · ' + widthLabel( diff.viewport );
	const tone = changeTone( diff.diff_percent, alert );
	return (
		<Card className="hlx-f-labs__diff">
			<CardHeader
				title={ label }
				subtitle={
					diff.height_change
						? sprintf( /* translators: %d: px */ __( 'Page height changed by %d px', 'helix' ), diff.height_change )
						: __( 'Same page height', 'helix' )
				}
				actions={
					<Badge tone={ tone } icon={ tone === 'success' ? 'check-circle' : 'alert-triangle' }>
						{ diff.diff_percent < 0.01
							? __( 'No visible change', 'helix' )
							: sprintf( /* translators: %s: percent */ __( '%s%% changed (estimated)', 'helix' ), diff.diff_percent.toFixed( 2 ) ) }
					</Badge>
				}
			/>
			<SegmentedControl
				size="sm"
				label={ __( 'View', 'helix' ) }
				value={ mode }
				onChange={ setMode }
				options={ [
					{ value: 'side', label: __( 'Side by side', 'helix' ) },
					{ value: 'slider', label: __( 'Slider', 'helix' ) },
					{ value: 'diff', label: __( 'Difference', 'helix' ) },
				] }
			/>
			<div className={ 'hlx-f-labs__view hlx-f-labs__view--' + ( diff.viewport < 1000 ? 'phone' : 'desktop' ) }>
				{ mode === 'side' && before && after ? (
					<div className="hlx-f-labs__side">
						<figure>
							<figcaption>{ __( 'Before', 'helix' ) }</figcaption>
							<img src={ before.image } alt={ sprintf( /* translators: %s: page */ __( 'Before: %s', 'helix' ), label ) } loading="lazy" />
						</figure>
						<figure>
							<figcaption>{ __( 'After', 'helix' ) }</figcaption>
							<img src={ after.image } alt={ sprintf( /* translators: %s: page */ __( 'After: %s', 'helix' ), label ) } loading="lazy" />
						</figure>
					</div>
				) : null }
				{ mode === 'slider' && before && after ? <Slider before={ before.image } after={ after.image } label={ label } /> : null }
				{ mode === 'diff' ? (
					diff.image ? (
						<figure className="hlx-f-labs__diffimg">
							<img
								src={ diff.image }
								alt={ sprintf(
									/* translators: 1: page, 2: number of areas */
									_n( 'Difference for %1$s: %2$d changed area highlighted in red', 'Difference for %1$s: %2$d changed areas highlighted in red', diff.regions.length, 'helix' ),
									label,
									diff.regions.length
								) }
								loading="lazy"
							/>
							<figcaption className="hlx-f-labs__legend">
								<span className="hlx-f-labs__key hlx-f-labs__key--changed" /> { __( 'Changed', 'helix' ) }
								<span className="hlx-f-labs__key hlx-f-labs__key--aa" /> { __( 'Edge smoothing only (ignored)', 'helix' ) }
							</figcaption>
						</figure>
					) : (
						<p className="hlx-f-labs__muted">{ __( 'No difference image was stored.', 'helix' ) }</p>
					)
				) : null }
				{ ( mode !== 'diff' && ( ! before || ! after ) ) ? (
					<p className="hlx-f-labs__muted">{ __( 'One of the screenshots was removed to save space.', 'helix' ) }</p>
				) : null }
			</div>
		</Card>
	);
}

function CaptureView( { id, alert, onClose } ) {
	const { data, error, loading, refetch } = useApi( () => api.capture( id ), [ id ] );
	// A capture can be compared with several baselines: load the shots of every baseline it was compared with.
	const baseIds = data && data.diffs ? Array.from( new Set( data.diffs.map( ( d ) => d.base_capture ) ) ).filter( ( b ) => b && b !== data.id ) : [];
	const baseQ = useApi(
		() => Promise.all( baseIds.map( ( b ) => api.capture( b ).catch( () => null ) ) ),
		[ data && data.id, baseIds.join( ',' ) ]
	);
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	if ( loading || ! data ) {
		return <Skeleton height={ 320 } />;
	}
	const shots = {};
	data.shots.forEach( ( s ) => ( shots[ s.id ] = s ) );
	( baseQ.data || [] ).forEach( ( c ) => {
		if ( c && c.shots ) {
			c.shots.forEach( ( s ) => ( shots[ s.id ] = s ) );
		}
	} );
	const diffs = data.diffs || [];
	return (
		<Stack gap={ 4 }>
			<Stack direction="row" justify="space-between" align="center">
				<h2 className="hlx-f-labs__h2">
					{ data.label || __( 'Capture', 'helix' ) } <span className="hlx-f-labs__muted">· <RelativeTime date={ data.created_at } /></span>
				</h2>
				<Button variant="ghost" icon="x" onClick={ onClose }>
					{ __( 'Close', 'helix' ) }
				</Button>
			</Stack>
			{ diffs.length ? (
				diffs.map( ( d ) => <DiffCard key={ d.id } diff={ d } shots={ shots } alert={ alert } /> )
			) : (
				<div className="hlx-f-labs__shots">
					{ data.shots.map( ( s ) => (
						<figure key={ s.id } className={ 'hlx-f-labs__shot hlx-f-labs__shot--' + ( s.viewport < 1000 ? 'phone' : 'desktop' ) }>
							<figcaption>
								{ s.path } · { widthLabel( s.viewport ) }
								{ s.note ? <span className="hlx-f-labs__muted"> · { s.note }</span> : null }
							</figcaption>
							<img src={ s.image } alt={ sprintf( /* translators: %s: page */ __( 'Screenshot of %s', 'helix' ), s.path ) } loading="lazy" />
						</figure>
					) ) }
				</div>
			) }
		</Stack>
	);
}

export default function VisualCheck( { params = {} } ) {
	const shell = useShell();
	const summaryQ = useApi( () => api.summary(), [] );
	const pagesQ = useApi( () => api.pages(), [] );
	const [ page, setPage ] = useState( 1 );
	const capturesQ = useApi( () => api.captures( { page, per_page: 20 } ), [ page ] );
	const [ summary, setSummary ] = useState( null );
	const [ chosen, setChosen ] = useState( null );
	const [ widths, setWidths ] = useState( 'both' );
	const [ progress, setProgress ] = useState( null );
	const [ errors, setErrors ] = useState( [] );
	const [ baseline, setBaseline ] = useState( '' );
	const signal = useRef( { cancelled: false } );
	const viewId = params.capture ? parseInt( params.capture, 10 ) : 0;

	useEffect( () => {
		if ( summaryQ.data ) {
			setSummary( summaryQ.data );
			setWidths( summaryQ.data.visual.widths );
		}
	}, [ summaryQ.data ] );

	const pages = useMemo( () => {
		const list = ( pagesQ.data && pagesQ.data.items ) || [];
		const saved = ( summary && summary.visual.urls ) || [];
		const extra = saved.filter( ( u ) => ! list.some( ( p ) => p.url === u ) ).map( ( u ) => ( { url: u, title: shortPath( u ) } ) );
		return extra.concat( list );
	}, [ pagesQ.data, summary ] );

	useEffect( () => {
		if ( chosen === null && pages.length && summary ) {
			const saved = summary.visual.urls || [];
			setChosen( saved.length ? saved : [ pages[ 0 ].url ] );
		}
	}, [ pages, summary ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const items = ( capturesQ.data && capturesQ.data.items ) || [];
	const baselines = items.filter( ( c ) => c.role === 'baseline' );
	useEffect( () => {
		if ( ! baseline && baselines.length ) {
			setBaseline( String( baselines[ 0 ].id ) );
		}
	}, [ baselines.length ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const busy = !! progress;
	const v = summary ? summary.visual : null;

	const onProgress = ( phase ) => ( p ) =>
		setProgress( { phase, ...p } );

	const take = async ( role ) => {
		signal.current = { cancelled: false };
		setErrors( [] );
		setProgress( { phase: 'capture', done: 0, total: 1 } );
		try {
			const res = await runCapture( {
				urls: chosen || [],
				widths: widthsFor( widths ),
				role,
				label: role === 'baseline' ? __( 'Baseline', 'helix' ) : __( 'New capture', 'helix' ),
				context: 'manual',
				maxHeight: v.max_height,
				onProgress: onProgress( 'capture' ),
				signal: signal.current,
			} );
			let errs = res.errors;
			if ( role === 'capture' && baseline ) {
				setProgress( { phase: 'compare', done: 0, total: res.capture.shots.length } );
				const cmp = await compareCaptures( parseInt( baseline, 10 ), res.capture.id, { threshold: v.threshold, onProgress: onProgress( 'compare' ) } );
				errs = errs.concat( cmp.errors );
				if ( cmp.unmatched > 0 ) {
					shell.toast.info(
						sprintf( /* translators: %d: count */ _n( '%d screenshot had no match in the baseline.', '%d screenshots had no match in the baseline.', cmp.unmatched, 'helix' ), cmp.unmatched )
					);
				}
			}
			setErrors( errs );
			capturesQ.refetch();
			summaryQ.refetch();
			if ( role === 'baseline' ) {
				setBaseline( String( res.capture.id ) );
				shell.toast.success( __( 'Baseline saved', 'helix' ) );
			} else {
				setParams( { capture: res.capture.id } );
			}
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		} finally {
			setProgress( null );
		}
	};

	const compareExisting = async ( row ) => {
		if ( ! baseline || String( row.id ) === baseline ) {
			shell.toast.info( __( 'Choose a different baseline to compare with.', 'helix' ) );
			return;
		}
		setProgress( { phase: 'compare', done: 0, total: row.shot_count } );
		try {
			const cmp = await compareCaptures( parseInt( baseline, 10 ), row.id, { threshold: v.threshold, onProgress: onProgress( 'compare' ) } );
			setErrors( cmp.errors );
			setParams( { capture: row.id } );
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		} finally {
			setProgress( null );
		}
	};

	const remove = async ( row ) => {
		const ok = await shell.confirm( {
			title: __( 'Delete this capture?', 'helix' ),
			message: __( 'Its screenshots and comparisons are deleted from the uploads folder. This cannot be undone.', 'helix' ),
			confirmLabel: __( 'Delete', 'helix' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		api.deleteCapture( row.id )
			.then( () => {
				if ( String( row.id ) === baseline ) {
					setBaseline( '' );
				}
				capturesQ.refetch();
				shell.toast.success( __( 'Capture deleted', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};

	const openSettings = () =>
		shell.openDrawer( {
			title: __( 'Visual check settings', 'helix' ),
			width: 520,
			content: (
				<VisualSettings
					summary={ summary }
					toast={ shell.toast }
					onSaved={ ( next ) => {
						setSummary( next );
						shell.closeDrawer();
					} }
				/>
			),
		} );

	if ( summaryQ.error ) {
		return <ErrorState error={ summaryQ.error } onRetry={ summaryQ.refetch } />;
	}

	const toggle = ( url, on ) => setChosen( ( cur ) => ( on ? Array.from( new Set( ( cur || [] ).concat( url ) ) ) : ( cur || [] ).filter( ( u ) => u !== url ) ) );

	return (
		<div className="hlx-f-labs">
			<PageHeader
				title={ __( 'Visual check', 'helix' ) }
				description={ __( 'Take screenshots of key pages before a change and again after it, then see exactly what moved. Safe Updates does this automatically around each update.', 'helix' ) }
				icon="eye"
				actions={
					<Button variant="secondary" icon="settings" onClick={ openSettings } disabled={ ! summary }>
						{ __( 'Settings', 'helix' ) }
					</Button>
				}
			/>
			<Callout tone="neutral" title={ __( 'Screenshots are an approximation', 'helix' ) }>
				{ __( 'Helix draws each page in your browser from its HTML and CSS. Videos, maps and other embedded frames, some filters and some fonts may look different from a real screenshot. Compare like with like: both captures are taken the same way, so real changes still stand out.', 'helix' ) }
			</Callout>
			{ viewId ? (
				<CaptureView id={ viewId } alert={ v ? v.alert_percent : 1 } onClose={ () => setParams( { capture: undefined } ) } />
			) : null }

			<Card>
				<CardHeader
					title={ __( 'Take screenshots', 'helix' ) }
					subtitle={ __( 'Pages load in a hidden frame in this tab while you are logged in; nothing is sent outside your site.', 'helix' ) }
				/>
				{ pagesQ.loading && ! pagesQ.data ? <Skeleton lines={ 4 } /> : null }
				{ pagesQ.error ? <ErrorState error={ pagesQ.error } onRetry={ pagesQ.refetch } /> : null }
				<fieldset className="hlx-f-labs__pages" disabled={ busy }>
					<legend className="screen-reader-text">{ __( 'Pages to capture', 'helix' ) }</legend>
					{ pages.map( ( p ) => (
						<Checkbox
							key={ p.url }
							label={ p.title + ' (' + shortPath( p.url ) + ')' }
							checked={ ( chosen || [] ).indexOf( p.url ) !== -1 }
							onChange={ ( on ) => toggle( p.url, on ) }
						/>
					) ) }
				</fieldset>
				<Stack direction="row" gap={ 3 } wrap align="end" className="hlx-f-labs__actions">
					<SegmentedControl
						label={ __( 'Widths', 'helix' ) }
						value={ widths }
						onChange={ setWidths }
						options={ [
							{ value: 'both', label: __( 'Both', 'helix' ) },
							{ value: 'desktop', label: '1440', icon: 'monitor' },
							{ value: 'mobile', label: '390', icon: 'smartphone' },
						] }
					/>
					<Button variant="secondary" icon="image" onClick={ () => take( 'baseline' ) } disabled={ busy || ! summary || ! ( chosen || [] ).length }>
						{ __( 'Take baseline', 'helix' ) }
					</Button>
					{ baselines.length ? (
						<Select
							label={ __( 'Compare with', 'helix' ) }
							value={ baseline }
							onChange={ setBaseline }
							options={ baselines.map( ( b ) => ( { value: String( b.id ), label: ( b.label || __( 'Baseline', 'helix' ) ) + ' · ' + new Date( b.created_at ).toLocaleString() } ) ) }
						/>
					) : null }
					<Button variant="primary" icon="refresh" onClick={ () => take( 'capture' ) } disabled={ busy || ! summary || ! ( chosen || [] ).length }>
						{ baseline ? __( 'Take new capture and compare', 'helix' ) : __( 'Take capture', 'helix' ) }
					</Button>
				</Stack>
				{ progress ? (
					<div className="hlx-f-labs__progress" aria-live="polite">
						<ProgressBar
							value={ progress.done || 0 }
							max={ Math.max( 1, progress.total || 1 ) }
							label={
								progress.url
									? sprintf(
										/* translators: 1: action, 2: path, 3: width */
										__( '%1$s %2$s at %3$d px…', 'helix' ),
										progress.phase === 'compare' ? __( 'Comparing', 'helix' ) : __( 'Capturing', 'helix' ),
										shortPath( progress.url ),
										progress.width
									)
									: __( 'Preparing…', 'helix' )
							}
						/>
						{ progress.phase === 'capture' ? (
							<Button size="sm" variant="ghost" onClick={ () => ( signal.current.cancelled = true ) }>
								{ __( 'Stop after this page', 'helix' ) }
							</Button>
						) : null }
					</div>
				) : null }
				{ errors.length ? (
					<Callout tone="warning" title={ __( 'Some pages could not be captured', 'helix' ) }>
						<ul className="hlx-f-labs__errors">
							{ errors.map( ( e, i ) => (
								<li key={ i }>
									{ shortPath( e.url ) } · { widthLabel( e.width ) }: { e.message }
								</li>
							) ) }
						</ul>
					</Callout>
				) : null }
			</Card>

			<Card pad={ false }>
				<DataTable
					caption={ __( 'Captures', 'helix' ) }
					rowKey="id"
					rows={ items }
					loading={ capturesQ.loading && ! capturesQ.data }
					skeletonRows={ 4 }
					page={ page }
					perPage={ 20 }
					total={ capturesQ.data ? capturesQ.data.total : 0 }
					onPage={ setPage }
					onRowClick={ ( r ) => setParams( { capture: r.id } ) }
					rowLabel={ ( r ) => sprintf( /* translators: %d: id */ __( 'Open capture %d', 'helix' ), r.id ) }
					empty={
						<EmptyState
							compact
							title={ __( 'No screenshots yet', 'helix' ) }
							description={ __( 'Pick a few important pages above and take a baseline. Take a new capture after any change to see what moved.', 'helix' ) }
							action={
								<Button variant="primary" icon="image" onClick={ () => take( 'baseline' ) } disabled={ busy || ! summary || ! ( chosen || [] ).length }>
									{ __( 'Take baseline', 'helix' ) }
								</Button>
							}
						/>
					}
					columns={ [
						{ key: 'label', label: __( 'Capture', 'helix' ), primary: true, render: ( r ) => r.label || '#' + r.id },
						{
							key: 'role',
							label: __( 'Type', 'helix' ),
							render: ( r ) =>
								r.role === 'baseline' ? <Badge tone="info" size="sm">{ __( 'Baseline', 'helix' ) }</Badge> : <Badge tone="neutral" size="sm">{ __( 'Capture', 'helix' ) }</Badge>,
						},
						{
							key: 'context',
							label: __( 'Source', 'helix' ),
							render: ( r ) => ( r.context === 'safe-updates' ? __( 'Safe Updates', 'helix' ) + ( r.ref ? ' #' + r.ref : '' ) : __( 'Manual', 'helix' ) ),
						},
						{ key: 'shot_count', label: __( 'Screenshots', 'helix' ), numeric: true },
						{ key: 'bytes', label: __( 'Size', 'helix' ), numeric: true, render: ( r ) => formatBytes( r.bytes ) },
						{ key: 'created_at', label: __( 'Taken', 'helix' ), render: ( r ) => <RelativeTime date={ r.created_at } /> },
						{
							key: 'actions',
							label: __( 'Actions', 'helix' ),
							hideLabel: true,
							align: 'end',
							render: ( r ) => (
								<Stack direction="row" gap={ 1 } justify="end">
									{ r.role === 'capture' && baseline && String( r.id ) !== baseline ? (
										<IconButton icon="layers" size="sm" label={ __( 'Compare with the selected baseline', 'helix' ) } onClick={ ( e ) => ( e.stopPropagation(), compareExisting( r ) ) } disabled={ busy } />
									) : null }
									<IconButton icon="trash" size="sm" label={ __( 'Delete capture', 'helix' ) } onClick={ ( e ) => ( e.stopPropagation(), remove( r ) ) } disabled={ busy } />
								</Stack>
							),
						},
					] }
				/>
			</Card>
			{ v ? (
				<p className="hlx-f-labs__muted hlx-f-labs__foot">
					{ sprintf(
						/* translators: 1: captures, 2: size */
						__( '%1$d captures stored, %2$s, in a protected folder in uploads. Older captures are deleted automatically.', 'helix' ),
						v.usage.captures,
						formatBytes( v.usage.bytes )
					) }
				</p>
			) : null }
		</div>
	);
}
