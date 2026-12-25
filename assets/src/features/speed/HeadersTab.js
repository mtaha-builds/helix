/**
 * Browser caching: server snippets to copy. Helix never writes them.
 */
import { __ } from '@wordpress/i18n';
import { Card, CardHeader, CodeBlock, Callout, ErrorState, SkeletonCard, Badge } from '../../components';
import { useApi, request } from '../../app';

export default function HeadersTab() {
	const { data, error, loading, refetch } = useApi( () => request( '/speed/snippets' ), [] );
	if ( error && ! data ) {
		return (
			<Card>
				<ErrorState error={ error } onRetry={ refetch } />
			</Card>
		);
	}
	if ( loading || ! data ) {
		return (
			<div className="hlx-f-speed__tab">
				<SkeletonCard lines={ 6 } />
			</div>
		);
	}
	const server = data.server;
	return (
		<div className="hlx-f-speed__tab">
			{ data.managed ? (
				<Callout tone="info" title={ __( 'WordPress.com already does this', 'helix' ) }>
					{ data.managed }
				</Callout>
			) : null }
			<Card>
				<CardHeader
					title={ __( 'Browser caching', 'helix' ) }
					subtitle={ __( 'Tells browsers to keep CSS, JavaScript, fonts and images for a year, so returning visitors do not download them again.', 'helix' ) }
					level={ 3 }
				/>
				<Callout tone="neutral" title={ __( 'Copy and paste, Helix does not write this', 'helix' ) }>
					{ data.note }
				</Callout>
			</Card>
			{ data.snippets.map( ( s ) => {
				const match = s.id === server || ( s.id === 'apache' && server === 'litespeed' );
				return (
					<Card key={ s.id }>
						<CardHeader
							title={ s.label }
							subtitle={ s.where }
							level={ 3 }
							actions={
								match ? (
									<Badge tone="info" icon="server">
										{ __( 'This server', 'helix' ) }
									</Badge>
								) : null
							}
						/>
						<CodeBlock code={ s.code } language={ s.language } label={ s.label } maxHeight={ 420 } />
					</Card>
				);
			} ) }
		</div>
	);
}
