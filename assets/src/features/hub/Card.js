/**
 * Dashboard card. Renders only when this install is a hub (at least one site).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	StackedBar,
	RelativeTime,
} from '../../components';
import { useApi, formatNumber } from '../../app';
import hubApi from './api';

const GRADES = [
	{ key: 'A', tone: 'success' },
	{ key: 'B', tone: 'brand' },
	{ key: 'C', tone: 'warning' },
	{ key: 'D', tone: 'orange' },
	{ key: 'F', tone: 'danger' },
];

export default function HubCard() {
	const { data } = useApi( () => hubApi.stats().catch( () => null ), [] );
	if ( ! data || ! data.total ) {
		return null;
	}
	const attention = data.with_critical + data.with_vulns + data.errors;
	return (
		<Card className="hlx-f-hub hlx-f-hub__dash">
			<CardHeader
				title={ __( 'Hub', 'helix' ) }
				subtitle={ sprintf(
					/* translators: %s: number of sites */
					_n(
						'%s connected site',
						'%s connected sites',
						data.total,
						'helix'
					),
					formatNumber( data.total )
				) }
				icon="grid"
				actions={
					<Button
						size="sm"
						variant="ghost"
						to="/hub"
						iconRight="arrow-right"
					>
						{ __( 'Open', 'helix' ) }
					</Button>
				}
			/>
			<StackedBar
				label={ __( 'Sites by grade', 'helix' ) }
				segments={ GRADES.map( ( g ) => ( {
					key: g.key,
					label: sprintf(
						/* translators: %s: grade letter */ __(
							'Grade %s',
							'helix'
						),
						g.key
					),
					value: data.grades[ g.key ] || 0,
					tone: g.tone,
				} ) ) }
			/>
			<dl className="hlx-f-hub__dash-kv">
				<div>
					<dt>{ __( 'Need attention', 'helix' ) }</dt>
					<dd>{ formatNumber( attention ) }</dd>
				</div>
				<div>
					<dt>{ __( 'Pending updates', 'helix' ) }</dt>
					<dd>{ formatNumber( data.updates ) }</dd>
				</div>
				<div>
					<dt>{ __( 'Last refresh', 'helix' ) }</dt>
					<dd>
						<RelativeTime
							date={ data.last_checked }
							fallback={ __( 'never', 'helix' ) }
						/>
					</dd>
				</div>
			</dl>
		</Card>
	);
}
