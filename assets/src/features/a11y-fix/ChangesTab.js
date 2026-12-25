/**
 * Change log of everything saved through this feature, with undo.
 */
import { __ } from '@wordpress/i18n';
import { Badge, Button, Card, DataTable, EmptyState, ErrorState, RelativeTime } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';

const ACTIONS = {
	alt_media: __( 'Alt text (media library)', 'helix' ),
	alt_content: __( 'Alt text (in content)', 'helix' ),
	title: __( 'Title', 'helix' ),
	excerpt: __( 'Excerpt (description)', 'helix' ),
	meta: __( 'SEO meta description', 'helix' ),
};

export default function ChangesTab( { onUndone } ) {
	const shell = useShell();
	const list = useApi( () => request( '/a11y-fix/changes' ), [] );

	const undo = async ( row ) => {
		const ok = await shell.confirm( {
			title: __( 'Undo this change?', 'helix' ),
			message: __( 'Helix puts back the value from before. If someone changed it again since, Helix stops and tells you instead of overwriting their work.', 'helix' ),
			confirmLabel: __( 'Undo', 'helix' ),
		} );
		if ( ! ok ) {
			return;
		}
		request( '/a11y-fix/undo/' + row.id, { method: 'POST' } )
			.then( () => {
				shell.toast.success( __( 'Change undone.', 'helix' ) );
				list.refetch();
				if ( onUndone ) {
					onUndone();
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};

	const columns = [
		{ key: 'action', label: __( 'Change', 'helix' ), width: '200px', render: ( r ) => ACTIONS[ r.action ] || r.action },
		{
			key: 'title',
			label: __( 'Item', 'helix' ),
			primary: true,
			render: ( r ) => (
				<span className="hlx-f-a11y-fix__rule">
					<span>{ r.title || '#' + r.object_id }</span>
					{ r.new ? <span className="hlx-f-a11y-fix__muted">“{ r.new }”</span> : null }
				</span>
			),
		},
		{ key: 'user', label: __( 'By', 'helix' ), width: '140px' },
		{ key: 'created_at', label: __( 'When', 'helix' ), width: '120px', render: ( r ) => <RelativeTime date={ r.created_at } /> },
		{
			key: 'undo',
			label: __( 'Undo', 'helix' ),
			hideLabel: true,
			width: '110px',
			render: ( r ) =>
				r.undone_at ? (
					<Badge tone="neutral" size="sm">{ __( 'Undone', 'helix' ) }</Badge>
				) : (
					<Button size="sm" variant="ghost" icon="rotate-ccw" onClick={ () => undo( r ) }>
						{ __( 'Undo', 'helix' ) }
					</Button>
				),
		},
	];

	if ( list.error && ! list.data ) {
		return (
			<Card>
				<ErrorState error={ list.error } onRetry={ list.refetch } />
			</Card>
		);
	}
	return (
		<Card pad={ false }>
			<DataTable
				caption={ __( 'Changes saved through accessibility fixes and the writing helper', 'helix' ) }
				columns={ columns }
				rows={ ( list.data && list.data.items ) || [] }
				rowKey={ ( r ) => r.id }
				loading={ list.loading && ! list.data }
				perPage={ 20 }
				empty={ <EmptyState compact title={ __( 'No changes yet', 'helix' ) } description={ __( 'Alt text, titles and descriptions you save from Helix are listed here, each with an undo.', 'helix' ) } action={ <Button onClick={ list.refetch }>{ __( 'Refresh', 'helix' ) }</Button> } /> }
			/>
		</Card>
	);
}
