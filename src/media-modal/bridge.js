/**
 * SMCStylus Media Manager – React to Backbone bridge for the media modal.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * React <-> Backbone treaty for the media modal.
 *
 * Two independent installers, both executed once at media-modal entry load,
 * both governed by the same kill-switch (`SMC__MediaManagerConfig.modalUi`)
 * and both silently degrading to stock behavior when anything is missing:
 *
 *  1. installMediaModalBridge(): subclass-and-reassign
 *     wp.media.view.AttachmentsBrowser so every browser view (editor modal,
 *     featured-image modal, upload.php grid) grows a React-rendered folder
 *     filter in its toolbar.
 *  2. installUploaderTargetWiring(): patch wp.Uploader.prototype.init to
 *     bind plupload's BeforeUpload, attaching the target folder from the
 *     shared store as a multipart param the server-side upload router reads.
 */
import { select } from '@wordpress/data';
import { createElement, createRoot } from '@wordpress/element';

import { STORE_NAME } from '../store';
import { shouldActivateBridge, shouldPatchUploader } from './bridgeGuard';
import FolderFilter from './FolderFilter';

/**
 * Multipart param read by SMC__Upload_Dir_Router (::FIELD) on the
 * async-upload.php / media-new.php ingress.
 *
 * @type {string}
 */
const TARGET_FIELD = 'smc__media_manager_target_folder';

/**
 * Subclass wp.media.view.AttachmentsBrowser and reassign it in place, so
 * every subsequent `new wp.media.view.AttachmentsBrowser()` (core frames
 * look the class up at construction time) gets the folder filter.
 *
 * @param {Window} win Window to install on (injectable for tests).
 * @return {boolean} Whether the bridge installed.
 */
export function installMediaModalBridge( win = window ) {
	try {
		if ( ! shouldActivateBridge( win ) ) {
			return false;
		}

		const view = win.wp.media.view;

		// Double-install guard: Backbone's extend() copies static properties
		// onto the subclass, so a re-evaluated entry sees the flag through
		// the already-reassigned class (and through any later subclasses).
		if ( view.AttachmentsBrowser.smc__folderFilterBridged ) {
			return false;
		}

		const Original = view.AttachmentsBrowser;

		view.AttachmentsBrowser = Original.extend( {
			createToolbar() {
				Original.prototype.createToolbar.apply( this, arguments );
				try {
					this.smc__mountFolderFilter();
				} catch ( e ) {
					// Silent degradation — stock modal keeps working.
				}
			},

			smc__mountFolderFilter() {
				if ( this.smc__root || ! this.toolbar?.el ) {
					return;
				}

				const mount = document.createElement( 'div' );
				mount.className = 'smc__media-manager__modal-filter';

				// Prefer the toolbar's secondary section (where core puts
				// its filter dropdowns); its el survives re-attachment with
				// children intact. Fall back to the toolbar root.
				const host = this.toolbar.secondary?.el || this.toolbar.el;
				host.appendChild( mount );

				this.smc__root = createRoot( mount );
				this.smc__root.render(
					<FolderFilter collection={ this.collection } />
				);
			},

			// wp.media views do NOT emit a 'dispose' event — dispose() is a
			// plain method on wp.media.View, so overriding it is the only
			// reliable teardown hook. Unmount React exactly when the view is
			// torn down (repeated modal opens must not leak roots).
			dispose() {
				if ( this.smc__root ) {
					try {
						this.smc__root.unmount();
					} catch ( e ) {
						// Never let React teardown break Backbone teardown.
					}
					this.smc__root = null;
				}
				return Original.prototype.dispose.apply( this, arguments );
			},
		} );

		view.AttachmentsBrowser.smc__folderFilterBridged = true;

		return true;
	} catch ( e ) {
		// Silent degradation — the stock modal stays untouched.
		return false;
	}
}

/**
 * Patch wp.Uploader.prototype.init (once — see shouldPatchUploader) so every
 * plupload instance attaches/removes the target-folder multipart param right
 * before each upload, reading the CURRENT store value at upload time.
 *
 * @param {Window} win Window to install on (injectable for tests).
 * @return {boolean} Whether the wiring installed.
 */
export function installUploaderTargetWiring( win = window ) {
	try {
		if ( ! shouldPatchUploader( win ) ) {
			return false;
		}

		const proto = win.wp.Uploader.prototype;
		const originalInit = proto.init;

		proto.init = function () {
			if ( originalInit ) {
				originalInit.apply( this, arguments );
			}
			try {
				this.uploader.bind( 'BeforeUpload', ( up ) => {
					try {
						const target = select(
							STORE_NAME
						)?.getTargetFolder?.();
						const params = up.settings.multipart_params || {};

						if (
							null !== target &&
							undefined !== target &&
							target >= 0
						) {
							params[ TARGET_FIELD ] = String( target );
						} else {
							delete params[ TARGET_FIELD ];
						}

						up.settings.multipart_params = params;
					} catch ( e ) {
						// Silent degradation — upload proceeds untargeted.
					}
				} );
			} catch ( e ) {
				// Silent degradation — uploader keeps stock behavior.
			}
		};

		proto.smc__targetFolderPatched = true;

		return true;
	} catch ( e ) {
		return false;
	}
}
