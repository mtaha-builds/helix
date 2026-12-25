/**
 * Issue triage drawer (core-issues copy of the shared IssueDrawer, plus copy
 * ID, pillar and the issueActions that features register).
 *
 * Issue detail drawer: every Issue field, recommendation blocks, evidence,
 * status change + notes (PATCH), history timeline and related snapshots.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Drawer from '../../components/Drawer';
import Icon from '../../components/Icon';
import Button, { Link } from '../../components/Button';
import { SeverityBadge, StatusBadge, ConfidenceBadge, Badge } from '../../components/Badge';
import { Select, TextField } from '../../components/Form';
import { KeyValue, CodeBlock, RelativeTime } from '../../components/Misc';
import Skeleton from '../../components/Skeleton';
import { ErrorState } from '../../components/EmptyState';
import { useToast } from '../../components/Toast';
import { CopyButton } from '../../components';
import { getFeatures } from '../../app/features';
import { useShell } from '../../app/shell';
import api, { errorMessage } from '../../app/api';
import useApi from '../../app/useApi';
import {
	ISSUE_STATUSES,
	ISSUE_STATUS_MAP,
	ISSUE_TYPES,
	SOURCE_TYPES,
	categoryLabel,
} from '../../app/labels';
import {
	formatDateTime,
	formatNumber,
	humanize,
	isScalar,
} from '../../app/formatters';

function asObject( v ) {
	if ( ! v ) {
		return {};
	}
	if ( typeof v === 'string' ) {
		try {
			const parsed = JSON.parse( v );
			return parsed && typeof parsed === 'object' ? parsed : { value: v };
		} catch ( e ) {
			return { value: v };
		}
	}
	return v;
}

function asList( v ) {
	if ( Array.isArray( v ) ) {
		return v;
	}
	if ( typeof v === 'string' && v ) {
		try {
			const parsed = JSON.parse( v );
			return Array.isArray( parsed ) ? parsed : [];
		} catch ( e ) {
			return [];
		}
	}
	return [];
}

function sourceText( source ) {
	const s = asObject( source );
	if ( ! s || ( ! s.type && ! s.slug && ! s.file ) ) {
		return '';
	}
	const parts = [];
	if ( s.type ) {
		parts.push( SOURCE_TYPES[ s.type ] || humanize( s.type ) );
	}
	if ( s.slug ) {
		parts.push( s.slug );
	}
	let out = parts.join( ': ' );
	if ( s.file ) {
		out += ( out ? ' — ' : '' ) + s.file + ( s.line ? ':' + s.line : '' );
	}
	return out;
}

const REC_BLOCKS = [
	{
		key: 'what',
		icon: 'search',
		label: __( 'What was detected', 'helix' ),
	},
	{
		key: 'why',
		icon: 'help-circle',
		label: __( 'Why it matters', 'helix' ),
	},
	{
		key: 'impact',
		icon: 'zap',
		label: __( 'What could be affected', 'helix' ),
	},
	{
		key: 'how',
		icon: 'wrench',
		label: __( 'How to resolve', 'helix' ),
	},
];

function Recommendation( { rec } ) {
	const r = asObject( rec );
	const has = Object.keys( r ).some(
		( k ) => r[ k ] !== '' && r[ k ] !== null && r[ k ] !== undefined
	);
	if ( ! has ) {
		return (
			<p className="hlx-muted">
				{ __(
					'No recommendation was recorded for this issue.',
					'helix'
				) }
			</p>
		);
	}
	const text = ( v ) =>
		isScalar( v ) ? String( v ) : <CodeBlock code={ v } />;
	return (
		<div className="hlx-rec">
			<div className="hlx-rec__blocks">
				{ REC_BLOCKS.filter( ( b ) => r[ b.key ] ).map( ( b ) => (
					<div
						key={ b.key }
						className={ 'hlx-rec__block hlx-rec__block--' + b.key }
					>
						<div className="hlx-rec__block-title">
							<Icon name={ b.icon } size={ 16 } />
							<span>{ b.label }</span>
						</div>
						<div className="hlx-rec__block-body">
							{ text( r[ b.key ] ) }
						</div>
					</div>
				) ) }
			</div>
			{ r.current !== undefined || r.suggested !== undefined ? (
				<div className="hlx-rec__compare">
					<div className="hlx-rec__value hlx-rec__value--current">
						<span className="hlx-rec__value-label">
							{ __( 'Current value', 'helix' ) }
						</span>
						<code>
							{ isScalar( r.current ) &&
							r.current !== '' &&
							r.current !== null
								? String( r.current )
								: '—' }
						</code>
					</div>
					<Icon
						name="arrow-right"
						size={ 18 }
						className="hlx-rec__arrow"
					/>
					<div className="hlx-rec__value hlx-rec__value--suggested">
						<span className="hlx-rec__value-label">
							{ __( 'Suggested value', 'helix' ) }
						</span>
						<code>
							{ isScalar( r.suggested ) &&
							r.suggested !== '' &&
							r.suggested !== null
								? String( r.suggested )
								: '—' }
						</code>
					</div>
				</div>
			) : null }
			<ul className="hlx-rec__facts">
				{ r.where ? (
					<li>
						<Icon name="file" size={ 14 } />
						<span>
							<strong>
								{ __(
									'Where it is configured:',
									'helix'
								) }
							</strong>{ ' ' }
							{ text( r.where ) }
						</span>
					</li>
				) : null }
				{ r.priority ? (
					<li>
						<Icon name="trend" size={ 14 } />
						<span>
							<strong>
								{ __( 'Priority:', 'helix' ) }
							</strong>{ ' ' }
							<SeverityBadge severity={ r.priority } size="sm" />
						</span>
					</li>
				) : null }
				{ r.hosting_access !== undefined ? (
					<li>
						<Icon name="server" size={ 14 } />
						<span>
							<strong>
								{ __(
									'Hosting access needed:',
									'helix'
								) }
							</strong>{ ' ' }
							{ r.hosting_access
								? __( 'Yes', 'helix' )
								: __( 'No', 'helix' ) }
						</span>
					</li>
				) : null }
				{ r.developer_required !== undefined ? (
					<li>
						<Icon name="code" size={ 14 } />
						<span>
							<strong>
								{ __( 'Developer required:', 'helix' ) }
							</strong>{ ' ' }
							{ r.developer_required
								? __( 'Yes', 'helix' )
								: __( 'No', 'helix' ) }
						</span>
					</li>
				) : null }
			</ul>
		</div>
	);
}

function History( { items } ) {
	const list = asList( items ).slice().reverse();
	if ( ! list.length ) {
		return (
			<p className="hlx-muted">
				{ __( 'No status changes yet.', 'helix' ) }
			</p>
		);
	}
	return (
		<ol className="hlx-timeline">
			{ list.map( ( h, i ) => {
				const def = ISSUE_STATUS_MAP[ h.status ];
				return (
					<li
						key={ i }
						className={
							'hlx-timeline__item hlx-tone--' +
							( def ? def.tone : 'neutral' )
						}
					>
						<span className="hlx-timeline__dot" aria-hidden="true">
							<Icon
								name={ def ? def.icon : 'circle-dot' }
								size={ 12 }
							/>
						</span>
						<div className="hlx-timeline__content">
							<div className="hlx-timeline__head">
								<StatusBadge
									status={ h.status }
									type="issue"
									size="sm"
								/>
								<RelativeTime date={ h.at } />
								{ h.user ? (
									<span className="hlx-muted">
										{ h.user }
									</span>
								) : null }
							</div>
							{ h.note ? (
								<p className="hlx-timeline__note">{ h.note }</p>
							) : null }
						</div>
					</li>
				);
			} ) }
		</ol>
	);
}

function DrawerSection( { title, icon, children } ) {
	return (
		<section className="hlx-drawer-section">
			<h3 className="hlx-drawer-section__title">
				{ icon ? <Icon name={ icon } size={ 16 } /> : null }
				{ title }
			</h3>
			{ children }
		</section>
	);
}

export default function IssueDrawer( {
	issueId,
	initial,
	open,
	onClose,
	onUpdated,
} ) {
	const toast = useToast();
	const shell = useShell();
	const { data, error, loading, refetch, setData } = useApi(
		() => ( issueId ? api.getIssue( issueId ) : Promise.resolve( null ) ),
		[ issueId ],
		{ immediate: !! ( open && issueId ), keepData: false }
	);
	const issue =
		data || ( initial && initial.id === issueId ? initial : null );
	const [ status, setStatus ] = useState( '' );
	const [ notes, setNotes ] = useState( '' );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		if ( issue ) {
			setStatus( issue.status || 'open' );
			setNotes( issue.notes || '' );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ issue && issue.id, issue && issue.status, issue && issue.notes ] );

	const save = async () => {
		if ( ! issue ) {
			return;
		}
		setSaving( true );
		try {
			const body = {};
			if ( status !== issue.status ) {
				body.status = status;
			}
			if ( notes !== ( issue.notes || '' ) ) {
				body.notes = notes;
			}
			if ( ! Object.keys( body ).length ) {
				toast.info( __( 'Nothing changed.', 'helix' ) );
				setSaving( false );
				return;
			}
			const updated = await api.updateIssue( issue.id, body );
			setData( ( prev ) => ( {
				...( prev || {} ),
				...updated,
				snapshots:
					( updated && updated.snapshots ) ||
					( prev && prev.snapshots ),
			} ) );
			toast.success(
				sprintf(
					/* translators: %s: issue number */
					__( '%s updated.', 'helix' ),
					issue.number
				)
			);
			if ( onUpdated ) {
				onUpdated( updated );
			}
		} catch ( e ) {
			toast.error(
				errorMessage(
					e,
					__( 'The issue could not be saved.', 'helix' )
				)
			);
		}
		setSaving( false );
	};

	const header = issue ? (
		<div className="hlx-issue-head">
			<code className="hlx-issue-number">{ issue.number }</code>
			<CopyButton
				text={ issue.number }
				label={ __( 'Copy issue ID', 'helix' ) }
				size="sm"
			/>
			<SeverityBadge
				severity={ issue.severity }
				status={ issue.status }
			/>
			<StatusBadge status={ issue.status } type="issue" />
			<ConfidenceBadge confidence={ issue.confidence } />
		</div>
	) : null;

	const featureActions = issue
		? ( getFeatures().issueActions || [] ).filter( ( a ) => {
				try {
					return ! a.when || a.when( issue );
				} catch ( e ) {
					return false;
				}
		  } )
		: [];
	const pillars = ( window.helixData && window.helixData.pillars ) || {};

	const snapshots =
		issue && Array.isArray( issue.snapshots ) ? issue.snapshots : [];
	const evidence = issue ? asObject( issue.evidence ) : {};

	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			title={
				issue ? issue.title : __( 'Loading issue…', 'helix' )
			}
			header={ header }
			width={ 720 }
			footer={
				issue ? (
					<div className="hlx-issue-form">
						<Select
							label={ __( 'Status', 'helix' ) }
							value={ status }
							onChange={ setStatus }
							options={ ISSUE_STATUSES.map( ( s ) => ( {
								value: s.value,
								label: s.label,
							} ) ) }
						/>
						<TextField
							label={ __( 'Notes', 'helix' ) }
							value={ notes }
							onChange={ setNotes }
							multiline
							rows={ 2 }
							placeholder={ __(
								'Add context for your team (optional)',
								'helix'
							) }
						/>
						<Button
							variant="primary"
							icon="check"
							loading={ saving }
							onClick={ save }
						>
							{ __( 'Save', 'helix' ) }
						</Button>
					</div>
				) : null
			}
		>
			{ error && ! issue ? (
				<ErrorState error={ error } onRetry={ refetch } compact />
			) : null }
			{ ! issue && loading ? (
				<div className="hlx-stack">
					<Skeleton lines={ 3 } />
					<Skeleton height={ 120 } />
					<Skeleton lines={ 4 } />
				</div>
			) : null }
			{ issue ? (
				<div className="hlx-stack hlx-stack--lg">
					<div className="hlx-issue-meta">
						<Badge tone="brand" icon="layers">
							{ issue.category_label ||
								categoryLabel( issue.category ) }
						</Badge>
						<Badge tone="neutral" icon="grid">
							{ ISSUE_TYPES[ issue.type ] || issue.type }
						</Badge>
						{ issue.pillar ? (
							<Badge tone="neutral" icon="target">
								{ pillars[ issue.pillar ] || issue.pillar }
							</Badge>
						) : null }
						<span className="hlx-muted">
							{ __( 'Last detected', 'helix' ) }{ ' ' }
							<RelativeTime date={ issue.last_detected } />
						</span>
					</div>
					{ featureActions.length ? (
						<div
							className="hlx-issue-actions"
							role="group"
							aria-label={ __( 'Actions', 'helix' ) }
						>
							{ featureActions.map( ( a ) => (
								<Button
									key={ a.feature + ':' + a.id }
									variant="secondary"
									size="sm"
									icon={ a.icon }
									onClick={ () => {
										try {
											const r = a.run( issue, shell );
											if ( r && typeof r.then === 'function' ) {
												r.then( () => onUpdated && onUpdated( issue ) ).catch( ( e ) =>
													toast.error( errorMessage( e, __( 'The action failed.', 'helix' ) ) )
												);
											}
										} catch ( e ) {
											toast.error( errorMessage( e, __( 'The action failed.', 'helix' ) ) );
										}
									} }
								>
									{ a.label }
								</Button>
							) ) }
						</div>
					) : null }
					{ issue.description ? (
						<p className="hlx-issue-desc">{ issue.description }</p>
					) : null }

					<DrawerSection
						title={ __( 'Recommendation', 'helix' ) }
						icon="wrench"
					>
						<Recommendation rec={ issue.recommendation } />
					</DrawerSection>

					<DrawerSection
						title={ __( 'Evidence', 'helix' ) }
						icon="file"
					>
						<KeyValue
							items={ evidence }
							emptyMessage={ __(
								'No evidence recorded.',
								'helix'
							) }
						/>
					</DrawerSection>

					<DrawerSection
						title={ __( 'Details', 'helix' ) }
						icon="info"
					>
						<KeyValue
							columns={ 2 }
							items={ [
								{
									key: 'number',
									label: __( 'Issue ID', 'helix' ),
									value: issue.number,
								},
								{
									key: 'category',
									label: __( 'Category', 'helix' ),
									value:
										issue.category_label ||
										categoryLabel( issue.category ),
								},
								{
									key: 'check',
									label: __( 'Check', 'helix' ),
									value: [ issue.module, issue.check ]
										.filter( Boolean )
										.join( ' › ' ),
								},
								{
									key: 'source',
									label: __( 'Source', 'helix' ),
									value: sourceText( issue.source ) || '—',
								},
								{
									key: 'first',
									label: __(
										'First detected',
										'helix'
									),
									value: formatDateTime(
										issue.first_detected
									),
								},
								{
									key: 'last',
									label: __( 'Last detected', 'helix' ),
									value: formatDateTime(
										issue.last_detected
									),
								},
								{
									key: 'occ',
									label: __( 'Occurrences', 'helix' ),
									value: formatNumber(
										issue.occurrence_count || 0
									),
								},
								{
									key: 'det',
									label: __(
										'Detections (scans)',
										'helix'
									),
									value: formatNumber(
										issue.detection_count || 0
									),
								},
								{
									key: 'resolved',
									label: __( 'Resolved at', 'helix' ),
									value: issue.resolved_at
										? formatDateTime( issue.resolved_at )
										: '—',
								},
							] }
						/>
					</DrawerSection>

					<DrawerSection
						title={ __( 'History', 'helix' ) }
						icon="history"
					>
						<History items={ issue.history } />
					</DrawerSection>

					<DrawerSection
						title={ __( 'Snapshots', 'helix' ) }
						icon="layers"
					>
						{ snapshots.length ? (
							<ul className="hlx-snap-list">
								{ snapshots.map( ( s ) => (
									<li key={ s.id }>
										<Link
											to="snapshots"
											params={ { snapshot: s.id } }
										>
											<code>
												{ s.number || '#' + s.id }
											</code>
										</Link>
										<RelativeTime date={ s.created_at } />
										{ s.severity ? (
											<SeverityBadge
												severity={ s.severity }
												size="sm"
											/>
										) : null }
										{ s.status ? (
											<StatusBadge
												status={ s.status }
												type="issue"
												size="sm"
											/>
										) : null }
									</li>
								) ) }
							</ul>
						) : (
							<p className="hlx-muted">
								{ loading
									? __( 'Loading…', 'helix' )
									: __(
											'No related snapshots.',
											'helix'
										) }
							</p>
						) }
					</DrawerSection>
				</div>
			) : null }
		</Drawer>
	);
}
