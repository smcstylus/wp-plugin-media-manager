<?php
/**
 * SMCStylus Media Manager – Plans and applies serialized-safe reference rewrites in resumable chunks.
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

use SMC__Media_Manager\Database\SMC__Journal_Table;
use SMC__Media_Manager\Database\SMC__Operations_Table;
use SMC__Media_Manager\Operations\SMC__Operation_Locks;
use WP_Error;

/**
 * Plans and applies serialized-safe reference rewrites in resumable chunks.
 *
 * The operation has a strict phase barrier:
 *
 *   planning: keyset scan -> byte-exact journal snapshots -> fingerprint gate
 *   applying: atomic journal claims -> core API update -> byte verification
 *
 * No value is mutated until the complete planned candidate set matches the
 * approved dry-run fingerprint. Both phases are crash-resumable: planning
 * deduplicates by a stable target label, while applying recognizes an already
 * stored post-image if a worker died between the core update and status write.
 *
 * One operation covers one page of url_map rows (see SMC__Reference_Locator);
 * a completed operation moves the url_map cursor on, so repeating
 * dry-run + apply walks the whole mapping table.
 *
 * Writes go straight to the database as the exact stored string (no
 * wp_update_post / update_option / update_metadata): those APIs run kses,
 * revisions, save_post hooks and sanitize filters, which change content when
 * there is no current user (cron, WP-CLI) and would break the byte-for-byte
 * guarantee the verification and the rollback rely on.
 */
final class SMC__Reference_Rewriter {

	public const OPERATION_TYPE      = 'reference_rewrite';
	public const DRY_RUN_GATE_OPTION = 'smc__media_manager_rewrite_dry_run_gate';

	private const PHASE_PLANNING    = 'planning';
	private const PHASE_APPLYING    = 'applying';
	private const PHASE_FAILED      = 'failed';
	private const PLAN_LOCK_PREFIX  = 'reference-plan:';
	private const PLAN_LOCK_TTL     = 900;
	private const MAX_BATCH_SIZE    = 500;

	private SMC__Operation_Locks $locks;

	public function __construct(
		private SMC__Reference_Locator $locator,
		private SMC__Operations_Table $operations,
		private SMC__Journal_Table $journal,
		?SMC__Operation_Locks $locks = null
	) {
		$this->locks = $locks ?? new SMC__Operation_Locks();
	}

	/**
	 * Runs the value-free report and records its short-lived approval receipt.
	 *
	 * @return array<string,mixed>
	 */
	public function dry_run( int $pair_limit = SMC__Reference_Locator::MAX_PAIRS_PER_PASS ): array {
		$pair_limit = min( SMC__Reference_Locator::MAX_PAIRS_PER_PASS, max( 1, $pair_limit ) );
		$after_id   = $this->locator->cursor();
		$report     = $this->locator->dry_run( $pair_limit, $after_id );
		$now        = time();
		$expires    = $now + $this->gate_ttl();

		update_option(
			self::DRY_RUN_GATE_OPTION,
			[
				'fingerprint'           => (string) $report['fingerprint'],
				'mapping_fingerprint'   => (string) $report['mapping_fingerprint'],
				'pair_limit'            => $pair_limit,
				'after_id'              => $after_id,
				'last_mapping_id'       => (int) $report['last_mapping_id'],
				'pairs'                 => (int) $report['pairs'],
				'candidate_items'       => (int) $report['candidate_items'],
				'eligible_items'        => (int) $report['eligible_items'],
				'skipped'               => (int) $report['skipped'],
				'total_replacements'    => (int) $report['total_replacements'],
				'eligible_replacements' => (int) $report['eligible_replacements'],
				'user_id'               => get_current_user_id(),
				'created_at'            => $now,
			],
			false
		);
		$report['gate_expires_at'] = gmdate( 'c', $expires );
		return $report;
	}

	/**
	 * Creates a resumable operation from an approved dry-run. This method
	 * persists only the cursor and expected hashes; candidate snapshots are
	 * added by execute_next() in bounded ID-range chunks.
	 *
	 * @return string|WP_Error Operation UUID.
	 */
	public function plan_operation( int $pair_limit = SMC__Reference_Locator::MAX_PAIRS_PER_PASS ): string|WP_Error {
		$pair_limit = min( SMC__Reference_Locator::MAX_PAIRS_PER_PASS, max( 1, $pair_limit ) );
		$gate       = $this->validate_gate_receipt( $pair_limit );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$operation_id = $this->operations->create(
			self::OPERATION_TYPE,
			max( 0, (int) $gate['eligible_items'] )
		);
		if ( '' === $operation_id ) {
			return $this->rewrite_failed_error();
		}

		$mapping_fingerprint = (string) $gate['mapping_fingerprint'];
		$payload             = [
			'version'               => 2,
			'phase'                 => self::PHASE_PLANNING,
			'pair_limit'            => $pair_limit,
			'after_id'              => (int) $gate['after_id'],
			'last_mapping_id'       => (int) $gate['last_mapping_id'],
			'pairs'                 => (int) $gate['pairs'],
			'dry_run_at'            => (int) $gate['created_at'],
			'expected_fingerprint'  => (string) $gate['fingerprint'],
			'mapping_fingerprint'   => $mapping_fingerprint,
			'expected_items'        => (int) $gate['candidate_items'],
			'expected_eligible'     => (int) $gate['eligible_items'],
			'expected_skipped'      => (int) $gate['skipped'],
			'cursor'                => $this->locator->initial_cursor(),
			'scan_fingerprint'      => $this->locator->fingerprint_seed( $mapping_fingerprint ),
			'planned_items'         => 0,
			'planned_eligible'      => 0,
			'planned_skipped'       => 0,
		];
		if ( ! $this->operations->set_payload( $operation_id, $payload ) ) {
			$this->operations->finish( $operation_id, 'failed' );
			return $this->rewrite_failed_error();
		}
		$this->journal_unsafe_mappings( $operation_id, $pair_limit, (int) $gate['after_id'] );

		return $operation_id;
	}

	/**
	 * Mappings whose destination path holds characters that must not be
	 * written into content are left out of the rewrite (see
	 * SMC__Reference_Locator::is_safe_new_path()). Each one gets a skipped
	 * journal row so the report says what was not rewritten and why; the file
	 * move and its redirect are not affected.
	 */
	private function journal_unsafe_mappings( string $operation_id, int $pair_limit, int $after_id ): void {
		foreach ( $this->locator->unsafe_mappings( $pair_limit, $after_id ) as $mapping ) {
			$row_id = $this->journal->insert_row(
				$operation_id,
				(int) $mapping->attachment_id > 0 ? (int) $mapping->attachment_id : null,
				'mapping:' . (int) $mapping->id,
				'mapping:' . (int) $mapping->id
			);
			if ( $row_id > 0 ) {
				$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_SKIPPED, 'smc__rewrite_unsafe_path' );
			}
		}
	}

	/**
	 * Synchronous compatibility driver used by rewrite-apply. Internally it
	 * runs the same persistent chunks as REST, Action Scheduler and WP-Cron.
	 *
	 * @return array{operation_id:string,pairs:int,completed:int,skipped:int,failed:int,replacements:int,more_pairs:bool}|WP_Error
	 */
	public function apply( int $pair_limit = SMC__Reference_Locator::MAX_PAIRS_PER_PASS ): array|WP_Error {
		$operation_id = $this->plan_operation( $pair_limit );
		if ( is_wp_error( $operation_id ) ) {
			return $operation_id;
		}

		$batch = max( 1, (int) apply_filters( 'smc__media_manager_rewrite_apply_batch_size', 100 ) );
		do {
			$result = $this->execute_next( $operation_id, $batch, 20 );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		} while ( ! $result['done'] );

		$operation = $this->operations->get( $operation_id );
		$payload   = null === $operation ? [] : $this->operation_payload( $operation );
		if ( null !== $operation
			&& 'failed' === (string) $operation->status
			&& 'smc__rewrite_dry_run_required' === (string) ( $payload['planning_error'] ?? '' )
		) {
			return $this->dry_run_required_error();
		}

		return $this->operation_result( $operation_id );
	}

	/**
	 * Drives one planning or apply chunk.
	 *
	 * @return array{done:bool,phase:string,counts:array<string,int>}|WP_Error
	 */
	public function execute_next( string $operation_id, int $batch = 100, int $time_budget_s = 20 ): array|WP_Error {
		$operation = $this->operations->get( $operation_id );
		if ( null === $operation || self::OPERATION_TYPE !== (string) $operation->operation_type ) {
			return new WP_Error(
				'smc__operation_failed',
				__( 'The requested reference rewrite operation could not be found.', 'smcstylus-media-manager' )
			);
		}

		$batch         = min( self::MAX_BATCH_SIZE, max( 1, $batch ) );
		$time_budget_s = max( 1, $time_budget_s );

		$payload = $this->operation_payload( $operation );
		$phase   = (string) ( $payload['phase'] ?? self::PHASE_FAILED );
		if ( 'cancel_requested' === (string) $operation->status ) {
			return $this->execute_cancellation( $operation, $payload, $batch );
		}
		if ( 'in_progress' !== (string) $operation->status ) {
			return [
				'done'   => true,
				'phase'  => $phase,
				'counts' => $this->status_counts( $operation_id ),
			];
		}

		if ( self::PHASE_PLANNING === $phase ) {
			return $this->execute_planning_chunk( $operation, $payload, max( 1, $batch ), $time_budget_s );
		}
		if ( self::PHASE_APPLYING !== $phase ) {
			return $this->fail_planning( $operation_id, $payload, 'smc__rewrite_journal_failed' );
		}

		$deadline = microtime( true ) + max( 1, $time_budget_s );
		$token    = wp_generate_uuid4();
		$rows     = $this->journal->claim_batch( $operation_id, $token, max( 1, $batch ) );

		// Resume post-write rows before untouched claims. If the budget expires,
		// a fresh claimed row can return to pending immediately.
		usort(
			$rows,
			static fn ( object $a, object $b ): int =>
				(int) ( SMC__Journal_Table::STATUS_CLAIMED === (string) $a->status )
				<=> (int) ( SMC__Journal_Table::STATUS_CLAIMED === (string) $b->status )
		);

		foreach ( $rows as $index => $row ) {
			if ( microtime( true ) >= $deadline ) {
				foreach ( array_slice( $rows, $index ) as $unstarted ) {
					if ( SMC__Journal_Table::STATUS_CLAIMED === (string) $unstarted->status ) {
						$this->journal->set_status( (int) $unstarted->id, SMC__Journal_Table::STATUS_PENDING );
					}
				}
				break;
			}
			$this->execute_row( $row );
		}

		$counts = $this->status_counts( $operation_id );
		$this->operations->update_progress( $operation_id, $counts['completed'], $counts['failed'] );
		$open = $this->open_count( $counts );
		if ( 0 === $open ) {
			$this->finish_operation( $operation_id, $payload, $counts );
		}

		return [
			'done'   => 0 === $open,
			'phase'  => self::PHASE_APPLYING,
			'counts' => $counts,
		];
	}

	/**
	 * Rolls back all mutated rows in reverse journal order.
	 *
	 * @return array{rolled_back:int,failed:int}|WP_Error
	 */
	public function rollback_operation( string $operation_id ): array|WP_Error {
		$operation = $this->operations->get( $operation_id );
		if ( null === $operation || self::OPERATION_TYPE !== (string) $operation->operation_type ) {
			return new WP_Error(
				'smc__rollback_failed',
				__( 'The requested reference rewrite operation could not be found.', 'smcstylus-media-manager' )
			);
		}
		if ( ! in_array( (string) $operation->status, [ 'completed', 'failed', 'cancelled' ], true ) ) {
			return new WP_Error(
				'smc__operation_locked',
				__( 'This rewrite operation is still running and cannot be rolled back yet.', 'smcstylus-media-manager' )
			);
		}

		if ( 0 === array_sum( $this->journal->counts_for_operation( $operation_id ) ) ) {
			return new WP_Error(
				'smc__rollback_failed',
				__( 'The requested operation has no journal rows to roll back.', 'smcstylus-media-manager' )
			);
		}

		$rolled_back = 0;
		$failed      = 0;
		$row_ids     = $this->journal->row_ids_with_status( $operation_id, [ SMC__Journal_Table::STATUS_COMPLETED, SMC__Journal_Table::STATUS_FAILED ] );
		foreach ( array_reverse( $row_ids ) as $row_id ) {
			$result = $this->rollback_row( $row_id );
			if ( is_wp_error( $result ) ) {
				++$failed;
			} else {
				++$rolled_back;
			}
		}

		if ( 0 === $failed ) {
			// The restored references are rewritable again.
			$this->locator->rewind_to( (int) ( $this->operation_payload( $operation )['after_id'] ?? 0 ) );
		}

		return [
			'rolled_back' => $rolled_back,
			'failed'      => $failed,
		];
	}

	/**
	 * Close a finished apply: `failed` when any row failed, else `completed`,
	 * and in that case the url_map cursor moves past the pass so the next
	 * dry-run covers the following mappings.
	 *
	 * @param array<string,mixed> $payload
	 * @param array<string,int>   $counts
	 */
	private function finish_operation( string $operation_id, array $payload, array $counts ): void {
		if ( $counts['failed'] > 0 ) {
			$this->operations->finish( $operation_id, 'failed' );
			return;
		}
		$this->operations->finish( $operation_id, 'completed' );
		$this->locator->advance_cursor( (int) ( $payload['after_id'] ?? 0 ), (int) ( $payload['last_mapping_id'] ?? 0 ) );
	}

	/**
	 * Cancel untouched rows while allowing an already-mutating row to finish
	 * or be reclaimed from its exact journal state after the stale timeout.
	 *
	 * Planning owns a dedicated lock. Waiting for it before the terminal CAS
	 * prevents a planning worker from inserting a late pending row after the
	 * cancellation was declared complete.
	 *
	 * @param array<string,mixed> $payload
	 * @return array{done:bool,phase:string,counts:array<string,int>}
	 */
	private function execute_cancellation( object $operation, array $payload, int $batch ): array {
		$operation_id = (string) $operation->operation_id;
		$phase        = (string) ( $payload['phase'] ?? self::PHASE_FAILED );
		$lock_name    = self::PLAN_LOCK_PREFIX . $operation_id;
		$holder       = wp_generate_uuid4();
		$holds_lock   = false;

		if ( self::PHASE_PLANNING === $phase ) {
			$holds_lock = $this->locks->acquire( $lock_name, $holder, self::PLAN_LOCK_TTL );
			if ( ! $holds_lock ) {
				return [
					'done'   => false,
					'phase'  => $phase,
					'counts' => $this->status_counts( $operation_id ),
				];
			}
		}

		try {
			$this->journal->cancel_pending( $operation_id );
			$token    = wp_generate_uuid4();
			$rows     = $this->journal->claim_batch( $operation_id, $token, min( self::MAX_BATCH_SIZE, max( 1, $batch ) ) );
			foreach ( $rows as $row ) {
				// Every row here was already inside the mutation state machine
				// before cancellation. Once reclaimed it must be drained now;
				// abandoning its refreshed claim would postpone recovery until
				// the full stale-claim timeout.
				$this->execute_row( $row );
			}

			$counts = $this->status_counts( $operation_id );
			$this->operations->update_progress( $operation_id, $counts['completed'], $counts['failed'] );
			$open = $this->open_count( $counts );
			if ( 0 === $open ) {
				$this->operations->finish_if_status( $operation_id, 'cancel_requested', 'cancelled' );
			}
			return [
				'done'   => 0 === $open,
				'phase'  => $phase,
				'counts' => $counts,
			];
		} finally {
			if ( $holds_lock ) {
				$this->locks->release( $lock_name, $holder );
			}
		}
	}

	/** @return bool|WP_Error */
	public function rollback_row( int $row_id ): bool|WP_Error {
		$row = $this->journal->get( $row_id );
		if ( null === $row ) {
			return new WP_Error(
				'smc__rollback_failed',
				__( 'The journal row for this rollback could not be found.', 'smcstylus-media-manager' )
			);
		}

		$payload = $this->journal->get_payload( $row );
		$target  = is_array( $payload['target'] ?? null ) ? $payload['target'] : [];
		$before  = $this->decode_image( $payload, 'before_b64' );
		$after   = $this->decode_image( $payload, 'after_b64' );
		if ( [] === $target || is_wp_error( $before ) || is_wp_error( $after ) ) {
			return $this->rollback_failure(
				$row_id,
				__( 'The rewrite rollback snapshot is incomplete.', 'smcstylus-media-manager' )
			);
		}

		$current = $this->read_raw( $target );
		if ( is_wp_error( $current ) ) {
			return $this->rollback_failure( $row_id, $current->get_error_message() );
		}
		if ( hash_equals( $before, $current ) ) {
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_ROLLED_BACK );
			$this->journal->set_rollback_status( $row_id, 'completed' );
			return true;
		}
		if ( ! hash_equals( $after, $current ) ) {
			return $this->rollback_failure(
				$row_id,
				__( 'This value changed after the rewrite, so rollback was refused.', 'smcstylus-media-manager' )
			);
		}

		$restored = $this->write_raw( $target, $before );
		if ( is_wp_error( $restored ) ) {
			return $this->rollback_failure( $row_id, $restored->get_error_message() );
		}
		$verified = $this->read_raw( $target );
		if ( is_wp_error( $verified ) || ! hash_equals( $before, $verified ) ) {
			return $this->rollback_failure(
				$row_id,
				__( 'The original value could not be restored exactly.', 'smcstylus-media-manager' )
			);
		}

		$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_ROLLED_BACK );
		$this->journal->set_rollback_status( $row_id, 'completed' );
		return true;
	}

	/**
	 * One planner call owns an expiring operation lock. Journal target labels
	 * make the work idempotent across the insert/cursor crash window.
	 *
	 * @param array<string,mixed> $payload
	 * @return array{done:bool,phase:string,counts:array<string,int>}
	 */
	private function execute_planning_chunk( object $operation, array $payload, int $chunk_size, int $time_budget_s = 20 ): array {
		$operation_id = (string) $operation->operation_id;
		$lock_name    = self::PLAN_LOCK_PREFIX . $operation_id;
		$holder       = wp_generate_uuid4();
		if ( ! $this->locks->acquire( $lock_name, $holder, self::PLAN_LOCK_TTL ) ) {
			return [
				'done'   => false,
				'phase'  => self::PHASE_PLANNING,
				'counts' => $this->status_counts( $operation_id ),
			];
		}

		try {
			$fresh = $this->operations->get( $operation_id );
			if ( null === $fresh || 'in_progress' !== (string) $fresh->status ) {
				return [
					'done'   => true,
					'phase'  => (string) ( $payload['phase'] ?? self::PHASE_FAILED ),
					'counts' => $this->status_counts( $operation_id ),
				];
			}
			$payload = $this->operation_payload( $fresh );
			if ( self::PHASE_PLANNING !== (string) ( $payload['phase'] ?? '' ) ) {
				return [
					'done'   => false,
					'phase'  => (string) ( $payload['phase'] ?? self::PHASE_FAILED ),
					'counts' => $this->status_counts( $operation_id ),
				];
			}

			$pair_limit = min( SMC__Reference_Locator::MAX_PAIRS_PER_PASS, max( 1, (int) ( $payload['pair_limit'] ?? 0 ) ) );
			$cursor     = is_array( $payload['cursor'] ?? null ) ? $payload['cursor'] : $this->locator->initial_cursor();
			$after_id   = (int) ( $payload['after_id'] ?? 0 );
			$chunk      = $this->locator->scan_chunk( $pair_limit, $cursor, $chunk_size, $after_id, max( 1.0, $time_budget_s * 0.7 ) );
			if ( (int) $chunk['pairs'] !== (int) ( $payload['pairs'] ?? -1 )
				|| ! hash_equals( (string) ( $payload['mapping_fingerprint'] ?? '' ), (string) $chunk['mapping_fingerprint'] )
			) {
				return $this->fail_planning( $operation_id, $payload, 'smc__rewrite_dry_run_required' );
			}

			$labels = array_map(
				fn ( array $item ): string => $this->target_label( $this->target_for_item( $item ) ),
				$chunk['items']
			);
			$planned_rows = $this->journal->rows_by_operation_sources( $operation_id, $labels );
			foreach ( $chunk['items'] as $item ) {
				$label = $this->target_label( $this->target_for_item( $item ) );
				if ( ! $this->journal_plan_item( $operation_id, $item, $planned_rows[ $label ] ?? null ) ) {
					return $this->fail_planning( $operation_id, $payload, 'smc__rewrite_journal_failed' );
				}
			}

			$payload['scan_fingerprint'] = $this->locator->advance_fingerprint(
				(string) ( $payload['scan_fingerprint'] ?? '' ),
				$chunk['items']
			);
			$payload['planned_items']    = (int) ( $payload['planned_items'] ?? 0 ) + count( $chunk['items'] );
			$payload['planned_eligible'] = (int) ( $payload['planned_eligible'] ?? 0 ) + count(
				array_filter( $chunk['items'], static fn ( array $item ): bool => ! $item['skipped'] )
			);
			$payload['planned_skipped']  = (int) ( $payload['planned_skipped'] ?? 0 ) + count(
				array_filter( $chunk['items'], static fn ( array $item ): bool => (bool) $item['skipped'] )
			);
			$payload['cursor'] = $chunk['cursor'];

			if ( ! $chunk['done'] ) {
				if ( ! $this->operations->set_payload( $operation_id, $payload ) ) {
					return $this->fail_planning( $operation_id, $payload, 'smc__rewrite_journal_failed' );
				}
				return [
					'done'   => false,
					'phase'  => self::PHASE_PLANNING,
					'counts' => $this->status_counts( $operation_id ),
				];
			}

			$matches_gate = hash_equals(
				(string) ( $payload['expected_fingerprint'] ?? '' ),
				(string) $payload['scan_fingerprint']
			)
				&& hash_equals(
					(string) ( $payload['mapping_fingerprint'] ?? '' ),
					$this->locator->mapping_fingerprint( $pair_limit, $after_id )
				)
				&& (int) ( $payload['expected_items'] ?? -1 ) === (int) $payload['planned_items']
				&& (int) ( $payload['expected_eligible'] ?? -1 ) === (int) $payload['planned_eligible']
				&& (int) ( $payload['expected_skipped'] ?? -1 ) === (int) $payload['planned_skipped'];
			if ( ! $matches_gate ) {
				return $this->fail_planning( $operation_id, $payload, 'smc__rewrite_dry_run_required' );
			}

			$payload['phase'] = self::PHASE_APPLYING;
			if ( ! $this->operations->set_payload( $operation_id, $payload ) ) {
				return $this->fail_planning( $operation_id, $payload, 'smc__rewrite_journal_failed' );
			}

			$counts = $this->status_counts( $operation_id );
			if ( 0 === $this->open_count( $counts ) ) {
				$this->operations->update_progress( $operation_id, $counts['completed'], $counts['failed'] );
				$this->finish_operation( $operation_id, $payload, $counts );
				return [ 'done' => true, 'phase' => self::PHASE_APPLYING, 'counts' => $counts ];
			}
			return [ 'done' => false, 'phase' => self::PHASE_APPLYING, 'counts' => $counts ];
		} finally {
			$this->locks->release( $lock_name, $holder );
		}
	}

	/** @param array<string,mixed> $item */
	private function journal_plan_item( string $operation_id, array $item, ?object $row ): bool {
		$target = $this->target_for_item( $item );
		$label  = $this->target_label( $target );
		$row_id = null === $row
			? $this->journal->insert_row( $operation_id, null, $label, $label )
			: (int) $row->id;
		if ( $row_id <= 0 ) {
			return false;
		}

		$snapshot = [
			'kind'         => self::OPERATION_TYPE,
			'version'      => 2,
			'target'       => $target,
			'before_b64'   => base64_encode( (string) $item['before_raw'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Keeps raw bytes safe in a JSON report, not code.
			'after_b64'    => base64_encode( (string) $item['after_raw'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Keeps raw bytes safe in a JSON report, not code.
			'replacements' => (int) $item['replacements'],
		];
		if ( ! $this->journal->set_payload( $row_id, $snapshot ) ) {
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_FAILED, 'smc__rewrite_journal_failed' );
			return false;
		}

		if ( $item['skipped'] ) {
			$reason = sanitize_key( (string) $item['skip_reason'] );
			$this->journal->set_status(
				$row_id,
				SMC__Journal_Table::STATUS_SKIPPED,
				'smc__rewrite_' . ( '' === $reason ? 'unsafe' : $reason )
			);
			return true;
		}

		return null === $row || SMC__Journal_Table::STATUS_PENDING === (string) $row->status;
	}

	/** Apply or resume one claimed rewrite row. */
	private function execute_row( object $row ): void {
		$row_id  = (int) $row->id;
		$status  = (string) $row->status;
		$payload = $this->journal->get_payload( $row );
		$target  = is_array( $payload['target'] ?? null ) ? $payload['target'] : [];
		$before  = $this->decode_image( $payload, 'before_b64' );
		$after   = $this->decode_image( $payload, 'after_b64' );
		if ( [] === $target || is_wp_error( $before ) || is_wp_error( $after ) ) {
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_FAILED, 'smc__rewrite_journal_failed' );
			return;
		}

		$current = $this->read_raw( $target );
		if ( is_wp_error( $current ) ) {
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_FAILED, 'smc__rewrite_target_missing' );
			return;
		}

		if ( SMC__Journal_Table::STATUS_DB_UPDATED === $status ) {
			$this->journal->set_status(
				$row_id,
				hash_equals( $after, $current ) ? SMC__Journal_Table::STATUS_COMPLETED : SMC__Journal_Table::STATUS_FAILED,
				hash_equals( $after, $current ) ? null : 'smc__rewrite_conflict'
			);
			return;
		}
		if ( SMC__Journal_Table::STATUS_CLAIMED !== $status ) {
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_FAILED, 'smc__rewrite_journal_failed' );
			return;
		}

		// Crash window recovery: the core update committed, but the worker died
		// before recording db_updated. Adopt the exact expected post-image.
		if ( hash_equals( $after, $current ) ) {
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_DB_UPDATED );
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_COMPLETED );
			return;
		}
		if ( ! hash_equals( $before, $current ) ) {
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_FAILED, 'smc__rewrite_conflict' );
			return;
		}

		$written = $this->write_raw( $target, $after, $before );
		if ( is_wp_error( $written ) ) {
			$this->record_failed_apply( $row_id, $target, $before, $after );
			return;
		}
		$actual = $this->read_raw( $target );
		if ( is_wp_error( $actual ) || ! hash_equals( $after, $actual ) ) {
			$this->record_failed_apply( $row_id, $target, $before, $after );
			return;
		}

		$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_DB_UPDATED );
		$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_COMPLETED );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{done:bool,phase:string,counts:array<string,int>}
	 */
	private function fail_planning( string $operation_id, array $payload, string $error_code ): array {
		foreach ( $this->journal->row_ids_with_status( $operation_id, [
			SMC__Journal_Table::STATUS_PENDING,
			SMC__Journal_Table::STATUS_CLAIMED,
			SMC__Journal_Table::STATUS_COPIED,
			SMC__Journal_Table::STATUS_VERIFIED,
			SMC__Journal_Table::STATUS_DB_UPDATED,
		] ) as $row_id ) {
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_FAILED, $error_code );
		}
		$payload['phase']          = self::PHASE_FAILED;
		$payload['planning_error'] = $error_code;
		$this->operations->set_payload( $operation_id, $payload );
		$counts = $this->status_counts( $operation_id );
		$this->operations->update_progress( $operation_id, $counts['completed'], $counts['failed'] );
		$this->operations->finish( $operation_id, 'failed' );
		return [ 'done' => true, 'phase' => self::PHASE_FAILED, 'counts' => $counts ];
	}

	/** @return array<string,mixed>|WP_Error */
	private function validate_gate_receipt( int $pair_limit ): array|WP_Error {
		$gate       = get_option( self::DRY_RUN_GATE_OPTION, [] );
		$now        = time();
		$created_at = is_array( $gate ) ? (int) ( $gate['created_at'] ?? 0 ) : 0;
		if ( ! is_array( $gate )
			|| (int) ( $gate['pair_limit'] ?? 0 ) !== $pair_limit
			|| (int) ( $gate['after_id'] ?? -1 ) !== $this->locator->cursor()
			|| (int) ( $gate['user_id'] ?? -1 ) !== get_current_user_id()
			|| ! is_string( $gate['fingerprint'] ?? null )
			|| ! is_string( $gate['mapping_fingerprint'] ?? null )
			|| ! isset( $gate['candidate_items'], $gate['eligible_items'], $gate['skipped'], $gate['pairs'] )
			|| $created_at <= 0
			|| $created_at > $now
			|| $now - $created_at > $this->gate_ttl()
			|| ! hash_equals( (string) $gate['mapping_fingerprint'], $this->locator->mapping_fingerprint( $pair_limit, (int) $gate['after_id'] ) )
		) {
			return $this->dry_run_required_error();
		}
		return $gate;
	}

	private function gate_ttl(): int {
		return max( 60, (int) apply_filters( 'smc__media_manager_rewrite_dry_run_ttl', DAY_IN_SECONDS ) );
	}

	/** @param array<string,mixed> $item @return array<string,mixed> */
	private function target_for_item( array $item ): array {
		$target = [
			'type' => (string) $item['type'],
			'id'   => (int) $item['id'],
			'name' => (string) $item['name'],
		];
		if ( isset( $item['post_id'] ) ) {
			$target['post_id'] = (int) $item['post_id'];
		}
		return $target;
	}

	/** @param array<string,mixed> $target */
	private function target_label( array $target ): string {
		return match ( (string) $target['type'] ) {
			'post_content' => 'post_content:' . (int) $target['id'],
			'postmeta'     => 'postmeta:' . (int) $target['id'],
			'option'       => 'option:' . (int) $target['id'],
			default        => 'unknown:' . (int) $target['id'],
		};
	}

	/** @param array<string,mixed> $target @return string|WP_Error */
	private function read_raw( array $target ): string|WP_Error {
		global $wpdb;
		$type = (string) ( $target['type'] ?? '' );
		$id   = (int) ( $target['id'] ?? 0 );
		if ( 'post_content' === $type ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) );
			return null === $row
				? $this->target_missing_error()
				: (string) $row->post_content;
		}
		if ( 'postmeta' === $type ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", $id ) );
			if ( null === $row
				|| (int) $row->post_id !== (int) ( $target['post_id'] ?? 0 )
				|| (string) $row->meta_key !== (string) ( $target['name'] ?? '' )
			) {
				return $this->target_missing_error();
			}
			return (string) $row->meta_value;
		}
		if ( 'option' === $type ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_id = %d", $id ) );
			if ( null === $row || (string) $row->option_name !== (string) ( $target['name'] ?? '' ) ) {
				return $this->target_missing_error();
			}
			return (string) $row->option_value;
		}
		return $this->target_missing_error();
	}

	/**
	 * Store $raw as the exact new value of the target. Plain `$wpdb->update`
	 * on the one column: no kses, no revision, no save_post, no
	 * post_modified bump, no sanitize/serialize round trip — what was
	 * planned is what is stored, and a rollback restores the original bytes
	 * the same way.
	 *
	 * @param array<string,mixed> $target
	 * @return bool|WP_Error
	 */
	private function write_raw( array $target, string $raw, ?string $expect = null ): bool|WP_Error {
		global $wpdb;
		$type = (string) ( $target['type'] ?? '' );
		$id   = (int) ( $target['id'] ?? 0 );

		// Compare-and-swap: with $expect the row is only written while it still holds that value, so an edit saved
		// between the read and this write is never overwritten (zero rows changed = conflict).
		if ( null !== $expect ) {
			$columns = [
				'post_content' => [ $wpdb->posts, 'post_content', 'ID' ],
				'postmeta'     => [ $wpdb->postmeta, 'meta_value', 'meta_id' ],
				'option'       => [ $wpdb->options, 'option_value', 'option_id' ],
			];
			if ( isset( $columns[ $type ] ) ) {
				list( $table, $column, $key ) = $columns[ $type ];
				$changed                      = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$column} = %s WHERE {$key} = %d AND {$column} = BINARY %s", $raw, $id, $expect ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column come from the fixed map above.
				if ( false === $changed ) {
					return $this->target_missing_error();
				}
				if ( 0 === (int) $changed ) {
					return new WP_Error( 'smc__rewrite_conflict', __( 'This value changed after the rewrite, so rollback was refused.', 'smcstylus-media-manager' ) );
				}
				if ( 'post_content' === $type ) {
					clean_post_cache( $id );
				} elseif ( 'postmeta' === $type ) {
					wp_cache_delete( (int) ( $target['post_id'] ?? 0 ), 'post_meta' );
				} else {
					wp_cache_delete( (string) ( $target['name'] ?? '' ), 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					wp_cache_delete( 'notoptions', 'options' );
				}
				return true;
			}
		}

		if ( 'post_content' === $type ) {
			$result = $wpdb->update( $wpdb->posts, [ 'post_content' => $raw ], [ 'ID' => $id ] );
			if ( false !== $result ) {
				clean_post_cache( $id );
			}
		} elseif ( 'postmeta' === $type ) {
			$result = $wpdb->update( $wpdb->postmeta, [ 'meta_value' => $raw ], [ 'meta_id' => $id ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact row by meta_id.
			if ( false !== $result ) {
				wp_cache_delete( (int) ( $target['post_id'] ?? 0 ), 'post_meta' );
			}
		} elseif ( 'option' === $type ) {
			$result = $wpdb->update( $wpdb->options, [ 'option_value' => $raw ], [ 'option_id' => $id ] );
			if ( false !== $result ) {
				wp_cache_delete( (string) ( $target['name'] ?? '' ), 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}
		} else {
			return $this->target_missing_error();
		}

		return false === $result
			? new WP_Error( 'smc__rewrite_write_failed', __( 'The reference rewrite could not be stored.', 'smcstylus-media-manager' ) )
			: true;
	}

	/** @param array<string,mixed> $payload @return string|WP_Error */
	private function decode_image( array $payload, string $key ): string|WP_Error {
		if ( ! is_string( $payload[ $key ] ?? null ) ) {
			return $this->target_missing_error();
		}
		$value = base64_decode( $payload[ $key ], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary payload or fixture, not code.
		return is_string( $value ) ? $value : $this->target_missing_error();
	}

	/** @param array<string,mixed> $target */
	private function record_failed_apply( int $row_id, array $target, string $before, string $after ): void {
		$current  = $this->read_raw( $target );
		$restored = ! is_wp_error( $current ) && hash_equals( $before, $current );
		if ( ! $restored && ! is_wp_error( $current ) && hash_equals( $after, $current ) ) {
			$result   = $this->write_raw( $target, $before );
			$check    = is_wp_error( $result ) ? $result : $this->read_raw( $target );
			$restored = ! is_wp_error( $check ) && hash_equals( $before, $check );
		}
		$this->journal->set_rollback_status( $row_id, $restored ? 'completed' : 'failed' );
		$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_FAILED, 'smc__rewrite_write_failed' );
	}

	/** @return array<string,mixed> */
	private function operation_payload( object $operation ): array {
		$payload = json_decode( (string) ( $operation->payload ?? '' ), true );
		return is_array( $payload ) ? $payload : [];
	}

	/** @return array{operation_id:string,pairs:int,completed:int,skipped:int,failed:int,replacements:int,more_pairs:bool} */
	private function operation_result( string $operation_id ): array {
		$operation    = $this->operations->get( $operation_id );
		$payload      = null === $operation ? [] : $this->operation_payload( $operation );
		$counts       = $this->status_counts( $operation_id );
		$replacements = 0;
		$after_id = 0;
		do {
			$page = $this->journal->rows_with_status_after( $operation_id, SMC__Journal_Table::STATUS_COMPLETED, $after_id, 100 );
			foreach ( $page as $row ) {
				$after_id      = (int) $row->id;
				$replacements += (int) ( $this->journal->get_payload( $row )['replacements'] ?? 0 );
			}
		} while ( 100 === count( $page ) );
		return [
			'operation_id' => $operation_id,
			'pairs'        => (int) ( $payload['pairs'] ?? 0 ),
			'completed'    => $counts['completed'],
			'skipped'      => $counts['skipped'],
			'failed'       => $counts['failed'],
			'replacements' => $replacements,
			'more_pairs'   => $this->locator->has_more(),
		];
	}

	/** @return array<string,int> */
	private function status_counts( string $operation_id ): array {
		$counts = $this->journal->counts_for_operation( $operation_id );
		foreach ( [
			SMC__Journal_Table::STATUS_PENDING,
			SMC__Journal_Table::STATUS_CLAIMED,
			SMC__Journal_Table::STATUS_COPIED,
			SMC__Journal_Table::STATUS_VERIFIED,
			SMC__Journal_Table::STATUS_DB_UPDATED,
			SMC__Journal_Table::STATUS_COMPLETED,
			SMC__Journal_Table::STATUS_FAILED,
			SMC__Journal_Table::STATUS_ROLLED_BACK,
			SMC__Journal_Table::STATUS_SKIPPED,
		] as $status ) {
			$counts[ $status ] ??= 0;
		}
		return $counts;
	}

	/** @param array<string,int> $counts */
	private function open_count( array $counts ): int {
		return $counts['pending'] + $counts['claimed'] + $counts['copied']
			+ $counts['verified'] + $counts['db_updated'];
	}

	private function rollback_failure( int $row_id, string $message ): WP_Error {
		$this->journal->set_rollback_status( $row_id, 'failed' );
		return new WP_Error( 'smc__rollback_failed', $message );
	}

	private function dry_run_required_error(): WP_Error {
		return new WP_Error(
			'smc__rewrite_dry_run_required',
			__( 'Run a fresh reference rewrite dry-run with the same limit before applying changes.', 'smcstylus-media-manager' )
		);
	}

	private function rewrite_failed_error(): WP_Error {
		return new WP_Error(
			'smc__rewrite_failed',
			__( 'The reference rewrite operation could not be created.', 'smcstylus-media-manager' )
		);
	}

	private function target_missing_error(): WP_Error {
		return new WP_Error(
			'smc__rewrite_target_missing',
			__( 'The reference rewrite target no longer exists.', 'smcstylus-media-manager' )
		);
	}
}
