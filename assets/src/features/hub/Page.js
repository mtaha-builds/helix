/**
 * Hub page: "Sites" (this install as a hub) and "This site" (pairing, as a child).
 */
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { PageHeader, Tabs, EarlyAccessTag } from '../../components';
import { useRoute, setParams } from '../../app';
import { useShell } from '../../app/shell';
import SitesTab from './SitesTab';
import ThisSiteTab from './ThisSiteTab';

export default function HubPage() {
	const shell = useShell();
	const route = useRoute();
	const params = route.params || {};
	const tab = params.tab === 'this-site' ? 'this-site' : 'sites';

	useEffect( () => {
		shell.setPageTitle( __( 'Hub', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	return (
		<div className="hlx-f-hub hlx-f-hub__page">
			<PageHeader
				title={ __( 'Hub', 'helix' ) }
				description={ __(
					'Look after several sites running Helix from here. Each connected site shares a read-only summary over signed requests.',
					'helix'
				) }
				icon="grid"
				badge={ <EarlyAccessTag /> }
			/>
			<Tabs
				label={ __( 'Hub sections', 'helix' ) }
				selected={ tab }
				onSelect={ ( id ) =>
					setParams( {
						tab: id === 'sites' ? undefined : id,
						site: undefined,
						add: undefined,
					} )
				}
				tabs={ [
					{
						id: 'sites',
						label: __( 'Sites', 'helix' ),
						icon: 'grid',
					},
					{
						id: 'this-site',
						label: __( 'This site', 'helix' ),
						icon: 'key',
					},
				] }
			>
				{ ( current ) =>
					current === 'this-site' ? <ThisSiteTab /> : <SitesTab />
				}
			</Tabs>
		</div>
	);
}
