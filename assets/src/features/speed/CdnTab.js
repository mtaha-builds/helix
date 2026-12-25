/**
 * CDN: rewrite static file addresses to the owner's own CDN hostname.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Input, Textarea, CodeBlock } from '../../components';
import { useSpeed, Option } from './parts';

export default function CdnTab() {
	const { summary, draft, set } = useSpeed();
	const blocked = summary.blocked || {};
	const site = summary.pages && summary.pages[ 0 ] ? summary.pages[ 0 ].url : '';
	let siteHost = '';
	try {
		siteHost = new window.URL( site ).host;
	} catch ( e ) {}
	const example = draft.cdn_host
		? sprintf( 'https://%1$s/wp-content/themes/…/style.css  →  https://%2$s/wp-content/themes/…/style.css', siteHost || 'example.com', draft.cdn_host.replace( /^https?:\/\//, '' ).replace( /\/.*$/, '' ) )
		: '';

	return (
		<div className="hlx-f-speed__tab">
			<Card>
				<CardHeader
					title={ __( 'Content delivery network', 'helix' ) }
					subtitle={ __( 'If you have a CDN “pull zone” (for example Bunny, KeyCDN or CloudFront) pointing at this site, Helix can send visitors to it for CSS, JavaScript, fonts and images. Helix never contacts the CDN itself.', 'helix' ) }
					level={ 3 }
				/>
				{ ! blocked.cdn_enabled ? (
					<div className="hlx-f-speed__fields">
						<Input
							label={ __( 'CDN hostname', 'helix' ) }
							value={ draft.cdn_host }
							onChange={ ( v ) => set( 'cdn_host', v ) }
							placeholder="cdn.example.com"
							help={ __( 'Only the hostname. The CDN must already be set up to fetch files from this site, otherwise images and styles will fail to load.', 'helix' ) }
						/>
						{ example ? <CodeBlock code={ example } label={ __( 'Example', 'helix' ) } copy={ false } /> : null }
					</div>
				) : null }
				<Option
					k="cdn_enabled"
					label={ __( 'Rewrite static files to the CDN', 'helix' ) }
					help={ __( 'Test with the preview first: open the page and check that images and styles still load. Switching this off puts every address back on the next page load.', 'helix' ) }
					disabled={ ! draft.cdn_host }
				/>
				{ ! blocked.cdn_enabled ? (
					<div className="hlx-f-speed__fields">
						<Textarea
							label={ __( 'Folders to include', 'helix' ) }
							mono
							rows={ 3 }
							value={ draft.cdn_include }
							onChange={ ( v ) => set( 'cdn_include', v ) }
							help={ __( 'One folder per line, relative to the site address. Default: wp-content and wp-includes.', 'helix' ) }
						/>
						<Textarea
							label={ __( 'Keep on this site', 'helix' ) }
							mono
							rows={ 3 }
							value={ draft.cdn_exclude }
							onChange={ ( v ) => set( 'cdn_exclude', v ) }
							help={ __( 'Addresses containing any of these stay on the site, one per line (for example .php or a font folder that needs CORS).', 'helix' ) }
						/>
					</div>
				) : null }
			</Card>
		</div>
	);
}
