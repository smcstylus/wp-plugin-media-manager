<?php
/**
 * SMCStylus Media Manager – Inert bridge wired when WPML is absent: no language, no cache suffix, counts pass through untouched.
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
 * Inert bridge wired when WPML is absent: no language, no cache suffix,
 * counts pass through untouched.
 */
final class SMC__Null_Wpml_Bridge implements SMC__Wpml_Bridge_Interface {

	public function is_active(): bool {
		return false;
	}

	public function current_language(): string {
		return '';
	}

	public function cache_suffix(): string {
		return '';
	}

	public function filter_counts( array $counts ): array {
		return $counts;
	}

	public function trid_siblings( int $attachment_id ): array {
		return [];
	}
}
