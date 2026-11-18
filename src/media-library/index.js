/**
 * SMCStylus Media Manager – Media Library entry.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * Media Library entry.
 *
 * Registers the shared folders store, then mounts the folder tree sidebar
 * into the `#smc__media-manager-root` container printed by SMC__Assets.
 */
import { createElement, createRoot } from '@wordpress/element';

import { registerFoldersStore } from '../store';
import App from './App';
import { positionMediaLayout } from './positionMediaLayout';
import './style.scss';

registerFoldersStore();

function mount() {
	const rootElement = document.getElementById( 'smc__media-manager-root' );
	if ( ! rootElement ) {
		return;
	}
	positionMediaLayout( rootElement );
	createRoot( rootElement ).render( <App /> );
}

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
