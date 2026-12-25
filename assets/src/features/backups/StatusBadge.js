/**
 * Backup status badge (icon + text, never colour alone).
 */
import { Badge } from '../../components';
import { statusOf } from './labels';

export default function StatusBadge( { status } ) {
	const s = statusOf( status );
	return (
		<Badge tone={ s.tone } icon={ s.icon } size="sm">
			{ s.label }
		</Badge>
	);
}
