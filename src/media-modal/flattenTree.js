/**
 * SMCStylus Media Manager – Flattens the folder tree into a picker list.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * Flatten the folder tree into a depth-annotated option list for a
 * `<select>` dropdown: Root first, then children depth-first in tree
 * order, each label indented by depth.
 */

/**
 * One indentation step (em space) prefixed per depth level.
 *
 * @type {string}
 */
export const INDENT = ' ';

/**
 * Flatten a folder tree node into `{ id, depth, label }` options.
 *
 * @param {?Object} tree Root tree node (`{ id, name, children[] }`) or null.
 * @return {Array} Flattened options, empty when the tree is absent.
 */
export function flattenTree( tree ) {
	const options = [];

	const walk = ( node, depth ) => {
		if ( ! node || 'object' !== typeof node || undefined === node.id ) {
			return;
		}

		options.push( {
			id: node.id,
			depth,
			label: INDENT.repeat( depth ) + String( node.name ),
		} );

		( Array.isArray( node.children ) ? node.children : [] ).forEach(
			( child ) => walk( child, depth + 1 )
		);
	};

	walk( tree, 0 );

	return options;
}
