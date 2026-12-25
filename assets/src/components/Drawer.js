/**
 * Side drawer dialog: focus trap, Escape closes, focus returns to the opener.
 * Slides in from the right over a fading backdrop and slides out on close
 * (the last content is kept on screen while it leaves).
 */
import { useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Portal from './Portal';
import Icon from './Icon';
import { useFocusTrap, useId, usePresence } from './hooks';

export default function Drawer( {
	open,
	onClose,
	title,
	subtitle,
	header,
	footer,
	width = 640,
	className = '',
	children,
} ) {
	const ref = useRef( null );
	const titleId = useId( 'hlx-drawer-title' );
	useFocusTrap( ref, open, onClose );
	const { render, closing } = usePresence( open, 220 );
	const last = useRef( null );
	if ( open ) {
		last.current = { title, subtitle, header, footer, children };
	}
	if ( ! render ) {
		return null;
	}
	const view =
		! open && last.current
			? last.current
			: { title, subtitle, header, footer, children };
	return (
		<Portal>
			<div
				className={
					'hlx-overlay hlx-overlay--drawer' +
					( closing ? ' is-closing' : '' )
				}
				onMouseDown={ ( e ) =>
					open && e.target === e.currentTarget && onClose && onClose()
				}
			>
				<div
					ref={ ref }
					className={ 'hlx-drawer ' + className }
					role="dialog"
					aria-modal="true"
					aria-labelledby={ titleId }
					aria-hidden={ closing ? 'true' : undefined }
					tabIndex={ -1 }
					style={ {
						'--hlx-drawer-width':
							typeof width === 'number' ? width + 'px' : width,
					} }
				>
					<div className="hlx-drawer__header">
						<div className="hlx-drawer__heading">
							{ view.header }
							<h2 className="hlx-drawer__title" id={ titleId }>
								{ view.title }
							</h2>
							{ view.subtitle ? (
								<p className="hlx-drawer__subtitle">
									{ view.subtitle }
								</p>
							) : null }
						</div>
						<button
							type="button"
							className="hlx-btn hlx-btn--ghost hlx-btn--icon hlx-btn--md"
							onClick={ onClose }
							disabled={ closing }
							aria-label={ __( 'Close', 'helix' ) }
						>
							<Icon name="x" size={ 20 } />
						</button>
					</div>
					<div className="hlx-drawer__body">{ view.children }</div>
					{ view.footer ? (
						<div className="hlx-drawer__footer">
							{ view.footer }
						</div>
					) : null }
				</div>
			</div>
		</Portal>
	);
}
