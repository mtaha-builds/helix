/**
 * Shared pieces of the speed toolkit UI: settings context, option toggles,
 * host notes, a background-job hook and its progress card.
 */
import { createContext, useCallback, useContext, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Toggle, Callout, Card, Button, ProgressBar, Badge } from '../../components';
import { request } from '../../app';

export const SpeedContext = createContext( null );

export const useSpeed = () => useContext( SpeedContext );

export const ACTIVE = [ 'queued', 'running' ];
export const isActive = ( job ) => !! job && ACTIVE.indexOf( job.status ) !== -1;

/**
 * Percentage change from a to b (negative = smaller).
 *
 * @param {number} a Before.
 * @param {number} b After.
 * @return {number|null} Percent.
 */
export function delta( a, b ) {
	if ( ! a ) {
		return null;
	}
	return Math.round( ( ( b - a ) / a ) * 100 );
}

/**
 * Note for an option the host already handles (WordPress.com, managed hosts,
 * another plugin). Shown in place of a switch that cannot be used.
 *
 * @param {Object} props
 * @param {string} props.reason Explanation from the server.
 */
export function HostNote( { reason } ) {
	const { summary } = useSpeed();
	const wpcom = summary && summary.host && summary.host.wpcom;
	return (
		<Callout
			tone="info"
			title={ wpcom ? __( 'WordPress.com already does this', 'helix' ) : __( 'Already handled elsewhere', 'helix' ) }
			className="hlx-f-speed__hostnote"
		>
			{ reason }
		</Callout>
	);
}

/**
 * A switch bound to one boolean setting in the draft. Blocked options render
 * disabled with the reason underneath.
 *
 * @param {Object}  props
 * @param {string}  props.k        Setting key.
 * @param {string}  props.label    Label.
 * @param {*}       props.help     Help text.
 * @param {boolean} props.disabled Extra disabled condition.
 */
export function Option( { k, label, help, disabled = false } ) {
	const { draft, set, summary } = useSpeed();
	const blocked = summary && summary.blocked ? summary.blocked[ k ] : null;
	return (
		<div className="hlx-f-speed__option">
			<Toggle
				label={ label }
				checked={ !! draft[ k ] && ! blocked }
				onChange={ ( v ) => set( k, v ) }
				help={ help }
				disabled={ !! blocked || disabled }
			/>
			{ blocked ? <HostNote reason={ blocked } /> : null }
		</div>
	);
}

/**
 * Drives a Helix background job while the page is open (WP-Cron keeps it
 * going otherwise). Resumes a job that was already running.
 *
 * @param {Object|null} initialJob Job from the summary.
 * @param {Function}    onDone     Called with the final job.
 * @return {Object} { job, running, track, cancel, error }
 */
export function useJob( initialJob, onDone ) {
	const [ job, setJob ] = useState( null );
	const [ error, setError ] = useState( null );
	const timer = useRef( null );
	const alive = useRef( true );
	const done = useRef( onDone );
	done.current = onDone;

	const stop = () => {
		if ( timer.current ) {
			window.clearTimeout( timer.current );
			timer.current = null;
		}
	};

	const loop = useCallback( ( current ) => {
		stop();
		if ( ! alive.current || ! isActive( current ) ) {
			return;
		}
		timer.current = window.setTimeout( () => {
			request( '/jobs/' + encodeURIComponent( current.id ) + '/tick', { method: 'POST' } )
				.then( ( next ) => {
					if ( ! alive.current || ! next ) {
						return;
					}
					setJob( next );
					if ( isActive( next ) ) {
						loop( next );
					} else if ( done.current ) {
						done.current( next );
					}
				} )
				.catch( ( e ) => alive.current && setError( e ) );
		}, 600 );
	}, [] );

	useEffect( () => {
		alive.current = true;
		return () => {
			alive.current = false;
			stop();
		};
	}, [] );

	useEffect( () => {
		if ( isActive( initialJob ) && ( ! job || job.id !== initialJob.id ) ) {
			setJob( initialJob );
			loop( initialJob );
		}
	}, [ initialJob && initialJob.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const track = useCallback(
		( next ) => {
			setError( null );
			if ( next ) {
				setJob( next );
				loop( next );
			}
			return next;
		},
		[ loop ]
	);

	const cancel = useCallback( () => {
		if ( ! job ) {
			return Promise.resolve();
		}
		stop();
		return request( '/jobs/' + encodeURIComponent( job.id ) + '/cancel', { method: 'POST' } ).then( ( next ) => {
			setJob( next );
			if ( done.current ) {
				done.current( next );
			}
		} );
	}, [ job ] );

	return { job, error, track, cancel, running: isActive( job ) };
}

/**
 * Progress card for a running job.
 *
 * @param {Object}   props
 * @param {Object}   props.runner useJob() result.
 * @param {string}   props.title  Title.
 * @param {string}   props.note   Small print.
 */
export function JobCard( { runner, title, note } ) {
	if ( ! runner.running || ! runner.job ) {
		return null;
	}
	const job = runner.job;
	return (
		<Card className="hlx-f-speed__job" aria-live="polite">
			<div className="hlx-f-speed__job-row">
				<div className="hlx-f-speed__job-text">
					<strong>{ title }</strong>
					<span className="hlx-f-speed__muted">{ job.message || __( 'Starting…', 'helix' ) }</span>
					{ note ? <span className="hlx-f-speed__muted">{ note }</span> : null }
				</div>
				<Button variant="ghost" size="sm" icon="stop" onClick={ runner.cancel }>
					{ __( 'Stop', 'helix' ) }
				</Button>
			</div>
			<ProgressBar value={ job.percent || 0 } max={ 100 } showValue active valueText={ job.message || title } />
		</Card>
	);
}

/**
 * Small "Live" / "Preview" / "Off" badge for the current mode.
 *
 * @param {Object}  props
 * @param {boolean} props.live   Applied to visitors.
 * @param {number}  props.active Number of switched-on options.
 */
export function ModeBadge( { live, active } ) {
	if ( ! active ) {
		return (
			<Badge tone="neutral" icon="minus-circle">
				{ __( 'All off', 'helix' ) }
			</Badge>
		);
	}
	return live ? (
		<Badge tone="success" icon="check-circle">
			{ __( 'Live for visitors', 'helix' ) }
		</Badge>
	) : (
		<Badge tone="info" icon="eye">
			{ __( 'Preview only', 'helix' ) }
		</Badge>
	);
}

/** Optimisation keys (mirrors Opt::optimisation_keys()). */
export const OPTIMISATIONS = [
	'minify_css',
	'minify_js',
	'defer_js',
	'delay_js',
	'remove_query_strings',
	'disable_emojis',
	'disable_embeds',
	'disable_dashicons',
	'lazy_images',
	'lazy_iframes',
	'add_dimensions',
	'webp_serve',
	'cdn_enabled',
];

/**
 * Number of switched-on optimisations (not counting the page cache).
 *
 * @param {Object} settings Settings.
 * @param {Object} blocked  Blocked map.
 * @return {number} Count.
 */
export function activeCount( settings, blocked = {} ) {
	if ( ! settings ) {
		return 0;
	}
	let n = OPTIMISATIONS.filter( ( k ) => settings[ k ] && ! blocked[ k ] ).length;
	if ( settings.hints && settings.hints.length ) {
		n++;
	}
	return n;
}

/**
 * Preview URL for a page (only the logged-in manager sees the result).
 *
 * @param {string} url Page URL.
 * @param {string} arg Query arg name.
 * @param {string} val Value ('1' = with, '0' = without).
 * @return {string} URL.
 */
export function previewUrl( url, arg = 'helix_speed_preview', val = '1' ) {
	try {
		const u = new window.URL( url );
		u.searchParams.set( arg, val );
		return u.toString();
	} catch ( e ) {
		return url + ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + arg + '=' + val;
	}
}

/**
 * "Saved 1.2 MB (34%)" text.
 *
 * @param {number}   before Bytes before.
 * @param {number}   after  Bytes after.
 * @param {Function} fmt    Byte formatter.
 * @return {string} Text.
 */
export function savedText( before, after, fmt ) {
	const d = delta( before, after );
	if ( d === null || d >= 0 ) {
		return __( 'No saving', 'helix' );
	}
	/* translators: 1: bytes saved, 2: percent */
	return sprintf( __( '%1$s smaller (%2$d%%)', 'helix' ), fmt( before - after ), Math.abs( d ) );
}
