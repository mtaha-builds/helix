/**
 * Snapshot History page: list + trend (default), detail (?view=detail&id=),
 * comparison (?view=compare&a=&b=).
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Menu, PageHeader, ProgressBar, Card } from '../../components';
import { useRoute, useScanRunner, navigate, errorMessage } from '../../app';
import { SNAPSHOT_TYPES, SNAPSHOT_TYPE_MODULES } from '../../app/labels';
import { useShell } from '../../app/shell';
import SnapshotList from './SnapshotList';
import SnapshotDetail from './SnapshotDetail';
import CompareView from './CompareView';
import './style.scss';

/** "Create snapshot": runs a scan of the chosen type inline with progress. */
function useCreateSnapshot( onDone ) {
	const shell = useShell();
	const runner = useScanRunner( {
		onFinish: () => {
			onDone();
			shell.bus.emit( 'scan:finished' );
			shell.bus.emit( 'refresh:/rating' );
			shell.toast.success( __( 'Snapshot saved.', 'helix' ) );
		},
	} );
	const items = SNAPSHOT_TYPES.map( ( t ) => ( {
		id: t.value,
		label: t.label,
		icon: t.value === 'custom' ? 'sliders' : 'scan',
		onSelect: () =>
			t.value === 'custom'
				? navigate( 'scan' )
				: runner.start( SNAPSHOT_TYPE_MODULES[ t.value ] || 'all', t.value ),
	} ) );
	const busy = runner.running || runner.starting;
	const p = runner.progress;
	const pct = p ? Math.round( Number( p.percent ) || 0 ) : 0;
	const trigger = (
		<Button variant="primary" icon="plus" iconRight="chevron-down" loading={ runner.starting } disabled={ busy }>
			{ __( 'Create snapshot', 'helix' ) }
		</Button>
	);
	const action = busy ? (
		<Button variant="secondary" icon="stop" onClick={ () => runner.cancel() }>
			{ __( 'Stop', 'helix' ) }
		</Button>
	) : (
		<Menu trigger={ trigger } items={ items } label={ __( 'Snapshot type', 'helix' ) } placement="bottom-end" />
	);
	const progress = busy || runner.error ? (
		<Card className="hlx-snaps-create" role="status">
			{ runner.error ? (
				<p className="hlx-snaps-create__error">
					{ errorMessage( runner.error, __( 'The snapshot could not be created.', 'helix' ) ) }
				</p>
			) : (
				<>
					<div className="hlx-snaps-create__row">
						<span>{ __( 'Creating snapshot…', 'helix' ) }</span>
						<span className="hlx-num">
							{ p
								? sprintf(
									/* translators: 1: checks done, 2: total, 3: percent */
									__( '%1$d of %2$d checks · %3$d%%', 'helix' ),
									p.done || 0,
									p.total || 0,
									pct
								)
								: '' }
						</span>
					</div>
					<ProgressBar value={ pct } max={ 100 } label={ __( 'Snapshot progress', 'helix' ) } />
				</>
			) }
		</Card>
	) : null;
	return { action, progress };
}

export default function Snapshots() {
	const [ listKey, setListKey ] = useState( 0 );
	const create = useCreateSnapshot( () => setListKey( ( k ) => k + 1 ) );
	const route = useRoute();
	const params = route.params || {};
	const view = params.view || 'list';
	const id = parseInt( params.id, 10 ) || 0;
	const a = parseInt( params.a, 10 ) || 0;
	const b = parseInt( params.b, 10 ) || 0;

	if ( view === 'detail' && id ) {
		return (
			<div className="hlx-page hlx-stack hlx-stack--lg hlx-snaps-page">
				<PageHeader
					icon="file"
					eyebrow={ __( 'Snapshots', 'helix' ) }
					title={ __( 'Snapshot details', 'helix' ) }
					description={ __(
						'Everything this snapshot recorded: summary, findings, recommendations and limitations.',
						'helix'
					) }
					back={ {
						page: 'snapshots',
						label: __( 'All snapshots', 'helix' ),
					} }
				/>
				<SnapshotDetail id={ id } />
			</div>
		);
	}

	if ( view === 'compare' ) {
		return (
			<div className="hlx-page hlx-stack hlx-stack--lg hlx-snaps-page">
				<PageHeader
					icon="layers"
					eyebrow={ __( 'Snapshots', 'helix' ) }
					title={ __( 'Compare snapshots', 'helix' ) }
					description={ __(
						'What changed between two snapshots: health score, issues, severities, software and environment.',
						'helix'
					) }
					back={ {
						page: 'snapshots',
						label: __( 'All snapshots', 'helix' ),
					} }
				/>
				<CompareView a={ a } b={ b } />
			</div>
		);
	}

	return (
		<div className="hlx-page hlx-stack hlx-stack--lg hlx-snaps-page">
			<PageHeader
				icon="history"
				title={ __( 'Snapshots', 'helix' ) }
				description={ __(
					'Every scan saves a numbered snapshot. Review past results, follow the health trend and compare two snapshots.',
					'helix'
				) }
				actions={ create.action }
			/>
			{ create.progress }
			<SnapshotList key={ listKey } params={ params } />
		</div>
	);
}
