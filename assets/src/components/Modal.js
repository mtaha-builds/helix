/**
 * Modal dialog: focus trap, Escape closes, focus returns to the opener.
 * Scales in from .98 over a fading backdrop and fades out on close.
 */
import { useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Portal from './Portal';
import Icon from './Icon';
import { useFocusTrap, useId, usePresence } from './hooks';

export default function Modal( {
	open,
	onClose,
	title,
	description,
	footer,
	size = 'md',
	role = 'dialog',
	className = '',
	children,
} ) {
	const ref = useRef( null );
	const titleId = useId( 'hlx-modal-title' );
	const descId = useId( 'hlx-modal-desc' );
	useFocusTrap( ref, open, onClose );
	const { render, closing } = usePresence( open, 180 );
	const last = useRef( null );
	if ( open ) {
		last.current = { title, description, footer, children };
	}
	if ( ! render ) {
		return null;
	}
	const view =
		! open && last.current
			? last.current
			: { title, description, footer, children };
	return (
		<Portal>
			<div
				className={
					'hlx-overlay hlx-overlay--modal' +
					( closing ? ' is-closing' : '' )
				}
				onMouseDown={ ( e ) =>
					open && e.target === e.currentTarget && onClose && onClose()
				}
			>
				<div
					ref={ ref }
					className={ `hlx-modal hlx-modal--${ size } ${ className }` }
					role={ role }
					aria-modal="true"
					aria-labelledby={ titleId }
					aria-describedby={ view.description ? descId : undefined }
					aria-hidden={ closing ? 'true' : undefined }
					tabIndex={ -1 }
				>
					<div className="hlx-modal__header">
						<h2 className="hlx-modal__title" id={ titleId }>
							{ view.title }
						</h2>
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
					{ view.description ? (
						<p className="hlx-modal__desc" id={ descId }>
							{ view.description }
						</p>
					) : null }
					<div className="hlx-modal__body">{ view.children }</div>
					{ view.footer ? (
						<div className="hlx-modal__footer">{ view.footer }</div>
					) : null }
				</div>
			</div>
		</Portal>
	);
}
