<?php
/**
 * SMCStylus Media Manager – Persistent, cron-driven thumbnail regeneration queue.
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

use SMC__Media_Manager\Operations\SMC__Operation_Locks;
use SMC__Media_Manager\Settings\SMC__Settings;
use WP_Error;

/**
 * Persistent, cron-driven thumbnail regeneration queue.
 *
 * A worker holds an expiring lock (renewed after every image), works for at
 * most BUDGET_SECONDS per run and saves its position after every image. Before
 * working it schedules a watchdog run: if the worker dies (fatal error, killed
 * request) the lock expires and the watchdog picks the queue up again from the
 * saved position, so a crash never leaves it stuck in `running`.
 */
final class SMC__Thumbnail_Queue {

	public const OPTION = 'smc__media_manager_thumbnail_queue';
	public const HOOK   = 'smc__media_manager_run_thumbnail_queue';

	private const LOCK             = 'thumbnail-queue';
	private const LOCK_TTL         = 120;
	private const BUDGET_SECONDS   = 20;
	private const DEFER_DELAY      = 60;
	private const MAX_DEFER_ROUNDS = 5;

	private SMC__Operation_Locks $locks;

	public function __construct( private SMC__Thumbnail_Regenerator $regenerator, ?SMC__Operation_Locks $locks = null ) {
		$this->locks = $locks ?? new SMC__Operation_Locks();
	}

	public function register(): void {
		add_action( self::HOOK, [ $this, 'run_scheduled' ] );
	}

	public function run_scheduled(): void {
		$this->run();
	}

	/** @param int[] $ids */
	public function start( array $ids, bool $only_missing, bool $delete_unregistered, int $started_by = 0 ): array|WP_Error {
		$current = $this->status();
		if ( 'running' === $current['status'] ) {
			return new WP_Error( 'smc__thumbnail_queue_running', __( 'A thumbnail regeneration queue is already running.', 'smcstylus-media-manager' ) );
		}

		$requested = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$ids       = array_values( array_filter( $requested, [ $this->regenerator, 'can_regenerate' ] ) );
		if ( [] !== $requested && [] === $ids ) {
			// Nothing asked for can be regenerated: this must never turn into a whole-library run.
			return new WP_Error( 'smc__thumbnail_nothing_to_do', __( 'None of the selected files can have its thumbnails regenerated.', 'smcstylus-media-manager' ) );
		}
		$all = [] === $requested;
		$state = [
			'status'              => 'running',
			'mode'                => $all ? 'all' : 'selected',
			'ids'                 => $ids,
			'index'               => 0,
			'after_id'            => 0,
			'total'               => $all ? $this->count_all() : count( $ids ),
			'processed'           => 0,
			'generated'           => 0,
			'skipped'             => 0,
			'deleted'             => 0,
			'failed'              => 0,
			'deferred'            => [],
			'defer_rounds'        => 0,
			'only_missing'        => $only_missing,
			'delete_unregistered' => $delete_unregistered,
			'started_by'          => max( 0, $started_by ),
			// Whole-library and delete-unregistered runs were authorised with manage_options.
			'privileged'          => $all || $delete_unregistered,
			'started_at'          => current_time( 'mysql', true ),
			'updated_at'          => current_time( 'mysql', true ),
		];
		update_option( self::OPTION, $state, false );
		$this->schedule();
		return $this->public_state( $state );
	}

	public function run(): array {
		$holder = wp_generate_uuid4();
		if ( ! $this->locks->acquire( self::LOCK, $holder, self::LOCK_TTL ) ) {
			// A live worker owns the queue (an expired lock is reclaimed above). Make sure
			// a later run exists in case that worker has died: this event was just consumed.
			$status = $this->status();
			if ( 'running' === $status['status'] ) {
				$this->schedule( self::LOCK_TTL + 5 );
			}
			return $status;
		}
		try {
			return $this->work( $holder );
		} finally {
			$this->locks->release( self::LOCK, $holder );
		}
	}

	private function work( string $holder ): array {
		$state = $this->raw_state();
		if ( 'running' !== $state['status'] ) {
			return $this->public_state( $state );
		}
		// Watchdog: runs again if this worker never reaches the end of its batch
		// (replaces a nearer event: the worker schedules the real next run itself).
		wp_unschedule_hook( self::HOOK );
		$this->schedule( self::LOCK_TTL + 30 );

		// The previous worker died while processing this image (fatal error, memory limit): count it as failed and
		// move on, otherwise every restart would crash on the same file and starve the rest of the queue.
		if ( ! empty( $state['current_id'] ) ) {
			$state = $this->skip_crashed_image( $state );
			if ( ! $this->save_running( $state ) ) {
				return $this->status();
			}
		}

		$deadline = microtime( true ) + self::BUDGET_SECONDS;
		$limit    = min( 100, max( 1, (int) SMC__Settings::get( 'batch_size', 100 ) ) );
		$finished = false;
		while ( true ) {
			$ids = 'selected' === $state['mode']
				? array_slice( $state['ids'], (int) $state['index'], $limit )
				: $this->next_ids( (int) $state['after_id'], $limit );
			if ( [] === $ids ) {
				$finished = true;
				break;
			}
			foreach ( $ids as $id ) {
				if ( microtime( true ) >= $deadline ) {
					break 2;
				}
				if ( 'running' !== $this->fresh_status() ) {
					return $this->status(); // Cancelled meanwhile: leave the cancelled state alone.
				}
				$this->locks->refresh( self::LOCK, $holder, self::LOCK_TTL );
				$state['current_id'] = $id;
				if ( ! $this->save_running( $state ) ) {
					return $this->status();
				}
				try {
					$result = $this->regenerator->regenerate( $id, (bool) $state['only_missing'], (bool) $state['delete_unregistered'] );
				} catch ( \Throwable $error ) {
					$result = new WP_Error( 'smc__thumbnail_exception', $error->getMessage() );
				}
				$state['current_id'] = 0;
				if ( is_wp_error( $result ) && SMC__Thumbnail_Regenerator::ERROR_LOCKED === $result->get_error_code() ) {
					$state['deferred'][] = $id; // A move holds its folder: try again later.
				} else {
					++$state['processed'];
					if ( is_wp_error( $result ) ) {
						++$state['failed'];
					} else {
						$state['generated'] += $result['generated'];
						$state['skipped']   += $result['skipped'];
						$state['deleted']   += $result['deleted'];
					}
				}
				$state['after_id']   = max( (int) $state['after_id'], $id );
				$state['index']      = (int) $state['index'] + 1;
				$state['updated_at'] = current_time( 'mysql', true );
				if ( ! $this->save_running( $state ) ) { // Position saved after every image.
					return $this->status(); // Cancelled while this image was being processed.
				}
			}
		}

		if ( $finished ) {
			$state = $this->finish_or_retry_deferred( $state );
		}
		if ( ! $this->save_running( $state ) ) {
			return $this->status();
		}
		if ( 'running' === $state['status'] ) {
			wp_unschedule_hook( self::HOOK );
			$this->schedule( $finished ? self::DEFER_DELAY : 5 );
		} else {
			wp_unschedule_hook( self::HOOK );
		}
		return $this->public_state( $state );
	}

	/**
	 * End of the pass: attachments skipped because a move held their folder go
	 * round again (a few times, a minute apart); after that they count as skipped.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	private function finish_or_retry_deferred( array $state ): array {
		$deferred = array_values( array_unique( array_map( 'intval', (array) $state['deferred'] ) ) );
		if ( [] !== $deferred && (int) $state['defer_rounds'] < self::MAX_DEFER_ROUNDS ) {
			$state['mode']         = 'selected';
			$state['ids']          = $deferred;
			$state['index']        = 0;
			$state['deferred']     = [];
			$state['defer_rounds'] = (int) $state['defer_rounds'] + 1;
			return $state;
		}
		$state['skipped']     += count( $deferred );
		$state['processed']   += count( $deferred );
		$state['deferred']     = [];
		$state['status']       = 'completed';
		$state['updated_at']   = current_time( 'mysql', true );
		$state['completed_at'] = $state['updated_at'];
		return $state;
	}

	/**
	 * Whether a user may cancel the running queue: administrators always; others only a
	 * queue they started themselves and that did not need manage_options (whole library or
	 * deleting unregistered files). Nothing running means there is nothing to protect.
	 */
	public function can_cancel( int $user_id, bool $is_admin ): bool {
		$state = $this->raw_state();
		if ( 'running' !== $state['status'] || $is_admin ) {
			return true;
		}
		return empty( $state['privileged'] ) && $user_id > 0 && (int) ( $state['started_by'] ?? 0 ) === $user_id;
	}

	public function cancel(): array {
		$state = $this->raw_state();
		if ( 'running' === $state['status'] ) {
			$state['status']       = 'cancelled';
			$state['completed_at'] = current_time( 'mysql', true );
			$state['updated_at']   = $state['completed_at'];
			update_option( self::OPTION, $state, false );
		}
		wp_unschedule_hook( self::HOOK );
		return $this->public_state( $state );
	}

	public function status(): array {
		return $this->public_state( $this->raw_state() );
	}

	private function schedule( int $delay = 5 ): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK );
		}
	}

	/** Save the state unless a cancel arrived from another request in the meantime. */
	/** @param array<string,mixed> $state */
	private function skip_crashed_image( array $state ): array {
		$id = (int) $state['current_id'];
		++$state['processed'];
		++$state['failed'];
		$state['current_id'] = 0;
		$state['after_id']   = max( (int) $state['after_id'], $id );
		if ( 'selected' === $state['mode'] && ( $state['ids'][ (int) $state['index'] ] ?? 0 ) === $id ) {
			$state['index'] = (int) $state['index'] + 1;
		}
		return $state;
	}

	private function save_running( array $state ): bool {
		if ( 'running' !== $this->fresh_status() ) {
			return false;
		}
		update_option( self::OPTION, $state, false );
		return true;
	}

	/** Status straight from the database: cancel arrives from another request. */
	private function fresh_status(): string {
		wp_cache_delete( self::OPTION, 'options' );
		$state = get_option( self::OPTION, [] );
		return is_array( $state ) ? (string) ( $state['status'] ?? 'idle' ) : 'idle';
	}

	/** @return int[] */
	private function next_ids( int $after_id, int $limit ): array {
		global $wpdb;
		$mimes = "'image/jpeg','image/png','image/webp','image/avif','image/gif'";
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit' AND post_mime_type IN ({$mimes}) AND ID > %d ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$after_id,
					$limit
				)
			)
		);
	}

	private function count_all(): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit' AND post_mime_type IN ('image/jpeg','image/png','image/webp','image/avif','image/gif')" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	private function raw_state(): array {
		$state = get_option( self::OPTION, [] );
		return is_array( $state ) ? array_merge( [
			'status' => 'idle', 'mode' => 'all', 'ids' => [], 'index' => 0, 'after_id' => 0,
			'total' => 0, 'processed' => 0, 'generated' => 0, 'skipped' => 0, 'deleted' => 0, 'failed' => 0,
			'deferred' => [], 'defer_rounds' => 0,
		], $state ) : [ 'status' => 'idle', 'mode' => 'all', 'ids' => [], 'index' => 0, 'after_id' => 0, 'total' => 0, 'processed' => 0, 'generated' => 0, 'skipped' => 0, 'deleted' => 0, 'failed' => 0 ];
	}

	private function public_state( array $state ): array {
		unset( $state['ids'], $state['deferred'], $state['started_by'], $state['privileged'], $state['current_id'] );
		$state['remaining'] = max( 0, (int) $state['total'] - (int) $state['processed'] );
		return $state;
	}
}
