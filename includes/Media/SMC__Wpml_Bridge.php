<?php
/**
 * SMCStylus Media Manager – Real WPML bridge, wired only when the 'wpml_current_language' filter is registered at boot.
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
 * Real WPML bridge, wired only when the 'wpml_current_language' filter is
 * registered at boot. Queries WPML's documented icl_translations schema
 * directly to restrict per-folder counts to the current language.
 */
final class SMC__Wpml_Bridge implements SMC__Wpml_Bridge_Interface {

	public function is_active(): bool {
		return true;
	}

	public function current_language(): string {
		return apply_filters( 'wpml_current_language', null ) ?? '';
	}

	public function cache_suffix(): string {
		return '_' . $this->current_language();
	}

	/**
	 * Re-runs the per-folder GROUP BY restricted to the current language.
	 * The input array is only a fallback for when the language is ''.
	 */
	public function filter_counts( array $counts ): array {
		global $wpdb;
		$lang = $this->current_language();
		// '' (no language) and 'all' (the admin's "All languages" view) count every attachment.
		if ( '' === $lang || 'all' === $lang ) {
			return $counts;
		}
		$icl  = $wpdb->prefix . 'icl_translations';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'SELECT i.folder_id, COUNT(*) AS cnt FROM ' . \SMC__Media_Manager\Database\SMC__Schema::items_table() . ' i
				 INNER JOIN ' . $wpdb->posts . " p ON p.ID = i.attachment_id AND p.post_type = 'attachment'
				 INNER JOIN $icl t ON t.element_id = i.attachment_id
					AND t.element_type = 'post_attachment' AND t.language_code = %s
				 GROUP BY i.folder_id",
				$lang
			)
		);
		$out  = [];
		foreach ( $rows as $row ) {
			$out[ (int) $row->folder_id ] = (int) $row->cnt;
		}
		return $out;
	}

	/**
	 * Other element_ids sharing the attachment's trid group in
	 * icl_translations. A NULL/missing trid means no group: empty array.
	 */
	public function trid_siblings( int $attachment_id ): array {
		global $wpdb;
		$icl  = $wpdb->prefix . 'icl_translations';
		$trid = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT trid FROM $icl WHERE element_id = %d AND element_type = 'post_attachment'",
				$attachment_id
			)
		);
		if ( null === $trid ) {
			return [];
		}
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT element_id FROM $icl
				 WHERE trid = %d AND element_type = 'post_attachment' AND element_id != %d
				 ORDER BY element_id ASC",
				$trid,
				$attachment_id
			)
		);
		return array_map( 'intval', $ids );
	}
}
