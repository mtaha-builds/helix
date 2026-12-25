/**
 * Labels and tones for content flags, AI-estimate bands and readability grades.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export const FLAGS = {
	empty: {
		label: __( 'Empty', 'helix' ),
		long: __( 'Published with no content', 'helix' ),
		tone: 'danger',
		kb: 'content.empty',
	},
	placeholder: {
		label: __( 'Placeholder', 'helix' ),
		long: __( 'Placeholder or dummy text', 'helix' ),
		tone: 'danger',
		kb: 'content.placeholder',
	},
	duplicate: {
		label: __( 'Near-duplicate', 'helix' ),
		long: __( 'Near-duplicate of another post', 'helix' ),
		tone: 'warning',
		kb: 'content.duplicate',
	},
	dup_title: {
		label: __( 'Duplicate title', 'helix' ),
		long: __( 'Title shared with another post', 'helix' ),
		tone: 'neutral',
		kb: 'content.dup_title',
	},
	thin: {
		label: __( 'Thin', 'helix' ),
		long: __( 'Thin content', 'helix' ),
		tone: 'warning',
		kb: 'content.thin',
	},
	stale: {
		label: __( 'Stale', 'helix' ),
		long: __( 'Possibly out of date', 'helix' ),
		tone: 'neutral',
		kb: 'content.stale',
	},
	readability: {
		label: __( 'Hard to read', 'helix' ),
		long: __( 'Low reading-ease score', 'helix' ),
		tone: 'warning',
		kb: 'content.readability',
	},
	long_sentences: {
		label: __( 'Long sentences', 'helix' ),
		long: __( 'Many long sentences', 'helix' ),
		tone: 'neutral',
		kb: 'content.long_sentences',
	},
	passive: {
		label: __( 'Passive voice', 'helix' ),
		long: __( 'Frequent passive voice', 'helix' ),
		tone: 'neutral',
		kb: 'content.passive',
	},
	headings: {
		label: __( 'Headings', 'helix' ),
		long: __( 'Heading structure problems', 'helix' ),
		tone: 'warning',
		kb: 'content.headings',
	},
	no_featured: {
		label: __( 'No image', 'helix' ),
		long: __( 'Missing featured image', 'helix' ),
		tone: 'neutral',
		kb: 'content.no_featured',
	},
	img_alt: {
		label: __( 'Missing alt', 'helix' ),
		long: __( 'Images without alt text', 'helix' ),
		tone: 'warning',
		kb: 'content.img_alt',
	},
	ai_possible: {
		label: __( 'Possibly machine-written', 'helix' ),
		long: __( 'Writing-style estimate: possible', 'helix' ),
		tone: 'info',
		kb: 'content.ai_style',
	},
	ai_likely: {
		label: __( 'Likely machine-written', 'helix' ),
		long: __( 'Writing-style estimate: likely', 'helix' ),
		tone: 'violet',
		kb: 'content.ai_style',
	},
};

/** Order used for "top problems" and filter chips (most serious first). */
export const FLAG_ORDER = [
	'empty',
	'placeholder',
	'duplicate',
	'img_alt',
	'thin',
	'headings',
	'readability',
	'dup_title',
	'no_featured',
	'stale',
	'long_sentences',
	'passive',
	'ai_likely',
	'ai_possible',
];

export const BANDS = {
	unlikely: { label: __( 'Unlikely', 'helix' ), tone: 'neutral' },
	possible: { label: __( 'Possible', 'helix' ), tone: 'info' },
	likely: { label: __( 'Likely', 'helix' ), tone: 'violet' },
	insufficient: { label: __( 'Not enough text', 'helix' ), tone: 'neutral' },
};

export const GRADES = {
	easy: __( 'Easy', 'helix' ),
	standard: __( 'Standard', 'helix' ),
	difficult: __( 'Difficult', 'helix' ),
	'very-difficult': __( 'Very difficult', 'helix' ),
	'n/a': __( 'Not scored', 'helix' ),
};

export const LANGS = {
	en: __( 'English', 'helix' ),
	fr: __( 'French', 'helix' ),
	other: __( 'Other or unknown', 'helix' ),
};

export const SIGNALS = {
	phrases: {
		label: __( 'Stock phrases', 'helix' ),
		help: __(
			'Phrases over-represented in machine-written text, per 1,000 words.',
			'helix'
		),
	},
	burstiness: {
		label: __( 'Even sentence lengths', 'helix' ),
		help: __(
			'Variation of sentence length (lower = more uniform). People usually vary more.',
			'helix'
		),
	},
	transitions: {
		label: __( 'Opening transitions', 'helix' ),
		help: __(
			'Share of sentences opening with "Moreover", "Furthermore", "De plus"…',
			'helix'
		),
	},
	uniform: {
		label: __( 'Uniform paragraphs', 'helix' ),
		help: __(
			'Variation of paragraph length (lower = more uniform).',
			'helix'
		),
	},
	triads: {
		label: __( 'Lists of three', 'helix' ),
		help: __(
			'"Fast, simple, and secure" patterns per 1,000 words.',
			'helix'
		),
	},
	punctuation: {
		label: __( 'Dashes and colons', 'helix' ),
		help: __(
			'Em-dashes plus half-weighted colons per 1,000 words.',
			'helix'
		),
	},
	lexical: {
		label: __( 'Low word variety', 'helix' ),
		help: __(
			'Moving-average type-token ratio over 100-word windows (lower = more repetitive).',
			'helix'
		),
	},
};

export const HEADING_ISSUES = {
	multiple_h1: __( 'More than one H1 in the content', 'helix' ),
	skipped_level: __( 'A heading level is skipped', 'helix' ),
	no_headings: __( '600+ words without a subheading', 'helix' ),
};

export function flagLabel( f ) {
	return FLAGS[ f ] ? FLAGS[ f ].label : f;
}

export function scoreTone( score ) {
	if ( score === null || score === undefined ) {
		return 'neutral';
	}
	if ( score >= 85 ) {
		return 'success';
	}
	return score >= 60 ? 'warning' : 'danger';
}

export function postsCount( n ) {
	return sprintf(
		/* translators: %s: number of posts */
		_n( '%s post', '%s posts', n, 'helix' ),
		Number( n || 0 ).toLocaleString()
	);
}

/**
 * Problems excluding the AI estimate, which is not a defect.
 *
 * @param {string[]} flags Flags.
 * @return {string[]} Problem flags.
 */
export function problemFlags( flags = [] ) {
	return flags.filter( ( f ) => f !== 'ai_possible' && f !== 'ai_likely' );
}
