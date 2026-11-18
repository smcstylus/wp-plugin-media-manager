/**
 * SMCStylus Media Manager – Babel configuration for the JavaScript build and tests.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * Local Babel config: @wordpress/babel-preset-default, but with the CLASSIC
 * JSX runtime forced.
 *
 * Why: the preset hardcodes `@babel/plugin-transform-react-jsx` with
 * `runtime: 'automatic'`, which makes every built bundle import
 * `react/jsx-runtime` — externalized by wp-scripts to the `react-jsx-runtime`
 * script handle, which only exists in WP >= 6.6. This plugin's floor is
 * WP 6.5 ("Requires at least"), where such bundles would silently never
 * load. The classic runtime compiles JSX to `createElement(...)` /
 * `Fragment`, imported explicitly from `@wordpress/element` in every JSX
 * file, so the extracted dependency is the `wp-element` handle instead.
 *
 * How the override works: top-level `plugins` run BEFORE preset-provided
 * plugins, so this classic transform consumes all JSX first and the
 * preset's automatic-runtime transform then finds nothing to do. Both
 * webpack (babel-loader defers to this file) and Jest (babel-jest loads it
 * as the root config) go through here.
 */
module.exports = {
	presets: [ '@wordpress/babel-preset-default' ],
	plugins: [
		[
			'@babel/plugin-transform-react-jsx',
			{
				runtime: 'classic',
				pragma: 'createElement',
				pragmaFrag: 'Fragment',
			},
		],
	],
};
