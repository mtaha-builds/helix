/**
 * Labels shared by the accessibility fixes screens.
 */
import { __ } from '@wordpress/i18n';

export const SUGGESTION_SOURCES = {
	library: __( 'Media library alt', 'helix' ),
	figcaption: __( 'Caption under the image', 'helix' ),
	caption: __( 'Media caption', 'helix' ),
	description: __( 'Media description', 'helix' ),
	title: __( 'Media title', 'helix' ),
	filename: __( 'File name', 'helix' ),
	heading: __( 'Nearest heading', 'helix' ),
};

export const IMAGE_STATUS = {
	missing: { label: __( 'No alt text', 'helix' ), tone: 'warning', icon: 'alert-triangle' },
	empty: { label: __( 'Empty alt (decorative?)', 'helix' ), tone: 'neutral', icon: 'help-circle' },
	fixed: { label: __( 'Saved', 'helix' ), tone: 'success', icon: 'check-circle' },
	decorative: { label: __( 'Decorative', 'helix' ), tone: 'info', icon: 'eye-off' },
	ignored: { label: __( 'Ignored', 'helix' ), tone: 'neutral', icon: 'minus-circle' },
};

export const META_SOURCES = {
	sentence: __( 'One sentence from the page', 'helix' ),
	sentences: __( 'Two sentences from the page', 'helix' ),
	shortened: __( 'A sentence from the page, shortened', 'helix' ),
};

export const TITLE_SOURCES = {
	title_site: __( 'Title with site name', 'helix' ),
	title_term: __( 'Title with category', 'helix' ),
	title_current: __( 'Current title', 'helix' ),
	title_main_part: __( 'Main part of the title', 'helix' ),
	title_shortened: __( 'Title, shortened', 'helix' ),
	title_heading: __( 'Title with a heading from the page', 'helix' ),
	heading: __( 'A heading from the page', 'helix' ),
};

export const FLESCH_BANDS = {
	easy: { label: __( 'Easy to read', 'helix' ), tone: 'success' },
	fair: { label: __( 'Fairly easy', 'helix' ), tone: 'info' },
	difficult: { label: __( 'Difficult', 'helix' ), tone: 'warning' },
	very_difficult: { label: __( 'Very difficult', 'helix' ), tone: 'danger' },
};

export const IMPACT_TONES = { critical: 'danger', serious: 'orange', moderate: 'warning', minor: 'neutral' };

export const BUILT_IN = __( 'Built-in suggestions, no AI service', 'helix' );
