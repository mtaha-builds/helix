/**
 * Generic category page: ?page=helix-issues&category=<slug> (or a
 * `category` prop) rendered through the shared CategoryView.
 */
import { __ } from '@wordpress/i18n';
import { CategoryView } from '../../components';
import { useRoute } from '../../app/router';

export default function CategoryPage( { category } ) {
	const route = useRoute();
	const slug = category || ( route.params && route.params.category ) || '';
	return (
		<div className="hlx-page hlx-category-page">
			<CategoryView
				key={ slug }
				category={ slug }
				back={ {
					page: 'dashboard',
					label: __( 'Overview', 'helix' ),
				} }
			/>
		</div>
	);
}
