/**
 * SMCStylus Media Manager – ApiFetch middleware factory for Gutenberg direct REST uploads.
 *
 * Gutenberg uploads dropped/selected files straight to POST /wp/v2/media
 * via apiFetch (no plupload involved), so the multipart target-folder param
 * never applies there. This middleware attaches the X-SMC-Media-Manager-Folder
 * header instead; the server-side SMC__Upload_Dir_Router reads it on the
 * REST ingress path and routes the upload after its own capability +
 * folder-validation gate.
 *
 * The target-folder getter is injected so the middleware is pure and
 * unit-testable without a registered store.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */
const HEADER = 'X-SMC-Media-Manager-Folder';

/**
 * Build the middleware.
 *
 * @param {Function} getTargetFolder Returns the current target folder id
 *                                   (int >= 0) or null/undefined for the
 *                                   default upload location.
 * @return {Function} apiFetch middleware `( options, next ) => result`.
 */
export function createFolderHeaderMiddleware( getTargetFolder ) {
	return ( options, next ) => {
		try {
			const isMediaPost =
				'POST' === options.method &&
				'string' === typeof options.path &&
				options.path.startsWith( '/wp/v2/media' );

			if ( isMediaPost ) {
				const target = getTargetFolder();

				if ( null !== target && undefined !== target && target >= 0 ) {
					options.headers = {
						...options.headers,
						[ HEADER ]: String( target ),
					};
				}
			}
		} catch ( error ) {
			// Silent degradation — never break an upload over folder routing.
		}

		return next( options );
	};
}
