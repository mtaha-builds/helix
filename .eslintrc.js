/**
 * ESLint config for the admin app.
 *
 * @wordpress/* packages are provided by WordPress at runtime (wp.element, wp.i18n, …) and
 * mapped to externals by @wordpress/scripts, so they are intentionally not listed as
 * package.json dependencies.
 */
module.exports = {
	root: true,
	extends: [ 'plugin:@wordpress/eslint-plugin/recommended' ],
	rules: {
		'import/no-extraneous-dependencies': 'off',
	},
	settings: {
		'import/core-modules': [
			'@wordpress/element',
			'@wordpress/i18n',
			'@wordpress/api-fetch',
			'@wordpress/url',
		],
	},
};
