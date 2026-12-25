/**
 * Drawer contents: one failing rule (advice) and one audited page (violations + elements).
 */
import { useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import {
	Button,
	Tag,
	Callout,
	CodeBlock,
	CopyButton,
	ErrorState,
	Skeleton,
	Sparkline,
	Icon,
	RelativeTime,
} from '../../components';
import { useApi } from '../../app';
import auditsApi from './api';
import { ERROR_LABELS } from './runner';
import { ImpactTag, IMPACT_LABELS, IMPACT_TONES } from './shared';

const AXE_DOCS = 'https://dequeuniversity.com/rules/axe/4.10/';
const WCAG_QUICKREF = 'https://www.w3.org/WAI/WCAG22/quickref/';

function Advice( { advice, help } ) {
	if ( ! advice ) {
		return (
			<p className="hlx-f-audits__prose">
				{ help ||
					__(
						'Helix has no plain-language guide for this rule yet; the rule reference explains it.',
						'helix'
					) }
			</p>
		);
	}
	return (
		<dl className="hlx-f-audits__advice">
			<dt>{ __( 'What to do', 'helix' ) }</dt>
			<dd>{ advice.advice }</dd>
			<dt>{ __( 'Who it affects', 'helix' ) }</dt>
			<dd>{ advice.who }</dd>
		</dl>
	);
}

function References( { id, wcag } ) {
	return (
		<p className="hlx-f-audits__refs">
			{ ( wcag || [] ).map( ( sc ) => (
				<a
					key={ sc }
					href={ WCAG_QUICKREF }
					target="_blank"
					rel="noopener noreferrer"
				>
					{ sprintf(
						/* translators: %s: success criterion */ __(
							'WCAG %s',
							'helix'
						),
						sc
					) }
					<Icon name="external" size={ 12 } />
				</a>
			) ) }
			<a
				href={ AXE_DOCS + encodeURIComponent( id ) }
				target="_blank"
				rel="noopener noreferrer"
			>
				{ __( 'Rule reference (Deque)', 'helix' ) }
				<Icon name="external" size={ 12 } />
				<span className="screen-reader-text">
					{ __( '(opens in a new tab)', 'helix' ) }
				</span>
			</a>
		</p>
	);
}

export function RuleDetail( { rule, onShowPages } ) {
	return (
		<div className="hlx-f-audits hlx-f-audits__drawer">
			<div className="hlx-f-audits__drawer-meta">
				<ImpactTag impact={ rule.impact } />
				<span className="hlx-f-audits__muted">
					{ sprintf(
						/* translators: 1: pages, 2: elements */
						__( '%1$d pages · %2$d elements', 'helix' ),
						rule.pages,
						rule.nodes
					) }
				</span>
			</div>
			<Advice advice={ rule.advice } help={ rule.help } />
			{ rule.help ? (
				<p className="hlx-f-audits__muted">
					{ __( 'axe-core:', 'helix' ) } { rule.help }
				</p>
			) : null }
			<References id={ rule.id } wcag={ rule.wcag } />
			<div>
				<Button variant="primary" icon="list" onClick={ onShowPages }>
					{ __( 'Show affected pages', 'helix' ) }
				</Button>
			</div>
		</div>
	);
}

function Violation( { v, defaultOpen } ) {
	const [ open, setOpen ] = useState( !! defaultOpen );
	const title = ( v.advice && v.advice.title ) || v.help || v.id;
	const id = 'hlx-a11y-v-' + v.id;
	return (
		<li className={ 'hlx-f-audits__viol' + ( open ? ' is-open' : '' ) }>
			<button
				type="button"
				className="hlx-f-audits__viol-head"
				aria-expanded={ open }
				aria-controls={ id }
				onClick={ () => setOpen( ! open ) }
			>
				<Icon
					name={ open ? 'chevron-down' : 'chevron-right' }
					size={ 16 }
				/>
				<span className="hlx-f-audits__viol-title">{ title }</span>
				<ImpactTag impact={ v.impact } />
				<span className="hlx-f-audits__count">
					{ sprintf(
						/* translators: %d: elements */
						_n( '%d element', '%d elements', v.count, 'helix' ),
						v.count
					) }
				</span>
			</button>
			{ open ? (
				<div className="hlx-f-audits__viol-body" id={ id }>
					<Advice advice={ v.advice } help={ v.help } />
					<References id={ v.id } wcag={ v.wcag } />
					<ol className="hlx-f-audits__nodes">
						{ ( v.nodes || [] ).map( ( n, i ) => (
							<li key={ i } className="hlx-f-audits__node">
								<div className="hlx-f-audits__node-target">
									<code>{ n.target }</code>
									<CopyButton
										text={ n.target }
										label={ __( 'Copy selector', 'helix' ) }
									/>
								</div>
								{ n.html ? (
									<CodeBlock
										code={ n.html }
										language="html"
										maxHeight={ 120 }
										label={ __( 'Element HTML', 'helix' ) }
									/>
								) : null }
								{ n.summary ? (
									<pre className="hlx-f-audits__summary">
										{ n.summary }
									</pre>
								) : null }
							</li>
						) ) }
					</ol>
					{ v.count > ( v.nodes || [] ).length ? (
						<p className="hlx-f-audits__muted">
							{ sprintf(
								/* translators: 1: shown, 2: total */
								__(
									'Showing the first %1$d of %2$d elements.',
									'helix'
								),
								( v.nodes || [] ).length,
								v.count
							) }
						</p>
					) : null }
				</div>
			) : null }
		</li>
	);
}

export function A11yPageDetail( { id } ) {
	const { data, error, loading, refetch } = useApi(
		() => auditsApi.a11yPage( id ),
		[ id ]
	);
	if ( error ) {
		return <ErrorState compact error={ error } onRetry={ refetch } />;
	}
	if ( loading || ! data ) {
		return (
			<div className="hlx-f-audits__drawer">
				<Skeleton lines={ 2 } />
				<Skeleton height={ 44 } />
				<Skeleton height={ 44 } />
				<Skeleton height={ 44 } />
			</div>
		);
	}
	const list = data.violations_list || [];
	const history = ( data.history || [] ).map(
		( h ) => h.critical + h.serious
	);
	return (
		<div className="hlx-f-audits hlx-f-audits__drawer">
			<div className="hlx-f-audits__drawer-meta">
				<a
					href={ data.url }
					target="_blank"
					rel="noopener noreferrer"
					className="hlx-f-audits__ext"
				>
					{ __( 'Open page', 'helix' ) }
					<Icon name="external" size={ 12 } />
					<span className="screen-reader-text">
						{ __( '(opens in a new tab)', 'helix' ) }
					</span>
				</a>
				<span className="hlx-f-audits__muted">
					{ __( 'Checked', 'helix' ) }{ ' ' }
					<RelativeTime date={ data.scanned_at } />
				</span>
				{ history.length > 1 ? (
					<span className="hlx-f-audits__spark">
						<Sparkline
							data={ history }
							width={ 96 }
							height={ 24 }
							label={ sprintf(
								/* translators: %s: values */
								__(
									'Critical + serious over the last audits: %s',
									'helix'
								),
								history.join( ', ' )
							) }
						/>
					</span>
				) : null }
			</div>
			{ data.status !== 'ok' ? (
				<Callout
					tone="warning"
					title={ __( 'This page could not be checked', 'helix' ) }
				>
					{ ERROR_LABELS[ data.error ] || data.error }
				</Callout>
			) : null }
			{ data.status === 'ok' && ! list.length ? (
				<Callout
					tone="success"
					title={ __( 'No violations found', 'helix' ) }
				>
					{ __(
						'axe-core found no failing rules here. Manual checks (keyboard, zoom, screen reader) still matter.',
						'helix'
					) }
				</Callout>
			) : null }
			{ list.length ? (
				<>
					<div className="hlx-f-audits__drawer-meta">
						{ [ 'critical', 'serious', 'moderate', 'minor' ].map(
							( i ) =>
								data[ i ] ? (
									<Tag key={ i } tone={ IMPACT_TONES[ i ] }>
										{ data[ i ] }{ ' ' }
										{ IMPACT_LABELS[ i ].toLowerCase() }
									</Tag>
								) : null
						) }
						<span className="hlx-f-audits__muted">
							{ sprintf(
								/* translators: %d: needs review */
								_n(
									'%d rule needs manual review',
									'%d rules need manual review',
									data.incomplete,
									'helix'
								),
								data.incomplete
							) }
						</span>
					</div>
					<ul className="hlx-f-audits__viols">
						{ list.map( ( v, i ) => (
							<Violation
								key={ v.id }
								v={ v }
								defaultOpen={ i === 0 }
							/>
						) ) }
					</ul>
				</>
			) : null }
		</div>
	);
}
