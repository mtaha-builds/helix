/**
 * "How to fix" step list for any Helix issue, built from its Knowledge entry.
 * Used in the issue drawer (issue action) and inside the accessibility pages.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Badge, Button, Callout, CodeBlock, CopyButton, ErrorState, Skeleton, Stack, Checkbox } from '../../components';
import { useApi, request } from '../../app';
import { useShell } from '../../app/shell';
import { BUILT_IN } from './labels';

const EFFORT = {
	minutes: __( 'A few minutes', 'helix' ),
	hour: __( 'About an hour', 'helix' ),
	day: __( 'About a day', 'helix' ),
};

export function HowToSteps( { guide, showFixLink = true } ) {
	const shell = useShell();
	const [ done, setDone ] = useState( {} );
	const steps = guide.steps || [];
	const fixes = ( guide.a11y_fix && guide.a11y_fix.fixes ) || [];
	return (
		<div className="hlx-f-a11y-fix__howto">
			<Stack direction="row" gap={ 2 } wrap align="center">
				<Badge tone="neutral" icon="list" size="sm">
					{ BUILT_IN }
				</Badge>
				{ guide.effort ? <Badge tone="info" size="sm">{ EFFORT[ guide.effort ] || guide.effort }</Badge> : null }
				{ guide.developer ? <Badge tone="warning" size="sm">{ __( 'Needs a developer', 'helix' ) }</Badge> : null }
			</Stack>
			{ guide.summary ? <p className="hlx-f-a11y-fix__lead">{ guide.summary }</p> : null }
			{ guide.why ? (
				<p className="hlx-f-a11y-fix__muted">
					<strong>{ __( 'Why it matters:', 'helix' ) }</strong> { guide.why }
				</p>
			) : null }
			{ steps.length ? (
				<ol className="hlx-f-a11y-fix__steps" aria-label={ __( 'Steps', 'helix' ) }>
					{ steps.map( ( s, i ) => (
						<li key={ i } className={ done[ i ] ? 'is-done' : '' }>
							<Checkbox
								label={ s }
								checked={ !! done[ i ] }
								onChange={ ( v ) => setDone( { ...done, [ i ]: v } ) }
							/>
						</li>
					) ) }
				</ol>
			) : null }
			{ guide.where ? (
				<p className="hlx-f-a11y-fix__muted">
					<strong>{ __( 'Where:', 'helix' ) }</strong> { guide.where }
				</p>
			) : null }
			{ guide.snippet ? <CodeBlock code={ guide.snippet } language={ guide.lang || 'text' } label={ __( 'Example', 'helix' ) } /> : null }
			{ showFixLink && fixes.length ? (
				<Callout
					tone="info"
					title={ __( 'A switchable fix can help meanwhile', 'helix' ) }
					action={
						<Button size="sm" onClick={ () => shell.navigate( '/a11y-fix', { tab: 'fixes', focus: fixes[ 0 ] } ) }>
							{ __( 'Open the fix', 'helix' ) }
						</Button>
					}
				>
					{ __( 'Helix has a front-end fix for this rule. Preview it before switching it on; it is off by default.', 'helix' ) }
				</Callout>
			) : null }
			<Stack direction="row" gap={ 2 } wrap>
				<CopyButton text={ guide.plain || '' } label={ __( 'Copy steps', 'helix' ) } copiedLabel={ __( 'Steps copied', 'helix' ) } showLabel />
				{ ( guide.docs || [] ).slice( 0, 2 ).map( ( d ) => (
					<Button key={ d[ 1 ] } variant="ghost" size="sm" iconRight="external" href={ d[ 1 ] } target="_blank" rel="noopener noreferrer">
						{ d[ 0 ] }
					</Button>
				) ) }
			</Stack>
		</div>
	);
}

export default function HowToDrawer( { issueId, code } ) {
	const { data, error, loading, refetch } = useApi(
		() => request( '/a11y-fix/howto', { query: issueId ? { issue: issueId } : { code } } ),
		[ issueId, code ]
	);
	if ( loading && ! data ) {
		return <Skeleton lines={ 7 } />;
	}
	if ( error && ! data ) {
		if ( error.status === 404 || ( error.data && error.data.status === 404 ) ) {
			return (
				<Callout tone="neutral" title={ __( 'No step-by-step guide yet', 'helix' ) }>
					{ __( 'This issue has no guide in the Helix knowledge base. Its description and recommendation still apply.', 'helix' ) }
				</Callout>
			);
		}
		return <ErrorState error={ error } onRetry={ refetch } compact />;
	}
	return <HowToSteps guide={ data } />;
}
