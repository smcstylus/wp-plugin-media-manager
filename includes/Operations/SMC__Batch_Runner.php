<?php
/**
 * SMCStylus Media Manager – Shared driver for every journal-backed long-running operation.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Operations;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Journal_Table;
use SMC__Media_Manager\Database\SMC__Operations_Table;
use SMC__Media_Manager\Rewrite\SMC__Reference_Rewriter;
use WP_Error;

/**
 * Shared driver for every journal-backed long-running operation.
 *
 * REST, Action Scheduler and WP-Cron may overlap safely because they all end
 * at the same engine claim primitive. Progress polling calls kick(), which
 * repairs a missing scheduled worker; claim_batch() simultaneously reclaims
 * stale intermediate rows, so a crashed process cannot wedge an operation.
 */
final class SMC__Batch_Runner {

	public const RUN_HOOK = 'smc__media_manager_run_operation';
	public const ACTION_SCHEDULER_GROUP = 'smcstylus-media-manager';
	public const MAX_BATCH_SIZE = 500;

	private const MOVE_TYPES = [ 'move', 'bulk_move', 'folder_rename' ];
	private const MAX_POOL_SIZE = 10;
	private const ACTIVE_STATUSES = [ 'in_progress', 'cancel_requested' ];

	public function __construct(
		private SMC__Move_Engine $move_engine,
		private SMC__Reference_Rewriter $reference_rewriter,
		private SMC__Operations_Table $operations,
		private SMC__Journal_Table $journal
	) {
	}

	public function register(): void {
		add_action( self::RUN_HOOK, [ $this, 'handle_scheduled' ], 10, 2 );
	}

	public function can_run_type( string $operation_type ): bool {
		return in_array( $operation_type, self::MOVE_TYPES, true )
			|| SMC__Reference_Rewriter::OPERATION_TYPE === $operation_type;
	}

	/**
	 * Execute one bounded engine call without choosing a transport.
	 *
	 * @return array{done:bool,phase?:string,counts:array<string,int>}|WP_Error
	 */
	public function execute_next( string $operation_id, int $batch = 5, int $time_budget_s = 20 ): array|WP_Error {
		$operation = $this->operations->get( $operation_id );
		if ( null === $operation || ! $this->can_run_type( (string) $operation->operation_type ) ) {
			return new WP_Error(
				'smc__operation_not_found',
				__( 'The requested operation cannot be driven by the batch runner.', 'smcstylus-media-manager' )
			);
		}

		$batch         = min( self::MAX_BATCH_SIZE, max( 1, $batch ) );
		$time_budget_s = max( 1, $time_budget_s );

		if ( SMC__Reference_Rewriter::OPERATION_TYPE === (string) $operation->operation_type ) {
			return $this->reference_rewriter->execute_next( $operation_id, $batch, $time_budget_s );
		}
		return $this->move_engine->execute_next( $operation_id, $batch, $time_budget_s );
	}

	/**
	 * Execute one call and ensure another driver exists while work remains.
	 * This is the REST-loop entrypoint.
	 *
	 * @return array{done:bool,phase?:string,counts:array<string,int>}|WP_Error
	 */
	public function run( string $operation_id, int $batch = 5, int $time_budget_s = 20 ): array|WP_Error {
		$result = $this->execute_next( $operation_id, $batch, $time_budget_s );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $result['done'] ) {
			$this->clear_scheduled( $operation_id );
		} else {
			$this->kick( $operation_id );
		}
		$status = $this->status( $operation_id, false );
		return is_wp_error( $status ) ? $result : array_merge( $result, $status );
	}

	/**
	 * Stop accepting fresh rows for a cancellable operation and drain any row
	 * already inside its state machine to a safe terminal state.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public function cancel( string $operation_id ): array|WP_Error {
		$operation = $this->operations->get( $operation_id );
		if ( null === $operation ) {
			return new WP_Error(
				'smc__operation_not_found',
				__( 'The requested operation does not exist.', 'smcstylus-media-manager' )
			);
		}
		$type = (string) $operation->operation_type;
		if ( ! in_array( $type, [ 'bulk_move', SMC__Reference_Rewriter::OPERATION_TYPE ], true ) ) {
			return new WP_Error(
				'smc__operation_not_cancellable',
				__( 'This operation type cannot be cancelled.', 'smcstylus-media-manager' )
			);
		}
		if ( ! $this->operations->request_cancel( $operation_id ) ) {
			return new WP_Error(
				'smc__operation_not_cancellable',
				__( 'This operation has already finished.', 'smcstylus-media-manager' )
			);
		}

		$this->journal->cancel_pending( $operation_id );
		$result = 'bulk_move' === $type
			? $this->move_engine->execute_next( $operation_id, 1, 1 )
			: $this->reference_rewriter->execute_next( $operation_id, 1, 1 );
		if ( is_wp_error( $result ) || ! $result['done'] ) {
			$this->kick( $operation_id );
		} else {
			$this->clear_scheduled( $operation_id );
		}
		return $this->status( $operation_id, false );
	}

	/**
	 * Arm the Action Scheduler pool when available, otherwise one WP-Cron
	 * fallback event. Duplicate poll-kicks are coalesced by scheduler identity.
	 * A scheduled callback passes its own slot as $replace_slot so the pool
	 * remains full after that in-progress action completes.
	 */
	public function kick( string $operation_id, int $delay_s = 1, ?int $replace_slot = null ): bool {
		$operation = $this->operations->get( $operation_id );
		if ( null === $operation
			|| ! $this->is_active( (string) $operation->status )
			|| ! $this->can_run_type( (string) $operation->operation_type )
		) {
			return false;
		}
		$delay_s = max( 1, $delay_s );

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$scheduled = false;
			$pool_size = min( self::MAX_POOL_SIZE, max( 1, (int) apply_filters( 'smc__media_manager_runner_pool_size', 2, $operation_id ) ) );
			for ( $slot = 0; $slot < $pool_size; ++$slot ) {
				$args            = [ $operation_id, $slot ];
				$replace_current = null !== $replace_slot && $slot === $replace_slot;
				if ( ! $replace_current
					&& function_exists( 'as_has_scheduled_action' )
					&& false !== as_has_scheduled_action( self::RUN_HOOK, $args, self::ACTION_SCHEDULER_GROUP )
				) {
					$scheduled = true;
					continue;
				}

				// Dedupe is args-aware above. Action Scheduler's `unique`
				// flag can coalesce different pool slots by hook/group.
				if ( $delay_s > 1 && function_exists( 'as_schedule_single_action' ) ) {
					$action_id = as_schedule_single_action(
						time() + $delay_s,
						self::RUN_HOOK,
						$args,
						self::ACTION_SCHEDULER_GROUP,
						false
					);
				} else {
					$action_id = as_enqueue_async_action(
						self::RUN_HOOK,
						$args,
						self::ACTION_SCHEDULER_GROUP,
						false
					);
				}
				$scheduled = $scheduled || ( is_int( $action_id ) && $action_id > 0 );
			}
			if ( $scheduled ) {
				return true;
			}
		}
		$args = [ $operation_id, 0 ];
		if ( false !== wp_next_scheduled( self::RUN_HOOK, $args ) ) {
			return true;
		}
		$result = wp_schedule_single_event(
			time() + $delay_s,
			self::RUN_HOOK,
			$args,
			true
		);
		return ! is_wp_error( $result ) && false !== $result;
	}

	/** Scheduled Action Scheduler / WP-Cron callback. */
	public function handle_scheduled( string $operation_id, int $slot = 0 ): void {
		$batch = max( 1, (int) apply_filters( 'smc__media_manager_runner_batch_size', 100, $operation_id ) );
		$time  = max( 1, (int) apply_filters( 'smc__media_manager_runner_time_budget', 20, $operation_id ) );
		$result = $this->execute_next( $operation_id, $batch, $time );
		if ( is_wp_error( $result ) ) {
			do_action( 'smc__media_manager_runner_error', $operation_id, $result );
			$this->kick( $operation_id, 10, $slot );
			return;
		}
		if ( $result['done'] ) {
			$this->clear_scheduled( $operation_id );
			return;
		}
		$delay = max( 1, (int) apply_filters( 'smc__media_manager_runner_delay', 5, $operation_id ) );
		$this->kick( $operation_id, $delay, $slot );
	}

	/**
	 * Value-safe status for CLI and future UI. Calling this method is the
	 * poll-kick: an in-progress operation with no worker gets re-armed.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public function status( string $operation_id, bool $kick = true ): array|WP_Error {
		$operation = $this->operations->get( $operation_id );
		if ( null === $operation ) {
			return new WP_Error(
				'smc__operation_not_found',
				__( 'The requested operation does not exist.', 'smcstylus-media-manager' )
			);
		}
		if ( $kick && $this->is_active( (string) $operation->status ) && $this->can_run_type( (string) $operation->operation_type ) ) {
			$this->kick( $operation_id );
		}

		$phase = 'running';
		$payload = [];
		if ( SMC__Reference_Rewriter::OPERATION_TYPE === (string) $operation->operation_type ) {
			$payload = json_decode( (string) ( $operation->payload ?? '' ), true );
			if ( is_array( $payload ) && is_string( $payload['phase'] ?? null ) ) {
				$phase = $payload['phase'];
			}
			$payload = is_array( $payload ) ? $payload : [];
		}

		$counts    = $this->status_counts( $operation_id );
		$open      = $counts[ SMC__Journal_Table::STATUS_PENDING ]
			+ $counts[ SMC__Journal_Table::STATUS_CLAIMED ]
			+ $counts[ SMC__Journal_Table::STATUS_COPIED ]
			+ $counts[ SMC__Journal_Table::STATUS_VERIFIED ]
			+ $counts[ SMC__Journal_Table::STATUS_DB_UPDATED ];
		$total     = (int) $operation->total_items;
		$remaining = min( $total, $open );
		$processed = max( 0, $total - $remaining );
		if ( SMC__Reference_Rewriter::OPERATION_TYPE === (string) $operation->operation_type && 'planning' === $phase ) {
			$processed = min( $total, max( 0, (int) ( $payload['planned_eligible'] ?? 0 ) ) );
			$remaining = max( 0, $total - $processed );
		}
		$elapsed   = max( 0, time() - (int) strtotime( (string) $operation->created_at . ' UTC' ) );
		$done      = ! $this->is_active( (string) $operation->status );
		$eta       = null;
		if ( ! $done && 'cancel_requested' !== (string) $operation->status && $processed > 0 && $remaining > 0 && $elapsed > 0 ) {
			$eta = (int) ceil( $remaining / ( $processed / $elapsed ) );
		}

		return [
			'operation_id'   => (string) $operation->operation_id,
			'operation_type' => (string) $operation->operation_type,
			'status'         => (string) $operation->status,
			'phase'          => $phase,
			'total_items'    => (int) $operation->total_items,
			'done_items'     => (int) $operation->done_items,
			'failed_items'   => (int) $operation->failed_items,
			'counts'         => $counts,
			'done'           => $done,
			'processed_items'  => $processed,
			'remaining_items'  => $remaining,
			'progress_percent' => $total > 0 ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : 100,
			'elapsed_seconds'  => $elapsed,
			'eta_seconds'      => $eta,
			'cancellable'      => in_array(
				(string) $operation->operation_type,
				[ 'bulk_move', SMC__Reference_Rewriter::OPERATION_TYPE ],
				true
			) && 'in_progress' === (string) $operation->status,
			'created_at'       => (string) $operation->created_at,
			'completed_at'     => null === $operation->completed_at ? null : (string) $operation->completed_at,
		];
	}

	private function is_active( string $status ): bool {
		return in_array( $status, self::ACTIVE_STATUSES, true );
	}

	private function clear_scheduled( string $operation_id ): void {
		wp_clear_scheduled_hook( self::RUN_HOOK, [ $operation_id, 0 ] );
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		for ( $slot = 0; $slot < self::MAX_POOL_SIZE; ++$slot ) {
			as_unschedule_all_actions( self::RUN_HOOK, [ $operation_id, $slot ], self::ACTION_SCHEDULER_GROUP );
		}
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
}
