<?php
/**
 * SMCStylus Media Manager – WPML integration seam (null-object pattern).
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Media;

defined( 'ABSPATH' ) || exit;

/**
 * WPML integration seam (null-object pattern). Callers never test for
 * WPML — they always call the bridge wired as service 'wpml_bridge'.
 */
interface SMC__Wpml_Bridge_Interface {
	public function is_active(): bool;
	/** Current admin language code ('' when WPML absent). */
	public function current_language(): string;
	/** Cache-key suffix, e.g. '_ro' or '' — used by the tree service. */
	public function cache_suffix(): string;
	/**
	 * Restrict a counts query to the current language. Receives/returns
	 * the array<int folder_id, int count>; the null bridge returns input.
	 */
	public function filter_counts( array $counts ): array;
	/**
	 * Attachment IDs of the other-language translations in the same trid group.
	 * Empty array when WPML is absent or the attachment has no translations.
	 *
	 * @return int[]
	 */
	public function trid_siblings( int $attachment_id ): array;
}
