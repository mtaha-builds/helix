/**
 * Accessibility fixes page: switchable front-end fixes, the alt text editor, the markup
 * report, the built-in writing helper and the change log (with undo).
 */
import { useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { PageHeader, Tabs, Card, ErrorState, Badge, Skeleton } from '../../components';
import { useApi, request } from '../../app';
import { useShell } from '../../app/shell';
import { setParams, useRoute } from '../../app/router';
import FixesTab from './FixesTab';
import AltTab from './AltTab';
import MarkupTab from './MarkupTab';
import WriterTab from './WriterTab';
import ChangesTab from './ChangesTab';
import { BUILT_IN } from './labels';

const TABS = [ 'fixes', 'alt', 'markup', 'writer', 'changes' ];

export default function A11yFixPage() {
	const shell = useShell();
	const route = useRoute();
	const params = ( route && route.params ) || {};
	const tab = TABS.indexOf( params.tab ) !== -1 ? params.tab : 'fixes';
	const overview = useApi( () => request( '/a11y-fix/overview' ), [] );

	useEffect( () => {
		shell.setPageTitle( __( 'Accessibility fixes', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const data = overview.data;
	const images = data ? data.images : null;
	const markup = data ? data.markup : null;
	const enabledCount = data ? data.enabled.length : 0;

	const tabs = [
		{
			id: 'fixes',
			label: __( 'Fixes', 'helix' ),
			icon: 'wrench',
			count: data ? enabledCount : undefined,
			content: <FixesTab overview={ overview } params={ params } />,
		},
		{
			id: 'alt',
			label: __( 'Alt text', 'helix' ),
			icon: 'image',
			count: images ? images.open : undefined,
			content: <AltTab overview={ overview } />,
		},
		{
			id: 'markup',
			label: __( 'Markup report', 'helix' ),
			icon: 'code',
			count: markup ? markup.posts : undefined,
			content: <MarkupTab overview={ overview } />,
		},
		{
			id: 'writer',
			label: __( 'Writing helper', 'helix' ),
			icon: 'pencil',
			content: <WriterTab params={ params } />,
		},
		{
			id: 'changes',
			label: __( 'Changes', 'helix' ),
			icon: 'history',
			content: <ChangesTab onUndone={ overview.refetch } />,
		},
	];

	return (
		<div className="hlx-f-a11y-fix">
			<PageHeader
				title={ __( 'Accessibility fixes', 'helix' ) }
				icon="accessibility"
				badge={ <Badge tone="neutral" size="sm">{ __( 'Early access', 'helix' ) }</Badge> }
				description={ __( 'Real fixes, not an overlay: small front-end corrections you preview and switch on one by one, alt text you approve before it is saved, and writing suggestions built from your own words.', 'helix' ) }
			/>
			{ overview.error && ! data ? (
				<Card>
					<ErrorState error={ overview.error } onRetry={ overview.refetch } />
				</Card>
			) : null }
			{ ! data && ! overview.error ? (
				<Card>
					<Skeleton lines={ 4 } />
				</Card>
			) : null }
			{ data ? (
				<Tabs
					label={ __( 'Accessibility fixes sections', 'helix' ) }
					tabs={ tabs }
					selected={ tab }
					onSelect={ ( id ) => setParams( { tab: id === 'fixes' ? undefined : id, paged: undefined, focus: undefined } ) }
				/>
			) : null }
			<p className="hlx-f-a11y-fix__footnote">
				{ sprintf(
					/* translators: %s: "Built-in suggestions, no AI service" */
					__( '%s. Every suggestion comes from rules inside Helix and text already on your site; nothing is sent anywhere.', 'helix' ),
					BUILT_IN
				) }
			</p>
		</div>
	);
}
