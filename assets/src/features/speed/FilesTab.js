/**
 * CSS and JavaScript: minify, defer, delay, query strings, WordPress extras
 * and heartbeat.
 */
import { __ } from '@wordpress/i18n';
import { Card, CardHeader, Textarea, Select, Toggle, Callout } from '../../components';
import { useSpeed, Option } from './parts';

export default function FilesTab() {
	const { draft, set } = useSpeed();
	return (
		<div className="hlx-f-speed__tab">
			<Card>
				<CardHeader
					title={ __( 'Smaller files', 'helix' ) }
					subtitle={ __( 'Minified copies are saved in uploads/helix-speed/min/. The theme and plugin files are never changed, and a new copy is made automatically when a file is updated.', 'helix' ) }
					level={ 3 }
				/>
				<Option
					k="minify_css"
					label={ __( 'Minify CSS', 'helix' ) }
					help={ __( 'Removes comments and spaces from stylesheets on this site. Files that are already minified (.min.css) are left as they are.', 'helix' ) }
				/>
				<Option
					k="minify_js"
					label={ __( 'Minify JavaScript', 'helix' ) }
					help={ __( 'Removes comments and indentation but keeps every line break, so the code behaves exactly as before. Typical saving is 20–50% on files that are not minified yet.', 'helix' ) }
				/>
				<Option
					k="remove_query_strings"
					label={ __( 'Remove version query strings', 'helix' ) }
					help={ __( 'Drops ?ver= from this site\'s CSS and JavaScript addresses, which helps some proxies cache them. Side effect: after an update, browsers may keep the old file until their cache expires.', 'helix' ) }
				/>
			</Card>

			<Card>
				<CardHeader
					title={ __( 'Loading order', 'helix' ) }
					subtitle={ __( 'Scripts that load before the page appears slow down the first paint. These options move them out of the way. Test with the preview: some scripts expect to run early.', 'helix' ) }
					level={ 3 }
				/>
				<Option
					k="defer_js"
					label={ __( 'Defer JavaScript', 'helix' ) }
					help={ __( 'Adds “defer” to scripts so the page shows first and scripts run in order once the HTML is ready. Scripts with async, modules and excluded files are left alone.', 'helix' ) }
				/>
				{ draft.defer_js ? (
					<Toggle
						label={ __( 'Defer jQuery too', 'helix' ) }
						checked={ !! draft.defer_jquery }
						onChange={ ( v ) => set( 'defer_jquery', v ) }
						help={ __( 'Off by default: many themes call jQuery from inline code in the page, which breaks if jQuery has not loaded yet.', 'helix' ) }
					/>
				) : null }
				<Option
					k="delay_js"
					label={ __( 'Delay JavaScript until interaction', 'helix' ) }
					help={ __( 'Scripts wait until the visitor scrolls, taps, clicks or presses a key, then run in their original order. Big savings for chat widgets, analytics and social embeds; exclude anything that must work straight away, such as a cookie banner or a menu.', 'helix' ) }
				/>
				{ draft.delay_js ? (
					<Select
						label={ __( 'Run delayed scripts anyway after', 'helix' ) }
						value={ String( draft.delay_timeout ) }
						onChange={ ( v ) => set( 'delay_timeout', parseInt( v, 10 ) ) }
						options={ [
							{ value: '0', label: __( 'Never (only on interaction)', 'helix' ) },
							{ value: '3', label: __( '3 seconds', 'helix' ) },
							{ value: '5', label: __( '5 seconds', 'helix' ) },
							{ value: '10', label: __( '10 seconds', 'helix' ) },
							{ value: '20', label: __( '20 seconds', 'helix' ) },
						] }
						help={ __( 'A timeout makes sure analytics still count visitors who only read and never scroll.', 'helix' ) }
					/>
				) : null }
				<Textarea
					label={ __( 'Leave these scripts alone', 'helix' ) }
					mono
					rows={ 4 }
					value={ draft.js_exclude }
					onChange={ ( v ) => set( 'js_exclude', v ) }
					placeholder={ 'cookie\nmenu.js\ngtag' }
					help={ __( 'Part of the file name, script id or inline code, one per line. Applies to minify, defer and delay. A script can also opt out with the attribute data-helix-nodelay.', 'helix' ) }
				/>
			</Card>

			<Card>
				<CardHeader
					title={ __( 'WordPress extras', 'helix' ) }
					subtitle={ __( 'Small files WordPress adds to every page that many sites never use.', 'helix' ) }
					level={ 3 }
				/>
				<Option
					k="disable_emojis"
					label={ __( 'Remove the emoji script', 'helix' ) }
					help={ __( 'Modern browsers show emoji natively. Removes about 16 KB of inline script and styles.', 'helix' ) }
				/>
				<Option
					k="disable_embeds"
					label={ __( 'Remove WordPress embeds', 'helix' ) }
					help={ __( 'Stops other sites from embedding your posts as cards and removes wp-embed. YouTube and other embeds in your own content keep working.', 'helix' ) }
				/>
				<Option
					k="disable_dashicons"
					label={ __( 'Remove Dashicons for visitors', 'helix' ) }
					help={ __( 'The admin icon font (about 35 KB) is kept for logged-in users and whenever another stylesheet on the page depends on it.', 'helix' ) }
				/>
				<Select
					label={ __( 'Heartbeat', 'helix' ) }
					value={ draft.heartbeat }
					onChange={ ( v ) => set( 'heartbeat', v ) }
					options={ [
						{ value: 'default', label: __( 'WordPress default', 'helix' ) },
						{ value: 'reduce', label: __( 'Every 60 seconds', 'helix' ) },
						{ value: 'disable_front', label: __( 'Off on the front end', 'helix' ) },
						{ value: 'reduce_disable_front', label: __( 'Every 60 seconds, off on the front end', 'helix' ) },
					] }
					help={ __( 'The heartbeat keeps sessions alive and handles autosave and post locking. Slowing it saves server work on busy dashboards. Applies straight away when saved, including wp-admin; it does not wait for “Apply to visitors”.', 'helix' ) }
				/>
				{ draft.heartbeat !== 'default' ? (
					<Callout tone="neutral">
						{ __( 'Autosave and “someone else is editing” warnings still work, just less often.', 'helix' ) }
					</Callout>
				) : null }
			</Card>
		</div>
	);
}
