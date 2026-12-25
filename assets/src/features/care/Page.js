/**
 * Support desk and privacy: one page, three tabs (tickets, privacy, settings).
 */
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { PageHeader, Tabs, EarlyAccessTag } from '../../components';
import { useShell } from '../../app/shell';
import { setParams, useRoute } from '../../app/router';
import TicketsTab from './Tickets';
import PrivacyTab from './Privacy';
import { SettingsForm } from './Settings';

export default function CarePage() {
	const shell = useShell();
	const route = useRoute();
	const params = ( route && route.params ) || {};
	const tab = [ 'tickets', 'privacy', 'settings' ].indexOf( params.tab ) > -1 ? params.tab : 'tickets';

	useEffect( () => {
		shell.setPageTitle( __( 'Support desk', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	return (
		<div className="hlx-f-care">
			<PageHeader
				title={ __( 'Support desk and privacy', 'helix' ) }
				description={ __( 'Raise and follow support requests with response targets, and keep cookies and consent in order.', 'helix' ) }
				icon="lifebuoy"
				badge={ <EarlyAccessTag /> }
			/>
			<Tabs
				label={ __( 'Support desk sections', 'helix' ) }
				selected={ tab }
				onSelect={ ( id ) => setParams( { tab: id === 'tickets' ? undefined : id, ticket: undefined } ) }
				tabs={ [
					{ id: 'tickets', label: __( 'Tickets', 'helix' ), icon: 'inbox', content: <TicketsTab params={ params } /> },
					{ id: 'privacy', label: __( 'Privacy', 'helix' ), icon: 'shield', content: <PrivacyTab /> },
					{ id: 'settings', label: __( 'Settings', 'helix' ), icon: 'settings', content: <SettingsForm /> },
				] }
			/>
		</div>
	);
}

export { PriorityBadge } from './PriorityBadge';
