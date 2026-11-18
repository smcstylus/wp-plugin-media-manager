<?php
/**
 * SMCStylus Media Manager – Resumable nightly reconciliation driven by small WP-Cron chunks.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Folders;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Operations_Table;

/**
 * Resumable nightly reconciliation driven by small WP-Cron chunks.
 */
final class SMC__Reconciliation_Scheduler {

	public const NIGHTLY_HOOK  = 'smc__media_manager_reconcile';
	public const CHUNK_HOOK    = 'smc__media_manager_reconcile_chunk';
	public const STATUS_OPTION = 'smc__media_manager_reconciliation_cron_status';

	private const CHUNK = 500;

	public function __construct(
		private SMC__Reconciliation $reconciliation,
		private SMC__Operations_Table $operations
	) {
	}

	public function register(): void {
		add_action( 'init', [ $this, 'ensure_scheduled' ] );
		add_action( self::NIGHTLY_HOOK, [ $this, 'start' ] );
		add_action( self::CHUNK_HOOK, [ $this, 'run_chunk' ] );
	}

	public static function activate(): void {
		if ( false === wp_next_scheduled( self::NIGHTLY_HOOK ) ) {
			wp_schedule_event( self::next_run_timestamp(), 'daily', self::NIGHTLY_HOOK );
		}
		if ( false === get_option( self::STATUS_OPTION, false ) ) {
			add_option(
				self::STATUS_OPTION,
				[ 'status' => 'idle', 'started_at' => '', 'completed_at' => '', 'operation_id' => '' ],
				'',
				true
			);
		}
	}

	public function ensure_scheduled(): void {
		self::activate();
		$status = $this->status();
		if ( 'running' === ( $status['status'] ?? '' ) && false === wp_next_scheduled( self::CHUNK_HOOK ) ) {
			$this->schedule_chunk();
		}
	}

	public function start(): void {
		$status = $this->status();
		if ( 'running' === ( $status['status'] ?? '' ) ) {
			$this->schedule_chunk();
			return;
		}

		$operation_id = $this->operations->create( 'reconcile' );
		if ( '' === $operation_id ) {
			$this->fail();
			return;
		}

		$this->save_status(
			[
				'status'       => 'running',
				'started_at'   => current_time( 'mysql', true ),
				'completed_at' => '',
				'operation_id' => $operation_id,
				'stage'        => 'missing',
				'after_id'     => 0,
				'cursor'       => null,
			]
		);
		$this->schedule_chunk();
	}

	public function run_chunk(): void {
		$status       = $this->status();
		$operation_id = (string) ( $status['operation_id'] ?? '' );
		if ( 'running' !== ( $status['status'] ?? '' ) ) {
			return;
		}
		if ( '' === $operation_id || null === $this->operations->get( $operation_id ) ) {
			// Its operation is gone (journal purged): fail it, otherwise the status stays `running` and every request re-arms it.
			$this->fail( $status );
			return;
		}

		try {
			if ( 'files' !== (string) ( $status['stage'] ?? 'missing' ) ) {
				$result = $this->reconciliation->missing_chunk(
					$operation_id,
					(int) ( $status['after_id'] ?? 0 ),
					self::CHUNK
				);
				if ( null !== $result['after_id'] ) {
					$status['after_id'] = $result['after_id'];
					$this->save_status( $status );
					$this->schedule_chunk();
					return;
				}
				$status['stage']    = 'files';
				$status['after_id'] = 0;
				$status['cursor']   = null;
				$this->save_status( $status );
				$this->schedule_chunk();
				return;
			}

			$cursor = isset( $status['cursor'] ) && is_string( $status['cursor'] ) ? $status['cursor'] : null;
			$result = $this->reconciliation->files_chunk( $operation_id, $cursor, self::CHUNK );
			if ( null !== $result['cursor'] ) {
				$status['cursor'] = $result['cursor'];
				$this->save_status( $status );
				$this->schedule_chunk();
				return;
			}

			$this->reconciliation->complete( $operation_id );
			$this->save_status(
				[
					'status'       => 'completed',
					'started_at'   => (string) ( $status['started_at'] ?? '' ),
					'completed_at' => current_time( 'mysql', true ),
					'operation_id' => $operation_id,
				]
			);
		} catch ( \Throwable $error ) {
			$this->operations->finish( $operation_id, 'failed' );
			$this->fail( $status );
		}
	}

	/** @return array<string,mixed> */
	public function status(): array {
		$status = get_option( self::STATUS_OPTION, [] );
		return is_array( $status ) ? $status : [];
	}

	private function schedule_chunk(): void {
		if ( false === wp_next_scheduled( self::CHUNK_HOOK ) ) {
			wp_schedule_single_event( time() + 1, self::CHUNK_HOOK );
		}
	}

	/** @param array<string,mixed> $status */
	private function fail( array $status = [] ): void {
		$this->save_status(
			[
				'status'       => 'failed',
				'started_at'   => (string) ( $status['started_at'] ?? '' ),
				'completed_at' => current_time( 'mysql', true ),
				'operation_id' => (string) ( $status['operation_id'] ?? '' ),
				'error_code'   => 'smc__reconciliation_cron_failed',
			]
		);
	}

	/** @param array<string,mixed> $status */
	private function save_status( array $status ): void {
		// Autoloaded: ensure_scheduled() reads it on every request.
		update_option( self::STATUS_OPTION, $status, true );
	}

	private static function next_run_timestamp(): int {
		$now  = current_datetime();
		$next = $now->setTime( 2, 0, 0 );
		if ( $next <= $now ) {
			$next = $next->modify( '+1 day' );
		}
		return $next->getTimestamp();
	}
}
