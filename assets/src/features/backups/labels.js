/**
 * Labels shared by the backups screens.
 */
import { __ } from '@wordpress/i18n';

export const KINDS = {
	full: { label: __( 'Full backup', 'helix' ), short: __( 'Full', 'helix' ), icon: 'archive', help: __( 'Database plus uploads, themes, plugins and must-use plugins.', 'helix' ) },
	db: { label: __( 'Database only', 'helix' ), short: __( 'Database', 'helix' ), icon: 'database', help: __( 'Posts, pages, settings, users and plugin data. Small and quick.', 'helix' ) },
	files: { label: __( 'Files only', 'helix' ), short: __( 'Files', 'helix' ), icon: 'folder', help: __( 'The folders chosen in the settings, without the database.', 'helix' ) },
	uploads: { label: __( 'Uploads only', 'helix' ), short: __( 'Uploads', 'helix' ), icon: 'image', help: __( 'The media library folder (wp-content/uploads).', 'helix' ) },
	safety: { label: __( 'Safety backup', 'helix' ), short: __( 'Safety', 'helix' ), icon: 'shield', help: __( 'Taken automatically before a restore, so the restore can be undone.', 'helix' ) },
};

export const STATUS = {
	running: { label: __( 'Running', 'helix' ), tone: 'info', icon: 'refresh' },
	complete: { label: __( 'Complete', 'helix' ), tone: 'success', icon: 'check-circle' },
	failed: { label: __( 'Failed', 'helix' ), tone: 'danger', icon: 'x-circle' },
	remote: { label: __( 'Off-site only', 'helix' ), tone: 'neutral', icon: 'cloud' },
	cancelled: { label: __( 'Cancelled', 'helix' ), tone: 'neutral', icon: 'minus-circle' },
};

export const TRIGGERS = {
	manual: __( 'Manual', 'helix' ),
	schedule: __( 'Scheduled', 'helix' ),
	safety: __( 'Before restore', 'helix' ),
	imported: __( 'Found on destination', 'helix' ),
};

export const ROOTS = {
	uploads: __( 'Uploads (media library)', 'helix' ),
	themes: __( 'Themes', 'helix' ),
	plugins: __( 'Plugins', 'helix' ),
	'mu-plugins': __( 'Must-use plugins', 'helix' ),
};

export const WEEKDAYS = [
	__( 'Sunday', 'helix' ),
	__( 'Monday', 'helix' ),
	__( 'Tuesday', 'helix' ),
	__( 'Wednesday', 'helix' ),
	__( 'Thursday', 'helix' ),
	__( 'Friday', 'helix' ),
	__( 'Saturday', 'helix' ),
];

export const kindOf = ( k ) => KINDS[ k ] || { label: k, short: k, icon: 'archive', help: '' };
export const statusOf = ( s ) => STATUS[ s ] || { label: s, tone: 'neutral', icon: 'circle-dot' };
