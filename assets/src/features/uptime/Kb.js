/**
 * Inline fix guide (GET helix/v1/knowledge?code=), shown inside panels and drawers.
 */
import { __ } from '@wordpress/i18n';
import { Skeleton, ErrorState, CodeBlock, Badge } from '../../components';
import { useApi, request } from '../../app';

const EFFORT = {
	minutes: __( 'Takes minutes', 'helix' ),
	hour: __( 'About an hour', 'helix' ),
	day: __( 'About a day', 'helix' ),
};

export default function Kb( { code } ) {
	const kb = useApi( () => request( '/knowledge', { query: { code } } ), [ code ] );
	if ( kb.loading && ! kb.data ) {
		return <Skeleton lines={ 5 } />;
	}
	if ( kb.error || ! kb.data ) {
		return <ErrorState error={ kb.error } onRetry={ kb.refetch } compact />;
	}
	const e = kb.data.item || kb.data;
	return (
		<div className="hlx-f-uptime__kb">
			<p>{ e.summary }</p>
			{ e.effort ? <Badge size="sm" tone="neutral">{ EFFORT[ e.effort ] || e.effort }</Badge> : null }
			{ e.why ? (
				<>
					<h4>{ __( 'Why it matters', 'helix' ) }</h4>
					<p>{ e.why }</p>
				</>
			) : null }
			{ e.steps && e.steps.length ? (
				<>
					<h4>{ __( 'What to do', 'helix' ) }</h4>
					<ol>
						{ e.steps.map( ( s, i ) => (
							<li key={ i }>{ s }</li>
						) ) }
					</ol>
				</>
			) : null }
			{ e.snippet ? <CodeBlock code={ e.snippet } language={ e.snippet_lang } /> : null }
			{ e.docs && e.docs.length ? (
				<ul className="hlx-f-uptime__kb-docs">
					{ e.docs.map( ( d, i ) => (
						<li key={ i }>
							<a href={ d[ 1 ] } target="_blank" rel="noopener noreferrer">
								{ d[ 0 ] }
							</a>
						</li>
					) ) }
				</ul>
			) : null }
		</div>
	);
}
