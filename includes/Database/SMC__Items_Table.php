<?php
/**
 * SMCStylus Media Manager – Thin $wpdb gateway owning ALL SQL against the items table (attachment_id → folder_id index).
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Thin $wpdb gateway owning ALL SQL against the items table
 * (attachment_id → folder_id index).
 */
final class SMC__Items_Table {

	/**
	 * Upsert one attachment → folder mapping. REPLACE INTO: attachment_id
	 * is the primary key, so re-indexing overwrites the previous row.
	 */
	public function set( int $attachment_id, int $folder_id ): void {
		global $wpdb;
		$table = SMC__Schema::items_table();
		$wpdb->query(
			$wpdb->prepare(
				"REPLACE INTO {$table} ( attachment_id, folder_id ) VALUES ( %d, %d )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$attachment_id,
				$folder_id
			)
		);
	}

	/** @return int|null Folder id (0 = Root), or null when the attachment is not indexed. */
	public function get_folder_id( int $attachment_id ): ?int {
		global $wpdb;
		$table = SMC__Schema::items_table();
		$value = $wpdb->get_var(
			$wpdb->prepare( "SELECT folder_id FROM {$table} WHERE attachment_id = %d", $attachment_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return null === $value ? null : (int) $value;
	}

	/**
	 * Bulk attachment → folder lookup for one list-table page: a single
	 * prepared IN() query. Unindexed ids are simply absent from the result
	 * (callers fall back to get_folder_id() per miss).
	 *
	 * @param int[] $attachment_ids Attachment ids to look up.
	 * @return array<int, int> attachment_id => folder_id (0 = Root).
	 */
	public function get_folder_ids( array $attachment_ids ): array {
		if ( [] === $attachment_ids ) {
			return [];
		}
		global $wpdb;
		$table        = SMC__Schema::items_table();
		$ids          = array_map( 'intval', array_values( $attachment_ids ) );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare( "SELECT attachment_id, folder_id FROM {$table} WHERE attachment_id IN ({$placeholders}) ORDER BY attachment_id ASC", $ids ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is %d markers only.
		);
		$map = [];
		foreach ( $rows as $row ) {
			$map[ (int) $row->attachment_id ] = (int) $row->folder_id;
		}
		return $map;
	}

	public function delete( int $attachment_id ): void {
		global $wpdb;
		$wpdb->delete( SMC__Schema::items_table(), [ 'attachment_id' => $attachment_id ], [ '%d' ] );
	}

	/**
	 * Attachment count per folder. Joined to wp_posts so rows orphaned by a
	 * missed delete hook never inflate the tree badges.
	 *
	 * @return array<int,int> folder_id => attachment count.
	 */
	public function counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			'SELECT i.folder_id, COUNT(*) AS cnt FROM ' . SMC__Schema::items_table() . ' i
			 INNER JOIN ' . $wpdb->posts . " p ON p.ID = i.attachment_id
			 WHERE p.post_type = 'attachment'
			 GROUP BY i.folder_id"
		);
		$counts = [];
		foreach ( $rows as $row ) {
			$counts[ (int) $row->folder_id ] = (int) $row->cnt;
		}
		return $counts;
	}

	/** @return int[] Attachment ids indexed to this folder. */
	public function attachment_ids_in( int $folder_id ): array {
		global $wpdb;
		$table = SMC__Schema::items_table();
		$ids   = $wpdb->get_col(
			$wpdb->prepare( "SELECT attachment_id FROM {$table} WHERE folder_id = %d", $folder_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return array_map( 'intval', $ids );
	}

	public function folder_has_items( int $folder_id ): bool {
		global $wpdb;
		$table = SMC__Schema::items_table();
		return (bool) $wpdb->get_var(
			$wpdb->prepare( "SELECT attachment_id FROM {$table} WHERE folder_id = %d LIMIT 1", $folder_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}
}
