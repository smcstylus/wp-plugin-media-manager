/**
 * SMCStylus Media Manager – Turns a picked folder id into the filter query value shared by every picker.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * The one place that turns a picked folder id into the filter query value.
 * Shared by every picker surface (sidebar tree, media modal filter); the
 * list-view dropdown (PHP) emits the same values.
 *
 * Contract (server: SMC__Attachment_Query_Filter::parse_folder_param):
 *  - Root (0)      -> '0'            EXACT: files directly in the uploads
 *                                    root. '0:recursive' would collapse
 *                                    into "All folders", making the Root
 *                                    entry a duplicate of the All entry.
 *  - folder (N>0)  -> 'N:recursive'  subtree-inclusive, matching the
 *                                    total_count badges (a year folder's
 *                                    files live in its month subfolders).
 *  - All (-1)      -> handled by the callers (param unset / '-1'), never
 *                     routed through here.
 *
 * @param {number} folderId Selected folder id (>= 0).
 * @return {string} Query var value.
 */
export function folderFilterValue( folderId ) {
	return 0 === folderId ? '0' : `${ folderId }:recursive`;
}
