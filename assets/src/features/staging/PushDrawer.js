/**
 * Push to live: choose folders and tables, preview the exact changes (dry run),
 * then confirm. Nothing reaches the live site before the confirm step.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Drawer,
	Button,
	Checkbox,
	Callout,
	Badge,
	Input,
	ProgressBar,
	Skeleton,
	ErrorState,
	StatCard,
	Grid,
	DataTable,
	Icon,
	RelativeTime,
} from '../../components';
import { useApi, request, errorMessage, formatBytes } from '../../app';
import { useShell } from '../../app/shell';
import { AREAS } from './labels';

const DEFAULT_AREAS = [ 'themes', 'plugins' ];
const n = ( v ) => ( typeof v === 'number' ? v.toLocaleString() : v );

function Choose( { site, initial, onPreview, busy } ) {
	const tables = useApi( () => request( '/staging/sites/' + site.name + '/tables' ), [ site.name ] );
	const [ areas, setAreas ] = useState( initial.areas || DEFAULT_AREAS );
	const [ picked, setPicked ] = useState( initial.tables || [] );
	const [ removeDeleted, setRemoveDeleted ] = useState( !! initial.remove_deleted );
	const items = ( tables.data && tables.data.items ) || [];

	const toggleArea = ( a ) => ( on ) => setAreas( on ? [ ...areas, a ] : areas.filter( ( x ) => x !== a ) );
	const anything = areas.length || picked.length;

	return (
		<div className="hlx-f-staging__choose">
			<fieldset className="hlx-f-staging__fieldset">
				<legend>{ __( 'Files', 'helix' ) }</legend>
				{ Object.keys( AREAS ).map( ( a ) => (
					<Checkbox
						key={ a }
						label={ AREAS[ a ].label }
						help={ AREAS[ a ].help }
						checked={ areas.indexOf( a ) !== -1 }
						onChange={ toggleArea( a ) }
						disabled={ a === 'uploads' && ! site.include_uploads }
					/>
				) ) }
				<Checkbox
					label={ __( 'Also remove live files that were deleted on staging', 'helix' ) }
					help={ __( 'Off: files are only added or updated. Removed files are kept in the backup either way.', 'helix' ) }
					checked={ removeDeleted }
					onChange={ setRemoveDeleted }
				/>
			</fieldset>

			<fieldset className="hlx-f-staging__fieldset">
				<legend>{ __( 'Database tables', 'helix' ) }</legend>
				<p className="hlx-f-staging__muted hlx-f-staging__small">
					{ __( 'A pushed table replaces the live table completely. Anything added on live since the copy was made (orders, comments, form entries, new users) is lost in that table. Push only what you changed.', 'helix' ) }
				</p>
				{ tables.error ? <ErrorState error={ tables.error } onRetry={ tables.refetch } compact /> : null }
				{ tables.loading && ! tables.data ? <Skeleton lines={ 6 } /> : null }
				{ items.length ? (
					<>
						<div className="hlx-f-staging__table-tools">
							<Button size="sm" variant="ghost" onClick={ () => setPicked( items.map( ( t ) => t.table ) ) }>
								{ __( 'Select all', 'helix' ) }
							</Button>
							<Button size="sm" variant="ghost" onClick={ () => setPicked( [] ) }>
								{ __( 'Select none', 'helix' ) }
							</Button>
						</div>
						<ul className="hlx-f-staging__table-list">
							{ items.map( ( t ) => (
								<li key={ t.table }>
									<Checkbox
										label={
											<span className="hlx-f-staging__table-label">
												<code>{ t.table }</code>
												{ t.is_new ? (
													<Badge tone="info" size="sm">
														{ __( 'New on staging', 'helix' ) }
													</Badge>
												) : null }
												{ t.core ? (
													<Badge tone="neutral" size="sm">
														{ __( 'WordPress', 'helix' ) }
													</Badge>
												) : null }
											</span>
										}
										checked={ picked.indexOf( t.table ) !== -1 }
										onChange={ ( on ) => setPicked( on ? [ ...picked, t.table ] : picked.filter( ( x ) => x !== t.table ) ) }
									/>
								</li>
							) ) }
						</ul>
					</>
				) : null }
			</fieldset>

			<div className="hlx-f-staging__drawer-foot">
				<Button variant="primary" icon="search" onClick={ () => onPreview( { areas, tables: picked, remove_deleted: removeDeleted } ) } disabled={ ! anything || busy } loading={ busy }>
					{ __( 'Preview changes', 'helix' ) }
				</Button>
				<span className="hlx-f-staging__muted hlx-f-staging__small">{ __( 'A preview only reads files and tables.', 'helix' ) }</span>
			</div>
		</div>
	);
}

function Samples( { title, list, total } ) {
	if ( ! total ) {
		return null;
	}
	return (
		<details className="hlx-f-staging__details">
			<summary>
				{ title } ({ n( total ) })
			</summary>
			<ul className="hlx-f-staging__paths">
				{ list.map( ( p ) => (
					<li key={ p }>{ p }</li>
				) ) }
				{ total > list.length ? (
					<li className="hlx-f-staging__muted">{ sprintf( /* translators: %d: count */ __( '…and %d more', 'helix' ), total - list.length ) }</li>
				) : null }
			</ul>
		</details>
	);
}

function Review( { plan, onBack, onPush, busy } ) {
	const [ typed, setTyped ] = useState( '' );
	const c = plan.counts || {};
	const fileChanges = ( c.A || 0 ) + ( c.M || 0 ) + ( c.D || 0 );
	const lostRows = plan.tables.filter( ( t ) => t.live_changed );
	const nothing = ! fileChanges && ! plan.tables.length;

	const columns = [
		{ key: 'table', label: __( 'Table', 'helix' ), primary: true, render: ( t ) => <code>{ t.table }</code> },
		{ key: 'staging_rows', label: __( 'Rows on staging', 'helix' ), numeric: true, render: ( t ) => n( t.staging_rows ) },
		{
			key: 'live_rows',
			label: __( 'Rows on live now', 'helix' ),
			numeric: true,
			render: ( t ) => ( t.is_new ? <Badge tone="info" size="sm">{ __( 'New table', 'helix' ) }</Badge> : n( t.live_rows ) ),
		},
		{
			key: 'changed',
			label: __( 'Live changed since copy', 'helix' ),
			render: ( t ) =>
				t.live_changed ? (
					<Badge tone="warning" icon="alert-triangle" size="sm">
						{ sprintf( /* translators: 1: rows then, 2: rows now */ __( '%1$s → %2$s rows', 'helix' ), n( t.live_then ), n( t.live_rows ) ) }
					</Badge>
				) : (
					<span className="hlx-f-staging__muted">{ t.live_then === null ? __( 'Unknown', 'helix' ) : __( 'No change in row count', 'helix' ) }</span>
				),
		},
	];

	return (
		<div className="hlx-f-staging__review">
			<p className="hlx-f-staging__muted hlx-f-staging__small">
				{ __( 'Preview made', 'helix' ) } <RelativeTime date={ plan.created_at } />.{ ' ' }
				<Button variant="ghost" size="sm" onClick={ onBack }>
					{ __( 'Change selection', 'helix' ) }
				</Button>
			</p>

			<Grid min="120px" gap={ 3 }>
				<StatCard label={ __( 'Files added', 'helix' ) } value={ c.A || 0 } icon="plus" tone="info" />
				<StatCard label={ __( 'Files updated', 'helix' ) } value={ c.M || 0 } icon="pencil" tone="info" />
				<StatCard label={ __( 'Files removed', 'helix' ) } value={ c.D || 0 } icon="trash" tone={ c.D ? 'warning' : 'neutral' } />
				<StatCard label={ __( 'Tables replaced', 'helix' ) } value={ plan.tables.length } icon="database" tone={ plan.tables.length ? 'warning' : 'neutral' } />
			</Grid>
			{ fileChanges ? (
				<p className="hlx-f-staging__muted hlx-f-staging__small">
					{ sprintf( /* translators: %s: size */ __( '%s of files will be copied to live.', 'helix' ), formatBytes ? formatBytes( c.bytes || 0 ) : c.bytes ) }
				</p>
			) : null }

			<Samples title={ __( 'Added', 'helix' ) } list={ plan.samples.A || [] } total={ c.A || 0 } />
			<Samples title={ __( 'Updated', 'helix' ) } list={ plan.samples.M || [] } total={ c.M || 0 } />
			<Samples title={ __( 'Removed from live', 'helix' ) } list={ plan.samples.D || [] } total={ c.D || 0 } />

			{ plan.tables.length ? (
				<DataTable columns={ columns } rows={ plan.tables } rowKey={ ( t ) => t.table } caption={ __( 'Tables that will replace the live tables', 'helix' ) } density="compact" />
			) : null }

			{ lostRows.length ? (
				<Callout tone="warning" title={ __( 'Live data changed after the copy was made', 'helix' ) }>
					{ sprintf(
						/* translators: %s: table names */
						__( 'The row count changed on live in %s. Those live changes (for example new orders, comments or sign-ups) will be replaced by the staging version. Untick these tables if you need to keep them.', 'helix' ),
						lostRows.map( ( t ) => t.table ).join( ', ' )
					) }
				</Callout>
			) : null }

			{ nothing ? (
				<Callout tone="success" title={ __( 'Nothing to push', 'helix' ) }>
					{ __( 'The chosen folders are the same on staging and live.', 'helix' ) }
				</Callout>
			) : (
				<>
					<Callout tone="info" title={ __( 'What Helix keeps before pushing', 'helix' ) }>
						{ __( 'Every live file that is updated or removed is copied to a protected backup first, and every live table that is replaced is kept as a backup table. "Undo push" puts them back. Search-engine visibility, scheduled tasks, Helix\'s own data and everyone\'s logins always stay as they are on live.', 'helix' ) }
					</Callout>
					<div className="hlx-f-staging__confirm">
						<Input label={ __( 'Type "push" to confirm', 'helix' ) } value={ typed } onChange={ setTyped } />
						<Button
							variant="danger"
							icon="upload"
							onClick={ () => onPush( typed ) }
							disabled={ typed.trim().toLowerCase() !== 'push' || busy || plan.expired }
							loading={ busy }
						>
							{ __( 'Push to live', 'helix' ) }
						</Button>
					</div>
					{ plan.expired ? (
						<Callout tone="warning" title={ __( 'This preview is out of date', 'helix' ) }>
							{ __( 'Previews are valid for two hours. Preview again so you see what will really change.', 'helix' ) }
						</Callout>
					) : null }
				</>
			) }
		</div>
	);
}

export default function PushDrawer( { site, onClose, plan, planning, pushing, runner, onStart } ) {
	const shell = useShell();
	const [ step, setStep ] = useState( 'choose' );
	const [ busy, setBusy ] = useState( false );
	const [ lastScope, setLastScope ] = useState( {} );

	const myPlan = useMemo( () => ( plan && site && plan.site === site.name ? plan : null ), [ plan, site ] );

	useEffect( () => {
		if ( site ) {
			setStep( myPlan && ! myPlan.expired ? 'review' : 'choose' );
		}
	}, [ site && site.name ] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( myPlan && step === 'choose' && ! planning && lastScope.requested ) {
			setStep( 'review' );
			setLastScope( { ...lastScope, requested: false } );
		}
	}, [ myPlan && myPlan.token, planning ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const preview = ( scope ) => {
		setBusy( true );
		setLastScope( { ...scope, requested: true } );
		onStart( 'staging_plan', request( '/staging/sites/' + site.name + '/plan', { method: 'POST', data: scope } ) )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};

	const push = ( confirm ) => {
		setBusy( true );
		onStart( 'staging_push', request( '/staging/sites/' + site.name + '/push', { method: 'POST', data: { token: myPlan.token, confirm } } ) )
			.then( () => {
				shell.toast.info( __( 'Push started. The live tables are swapped in at the very end.', 'helix' ) );
				onClose();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};

	let body;
	if ( ! site ) {
		body = null;
	} else if ( planning ) {
		body = (
			<div className="hlx-f-staging__planning" aria-live="polite">
				<p>
					<Icon name="search" size={ 16 } /> { ( runner.job && runner.job.message ) || __( 'Comparing staging with live…', 'helix' ) }
				</p>
				<ProgressBar value={ ( runner.job && runner.job.percent ) || 0 } max={ 100 } label={ __( 'Preview progress', 'helix' ) } active />
			</div>
		);
	} else if ( pushing ) {
		body = (
			<Callout tone="info" title={ __( 'A push is running', 'helix' ) }>
				{ __( 'Follow its progress on the Staging page.', 'helix' ) }
			</Callout>
		);
	} else if ( step === 'review' && myPlan ) {
		body = <Review plan={ myPlan } onBack={ () => setStep( 'choose' ) } onPush={ push } busy={ busy } />;
	} else {
		body = (
			<Choose
				site={ site }
				initial={ myPlan ? { areas: myPlan.areas, tables: myPlan.tables.map( ( t ) => t.table ), remove_deleted: myPlan.remove_deleted } : lastScope }
				onPreview={ preview }
				busy={ busy }
			/>
		);
	}

	return (
		<Drawer
			open={ !! site }
			onClose={ onClose }
			title={ __( 'Push to live', 'helix' ) }
			subtitle={ site ? sprintf( /* translators: %s: name */ __( 'From staging copy "%s"', 'helix' ), site.name ) : '' }
			width={ 640 }
		>
			<div className="hlx-f-staging hlx-f-staging__drawer">{ body }</div>
		</Drawer>
	);
}
