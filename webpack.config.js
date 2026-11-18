/**
 * SMCStylus Media Manager – Webpack configuration for the admin bundles.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

module.exports = {
	...defaultConfig,
	entry: {
		'media-library': path.resolve( __dirname, 'src/media-library/index.js' ),
		'media-modal': path.resolve( __dirname, 'src/media-modal/index.js' ),
		editor: path.resolve( __dirname, 'src/editor/index.js' ),
		'thumbnail-regenerator': path.resolve( __dirname, 'src/thumbnail-regenerator/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'assets/build' ),
	},
};
