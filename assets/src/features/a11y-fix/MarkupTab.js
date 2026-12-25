/**
 * Markup report: repeated ids and empty headings found in published content (report only).
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, Button, Callout, Card, DataTable, EmptyState, Grid, StatCard, Stack, Tag } from '../../components';
import { useApi, request } from '../../app';
import { useShell } from '../../app/shell';

const PER_PAGE = 25;

export default function MarkupTab( { overview } ) {
	const shell = useShell();
	const [ page, setPage ] = useState( 1 );
	const counts = overview.data.markup;
	const scanned = !! overview.data.scan.last_run_finished;
	const list = useApi( () => request( '/a11y-fix/markup', { query: { page, per_page: PER_PAGE } } ), [ page ] );

	const columns = [
		{
			key: 'title',
			label: __( 'Content', 'helix' ),
			primary: true,
			render: ( r ) => (
				<span className="hlx-f-a11y-fix__rule">
					<span>{ r.title || __( '(no title)', 'helix' ) }</span>
					<span className="hlx-f-a11y-fix__muted">{ r.type }</span>
				</span>
			),
		},
		{
			key: 'dupes',
			label: __( 'Repeated ids', 'helix' ),
			render: ( r ) =>
				r.duplicate_ids.length ? (
					<Stack direction="row" gap={ 1 } wrap>
						{ r.duplicate_ids.slice( 0, 6 ).map( ( d ) => (
							<Tag key={ d.id } icon="code">
								{ '#' + d.id + ' ×' + d.count }
							</Tag>
						) ) }
						{ r.duplicate_ids.length > 6 ? <span className="hlx-f-a11y-fix__muted">{ sprintf( /* translators: %d: more */ __( '+%d more', 'helix' ), r.duplicate_ids.length - 6 ) }</span> : null }
					</Stack>
				) : (
					<span className="hlx-f-a11y-fix__muted">—</span>
				),
		},
		{
			key: 'empty',
			label: __( 'Empty headings', 'helix' ),
			width: '150px',
			render: ( r ) =>
				r.empty_headings ? (
					<Badge tone="warning" size="sm">
						{ r.empty_headings + ( r.heading_tags ? ' (' + r.heading_tags + ')' : '' ) }
					</Badge>
				) : (
					<span className="hlx-f-a11y-fix__muted">—</span>
				),
		},
		{
			key: 'actions',
			label: __( 'Actions', 'helix' ),
			hideLabel: true,
			width: '170px',
			render: ( r ) => (
				<Stack direction="row" gap={ 1 }>
					{ r.edit_url ? (
						<Button size="sm" variant="ghost" href={ r.edit_url } iconRight="external" target="_blank" rel="noopener noreferrer">
							{ __( 'Edit', 'helix' ) }
						</Button>
					) : null }
					{ r.view_url ? (
						<Button size="sm" variant="ghost" href={ r.view_url } iconRight="external" target="_blank" rel="noopener noreferrer">
							{ __( 'View', 'helix' ) }
						</Button>
					) : null }
				</Stack>
			),
		},
	];

	return (
		<div className="hlx-f-a11y-fix__tab">
			<Grid min="180px" gap={ 3 }>
				<StatCard label={ __( 'Repeated ids', 'helix' ) } value={ counts.duplicate_id } icon="code" tone={ counts.duplicate_id ? 'warning' : 'neutral' } />
				<StatCard label={ __( 'Empty headings', 'helix' ) } value={ counts.empty_heading } icon="type" tone={ counts.empty_heading ? 'warning' : 'neutral' } />
				<StatCard label={ __( 'Items affected', 'helix' ) } value={ counts.posts } icon="file-text" tone="neutral" />
			</Grid>
			<Callout tone="neutral" title={ __( 'What this report covers', 'helix' ) }>
				{ __( 'It reads the stored content of each published post and page. Markup the theme, widgets or page builders add around it is not included; the accessibility audit checks complete pages. Updated by the same background check as Alt text.', 'helix' ) }
			</Callout>
			<Card pad={ false }>
				<DataTable
					caption={ __( 'Published content with repeated ids or empty headings', 'helix' ) }
					columns={ columns }
					rows={ ( list.data && list.data.items ) || [] }
					rowKey={ ( r ) => r.post_id }
					loading={ list.loading && ! list.data }
					page={ page }
					perPage={ PER_PAGE }
					total={ ( list.data && list.data.total ) || 0 }
					onPage={ setPage }
					empty={
						scanned ? (
							<EmptyState compact illustration="success" title={ __( 'Clean markup', 'helix' ) } description={ __( 'No repeated ids or empty headings in published content.', 'helix' ) } action={ <Button onClick={ () => shell.navigate( '/a11y-fix', { tab: 'alt' } ) }>{ __( 'Check again from Alt text', 'helix' ) }</Button> } />
						) : (
							<EmptyState compact title={ __( 'Not checked yet', 'helix' ) } description={ __( 'Start the check from the Alt text tab; it reads images and markup in one pass.', 'helix' ) } action={ <Button variant="primary" onClick={ () => shell.navigate( '/a11y-fix', { tab: 'alt' } ) }>{ __( 'Go to Alt text', 'helix' ) }</Button> } />
						)
					}
				/>
			</Card>
			{ counts.empty_heading ? (
				<p className="hlx-f-a11y-fix__muted">
					{ sprintf(
						/* translators: %d: count */
						_n( 'Until %d empty heading is removed, the "Hide empty headings" fix can hide it from screen readers.', 'Until the %d empty headings are removed, the "Hide empty headings" fix can hide them from screen readers.', counts.empty_heading, 'helix' ),
						counts.empty_heading
					) }{ ' ' }
					<Button size="sm" variant="ghost" onClick={ () => shell.navigate( '/a11y-fix', { focus: 'empty_headings' } ) }>
						{ __( 'Open the fix', 'helix' ) }
					</Button>
				</p>
			) : null }
		</div>
	);
}
