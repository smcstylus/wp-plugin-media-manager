<?php
/**
 * SMCStylus Media Manager – Thin $wpdb gateway owning ALL SQL against the folders table.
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
 * Thin $wpdb gateway owning ALL SQL against the folders table.
 */
final class SMC__Folders_Table {

	/**
	 * Insert a folder row. Timestamps and creator are filled in here.
	 *
	 * @param array $data Column => value map (parent_id, name, relative_path, path_hash, status...).
	 * @return int New row id, or 0 on failure (e.g. a lost path_hash UNIQUE
	 *             race). 0 is the failure sentinel — never a valid folder id;
	 *             callers MUST check it, or a failed insert would alias the
	 *             synthetic Root.
	 */
	public function insert( array $data ): int {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$data = array_merge(
			[
				'created_by' => get_current_user_id(),
				'created_at' => $now,
				'updated_at' => $now,
			],
			$data
		);
		$result = $wpdb->insert( SMC__Schema::folders_table(), $data );
		if ( false === $result || $wpdb->insert_id <= 0 ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	public function get( int $id ): ?object {
		global $wpdb;
		$table = SMC__Schema::folders_table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/** @phpstan-impure */
	public function get_by_hash( string $path_hash ): ?object {
		global $wpdb;
		$table = SMC__Schema::folders_table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE path_hash = %s", $path_hash ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/** @return object[] */
	public function children( int $parent_id ): array {
		global $wpdb;
		$table = SMC__Schema::folders_table();
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE parent_id = %d ORDER BY name ASC", $parent_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	public function update( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( SMC__Schema::folders_table(), $data, [ 'id' => $id ] );
	}

	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( SMC__Schema::folders_table(), [ 'id' => $id ], [ '%d' ] );
	}

	public function bump_child_count( int $id, int $delta ): void {
		global $wpdb;
		$table = SMC__Schema::folders_table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET child_count = GREATEST( CAST( child_count AS SIGNED ) + %d, 0 ), updated_at = %s WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$delta,
				current_time( 'mysql', true ),
				$id
			)
		);
	}

	/** @return object[] All folder rows (id-indexed walks are done in PHP by callers). */
	public function all(): array {
		global $wpdb;
		$table = SMC__Schema::folders_table();
		return $wpdb->get_results( "SELECT * FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- no user input.
	}
}
