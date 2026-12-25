/**
 * Per-site drawer: the child's last summary, connection details and actions.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Drawer,
	Button,
	GradeChip,
	StackedBar,
	KeyValue,
	Section,
	Callout,
	RelativeTime,
	CopyButton,
	Skeleton,
	ErrorState,
	Tag,
	Icon,
} from '../../components';
import { useApi, request, formatNumber } from '../../app';
import hubApi, { knowledgeFor } from './api';
import { StatusTag, shortUrl } from './parts';

const SEVERITIES = [
	{ key: 'critical', label: __( 'Critical', 'helix' ) },
	{ key: 'high', label: __( 'High', 'helix' ) },
	{ key: 'medium', label: __( 'Medium', 'helix' ) },
	{ key: 'low', label: __( 'Low', 'helix' ) },
	{ key: 'info', label: __( 'Info', 'helix' ) },
];

function HowToFix( { code } ) {
	const kb = knowledgeFor( code );
	const { data } = useApi(
		() =>
			kb
				? request( '/knowledge', { query: { code: kb } } )
				: Promise.resolve( null ),
		[ kb ]
	);
	if ( ! kb || ! data || ! data.title ) {
		return null;
	}
	return (
		<div className="hlx-f-hub__kb">
			<p className="hlx-f-hub__kb-title">{ data.title }</p>
			{ data.summary ? (
				<p className="hlx-muted">{ data.summary }</p>
			) : null }
			{ data.steps && data.steps.length ? (
				<ol className="hlx-f-hub__kb-steps">
					{ data.steps.map( ( s, i ) => (
						<li key={ i }>{ s }</li>
					) ) }
				</ol>
			) : null }
		</div>
	);
}

function DrawerSkeleton() {
	return (
		<div className="hlx-f-hub__drawer-sk" aria-hidden="true">
			<div className="hlx-f-hub__drawer-sk-head">
				<Skeleton width={ 48 } height={ 48 } radius={ 8 } />
				<div>
					<Skeleton width={ 160 } height={ 14 } />
					<Skeleton width={ 220 } height={ 12 } />
				</div>
			</div>
			<Skeleton height={ 8 } />
			<Skeleton lines={ 4 } />
			<Skeleton lines={ 3 } />
		</div>
	);
}

function Body( { site } ) {
	const s = site.summary || {};
	const rating = s.rating || {};
	const issues = s.issues || {};
	const updates = s.updates || {};
	const vulns = s.vulns || { total: 0, items: [] };
	const scan = s.scan || {};
	const monitoring = s.monitoring || {};
	const info = s.site || {};
	const pillars = Array.isArray( rating.pillars ) ? rating.pillars : [];
	const categories = Array.isArray( s.categories ) ? s.categories : [];
	const hasSummary = !! s.version;

	return (
		<div className="hlx-f-hub__drawer">
			<div className="hlx-f-hub__drawer-head">
				<GradeChip
					grade={ site.grade || null }
					score={ site.score }
					size="lg"
				/>
				<div className="hlx-f-hub__drawer-score">
					<span className="hlx-f-hub__drawer-score-n">
						{ site.score === null ? '–' : site.score }
						<span className="hlx-muted"> / 100</span>
					</span>
					<span className="hlx-muted">
						{ ! hasSummary
							? __( 'No data from the site yet.', 'helix' )
							: site.score === null
								? __(
										'Not scored yet: the site has no completed scan.',
										'helix'
									)
								: rating.source === 'rating'
									? __(
											'Helix Score across seven pillars',
											'helix'
										)
									: __(
											'Helix Score from open issues',
											'helix'
										) }
					</span>
				</div>
				<StatusTag site={ site } />
			</div>

			{ site.status !== 'ok' && site.last_error ? (
				<Callout
					tone={ site.status === 'revoked' ? 'danger' : 'warning' }
					title={
						site.status === 'revoked'
							? __(
									'The site no longer accepts this hub',
									'helix'
								)
							: __( 'Last refresh failed', 'helix' )
					}
				>
					<p>{ site.last_error }</p>
					<HowToFix code={ site.error_code } />
					{ hasSummary ? (
						<p className="hlx-muted">
							{ __(
								'The data below is from the last successful refresh.',
								'helix'
							) }
						</p>
					) : null }
				</Callout>
			) : null }

			{ ! hasSummary ? (
				<Callout
					tone="neutral"
					title={ __( 'No summary yet', 'helix' ) }
				>
					{ __( 'Refresh the site to load its summary.', 'helix' ) }
				</Callout>
			) : (
				<>
					<Section title={ __( 'Open issues', 'helix' ) } level={ 3 }>
						{ issues.open ? (
							<StackedBar
								label={ sprintf(
									/* translators: %d: number of open issues */
									_n(
										'%d open issue by severity',
										'%d open issues by severity',
										issues.open,
										'helix'
									),
									issues.open
								) }
								segments={ SEVERITIES.map( ( sev ) => ( {
									key: sev.key,
									label: sev.label,
									value: issues[ sev.key ] || 0,
									tone: sev.key,
								} ) ) }
							/>
						) : (
							<p className="hlx-muted">
								{ __(
									'No open issues reported by the site.',
									'helix'
								) }
							</p>
						) }
					</Section>

					{ pillars.length ? (
						<Section title={ __( 'Pillars', 'helix' ) } level={ 3 }>
							<ul className="hlx-f-hub__pillars">
								{ pillars.map( ( p ) => (
									<li key={ p.id || p.label }>
										<span>{ p.label || p.id }</span>
										<GradeChip
											grade={ p.grade || null }
											score={ p.score }
											size="sm"
										/>
									</li>
								) ) }
							</ul>
						</Section>
					) : null }

					<Section title={ __( 'Updates', 'helix' ) } level={ 3 }>
						<KeyValue
							columns={ 3 }
							items={ [
								{
									key: 'core',
									label: __( 'WordPress', 'helix' ),
									value: updates.core
										? sprintf(
												/* translators: %s: version */ __(
													'Update to %s',
													'helix'
												),
												updates.core_to || ''
											)
										: __( 'Up to date', 'helix' ),
								},
								{
									key: 'plugins',
									label: __( 'Plugins', 'helix' ),
									value: formatNumber( updates.plugins || 0 ),
								},
								{
									key: 'themes',
									label: __( 'Themes', 'helix' ),
									value: formatNumber( updates.themes || 0 ),
								},
							] }
						/>
						{ updates.checked_at ? (
							<p className="hlx-f-hub__note">
								{ __(
									'WordPress last checked for updates',
									'helix'
								) }{ ' ' }
								<RelativeTime date={ updates.checked_at } />
							</p>
						) : null }
						{ info.wpcom ? (
							<p className="hlx-f-hub__note">
								{ __(
									'Hosted on WordPress.com: core updates are managed by the host.',
									'helix'
								) }
							</p>
						) : null }
					</Section>

					<Section
						title={ __( 'Known vulnerabilities', 'helix' ) }
						level={ 3 }
					>
						{ vulns.total ? (
							<ul className="hlx-f-hub__vulns">
								{ ( vulns.items || [] ).map( ( v, i ) => (
									<li key={ i }>
										<Icon
											name="alert-octagon"
											size={ 16 }
										/>
										<span className="hlx-f-hub__vuln-c">
											{ v.component }
										</span>
										<span className="hlx-f-hub__vuln-t">
											{ v.title }
										</span>
										{ v.severity ? (
											<Tag tone={ v.severity }>
												{ v.severity }
											</Tag>
										) : null }
									</li>
								) ) }
							</ul>
						) : (
							<p className="hlx-muted">
								{ __(
									'None reported. This depends on the vulnerability data available on the site.',
									'helix'
								) }
							</p>
						) }
					</Section>

					{ categories.length ? (
						<Section title={ __( 'Areas', 'helix' ) } level={ 3 }>
							<ul className="hlx-f-hub__cats">
								{ categories.map( ( c ) => (
									<li
										key={ c.slug }
										className={ 'is-' + c.status }
									>
										<span
											className="hlx-f-hub__cat-dot"
											aria-hidden="true"
										/>
										<span className="hlx-f-hub__cat-l">
											{ c.label }
										</span>
										<span className="hlx-f-hub__cat-n">
											{ c.open
												? sprintf(
														/* translators: %d: open issues */ _n(
															'%d open',
															'%d open',
															c.open,
															'helix'
														),
														c.open
													)
												: __( 'clear', 'helix' ) }
										</span>
									</li>
								) ) }
							</ul>
						</Section>
					) : null }
				</>
			) }

			<Section title={ __( 'Site', 'helix' ) } level={ 3 }>
				<KeyValue
					columns={ 2 }
					items={ [
						{
							key: 'url',
							label: __( 'Address', 'helix' ),
							value: shortUrl( site.url ),
						},
						{
							key: 'versions',
							label: __( 'WordPress / PHP', 'helix' ),
							value: `${ site.wp_version || '–' } / ${ site.php_version || '–' }`,
						},
						{
							key: 'helix',
							label: __( 'Helix version', 'helix' ),
							value: info.helix || '–',
						},
						{
							key: 'env',
							label: __( 'Environment', 'helix' ),
							value: info.environment || '–',
						},
						{
							key: 'scan',
							label: __( 'Last scan', 'helix' ),
							render: scan.running ? (
								sprintf(
									/* translators: %d: percent */ __(
										'Running (%d%%)',
										'helix'
									),
									scan.percent || 0
								)
							) : (
								<RelativeTime
									date={ scan.last || site.last_scan }
									fallback={ __( 'never', 'helix' ) }
								/>
							),
						},
						{
							key: 'monitoring',
							label: __( 'Scheduled scans', 'helix' ),
							value: monitoring.enabled
								? [
										monitoring.daily
											? __( 'daily', 'helix' )
											: null,
										monitoring.weekly
											? __( 'weekly', 'helix' )
											: null,
									]
										.filter( Boolean )
										.join( ', ' ) || __( 'on', 'helix' )
								: __( 'off', 'helix' ),
						},
					] }
				/>
			</Section>

			<Section title={ __( 'Connection', 'helix' ) } level={ 3 }>
				<KeyValue
					columns={ 2 }
					items={ [
						{
							key: 'key',
							label: __( 'Key id', 'helix' ),
							render: (
								<span className="hlx-f-hub__key">
									<code>{ site.key_id }</code>
									<CopyButton
										text={ site.key_id }
										label={ __( 'Copy key id', 'helix' ) }
									/>
								</span>
							),
						},
						{
							key: 'added',
							label: __( 'Connected', 'helix' ),
							render: <RelativeTime date={ site.created } />,
						},
						{
							key: 'checked',
							label: __( 'Last refresh', 'helix' ),
							render: (
								<RelativeTime
									date={ site.last_checked }
									fallback={ __( 'never', 'helix' ) }
								/>
							),
						},
						{
							key: 'access',
							label: __( 'Access', 'helix' ),
							value: __( 'Read summary, start scan', 'helix' ),
						},
					] }
				/>
			</Section>
		</div>
	);
}

export default function SiteDrawer( {
	siteId,
	onClose,
	busy,
	onRefresh,
	onScan,
	onRemove,
	listRow,
} ) {
	const open = siteId > 0;
	const { data, error, loading, refetch, setData } = useApi(
		() => ( open ? hubApi.site( siteId ) : Promise.resolve( null ) ),
		[
			siteId,
			listRow ? listRow.last_checked : null,
			listRow ? listRow.status : null,
		]
	);
	const site = data && data.id === siteId ? data : null;

	const footer = site ? (
		<div className="hlx-f-hub__drawer-foot">
			<Button
				icon="refresh"
				loading={ busy === 'refresh' }
				disabled={ !! busy || site.status === 'revoked' }
				onClick={ async () => {
					const fresh = await onRefresh( site.id );
					if ( fresh ) {
						setData( fresh );
					}
				} }
			>
				{ __( 'Refresh', 'helix' ) }
			</Button>
			<Button
				icon="scan"
				loading={ busy === 'scan' }
				disabled={ !! busy || site.status !== 'ok' }
				onClick={ () => onScan( site ) }
			>
				{ __( 'Run full scan', 'helix' ) }
			</Button>
			{ site.admin_url ? (
				<Button
					variant="ghost"
					iconRight="external"
					href={ site.admin_url }
					target="_blank"
					rel="noopener noreferrer"
				>
					{ __( 'Open site Helix', 'helix' ) }
				</Button>
			) : null }
			<span className="hlx-f-hub__spacer" />
			<Button
				variant="danger"
				icon="trash"
				onClick={ () => onRemove( site ) }
			>
				{ __( 'Remove', 'helix' ) }
			</Button>
		</div>
	) : null;

	let body;
	if ( error && ! site ) {
		body = <ErrorState error={ error } onRetry={ refetch } compact />;
	} else if ( ! site || loading ) {
		body = site ? <Body site={ site } /> : <DrawerSkeleton />;
	} else {
		body = <Body site={ site } />;
	}

	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			title={
				site
					? site.name
					: listRow
						? listRow.name
						: __( 'Site', 'helix' )
			}
			subtitle={
				site
					? shortUrl( site.url )
					: listRow
						? shortUrl( listRow.url )
						: ''
			}
			footer={ footer }
			width={ 600 }
			className="hlx-f-hub"
		>
			{ body }
		</Drawer>
	);
}
