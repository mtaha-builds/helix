/**
 * Dashboard cards (span 1 each): latest accessibility audit and SEO crawl.
 */
import { __ } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	Skeleton,
	RelativeTime,
	ErrorState,
} from '../../components';
import { useApi } from '../../app';
import { useShell } from '../../app/shell';
import auditsApi from './api';

function Metric( { value, label, tone } ) {
	return (
		<div
			className={ 'hlx-f-audits__metric' + ( tone ? ' is-' + tone : '' ) }
		>
			<span className="hlx-f-audits__metric-value">{ value }</span>
			<span className="hlx-f-audits__metric-label">{ label }</span>
		</div>
	);
}

function seoTone( t ) {
	if ( t.errors ) {
		return 'danger';
	}
	return t.issues ? 'warning' : 'success';
}

function AuditCard( { kind } ) {
	const shell = useShell();
	const { data, error, loading, refetch } = useApi(
		() => auditsApi.overview(),
		[]
	);
	const isA11y = kind === 'a11y';
	const path = isA11y ? '/accessibility' : '/seo';
	const title = isA11y
		? __( 'Accessibility', 'helix' )
		: __( 'SEO', 'helix' );
	const block = data ? data[ kind ] : null;
	const latest = block ? block.latest : null;
	const t = latest && latest.summary ? latest.summary.totals : null;
	let body;
	if ( error ) {
		body = <ErrorState compact error={ error } onRetry={ refetch } />;
	} else if ( loading && ! data ) {
		body = <Skeleton lines={ 3 } />;
	} else if ( ! t ) {
		body = (
			<div className="hlx-f-audits__card-empty">
				<p className="hlx-f-audits__muted">
					{ isA11y
						? __(
								'No audit yet. Check your key pages against WCAG 2.2 with axe-core.',
								'helix'
							)
						: __(
								'No crawl yet. Check titles, indexing, sitemaps and broken pages.',
								'helix'
							) }
				</p>
				<Button
					size="sm"
					variant="secondary"
					onClick={ () => shell.navigate( path ) }
				>
					{ isA11y
						? __( 'Run an audit', 'helix' )
						: __( 'Start a crawl', 'helix' ) }
				</Button>
			</div>
		);
	} else {
		body = (
			<>
				<div className="hlx-f-audits__metrics">
					{ isA11y ? (
						<>
							<Metric
								value={ t.critical + t.serious }
								label={ __( 'Critical + serious', 'helix' ) }
								tone={
									t.critical + t.serious
										? 'danger'
										: 'success'
								}
							/>
							<Metric
								value={ t.rules }
								label={ __( 'Failing rules', 'helix' ) }
							/>
							<Metric
								value={ t.pages }
								label={ __( 'Pages', 'helix' ) }
							/>
						</>
					) : (
						<>
							<Metric
								value={ t.issues }
								label={ __( 'Issues', 'helix' ) }
								tone={ seoTone( t ) }
							/>
							<Metric
								value={ t.errors }
								label={ __( 'Broken pages', 'helix' ) }
							/>
							<Metric
								value={ t.pages }
								label={ __( 'Pages', 'helix' ) }
							/>
						</>
					) }
				</div>
				<p className="hlx-f-audits__muted hlx-f-audits__card-foot">
					{ isA11y
						? __( 'Audited', 'helix' )
						: __( 'Crawled', 'helix' ) }{ ' ' }
					<RelativeTime date={ latest.finished_at } />
					{ block.active ? ' · ' + __( 'running now', 'helix' ) : '' }
				</p>
			</>
		);
	}
	return (
		<Card className="hlx-f-audits hlx-f-audits__card">
			<CardHeader
				title={ title }
				icon={ isA11y ? 'accessibility' : 'search' }
				actions={
					<Button
						size="sm"
						variant="ghost"
						iconRight="arrow-right"
						onClick={ () => shell.navigate( path ) }
					>
						{ __( 'Open', 'helix' ) }
					</Button>
				}
			/>
			{ body }
		</Card>
	);
}

export function A11yCard() {
	return <AuditCard kind="a11y" />;
}

export function SeoCard() {
	return <AuditCard kind="seo" />;
}

export default A11yCard;
