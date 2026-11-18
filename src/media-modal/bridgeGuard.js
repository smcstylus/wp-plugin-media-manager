/**
 * SMCStylus Media Manager – Guard for the media modal bridge.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * Pure activation predicates for the media-modal Backbone bridge.
 *
 * Extracted from bridge.js so the guard logic is unit-testable without
 * faking wp.media in jsdom. Both guards implement the kill-switch: an
 * explicit `modalUi: false` in the config global disables everything,
 * while a MISSING config global counts as enabled (the config is inlined
 * before this bundle's handle, so absence means a degraded page — the
 * wp.* checks below still decide).
 */

/**
 * Whether the config global on the given window enables the modal UI.
 *
 * @param {?Object} win Window-like object.
 * @return {boolean} False only for an explicit `modalUi: false`.
 */
function modalUiEnabled( win ) {
	return win.SMC__MediaManagerConfig?.modalUi !== false;
}

/**
 * Whether the AttachmentsBrowser subclass-and-reassign bridge may install.
 *
 * @param {?Object} win Window-like object (injectable for tests).
 * @return {boolean} True when the bridge should activate.
 */
export function shouldActivateBridge( win ) {
	return (
		!! win &&
		modalUiEnabled( win ) &&
		!! win.wp?.media?.view?.AttachmentsBrowser
	);
}

/**
 * Whether the wp.Uploader BeforeUpload wiring may install. Refuses when a
 * previous evaluation already patched the prototype (double-patch guard —
 * the flag is set by installUploaderTargetWiring()).
 *
 * @param {?Object} win Window-like object (injectable for tests).
 * @return {boolean} True when the uploader patch should install.
 */
export function shouldPatchUploader( win ) {
	return (
		!! win &&
		modalUiEnabled( win ) &&
		!! win.wp?.Uploader?.prototype &&
		! win.wp.Uploader.prototype.smc__targetFolderPatched
	);
}
