/**
 * Example dashboard card (span 1).
 */
import { __ } from '@wordpress/i18n';
import { Card, CardHeader, StatCard } from '../../components';

export default function ExampleCard() {
	return (
		<Card className="hlx-f-example">
			<CardHeader title={ __( 'Example', 'helix' ) } />
			<StatCard label={ __( 'Items', 'helix' ) } value={ 0 } />
		</Card>
	);
}
