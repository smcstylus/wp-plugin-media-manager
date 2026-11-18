<?php
/**
 * SMCStylus Media Manager – $wpdb gateway for the 404→301 url map — the data layer of the safety net.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Rewrite;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Schema;

/**
 * $wpdb gateway for the 404→301 url map — the data layer of the safety net.
 *
 * One row per vacated path: old_path (keyed by old_path_hash UNIQUE) → the
 * path the file lives at NOW. Chains never grow beyond a single hop: every
 * record() first re-points existing rows whose new_path is the path being
 * vacated (A→B + move B→C collapses A→B into A→C), so lookup() is always
 * one query, never a walk.
 */
final class SMC__Url_Map_Repository {

	/**
	 * Highest mapping id whose reference rewrite has completed. Rewrite
	 * passes walk the mappings in id order, `MAX_PAIRS_PER_PASS` at a time,
	 * so the cursor is what lets successive passes reach every mapping.
	 */
	public const CURSOR_OPTION = 'smc__media_manager_rewrite_cursor';

	/**
	 * Record a move in the url map, keeping every mapping single-hop.
	 *
	 * Collapse order (each step depends on the previous one):
	 *  1. Chain collapse: existing rows pointing AT the vacated path follow
	 *     the file (single UPDATE — A→B becomes A→C when B moves to C).
	 *  2. Upsert own row keyed by old_path_hash (a re-move of the same
	 *     origin UPDATEs instead of inserting — the UNIQUE key stays honest).
	 *  3. Self-referential sweep binding the CURRENT $new_path: moving B→A
	 *     collapses A→B into A→A in step 1, and that row is keyed by
	 *     md5(A) — NOT md5(B) — so a sweep keyed on $old_path's hash would
	 *     miss it. Matching on new_path catches both the collapsed-to-self
	 *     row and a directly recorded no-op mapping.
	 *
	 * @return int Affected row id, or 0 on failure (house sentinel — never a
	 *             valid id). Also 0 when the mapping itself was self-
	 *             referential and therefore swept: no row remains to point at.
	 */
	public function record( int $attachment_id, string $old_path, string $new_path ): int {
		global $wpdb;
		$table = SMC__Schema::url_map_table();

		// 1) Chain collapse (single hop): rows pointing at the vacated path
		//    follow the file so no lookup ever needs a second hop. They change
		//    in place, so a rewrite cursor that already passed them rewinds.
		$this->rewind_before_rows_pointing_at( $old_path );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET new_path = %s WHERE new_path = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$new_path,
				$old_path
			)
		);

		// 2) Upsert own row by hash: a re-move of the same origin path
		//    updates the existing row (old_path_hash is UNIQUE).
		$hash        = md5( $old_path );
		$existing_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE old_path_hash = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$hash
			)
		);
		if ( $existing_id > 0 ) {
			$this->rewind_before( $existing_id );
			$wpdb->update(
				$table,
				[
					'attachment_id' => $attachment_id,
					'new_path'      => $new_path,
				],
				[ 'id' => $existing_id ]
			);
			$id = $existing_id;
		} else {
			$result = $wpdb->insert(
				$table,
				[
					'attachment_id' => $attachment_id,
					'old_path'      => $old_path,
					'old_path_hash' => $hash,
					'new_path'      => $new_path,
					'created_at'    => current_time( 'mysql', true ),
				]
			);
			$id = ( false === $result || $wpdb->insert_id <= 0 ) ? 0 : (int) $wpdb->insert_id;
		}

		// 3) Self-referential sweep — bind the CURRENT new_path (see docblock:
		//    the collapsed-to-self row belongs to a DIFFERENT old_path).
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE new_path = %s AND old_path = new_path", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$new_path
			)
		);

		if ( $old_path === $new_path ) {
			return 0; // Own mapping was a no-op and was swept — no row to report.
		}
		return $id;
	}

	/** Current path for a vacated one, or null when unmapped. */
	public function lookup( string $old_path ): ?string {
		global $wpdb;
		$table = SMC__Schema::url_map_table();
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT new_path FROM {$table} WHERE old_path_hash = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				md5( $old_path )
			)
		);
		return null === $value ? null : (string) $value;
	}

	/** Count a served redirect: hits+1, stamp last_hit_at. */
	public function record_hit( string $old_path ): void {
		global $wpdb;
		$table = SMC__Schema::url_map_table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET hits = hits + 1, last_hit_at = %s WHERE old_path_hash = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				current_time( 'mysql', true ),
				md5( $old_path )
			)
		);
	}

	/**
	 * Inverse of record()'s chain collapse — move-compensation support.
	 *
	 * record( id, old, new ) re-points every pre-existing A→old row onto
	 * the destination (A→new). When the move then FAILS, those rows aim at
	 * a path whose copies are about to be deleted — a previously-working
	 * 301 would decay into a 404 on every failed move. This re-points every
	 * mapping currently aimed at $vacated_new_path back to $restored_path
	 * (the again-live old location). The caller's own old→new row becomes
	 * self-referential here and must be swept via delete_for_paths().
	 */
	public function repoint( string $vacated_new_path, string $restored_path ): void {
		global $wpdb;
		$table = SMC__Schema::url_map_table();
		$this->rewind_before_rows_pointing_at( $vacated_new_path );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET new_path = %s WHERE new_path = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$restored_path,
				$vacated_new_path
			)
		);
	}

	/**
	 * Remove the mappings an operation created — rollback support.
	 *
	 * @param string[] $old_paths Origin paths whose rows must go.
	 */
	public function delete_for_paths( array $old_paths ): void {
		if ( [] === $old_paths ) {
			return;
		}
		global $wpdb;
		$table        = SMC__Schema::url_map_table();
		$hashes       = array_map( 'md5', array_values( $old_paths ) );
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE old_path_hash IN ({$placeholders})", $hashes ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is %s markers only.
		);
	}

	/** Total mapping rows (tests/ops UI). */
	public function count(): int {
		global $wpdb;
		$table = SMC__Schema::url_map_table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Delete mappings older than the configured retention window. */
	public function prune_older_than( int $days ): int {
		if ( $days <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table  = SMC__Schema::url_map_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			)
		);
	}

	/**
	 * Mappings for the reference rewriter, in id order, after a cursor.
	 *
	 * @param int $limit    Maximum rows (one rewrite pass).
	 * @param int $after_id Only rows with a greater id (the pass cursor).
	 * @return object[] Rows exposing id, old_path, new_path and attachment_id.
	 */
	public function mappings( int $limit = 50, int $after_id = 0 ): array {
		global $wpdb;
		$table = SMC__Schema::url_map_table();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, attachment_id, old_path, new_path FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				max( 0, $after_id ),
				max( 1, $limit )
			)
		);
	}

	/** Highest mapping id already covered by a completed rewrite pass. */
	public function cursor(): int {
		return max( 0, (int) get_option( self::CURSOR_OPTION, 0 ) );
	}

	/**
	 * Move the cursor forward after a pass — but only if nothing rewound it
	 * meanwhile ($expected is the cursor the pass started from).
	 */
	public function advance_cursor( int $expected, int $to ): void {
		if ( $this->cursor() === $expected && $to > $expected ) {
			update_option( self::CURSOR_OPTION, $to, false );
		}
	}

	/** Make sure mapping ids greater than $id are (again) covered by the next pass. */
	public function rewind_to( int $id ): void {
		if ( $this->cursor() > max( 0, $id ) ) {
			update_option( self::CURSOR_OPTION, max( 0, $id ), false );
		}
	}

	/** Rewind so that mapping $id itself is covered by the next pass. */
	private function rewind_before( int $id ): void {
		$this->rewind_to( $id - 1 );
	}

	/** An in-place change of rows pointing at $path invalidates earlier passes over them. */
	private function rewind_before_rows_pointing_at( string $path ): void {
		global $wpdb;
		$table = SMC__Schema::url_map_table();
		$first = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT MIN(id) FROM {$table} WHERE new_path = %s", $path ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( $first > 0 ) {
			$this->rewind_before( $first );
		}
	}
}
