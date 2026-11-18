<?php
/**
 * SMCStylus Media Manager – Thin $wpdb gateway owning ALL SQL against the operations table (long-running operation progress rows, addressed by UUID).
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
 * Thin $wpdb gateway owning ALL SQL against the operations table
 * (long-running operation progress rows, addressed by UUID).
 */
final class SMC__Operations_Table {

	/**
	 * Insert a new operation row and return its UUID. The row starts in
	 * status `in_progress` — an operation exists only once it is running.
	 *
	 * $operation_id lets a caller supply a pre-generated UUID: the move
	 * engine must hold its folder locks under the operation id BEFORE any
	 * row exists (locks-first ordering), so the id is minted before create().
	 * total_items is immutable after this call — ON PURPOSE: callers must
	 * classify first and pass an exact total; there is no setter.
	 *
	 * Returns '' (empty-string sentinel — never a valid UUID) when the
	 * insert fails: callers MUST treat '' as "no operation row exists".
	 * Defensive path, code-inspected (no insert failure is reproducible
	 * under the test harness).
	 */
	public function create( string $type, int $total = 0, ?string $operation_id = null ): string {
		global $wpdb;
		$operation_id = $operation_id ?? wp_generate_uuid4();
		$result       = $wpdb->insert(
			SMC__Schema::operations_table(),
			[
				'operation_id'   => $operation_id,
				'operation_type' => $type,
				'user_id'        => get_current_user_id(),
				'total_items'    => $total,
				'status'         => 'in_progress',
				'created_at'     => current_time( 'mysql', true ),
			]
		);
		if ( false === $result || $wpdb->insert_id <= 0 ) {
			return '';
		}
		return $operation_id;
	}

	public function get( string $operation_id ): ?object {
		global $wpdb;
		$table = SMC__Schema::operations_table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE operation_id = %s", $operation_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * The most recent value-safe operation headers, newest first.
	 *
	 * @return object[] Up to $limit operation headers.
	 */
	public function latest( int $limit = 50 ): array {
		return $this->report_rows( $limit );
	}

	/**
	 * Most recent operation still owned by a runner.
	 *
	 * Both active statuses are included so a page refresh keeps monitoring a
	 * cancellation while already-claimed work drains to a terminal state.
	 */
	public function latest_active( string $type = '' ): ?object {
		global $wpdb;
		$table = SMC__Schema::operations_table();
		$where = "status IN ('in_progress','cancel_requested')";
		$args  = [];
		if ( '' !== $type ) {
			$where .= ' AND operation_type = %s';
			$args[] = $type;
		}
		$sql = "SELECT operation_id, operation_type, user_id, total_items, done_items,
			failed_items, status, created_at, completed_at
			FROM {$table} WHERE {$where}
			ORDER BY created_at DESC, id DESC LIMIT 1";
		return [] === $args
			? $wpdb->get_row( $sql ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed internal query.
			: $wpdb->get_row( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is internal; type is prepared.
	}

	/**
	 * Value-safe operation headers for operational reports.
	 *
	 * @return object[] Up to $limit rows, newest first.
	 */
	public function report_rows( int $limit = 50, string $status = '', string $type = '' ): array {
		global $wpdb;
		$table = SMC__Schema::operations_table();
		$where = [];
		$args  = [];
		if ( '' !== $status ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		if ( '' !== $type ) {
			$where[] = 'operation_type = %s';
			$args[]  = $type;
		}
		$sql    = "SELECT operation_id, operation_type, user_id, total_items, done_items,
			failed_items, status, created_at, completed_at
			FROM {$table}";
		$sql   .= [] === $where ? '' : ' WHERE ' . implode( ' AND ', $where );
		$sql   .= ' ORDER BY created_at DESC, id DESC LIMIT %d';
		$args[] = max( 1, min( 500, $limit ) );
		return $wpdb->get_results(
			$wpdb->prepare( $sql, $args ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal; all values are prepared.
		);
	}

	/** Progress is monotonic across overlapping REST/AS/Cron workers. */
	public function update_progress( string $operation_id, int $done, int $failed ): void {
		global $wpdb;
		$table = SMC__Schema::operations_table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET done_items = GREATEST(done_items, %d), failed_items = GREATEST(failed_items, %d)
				 WHERE operation_id = %s",
				max( 0, $done ),
				max( 0, $failed ),
				$operation_id
			)
		);
	}

	/**
	 * Terminal transition: `completed` or `failed`, stamping completed_at.
	 */
	public function finish( string $operation_id, string $status ): void {
		global $wpdb;
		$wpdb->update(
			SMC__Schema::operations_table(),
			[
				'status'       => $status,
				'completed_at' => current_time( 'mysql', true ),
			],
			[ 'operation_id' => $operation_id ]
		);
	}

	/**
	 * Request cancellation without racing a worker's terminal transition.
	 * Repeated requests while already cancelling are idempotent.
	 */
	public function request_cancel( string $operation_id ): bool {
		global $wpdb;
		$table   = SMC__Schema::operations_table();
		$changed = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'cancel_requested'
				 WHERE operation_id = %s AND status = 'in_progress'",
				$operation_id
			)
		);
		if ( 1 === $changed ) {
			return true;
		}
		$current = $this->get( $operation_id );
		return null !== $current && 'cancel_requested' === (string) $current->status;
	}

	/**
	 * Terminal compare-and-swap used by overlapping workers. Only the
	 * worker that still observes $expected_status may close the operation.
	 */
	public function finish_if_status( string $operation_id, string $expected_status, string $final_status ): bool {
		global $wpdb;
		$table = SMC__Schema::operations_table();
		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, completed_at = %s
				 WHERE operation_id = %s AND status = %s",
				$final_status,
				current_time( 'mysql', true ),
				$operation_id,
				$expected_status
			)
		);
	}

	public function set_payload( string $operation_id, array $payload ): bool {
		global $wpdb;
		$encoded = wp_json_encode( $payload );
		if ( ! is_string( $encoded ) ) {
			return false;
		}
		$result = $wpdb->update(
			SMC__Schema::operations_table(),
			[ 'payload' => $encoded ],
			[ 'operation_id' => $operation_id ]
		);
		return false !== $result;
	}

	/**
	 * Retention: delete finished operations (completed, cancelled, rolled back,
	 * failed) that ended more than $days days ago, together with their journal
	 * rows. Running operations, the one the latest reconciliation report points
	 * to ($keep_operation_id) and the url map are never touched; a newer
	 * operation's rollback only reads its own journal rows, so it is unaffected.
	 * Works in batches so one call never holds a long lock.
	 *
	 * @return int Operations deleted.
	 */
	public function purge_finished( int $days, string $keep_operation_id = '', int $batch = 200, int $max_batches = 10 ): int {
		if ( $days <= 0 ) {
			return 0;
		}
		global $wpdb;
		$operations = SMC__Schema::operations_table();
		$journal    = SMC__Schema::journal_table();
		$cutoff     = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		$purged     = 0;

		for ( $round = 0; $round < $max_batches; ++$round ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT operation_id FROM {$operations}
					 WHERE status IN ('completed','cancelled','rolled_back','failed')
					 AND completed_at IS NOT NULL AND completed_at < %s AND operation_id <> %s
					 ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$cutoff,
					$keep_operation_id,
					$batch
				)
			);
			if ( [] === $ids ) {
				break;
			}
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$journal} WHERE operation_id IN ({$placeholders})", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare 
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$operations} WHERE operation_id IN ({$placeholders})", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare 
			$purged += count( $ids );
			if ( count( $ids ) < $batch ) {
				break;
			}
		}
		return $purged;
	}
}
