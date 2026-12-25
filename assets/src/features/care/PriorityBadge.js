/**
 * Ticket priority badge (own module so Page and Tickets do not import each other).
 */
import { __ } from '@wordpress/i18n';
import { Badge } from '../../components';

export function PriorityBadge( { priority } ) {
	const map = {
		urgent: [ 'danger', 'sev-critical', __( 'Urgent', 'helix' ) ],
		high: [ 'orange', 'sev-high', __( 'High', 'helix' ) ],
		normal: [ 'info', 'sev-medium', __( 'Normal', 'helix' ) ],
		low: [ 'neutral', 'sev-low', __( 'Low', 'helix' ) ],
	};
	const m = map[ priority ] || map.normal;
	return (
		<Badge tone={ m[ 0 ] } icon={ m[ 1 ] } size="sm">
			{ m[ 2 ] }
		</Badge>
	);
}

export default PriorityBadge;
