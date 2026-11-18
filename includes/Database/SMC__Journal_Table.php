<?php
/**
 * SMCStylus Media Manager – Thin $wpdb gateway owning all SQL against the operation journal table.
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
 * Thin $wpdb gateway owning all SQL against the operation journal table.
 *
 * One row per operation item. Move rows identify attachments; rewrite rows
 * identify database targets through stable labels and may have no attachment.
 * This table is the crash-safety backbone: no filesystem or DB mutation may
 * happen before a row carries its rollback snapshot (payload), and file
 * sources are deleted only after the row has passed `verified` + `db_updated`.
 *
 * `claim_batch()` is the concurrency primitive — the guarded UPDATE is the
 * mutex (InnoDB row locks make a double-claim impossible), the follow-up
 * SELECT returns exactly the rows this token won.
 */
final class SMC__Journal_Table {

	public const STATUS_PENDING     = 'pending';
	public const STATUS_CLAIMED     = 'claimed';
	public const STATUS_COPIED      = 'copied';
	public const STATUS_VERIFIED    = 'verified';
	public const STATUS_DB_UPDATED  = 'db_updated';
	public const STATUS_COMPLETED   = 'completed';
	public const STATUS_FAILED      = 'failed';
	public const STATUS_ROLLED_BACK = 'rolled_back';
	public const STATUS_SKIPPED     = 'skipped';

	/** Statuses that end a row's lifecycle and stamp completed_at. */
	private const TERMINAL_STATUSES = [
		self::STATUS_COMPLETED,
		self::STATUS_FAILED,
		self::STATUS_ROLLED_BACK,
		self::STATUS_SKIPPED,
	];

	/**
	 * Insert a journal row in status `pending`.
	 *
	 * @return int New row id, or 0 on failure. 0 is the failure sentinel —
	 *             never a valid journal id; callers MUST check it (same
	 *             discipline as the v0.5 gateways).
	 */
	public function insert_row( string $operation_id, ?int $attachment_id, string $source, string $destination ): int {
		global $wpdb;
		$result = $wpdb->insert(
			SMC__Schema::journal_table(),
			[
				'operation_id'              => $operation_id,
				'attachment_id'             => $attachment_id,
				'source_relative_path'      => $source,
				'destination_relative_path' => $destination,
				'status'                    => self::STATUS_PENDING,
				'created_at'                => current_time( 'mysql', true ),
			]
		);
		if ( false === $result || $wpdb->insert_id <= 0 ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Insert one terminal, value-safe reconciliation finding.
	 */
	public function insert_report_row( string $operation_id, ?int $attachment_id, string $path, string $error_code ): int {
		global $wpdb;
		$result = $wpdb->insert(
			SMC__Schema::journal_table(),
			[
				'operation_id'         => $operation_id,
				'attachment_id'        => $attachment_id,
				'source_relative_path' => $path,
				'status'               => self::STATUS_SKIPPED,
				'error_code'           => $error_code,
				'created_at'           => current_time( 'mysql', true ),
				'completed_at'         => current_time( 'mysql', true ),
			]
		);
		return false === $result || $wpdb->insert_id <= 0 ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Atomically claim up to $limit rows of an operation for one driver
	 * request. The UPDATEs are the mutex (InnoDB row locks): rows still
	 * `pending` are taken, PLUS rows stranded at ANY intermediate status
	 * (`claimed`, `copied`, `verified`, `db_updated`) whose claim went stale
	 * (claimed_at older than `smc__media_manager_stale_claim_seconds`,
	 * default 600). Two UPDATEs on purpose: the stale branch must NOT
	 * overwrite the recorded status — it is the state machine's RESUME
	 * point — so it only refreshes claim_token + claimed_at. Re-claiming
	 * stale rows of the SAME operation is safe because every engine step is
	 * idempotent/resumable and sources survive every pre-delete state; a
	 * request that died mid-drive therefore cannot wedge the operation
	 * forever. This is the shared runner's stale-claim reaper.
	 *
	 * Callers mint a FRESH UUID per claim call — tokens are never reused.
	 *
	 * @return object[] Full row objects won by $claim_token.
	 */
	public function claim_batch( string $operation_id, string $claim_token, int $limit ): array {
		global $wpdb;
		$table      = SMC__Schema::journal_table();
		$operations = SMC__Schema::operations_table();

		$stale_seconds = (int) apply_filters( 'smc__media_manager_stale_claim_seconds', 600 );
		$stale_cutoff  = gmdate( 'Y-m-d H:i:s', time() - $stale_seconds );
		$now           = current_time( 'mysql', true );

		// Fresh work: pending → claimed under this token. Candidates come
		// from a plain SELECT (joined to the operation so a cancelled or
		// finished operation yields nothing) and the UPDATE re-checks
		// `status = 'pending'`: of two workers that picked the same ids, the
		// row lock lets exactly one UPDATE match each row. A multi-table
		// UPDATE ... LIMIT would be rejected by MySQL (error 1221), so the
		// claim stays on portable single-table statements.
		$candidate_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT journal.id FROM {$table} AS journal
				INNER JOIN {$operations} AS operation
					ON operation.operation_id = journal.operation_id
				WHERE journal.operation_id = %s AND journal.status = 'pending'
				AND operation.status = 'in_progress'
				ORDER BY journal.id ASC
				LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$operation_id,
				$limit
			)
		);
		$claimed_fresh = 0;
		if ( [] !== $candidate_ids ) {
			$claimed_fresh = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table}
					SET status = 'claimed', claim_token = %s, claimed_at = %s
					WHERE id IN (" . implode( ',', array_map( 'intval', $candidate_ids ) ) . ")
					AND operation_id = %s AND status = 'pending'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$claim_token,
					$now,
					$operation_id
				)
			);
		}

		// Stale intermediates: token + claimed_at ONLY — the status stays,
		// the engine resumes each row from exactly where it stranded. Rows
		// claimed by the UPDATE above carry claimed_at = $now and can never
		// match the stale cutoff. The UPDATE repeats the stale test, so a row
		// re-claimed by another worker in between is not taken twice.
		$remaining = $limit - $claimed_fresh;
		if ( $remaining > 0 ) {
			$stale_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$table}
					WHERE operation_id = %s
					AND status IN ('claimed','copied','verified','db_updated')
					AND claimed_at < %s
					ORDER BY id ASC
					LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$operation_id,
					$stale_cutoff,
					$remaining
				)
			);
			if ( [] !== $stale_ids ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table}
						SET claim_token = %s, claimed_at = %s
						WHERE id IN (" . implode( ',', array_map( 'intval', $stale_ids ) ) . ")
						AND operation_id = %s
						AND status IN ('claimed','copied','verified','db_updated')
						AND claimed_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$claim_token,
						$now,
						$operation_id,
						$stale_cutoff
					)
				);
			}
		}

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE operation_id = %s AND claim_token = %s
				AND status IN ('claimed','copied','verified','db_updated')
				ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$operation_id,
				$claim_token
			)
		);
	}

	/**
	 * Close work that has not started after cancellation. Claimed and
	 * intermediate rows are deliberately untouched: their current worker
	 * must either finish safely or become stale and be resumed.
	 */
	public function cancel_pending( string $operation_id ): int {
		global $wpdb;
		$table = SMC__Schema::journal_table();
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET status = 'skipped', error_code = 'smc__operation_cancelled',
				     completed_at = %s
				 WHERE operation_id = %s AND status = 'pending'",
				current_time( 'mysql', true ),
				$operation_id
			)
		);
	}

	/**
	 * Transition a row's status. Terminal statuses (completed, failed,
	 * rolled_back, skipped) also stamp completed_at; error_code is written
	 * only when provided, so a later transition never erases it.
	 */
	public function set_status( int $row_id, string $status, ?string $error_code = null ): void {
		global $wpdb;
		$data = [ 'status' => $status ];
		if ( in_array( $status, self::TERMINAL_STATUSES, true ) ) {
			$data['completed_at'] = current_time( 'mysql', true );
		}
		if ( null !== $error_code ) {
			$data['error_code'] = $error_code;
		}
		$wpdb->update( SMC__Schema::journal_table(), $data, [ 'id' => $row_id ] );
	}

	/** Write the rollback snapshot. MUST happen before any mutation. */
	public function set_payload( int $row_id, array $payload ): bool {
		global $wpdb;
		$encoded = wp_json_encode( $payload );
		if ( ! is_string( $encoded ) ) {
			return false;
		}
		$result = $wpdb->update(
			SMC__Schema::journal_table(),
			[ 'payload' => $encoded ],
			[ 'id' => $row_id ]
		);
		return false !== $result;
	}

	/** @return array Decoded payload; [] when null, empty, or invalid JSON. */
	public function get_payload( object $row ): array {
		if ( empty( $row->payload ) ) {
			return [];
		}
		$decoded = json_decode( (string) $row->payload, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	public function get( int $row_id ): ?object {
		global $wpdb;
		$table = SMC__Schema::journal_table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $row_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Existing planner rows keyed by stable target label, in one query.
	 *
	 * @param string[] $sources
	 * @return array<string,object>
	 */
	public function rows_by_operation_sources( string $operation_id, array $sources ): array {
		global $wpdb;
		$sources = array_values( array_filter( array_unique( array_map( 'strval', $sources ) ) ) );
		if ( [] === $sources ) {
			return [];
		}
		$table        = SMC__Schema::journal_table();
		$placeholders = implode( ',', array_fill( 0, count( $sources ), '%s' ) );
		$args         = array_merge( [ $operation_id ], $sources );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE operation_id = %s AND source_relative_path IN ({$placeholders}) ORDER BY id ASC",
				$args
			)
		);
		$by_source = [];
		foreach ( $rows as $row ) {
			$by_source[ (string) $row->source_relative_path ] ??= $row;
		}
		return $by_source;
	}

	/**
	 * Move already-reported findings of an earlier operation over to the current
	 * one, so a finding that is still true is not written again every run.
	 * Without $attachments only rows that carry no attachment (unregistered files) are adopted; with it (path =>
	 * attachment id, for missing files) a row is adopted when the path AND the attachment are the same.
	 *
	 * @param string[]                    $paths
	 * @param array<string,int|null>|null $attachments Attachment id each path is reported for.
	 * @return string[] The paths that were adopted.
	 */
	public function adopt_report_rows( string $from_operation_id, string $to_operation_id, array $paths, string $error_code, ?array $attachments = null ): array {
		global $wpdb;
		$paths = array_values( array_unique( array_map( 'strval', $paths ) ) );
		if ( [] === $paths || $from_operation_id === $to_operation_id ) {
			return [];
		}
		$table        = SMC__Schema::journal_table();
		$placeholders = implode( ',', array_fill( 0, count( $paths ), '%s' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The placeholders are generated from the length of the list.
				'SELECT id, source_relative_path, attachment_id FROM ' . $table . '
				 WHERE operation_id = %s AND error_code = %s' . ( null === $attachments ? ' AND attachment_id IS NULL' : '' ) . " AND source_relative_path IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( [ $from_operation_id, $error_code ], $paths )
			)
		);
		if ( null !== $attachments ) {
			$rows = array_values( array_filter( $rows, static fn ( object $row ): bool => (int) $row->attachment_id === (int) ( $attachments[ (string) $row->source_relative_path ] ?? 0 ) ) );
		}
		if ( [] === $rows ) {
			return [];
		}
		$ids = implode( ',', array_map( static fn ( object $row ): int => (int) $row->id, $rows ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET operation_id = %s WHERE id IN ({$ids}) AND operation_id = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer ids.
				$to_operation_id,
				$from_operation_id
			)
		);
		return array_map( static fn ( object $row ): string => (string) $row->source_relative_path, $rows );
	}

	/**
	 * Value-safe reconciliation rows for report exports.
	 *
	 * @return object[] Rows containing only attachment id, relative path,
	 *                  error code, and detection timestamp.
	 */
	public function reconciliation_rows( string $operation_id ): array {
		global $wpdb;
		$table = SMC__Schema::journal_table();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT attachment_id, source_relative_path, error_code, completed_at
				 FROM {$table}
				 WHERE operation_id = %s
				 AND error_code IN ('smc__reconcile_missing_file','smc__reconcile_unregistered_file')
				 ORDER BY source_relative_path ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$operation_id
			)
		);
	}

	/** @return object[] All journal rows of an operation, in insert order. */
	public function rows_for_operation( string $operation_id ): array {
		global $wpdb;
		$table = SMC__Schema::journal_table();
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE operation_id = %s ORDER BY id ASC", $operation_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * One page of an operation's rows for display: the columns a client may
	 * see and never the payload (rollback snapshots can be large).
	 *
	 * @return object[]
	 */
	public function rows_page( string $operation_id, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$table = SMC__Schema::journal_table();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, attachment_id, source_relative_path, destination_relative_path, status, error_code
				 FROM {$table} WHERE operation_id = %s ORDER BY id ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$operation_id,
				max( 1, $limit ),
				max( 0, $offset )
			)
		);
	}

	/**
	 * Ids of an operation's rows in any of the given statuses (no payloads).
	 *
	 * @param string[] $statuses
	 * @return int[]
	 */
	public function row_ids_with_status( string $operation_id, array $statuses ): array {
		global $wpdb;
		if ( [] === $statuses ) {
			return [];
		}
		$table        = SMC__Schema::journal_table();
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE operation_id = %s AND status IN ({$placeholders}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( [ $operation_id ], array_values( $statuses ) )
				)
			)
		);
	}

	/**
	 * Full rows of one status, a page at a time after a keyset id, so a large
	 * operation is never loaded into memory at once.
	 *
	 * @return object[]
	 */
	public function rows_with_status_after( string $operation_id, string $status, int $after_id, int $limit ): array {
		global $wpdb;
		$table = SMC__Schema::journal_table();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE operation_id = %s AND status = %s AND id > %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$operation_id,
				$status,
				max( 0, $after_id ),
				max( 1, $limit )
			)
		);
	}

	/** @return array<string,int> status => row count, single GROUP BY query. */
	public function counts_for_operation( string $operation_id ): array {
		global $wpdb;
		$table  = SMC__Schema::journal_table();
		$rows   = $wpdb->get_results(
			$wpdb->prepare( "SELECT status, COUNT(*) AS cnt FROM {$table} WHERE operation_id = %s GROUP BY status", $operation_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$counts = [];
		foreach ( $rows as $row ) {
			$counts[ (string) $row->status ] = (int) $row->cnt;
		}
		return $counts;
	}

	/**
	 * @param string[] $error_codes
	 * @return array<string,int>
	 */
	public function counts_by_error_code( string $operation_id, array $error_codes ): array {
		if ( [] === $error_codes ) {
			return [];
		}
		global $wpdb;
		$table        = SMC__Schema::journal_table();
		$placeholders = implode( ',', array_fill( 0, count( $error_codes ), '%s' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT error_code, COUNT(*) AS cnt
				 FROM {$table}
				 WHERE operation_id = %s AND error_code IN ({$placeholders})
				 GROUP BY error_code",
				array_merge( [ $operation_id ], array_values( $error_codes ) )
			)
		);
		$counts = [];
		foreach ( $rows as $row ) {
			$counts[ (string) $row->error_code ] = (int) $row->cnt;
		}
		return $counts;
	}

	public function set_rollback_status( int $row_id, string $status ): void {
		global $wpdb;
		$wpdb->update(
			SMC__Schema::journal_table(),
			[ 'rollback_status' => $status ],
			[ 'id' => $row_id ]
		);
	}
}
