/**
 * Labels shared by the staging screens.
 */
import { __ } from '@wordpress/i18n';

export const SITE_STATUS = {
	building: { label: __( 'Building', 'helix' ), tone: 'info', icon: 'refresh' },
	ready: { label: __( 'Ready', 'helix' ), tone: 'success', icon: 'check-circle' },
	failed: { label: __( 'Not finished', 'helix' ), tone: 'danger', icon: 'x-circle' },
	deleting: { label: __( 'Deleting', 'helix' ), tone: 'neutral', icon: 'trash' },
};

export const PUSH_STATUS = {
	running: { label: __( 'Running', 'helix' ), tone: 'info', icon: 'refresh' },
	done: { label: __( 'Pushed', 'helix' ), tone: 'success', icon: 'check-circle' },
	failed: { label: __( 'Stopped', 'helix' ), tone: 'danger', icon: 'x-circle' },
	undone: { label: __( 'Undone', 'helix' ), tone: 'neutral', icon: 'rotate-ccw' },
};

export const AREAS = {
	themes: { label: __( 'Themes', 'helix' ), icon: 'palette', help: __( 'wp-content/themes', 'helix' ) },
	plugins: { label: __( 'Plugins', 'helix' ), icon: 'plug', help: __( 'wp-content/plugins (Helix itself is never replaced)', 'helix' ) },
	'mu-plugins': { label: __( 'Must-use plugins', 'helix' ), icon: 'puzzle', help: __( 'wp-content/mu-plugins', 'helix' ) },
	uploads: { label: __( 'Media uploads', 'helix' ), icon: 'image', help: __( 'wp-content/uploads', 'helix' ) },
	languages: { label: __( 'Translations', 'helix' ), icon: 'globe', help: __( 'wp-content/languages', 'helix' ) },
};

export const JOB_KIND = {
	staging_build: __( 'Creating staging copy', 'helix' ),
	staging_plan: __( 'Previewing changes', 'helix' ),
	staging_push: __( 'Pushing to live', 'helix' ),
	staging_undo: __( 'Undoing push', 'helix' ),
	staging_remove: __( 'Deleting', 'helix' ),
};

export const statusOf = ( map, key ) => map[ key ] || { label: key, tone: 'neutral', icon: 'circle-dot' };
