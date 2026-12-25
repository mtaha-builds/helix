/**
 * Top bar: page title, palette trigger, grade, run scan, notices, bell,
 * assistant and theme switch. Every REST call here degrades gracefully when
 * the route does not exist yet (404 → the control is hidden).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Icon from '../../components/Icon';
import { Kbd, GradeChip } from '../../components/Kit';
import { Popover } from '../../components/Overlay';
import { RelativeTime } from '../../components/Misc';
import { request, routeAvailable } from '../api';
import { navigate } from '../router';
import { bus } from '../bus';
import { openAssistant } from '../shell';
import { useTheme } from '../theme';
import WpNotices from './WpNotices';

function useOptional( path, deps = [], poll = 0 ) {
	const [ state, setState ] = useState( { data: null, missing: false } );
	useEffect( () => {
		let alive = true;
		let timer = null;
		const load = () =>
			request( path )
				.then( ( data ) => alive && setState( { data, missing: false } ) )
				.catch( () => alive && setState( ( s ) => ( { data: s.data, missing: true } ) ) );
		routeAvailable( path ).then( ( ok ) => {
			if ( ! alive ) {
				return;
			}
			if ( ! ok ) {
				setState( { data: null, missing: true } );
				return;
			}
			load();
			if ( poll ) {
				timer = window.setInterval( load, poll );
			}
		} );
		const off = bus.on( 'refresh:' + path, load );
		return () => {
			alive = false;
			off();
			if ( timer ) {
				window.clearInterval( timer );
			}
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, deps );
	return state;
}

function Grade() {
	const { data } = useOptional( '/rating', [] );
	if ( ! data || ! data.grade ) {
		return null;
	}
	return (
		<button
			type="button"
			className="hlx-topbar__grade"
			onClick={ () => navigate( '/rating' ) }
			title={ __( 'Site rating', 'helix' ) }
		>
			<GradeChip grade={ data.grade } score={ data.score } size="sm" />
			{ data.score !== undefined ? (
				<span className="hlx-topbar__score">{ data.score }</span>
			) : null }
		</button>
	);
}

function Notifications() {
	const [ open, setOpen ] = useState( false );
	const ref = useRef( null );
	const { data, missing } = useOptional( '/notifications', [], 120000 );
	if ( missing && ! data ) {
		return null;
	}
	const items = ( data && ( data.items || ( Array.isArray( data ) ? data : [] ) ) ) || [];
	const unread =
		data && data.unread !== undefined
			? data.unread
			: items.filter( ( n ) => ! n.read ).length;
	const markAll = () => {
		request( '/notifications/read', { method: 'POST', data: { all: true } } )
			.then( () => bus.emit( 'refresh:/notifications' ) )
			.catch( () => {} );
	};
	return (
		<>
			<button
				ref={ ref }
				type="button"
				className="hlx-topbar__icon"
				aria-haspopup="dialog"
				aria-expanded={ open ? 'true' : 'false' }
				onClick={ () => setOpen( ( o ) => ! o ) }
				aria-label={
					unread
						? sprintf(
								/* translators: %d: unread notifications */
								__( 'Notifications, %d unread', 'helix' ),
								unread
						  )
						: __( 'Notifications', 'helix' )
				}
				title={ __( 'Notifications', 'helix' ) }
			>
				<Icon name="bell" size={ 16 } />
				{ unread ? <span className="hlx-topbar__dot" aria-hidden="true" /> : null }
			</button>
			<Popover
				open={ open }
				onClose={ () => setOpen( false ) }
				anchorRef={ ref }
				placement="bottom-end"
				label={ __( 'Notifications', 'helix' ) }
				width={ 360 }
				className="hlx-notif"
			>
				<div className="hlx-notif__head">
					<span className="hlx-notif__title">{ __( 'Notifications', 'helix' ) }</span>
					{ unread ? (
						<button type="button" className="hlx-linkbtn" onClick={ markAll }>
							{ __( 'Mark all read', 'helix' ) }
						</button>
					) : null }
				</div>
				{ items.length ? (
					<ul className="hlx-notif__list">
						{ items.slice( 0, 12 ).map( ( n ) => (
							<li key={ n.id } className={ 'hlx-notif__item' + ( n.read ? '' : ' is-unread' ) }>
								<button
									type="button"
									className="hlx-notif__btn"
									onClick={ () => {
										setOpen( false );
										const to = n.path || n.link || n.url;
										if ( to && String( to ).charAt( 0 ) === '/' ) {
											navigate( to );
										} else if ( to && /^https?:/i.test( to ) ) {
											window.location.href = to;
										}
										if ( ! n.read ) {
											request( '/notifications/read', { method: 'POST', data: { ids: [ n.id ] } } )
												.then( () => bus.emit( 'refresh:/notifications' ) )
												.catch( () => {} );
										}
									} }
								>
									<span className={ 'hlx-notif__sev hlx-fill--' + ( n.severity || 'info' ) } aria-hidden="true" />
									<span className="hlx-notif__body">
										<span className="hlx-notif__text">{ n.title || n.message }</span>
										<RelativeTime date={ n.created_at || n.time } className="hlx-notif__time" />
									</span>
								</button>
							</li>
						) ) }
					</ul>
				) : (
					<p className="hlx-notif__empty">
						{ __( 'You are all caught up. New findings and alerts will show here.', 'helix' ) }
					</p>
				) }
			</Popover>
		</>
	);
}

function ThemeSwitch() {
	const { theme, toggle, preference } = useTheme();
	const dark = theme === 'dark';
	const onClick = () => {
		toggle();
		const next = dark ? 'light' : 'dark';
		routeAvailable( '/me/preferences' ).then( ( ok ) => ok && request( '/me/preferences', { method: 'POST', data: { theme: next } } ).catch( () => {} ) );
	};
	return (
		<button
			type="button"
			className="hlx-topbar__icon"
			onClick={ onClick }
			aria-pressed={ dark ? 'true' : 'false' }
			aria-label={ __( 'Dark theme', 'helix' ) }
			title={
				( dark ? __( 'Switch to light theme', 'helix' ) : __( 'Switch to dark theme', 'helix' ) ) +
				( preference === 'system' ? ' ' + __( '(following system)', 'helix' ) : '' )
			}
		>
			<Icon name={ dark ? 'sun' : 'moon' } size={ 16 } />
		</button>
	);
}

export default function TopBar( { title, path } ) {
	return (
		<header className="hlx-topbar">
			<h1 className="hlx-topbar__title">{ title }</h1>
			<button
				type="button"
				className="hlx-topbar__search"
				onClick={ () => bus.emit( 'palette:open' ) }
				aria-keyshortcuts="Control+K Meta+K"
			>
				<Icon name="search" size={ 14 } />
				<span className="hlx-topbar__search-text">{ __( 'Search or jump to…', 'helix' ) }</span>
				<Kbd keys="mod+k" />
			</button>
			<div className="hlx-topbar__actions">
				<Grade />
				{ path !== '/scan' ? (
					<button
						type="button"
						className="hlx-btn hlx-btn--primary hlx-btn--sm"
						onClick={ () => navigate( 'scan' ) }
					>
						<Icon name="play" size={ 14 } />
						<span>{ __( 'Run scan', 'helix' ) }</span>
					</button>
				) : null }
				<button
					type="button"
					className="hlx-topbar__ask"
					onClick={ () => openAssistant( { path } ) }
				>
					<Icon name="help-chat" size={ 16 } />
					<span>{ __( 'Ask Helix', 'helix' ) }</span>
				</button>
				<WpNotices />
				<Notifications />
				<ThemeSwitch />
			</div>
		</header>
	);
}
