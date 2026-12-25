/**
 * The Helix single-page admin app: shell (sidebar, top bar, palette) around
 * the current route. Routes come from the feature registry
 * (assets/src/features/<id>/index.js); the core pages live in the core-*
 * feature folders.
 */
import { Component, Suspense, useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	ToastProvider,
	EmptyState,
	Button,
	PageTransition,
} from '../components';
import { RouteSkeleton } from '../components/Skeleton';
import { useRoute, pathForKey } from './router';
import { applyTheme } from './theme';
import { getFeatures, matchRoute } from './features';
import { ShellProvider } from './shell';
import AppShell from './layout/AppShell';

export class PageBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { error: null };
	}
	static getDerivedStateFromError( error ) {
		return { error };
	}
	componentDidCatch( error ) {
		// eslint-disable-next-line no-console
		console.error( '[Helix]', error );
	}
	render() {
		if ( this.state.error ) {
			if ( this.props.fallback !== undefined ) {
				return this.props.fallback;
			}
			return (
				<div className="hlx-card hlx-card--pad-lg">
					<EmptyState
						illustration="error"
						title={ __( 'This page could not be displayed', 'helix' ) }
						description={ String(
							( this.state.error && this.state.error.message ) ||
								this.state.error
						) }
						action={
							<Button
								variant="secondary"
								icon="refresh"
								onClick={ () => this.setState( { error: null } ) }
							>
								{ __( 'Try again', 'helix' ) }
							</Button>
						}
					/>
				</div>
			);
		}
		return this.props.children;
	}
}

function NotFound() {
	return (
		<div className="hlx-card hlx-card--pad-lg hlx-notfound">
			<EmptyState
				title={ __( 'Page not found', 'helix' ) }
				description={ __(
					'This Helix page does not exist, or the feature that provides it is turned off.',
					'helix'
				) }
				action={
					<Button variant="secondary" icon="home" to="dashboard">
						{ __( 'Go to overview', 'helix' ) }
					</Button>
				}
			/>
		</div>
	);
}

/** Resolve the current route to { View, props, title, key, path }. */
export function resolveView( route ) {
	const path = pathForKey( route.page );
	const match = matchRoute( path );
	if ( match ) {
		return {
			View: match.route.component,
			props: { params: route.params || {}, routeParams: match.params },
			title: match.route.title,
			key: match.route.path + ':' + JSON.stringify( match.params ),
			path,
		};
	}
	return {
		View: NotFound,
		props: {},
		title: __( 'Not found', 'helix' ),
		key: '404:' + path,
		path,
	};
}

function GlobalPanels() {
	const { globalPanels } = getFeatures();
	return globalPanels.map( ( p ) => {
		const Panel = p.component;
		return (
			<PageBoundary key={ p.feature + ':' + p.id } fallback={ null }>
				<Suspense fallback={ null }>
					<Panel />
				</Suspense>
			</PageBoundary>
		);
	} );
}

export default function App() {
	const route = useRoute();
	useEffect( () => {
		applyTheme();
	}, [] );
	const { View, props, title, key, path } = resolveView( route );
	return (
		<ToastProvider>
			<ShellProvider route={ { ...route, path } }>
				<AppShell route={ route } path={ path } title={ title }>
					<PageTransition routeKey={ key }>
						<PageBoundary key={ key }>
							<Suspense fallback={ <RouteSkeleton /> }>
								<View { ...props } />
							</Suspense>
						</PageBoundary>
					</PageTransition>
				</AppShell>
				<GlobalPanels />
			</ShellProvider>
		</ToastProvider>
	);
}
