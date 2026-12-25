/**
 * Database: read-only view of the latest database check results.
 * Size / engine / charset cards, the 15 largest tables with row counts,
 * the autoload gauge with the largest options, transients, orphaned
 * metadata and overhead, missing tables and indexes, slow-query support
 * and the category issue table. Helix never cleans or repairs tables.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	BarList,
	Button,
	Card,
	CardHeader,
	CheckStatusIcon,
	CountUp,
	ErrorState,
	Icon,
	IssueTable,
	PageHeader,
	RelativeTime,
	Reveal,
	Section,
	Skeleton,
} from '../../components';
import { formatBytes, formatNumber } from '../../app';
import { useLatestResults, asArray, asObject, num } from '../core-shared/data';
import {
	AuditNotice,
	CheckList,
	Gauge,
	MetricTile,
	NoData,
	NotScanned,
	StatePill,
	useAuditScan,
} from '../core-shared/components';
import './style.scss';

const M = 'database';

const ORPHANS = [
	{ check: 'orphan_postmeta', label: __( 'Post meta', 'helix' ) },
	{ check: 'orphan_commentmeta', label: __( 'Comment meta', 'helix' ) },
	{ check: 'orphan_termmeta', label: __( 'Term meta', 'helix' ) },
	{
		check: 'orphan_relationships',
		label: __( 'Term relationships', 'helix' ),
	},
];

function topKey( obj ) {
	const o = asObject( obj );
	return Object.keys( o ).sort( ( a, b ) => num( o[ b ] ) - num( o[ a ] ) );
}

function SummaryCards( { res } ) {
	const c = res.data( M, 'connection' );
	const t = res.data( M, 'tables' );
	const engines = topKey( t.engines );
	const collations = topKey( t.collations );
	return (
		<Reveal stagger className="hlx-grid hlx-grid--4">
			<MetricTile
				label={ __( 'Database size', 'helix' ) }
				icon="database"
				tone="brand"
				display={
					t.total_size !== undefined
						? formatBytes( num( t.total_size ) )
						: '—'
				}
				hint={ __(
					'Data + indexes (information_schema estimate)',
					'helix'
				) }
			/>
			<MetricTile
				label={ __( 'Tables', 'helix' ) }
				icon="table"
				tone="violet"
				value={
					t.table_count !== undefined ? num( t.table_count ) : null
				}
				hint={
					t.database_table_count !== undefined &&
					num( t.database_table_count ) !== num( t.table_count )
						? sprintf(
								/* translators: %s: total tables in the database */
								__(
									'%s tables in the whole database',
									'helix'
								),
								formatNumber( num( t.database_table_count ) )
							)
						: sprintf(
								/* translators: %s: table prefix */
								__( 'Prefix %s', 'helix' ),
								c.table_prefix || t.prefix || '—'
							)
				}
			/>
			<MetricTile
				label={ __( 'Server & engine', 'helix' ) }
				icon="server"
				tone="info"
				display={
					c.version
						? `${ c.server || '' } ${ c.version }`.trim()
						: '—'
				}
				hint={
					engines.length
						? engines
								.map(
									( e ) =>
										`${ e } ${ formatNumber( num( asObject( t.engines )[ e ] ) ) }`
								)
								.join( ' · ' )
						: null
				}
			/>
			<MetricTile
				label={ __( 'Character set', 'helix' ) }
				icon="file"
				tone={ c.utf8mb4_supported === false ? 'warning' : 'success' }
				display={ c.database_charset || c.connection_charset || '—' }
				hint={
					collations[ 0 ] ||
					c.database_collation ||
					c.connection_collate ||
					null
				}
			/>
		</Reveal>
	);
}

function TablesPanel( { res } ) {
	const t = res.data( M, 'tables' );
	const r = res.get( M, 'tables' );
	const largest = asArray( t.largest ).slice( 0, 15 );
	const total = num( t.total_size );
	return (
		<Card className="hlx-db-tables">
			<CardHeader
				title={ __( 'Largest tables', 'helix' ) }
				subtitle={ __(
					'Top 15 by data + index size, with estimated row counts.',
					'helix'
				) }
				icon="table"
				actions={
					r ? <CheckStatusIcon status={ r.status } withLabel /> : null
				}
			/>
			{ largest.length ? (
				<BarList
					label={ __( 'Table sizes', 'helix' ) }
					items={ largest.map( ( x ) => ( {
						key: x.table,
						label: (
							<span className="hlx-db-table-name">
								<span className="hlx-audit-mono">
									{ x.table }
								</span>
								{ x.core ? (
									<Badge tone="brand" size="sm">
										{ __( 'core', 'helix' ) }
									</Badge>
								) : null }
							</span>
						),
						hint: sprintf(
							/* translators: 1: rows, 2: engine, 3: share of total */
							__(
								'%1$s rows · %2$s · %3$s%% of total',
								'helix'
							),
							formatNumber( num( x.rows ) ),
							x.engine || '—',
							formatNumber(
								total ? ( num( x.size ) / total ) * 100 : 0,
								{ maximumFractionDigits: 1 }
							)
						),
						value: num( x.size ),
						display: x.size_h || formatBytes( x.size ),
						tone: x.core ? 'brand' : 'violet',
					} ) ) }
				/>
			) : (
				<NoData />
			) }
			{ r && r.limitation ? (
				<p className="hlx-db-note">
					<Icon name="info" size={ 14 } />
					<span>{ r.limitation }</span>
				</p>
			) : null }
		</Card>
	);
}

function AutoloadPanel( { res } ) {
	const d = res.data( M, 'autoload' );
	const r = res.get( M, 'autoload' );
	const big = res.data( M, 'large_options' );
	const bytes = num( d.bytes );
	const limit = num( d.limit, 800000 );
	const largest = asArray( d.largest ).slice( 0, 10 );
	const huge = asArray( big.options );
	return (
		<Card className="hlx-db-autoload">
			<CardHeader
				title={ __( 'Autoloaded options', 'helix' ) }
				subtitle={ __(
					'Read on every page load; large values slow every request.',
					'helix'
				) }
				icon="zap"
				actions={
					r ? <CheckStatusIcon status={ r.status } withLabel /> : null
				}
			/>
			{ r ? (
				<>
					<Gauge
						value={ bytes }
						max={ limit }
						label={ __( 'of limit', 'helix' ) }
						caption={ sprintf(
							/* translators: 1: size, 2: limit, 3: count */
							__(
								'%1$s of %2$s recommended · %3$s options',
								'helix'
							),
							d.size_h || formatBytes( bytes ),
							d.limit_h || formatBytes( limit ),
							formatNumber( num( d.count ) )
						) }
						size={ 200 }
					/>
					<BarList
						label={ __(
							'Largest autoloaded options',
							'helix'
						) }
						items={ largest.map( ( o ) => ( {
							key: o.name,
							label: (
								<span className="hlx-audit-mono">
									{ o.name }
								</span>
							),
							value: num( o.bytes ),
							display: o.size_h || formatBytes( o.bytes ),
							tone: 'violet',
						} ) ) }
					/>
					{ huge.length ? (
						<div className="hlx-notice hlx-notice--warning">
							<Icon name="alert-triangle" size={ 16 } />
							<span>
								{ sprintf(
									/* translators: 1: number of options, 2: threshold */
									_n(
										'%1$s option is larger than %2$s.',
										'%1$s options are larger than %2$s.',
										huge.length,
										'helix'
									),
									formatNumber( huge.length ),
									formatBytes( num( big.threshold, 1048576 ) )
								) }
							</span>
						</div>
					) : null }
					<div className="hlx-audit-chips hlx-db-chips">
						<StatePill
							on={ !! d.object_cache }
							onLabel={ __(
								'Persistent object cache',
								'helix'
							) }
							offLabel={ __(
								'No persistent object cache',
								'helix'
							) }
							warnOff={ false }
						/>
					</div>
				</>
			) : (
				<NoData />
			) }
		</Card>
	);
}

function HousekeepingCards( { res } ) {
	const tr = res.data( M, 'transients' );
	const trR = res.get( M, 'transients' );
	const ov = res.data( M, 'overhead' );
	const ovR = res.get( M, 'overhead' );
	const orphanResults = ORPHANS.map( ( o ) => ( {
		...o,
		result: res.get( M, o.check ),
		data: res.data( M, o.check ),
	} ) );
	const orphanTotal = orphanResults.reduce(
		( s, o ) => s + num( o.data.count ),
		0
	);
	const orphanCapped = orphanResults.some( ( o ) => o.data.capped );
	const flagged = asArray( ov.tables );
	return (
		<Reveal stagger className="hlx-grid hlx-grid--3">
			<Card className="hlx-db-card">
				<CardHeader
					title={ __( 'Transients', 'helix' ) }
					icon="clock"
					actions={
						trR ? (
							<CheckStatusIcon status={ trR.status } withLabel />
						) : null
					}
				/>
				{ trR ? (
					<>
						<div className="hlx-db-big">
							<CountUp value={ num( tr.total ) } />
							<span className="hlx-db-big__unit">
								{ tr.size_h || formatBytes( num( tr.bytes ) ) }
							</span>
						</div>
						<ul className="hlx-audit-list">
							<li>
								<Icon
									name="alert-circle"
									size={ 14 }
									className={
										num( tr.expired )
											? 'hlx-tone--warning'
											: 'hlx-tone--success'
									}
								/>
								<span className="hlx-audit-list__main">
									{ __(
										'Expired, waiting for cleanup',
										'helix'
									) }
								</span>
								<span className="hlx-audit-list__value">
									{ formatNumber(
										num( tr.expired ) +
											num( tr.network_expired )
									) }
								</span>
							</li>
							<li>
								<Icon name="calendar" size={ 14 } />
								<span className="hlx-audit-list__main">
									{ __( 'Cleanup task', 'helix' ) }
								</span>
								<span className="hlx-audit-list__value">
									{ tr.cleanup_scheduled ? (
										<RelativeTime
											date={ tr.cleanup_next }
											fallback={ __(
												'Scheduled',
												'helix'
											) }
										/>
									) : (
										__( 'Not scheduled', 'helix' )
									) }
								</span>
							</li>
						</ul>
					</>
				) : (
					<NoData />
				) }
			</Card>

			<Card className="hlx-db-card">
				<CardHeader
					title={ __( 'Orphaned rows', 'helix' ) }
					icon="link"
					actions={
						orphanResults.some( ( o ) => o.result ) ? (
							<Badge
								tone={ orphanTotal ? 'warning' : 'success' }
								icon={
									orphanTotal
										? 'alert-triangle'
										: 'check-circle'
								}
								size="sm"
							>
								{ orphanTotal
									? __( 'Candidates', 'helix' )
									: __( 'None', 'helix' ) }
							</Badge>
						) : null
					}
				/>
				{ orphanResults.some( ( o ) => o.result ) ? (
					<>
						<div className="hlx-db-big">
							<CountUp value={ orphanTotal } />
							{ orphanCapped ? (
								<span className="hlx-db-big__unit">+</span>
							) : null }
							<span className="hlx-db-big__unit">
								{ __( 'rows', 'helix' ) }
							</span>
						</div>
						<ul className="hlx-audit-list">
							{ orphanResults.map( ( o ) => (
								<li key={ o.check }>
									{ o.result ? (
										<CheckStatusIcon
											status={ o.result.status }
											size={ 14 }
										/>
									) : (
										<Icon name="minus-circle" size={ 14 } />
									) }
									<span className="hlx-audit-list__main">
										{ o.label }
									</span>
									<span className="hlx-audit-list__value">
										{ o.result
											? o.data.display ||
												formatNumber(
													num( o.data.count )
												)
											: '—' }
									</span>
								</li>
							) ) }
						</ul>
					</>
				) : (
					<NoData />
				) }
			</Card>

			<Card className="hlx-db-card">
				<CardHeader
					title={ __( 'Overhead', 'helix' ) }
					icon="layers"
					actions={
						ovR ? (
							<CheckStatusIcon status={ ovR.status } withLabel />
						) : null
					}
				/>
				{ ovR ? (
					<>
						<div className="hlx-db-big">
							<span>
								{ ov.total_free_h ||
									formatBytes( num( ov.total_free ) ) }
							</span>
							<span className="hlx-db-big__unit">
								{ __( 'data_free', 'helix' ) }
							</span>
						</div>
						{ flagged.length ? (
							<ul className="hlx-audit-list">
								{ flagged.slice( 0, 6 ).map( ( t ) => (
									<li key={ t.table || t.name }>
										<Icon
											name="table"
											size={ 14 }
											className="hlx-tone--warning"
										/>
										<span className="hlx-audit-list__main hlx-audit-mono">
											{ t.table || t.name }
										</span>
										<span className="hlx-audit-list__value">
											{ t.free_h ||
												t.size_h ||
												formatBytes( num( t.free ) ) }
										</span>
									</li>
								) ) }
							</ul>
						) : (
							<p className="hlx-db-ok">
								<Icon name="check-circle" size={ 16 } />
								<span>
									{ __(
										'No table has significant reclaimable space.',
										'helix'
									) }
								</span>
							</p>
						) }
						<p className="hlx-db-note">
							<Icon name="info" size={ 14 } />
							<span>
								{ ov.shared_tablespace
									? __(
											'InnoDB uses a shared tablespace here, so free space is not per table.',
											'helix'
										)
									: __(
											'InnoDB pre-allocates space; small values are normal.',
											'helix'
										) }
							</span>
						</p>
					</>
				) : (
					<NoData />
				) }
			</Card>
		</Reveal>
	);
}

function StructurePanel( { res } ) {
	const core = res.data( M, 'core_tables' );
	const coreR = res.get( M, 'core_tables' );
	const idx = res.data( M, 'indexes' );
	const idxR = res.get( M, 'indexes' );
	const large = res.data( M, 'large_tables' );
	const largeR = res.get( M, 'large_tables' );
	const slowR = res.get( M, 'slow_queries' );
	const slow = res.data( M, 'slow_queries' );
	const missing = asArray( core.missing );
	const noPk = [
		...asArray( idx.core_without_primary ),
		...asArray( idx.other_without_primary ),
	];
	const missingIdx = asArray( idx.missing_core_indexes );
	const flagged = asArray( large.flagged );
	const fmt = ( x ) =>
		typeof x === 'object' && x
			? x.table || x.name || JSON.stringify( x )
			: String( x );
	return (
		<Card>
			<CardHeader
				title={ __( 'Structure & integrity', 'helix' ) }
				subtitle={ __(
					'Expected WordPress tables, primary keys and core indexes.',
					'helix'
				) }
				icon="shield-check"
			/>
			<ul className="hlx-db-structure">
				<li>
					{ coreR ? (
						<CheckStatusIcon status={ coreR.status } size={ 18 } />
					) : (
						<Icon name="minus-circle" size={ 18 } />
					) }
					<div>
						<strong>
							{ __( 'Missing WordPress tables', 'helix' ) }
						</strong>
						{ missing.length ? (
							<ul className="hlx-db-pills">
								{ missing.map( ( m ) => (
									<li
										key={ fmt( m ) }
										className="hlx-audit-mono"
									>
										{ fmt( m ) }
									</li>
								) ) }
							</ul>
						) : (
							<span className="hlx-muted">
								{ coreR
									? sprintf(
											/* translators: %s: number of expected tables */
											__(
												'All %s expected tables exist.',
												'helix'
											),
											formatNumber( num( core.expected ) )
										)
									: __( 'Not checked.', 'helix' ) }
							</span>
						) }
					</div>
				</li>
				<li>
					{ idxR ? (
						<CheckStatusIcon status={ idxR.status } size={ 18 } />
					) : (
						<Icon name="minus-circle" size={ 18 } />
					) }
					<div>
						<strong>
							{ __(
								'Primary keys & core indexes',
								'helix'
							) }
						</strong>
						{ noPk.length || missingIdx.length ? (
							<ul className="hlx-db-pills">
								{ noPk.map( ( m ) => (
									<li
										key={ 'pk' + fmt( m ) }
										className="hlx-audit-mono"
									>
										{ sprintf(
											/* translators: %s: table name */
											__(
												'%s · no primary key',
												'helix'
											),
											fmt( m )
										) }
									</li>
								) ) }
								{ missingIdx.map( ( m ) => (
									<li
										key={ 'ix' + fmt( m ) }
										className="hlx-audit-mono"
									>
										{ fmt( m ) }
									</li>
								) ) }
							</ul>
						) : (
							<span className="hlx-muted">
								{ idxR
									? sprintf(
											/* translators: %s: number of tables */
											__(
												'%s tables checked, nothing missing.',
												'helix'
											),
											formatNumber(
												num( idx.tables_checked )
											)
										)
									: __( 'Not checked.', 'helix' ) }
							</span>
						) }
					</div>
				</li>
				<li>
					{ largeR ? (
						<CheckStatusIcon status={ largeR.status } size={ 18 } />
					) : (
						<Icon name="minus-circle" size={ 18 } />
					) }
					<div>
						<strong>
							{ __( 'Unusually large tables', 'helix' ) }
						</strong>
						<span className="hlx-muted">
							{ largeR
								? flagged.length
									? flagged.map( fmt ).join( ', ' )
									: sprintf(
											/* translators: 1: options size, 2: postmeta size, 3: meta rows per post */
											__(
												'options %1$s · postmeta %2$s · %3$s meta rows per post',
												'helix'
											),
											formatBytes(
												num( large.options_size )
											),
											formatBytes(
												num( large.postmeta_size )
											),
											formatNumber(
												num( large.postmeta_per_post ),
												{ maximumFractionDigits: 1 }
											)
										)
								: __( 'Not checked.', 'helix' ) }
						</span>
					</div>
				</li>
				<li>
					{ slowR ? (
						<CheckStatusIcon status={ slowR.status } size={ 18 } />
					) : (
						<Icon name="minus-circle" size={ 18 } />
					) }
					<div>
						<strong>{ __( 'Slow queries', 'helix' ) }</strong>
						<span className="hlx-muted">
							{ slowR
								? slowR.message
								: __( 'Not checked.', 'helix' ) }
						</span>
						{ slowR ? (
							<span className="hlx-db-pillrow">
								<StatePill
									on={ !! slow.savequeries }
									onLabel="SAVEQUERIES"
									offLabel={ __(
										'SAVEQUERIES off',
										'helix'
									) }
									warnOff={ false }
								/>
								<StatePill
									on={ !! slow.query_monitor }
									onLabel="Query Monitor"
									offLabel={ __(
										'No query monitor',
										'helix'
									) }
									warnOff={ false }
								/>
							</span>
						) : null }
					</div>
				</li>
			</ul>
		</Card>
	);
}

export default function Database() {
	const [ refresh, setRefresh ] = useState( 0 );
	const res = useLatestResults( [ M ], refresh );
	const scan = useAuditScan( {
		modules: [ M ],
		type: 'database',
		label: __( 'Database', 'helix' ),
		onDone: () => setRefresh( ( k ) => k + 1 ),
	} );
	const snap = res.snapshotFor[ M ];
	const conn = res.get( M, 'connection' );
	const cd = res.data( M, 'connection' );

	return (
		<div className="hlx-page hlx-database-page hlx-stack hlx-stack--lg">
			<PageHeader
				icon="database"
				eyebrow={ __( 'Database', 'helix' ) }
				title={ __( 'Database', 'helix' ) }
				description={ __(
					'Size, tables, autoloaded options, transients, orphaned rows and structure of the WordPress database.',
					'helix'
				) }
				actions={ scan.button( 'hero' ) }
			/>

			<AuditNotice
				tone="info"
				icon="lock"
				title={ __( 'Read-only', 'helix' ) }
			>
				{ __(
					'Helix only reads the database. It never deletes, repairs, optimises or changes tables, options or transients. Take a backup before any cleanup you do yourself.',
					'helix'
				) }
			</AuditNotice>

			{ scan.panel }

			{ res.error ? (
				<ErrorState error={ res.error } onRetry={ res.refetch } />
			) : null }

			{ res.loading ? (
				<div className="hlx-grid hlx-grid--4">
					{ [ 0, 1, 2, 3 ].map( ( i ) => (
						<Card key={ i }>
							<Skeleton lines={ 3 } height={ 16 } />
						</Card>
					) ) }
				</div>
			) : null }

			{ ! res.loading && ! res.scanned ? (
				<NotScanned
					missingRoute={ res.missingRoute }
					title={ __( 'No database scan yet', 'helix' ) }
					description={ __(
						'Run a database scan to measure tables, autoloaded options, transients and orphaned rows. It only reads information_schema and a few counts.',
						'helix'
					) }
					action={ scan.button( 'primary' ) }
				/>
			) : null }

			{ res.scanned ? (
				<>
					<div className="hlx-audit-meta">
						{ conn ? (
							<span>
								<CheckStatusIcon
									status={ conn.status }
									size={ 14 }
								/>
								{ cd.connected
									? sprintf(
											/* translators: 1: latency, 2: extension */
											__(
												'Connected · %1$s ms round trip · %2$s',
												'helix'
											),
											formatNumber(
												num( cd.latency_ms ),
												{ maximumFractionDigits: 2 }
											),
											cd.extension || 'mysqli'
										)
									: conn.message }
							</span>
						) : null }
						{ snap ? (
							<span>
								<Icon name="history" size={ 14 } />
								{ __( 'Measured', 'helix' ) }{ ' ' }
								<RelativeTime
									date={
										snap.completed_at || snap.created_at
									}
								/>
							</span>
						) : null }
						{ snap && snap.number ? (
							<span>
								<Icon name="file" size={ 14 } />
								{ snap.number }
							</span>
						) : null }
					</div>

					<SummaryCards res={ res } />

					<div className="hlx-grid hlx-grid--3 hlx-db-row">
						<div className="hlx-span-2">
							<TablesPanel res={ res } />
						</div>
						<AutoloadPanel res={ res } />
					</div>

					<HousekeepingCards res={ res } />

					<StructurePanel res={ res } />

					<Section
						title={ __( 'All database checks', 'helix' ) }
						icon="list"
					>
						<Card>
							<details className="hlx-audit-all">
								<summary>
									<Icon name="chevron-down" size={ 16 } />
									<span>
										{ sprintf(
											/* translators: %s: number of checks */
											__(
												'Show the %s check results with limitations',
												'helix'
											),
											formatNumber(
												res.results( M ).length
											)
										) }
									</span>
								</summary>
								<CheckList results={ res.results( M ) } />
							</details>
						</Card>
					</Section>
				</>
			) : null }

			<Section
				title={ __( 'Database issues', 'helix' ) }
				icon="bug"
				actions={
					<Button
						size="sm"
						variant="secondary"
						to="issues"
						params={ { cat: 'database' } }
						iconRight="arrow-right"
					>
						{ __( 'Open in Issues', 'helix' ) }
					</Button>
				}
			>
				<Card padding="none">
					<IssueTable
						query={ { category: 'database' } }
						initialSort={ { key: 'severity', order: 'desc' } }
						hideColumns={ [ 'category' ] }
						caption={ __( 'Database issues', 'helix' ) }
						refreshKey={ refresh }
						emptyMessage={ __(
							'No database issues recorded.',
							'helix'
						) }
					/>
				</Card>
			</Section>
		</div>
	);
}
