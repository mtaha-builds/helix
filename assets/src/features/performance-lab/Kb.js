/**
 * Knowledge entry rendered inside a drawer (GET helix/v1/knowledge?code=).
 */
import { __ } from '@wordpress/i18n';
import { Skeleton, ErrorState, CodeBlock, Badge } from '../../components';
import { useApi, request } from '../../app';

const EFFORT = {
	minutes: __( 'Minutes', 'helix' ),
	hour: __( 'About an hour', 'helix' ),
	day: __( 'About a day', 'helix' ),
};

export default function Kb( { code } ) {
	const kb = useApi( () => request( '/knowledge', { query: { code } } ), [ code ] );
	if ( kb.loading && ! kb.data ) {
		return <Skeleton lines={ 6 } />;
	}
	if ( kb.error || ! kb.data ) {
		return <ErrorState error={ kb.error } onRetry={ kb.refetch } />;
	}
	const e = kb.data.item || kb.data;
	return (
		<div className="hlx-f-performance-lab__kb">
			<p>{ e.summary }</p>
			{ e.effort ? <Badge size="sm" tone="neutral">{ EFFORT[ e.effort ] || e.effort }</Badge> : null }
			{ e.why ? (
				<>
					<h3>{ __( 'Why it matters', 'helix' ) }</h3>
					<p>{ e.why }</p>
				</>
			) : null }
			{ e.steps && e.steps.length ? (
				<>
					<h3>{ __( 'What to do', 'helix' ) }</h3>
					<ol>
						{ e.steps.map( ( s, i ) => (
							<li key={ i }>{ s }</li>
						) ) }
					</ol>
				</>
			) : null }
			{ e.snippet ? <CodeBlock code={ e.snippet } language={ e.snippet_lang } /> : null }
			{ e.docs && e.docs.length ? (
				<>
					<h3>{ __( 'Further reading', 'helix' ) }</h3>
					<ul>
						{ e.docs.map( ( d, i ) => (
							<li key={ i }>
								<a href={ d[ 1 ] } target="_blank" rel="noopener noreferrer">
									{ d[ 0 ] }
								</a>
							</li>
						) ) }
					</ul>
				</>
			) : null }
		</div>
	);
}

export function openKb( shell, code, title ) {
	shell.openDrawer( { title, content: <Kb code={ code } />, width: 520 } );
}
