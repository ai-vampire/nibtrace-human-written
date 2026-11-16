/**
 * ESLint flat config: the @wordpress/scripts defaults, plus the local folders that hold no
 * project code (the M0 spike's leftovers and generated output).
 */
const defaults = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	{
		ignores: [ 'spike/**', '**/.local/**', 'docs/**' ],
	},
	...defaults,
];
