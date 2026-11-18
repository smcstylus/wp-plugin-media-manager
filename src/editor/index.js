/**
 * SMCStylus Media Manager – Block editor entry.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * Block Editor entry.
 *
 * Registers the shared folders store and installs the apiFetch middleware
 * that routes Gutenberg's direct REST uploads (drag into an Image block,
 * media placeholder uploads — plain POST /wp/v2/media, no plupload) into
 * the store's target folder via the X-SMC-Media-Manager-Folder header.
 *
 * The target folder is only ever set from the media-modal UI; when that UI
 * is disabled (kill-switch) or never touched, the getter stays null and the
 * middleware forwards every request untouched.
 */
import apiFetch from '@wordpress/api-fetch';
import { select } from '@wordpress/data';

import { registerFoldersStore, STORE_NAME } from '../store';
import { createFolderHeaderMiddleware } from './folderHeaderMiddleware';

registerFoldersStore();

// Double-install guard: apiFetch middleware has no dedupe, so a re-evaluated
// bundle must not stack a second (harmless but wasteful) middleware.
if ( ! window.SMC__MediaManagerFolderMiddlewareInstalled ) {
	window.SMC__MediaManagerFolderMiddlewareInstalled = true;

	apiFetch.use(
		createFolderHeaderMiddleware(
			() => select( STORE_NAME )?.getTargetFolder?.()
		)
	);
}
