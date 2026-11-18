/**
 * SMCStylus Media Manager – Media modal entry.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

/**
 * Media Modal entry.
 *
 * Loads wherever core sets up the media modal (wp_enqueue_media): editor
 * screens, product pages, upload.php. Registers the shared folders store,
 * then installs the Backbone bridge (AttachmentsBrowser folder filter) and
 * the plupload target-folder wiring — both at module load, both no-ops when
 * the kill-switch (`SMC__MediaManagerConfig.modalUi === false`) is set or
 * wp.media / wp.Uploader are absent.
 *
 * Must stand alone: no imports from the media-library sources — shared code
 * goes through ../store only.
 */
import { registerFoldersStore } from '../store';
import {
	installMediaModalBridge,
	installUploaderTargetWiring,
} from './bridge';
import './style.scss';

registerFoldersStore();
installMediaModalBridge();
installUploaderTargetWiring();
