<?php
/**
 * SMCStylus Media Manager – REST surface for long-running operations: list, detail, the run driver loop, cancellation, and rollback.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\REST;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Journal_Table;
use SMC__Media_Manager\Database\SMC__Operations_Table;
use SMC__Media_Manager\Operations\SMC__Batch_Runner;
use SMC__Media_Manager\Operations\SMC__Rollback_Engine;

/**
 * REST surface for long-running operations: list, detail, the run driver
 * loop, cancellation, and rollback.
 *
 * Capability matrix (spec): run → smc__move_media_files (running IS
 * moving), get/list → smc__view_media_operation_logs, rollback →
 * smc__rollback_media_operations.
 *
 * NOTHING internal goes on the wire: neither the operations-row payload
 * (holds the operation's lock names) nor the journal-row payload (rollback
 * snapshots with manifests) is ever serialized — journal rows expose
 * exactly { id, attachment_id, source, destination, status, error_code }.
 */
final class SMC__Operations_Controller extends \WP_REST_Controller {

	/** Operation ids are UUIDv4 — the route regex refuses anything else. */
	private const ID_PATTERN = '[a-f0-9\-]{36}';

	public function __construct(
		private SMC__Batch_Runner $runner,
		private SMC__Rollback_Engine $rollback_engine,
		private SMC__Operations_Table $operations,
		private SMC__Journal_Table $journal
	) {
		$this->namespace = 'smcstylus-media-manager/v1';
		$this->rest_base = 'operations';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => static fn () => current_user_can( 'smc__view_media_operation_logs' ),
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>' . self::ID_PATTERN . ')',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_item' ],
					'permission_callback' => static fn () => current_user_can( 'smc__view_media_operation_logs' ),
					'args'                => [
						'page'     => [ 'type' => 'integer', 'default' => 1, 'minimum' => 1, 'maximum' => 100000, 'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'absint' ],
						'per_page' => [ 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 500, 'validate_callback' => 'rest_validate_request_arg', 'sanitize_callback' => 'absint' ],
					],
				],
			]
		);

		// Light progress poll (no journal rows): used while a cancel drains, so
		// users who may move/cancel but not read the log can still follow it.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>' . self::ID_PATTERN . ')/status',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_status' ],
					'permission_callback' => static fn () => current_user_can( 'smc__view_media_operation_logs' )
						|| current_user_can( 'smc__move_media_files' )
						|| current_user_can( 'smc__bulk_move_media_files' ),
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>' . self::ID_PATTERN . ')/run',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'run' ],
					'permission_callback' => static fn () => current_user_can( 'smc__move_media_files' ),
					'args'                => [
						'batch'       => [
							'description'       => __( 'Maximum number of items to process in this call.', 'smcstylus-media-manager' ),
							'type'              => 'integer',
							'default'           => 5,
							'minimum'           => 1,
							'maximum'           => SMC__Batch_Runner::MAX_BATCH_SIZE,
							// Explicit validate_callback is LOAD-BEARING with a
							// sanitize_callback present (v0.5 lesson): core skips
							// schema validation for hand-written args otherwise.
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						],
						'time_budget' => [
							'description'       => __( 'Soft time budget for this call, in seconds.', 'smcstylus-media-manager' ),
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							// One request holds a PHP worker for at most this long, whatever the caller asks.
							'maximum'           => 30,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						],
					],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>' . self::ID_PATTERN . ')/rollback',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'rollback' ],
					'permission_callback' => static fn () => current_user_can( 'smc__rollback_media_operations' ),
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>' . self::ID_PATTERN . ')/cancel',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'cancel' ],
					'permission_callback' => static fn () => current_user_can( 'smc__bulk_move_media_files' ),
				],
			]
		);
	}

	/**
	 * GET /operations — the last 50 operations, newest first.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function get_items( $request ): \WP_REST_Response {
		$visible = array_filter( $this->operations->latest(), [ $this, 'may_access' ] );
		return new \WP_REST_Response(
			[ 'operations' => array_map( [ $this, 'serialize_operation' ], array_values( $visible ) ) ],
			200
		);
	}

	/**
	 * Operations belong to the user who started them: everyone else needs
	 * `manage_options`. Operations started by cron or WP-CLI (user 0) are
	 * administrators' only.
	 */
	private function may_access( object $operation ): bool {
		return current_user_can( 'manage_options' )
			|| ( (int) $operation->user_id > 0 && (int) $operation->user_id === get_current_user_id() );
	}

	private function forbidden_error(): \WP_Error {
		return new \WP_Error(
			'smc__insufficient_permissions',
			__( 'This operation belongs to another user.', 'smcstylus-media-manager' )
		);
	}

	/**
	 * GET /operations/{id} — operation + per-status counts + one page of
	 * journal rows (page/per_page; the client polls this, so it never loads
	 * every row or any payload).
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function get_item( $request ): \WP_REST_Response {
		$operation_id = (string) $request['id'];
		$operation    = $this->operations->get( $operation_id );
		if ( null === $operation ) {
			return $this->error_response( self::not_found_error() );
		}
		if ( ! $this->may_access( $operation ) ) {
			return $this->error_response( $this->forbidden_error() );
		}
		$progress = $this->runner->status( $operation_id );
		$counts   = $this->counts( $operation_id );
		$per_page = min( 500, max( 1, (int) ( $request['per_page'] ?? 50 ) ) );
		$page     = max( 1, (int) ( $request['page'] ?? 1 ) );

		return new \WP_REST_Response(
			[
				'operation'  => $this->serialize_operation( $operation ),
				'counts'     => $counts,
				'progress'   => is_wp_error( $progress ) ? null : $progress,
				'rows'       => array_map( [ $this, 'serialize_row' ], $this->journal->rows_page( $operation_id, $per_page, ( $page - 1 ) * $per_page ) ),
				'rows_total' => array_sum( $counts ),
				'page'       => $page,
				'per_page'   => $per_page,
			],
			200
		);
	}

	/**
	 * GET /operations/{id}/status — operation + counts + progress only.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function get_status( $request ): \WP_REST_Response {
		$operation_id = (string) $request['id'];
		$operation    = $this->operations->get( $operation_id );
		if ( null === $operation ) {
			return $this->error_response( self::not_found_error() );
		}
		if ( ! $this->may_access( $operation ) ) {
			return $this->error_response( $this->forbidden_error() );
		}
		$progress = $this->runner->status( $operation_id );

		return new \WP_REST_Response(
			[
				'operation' => $this->serialize_operation( $operation ),
				'counts'    => $this->counts( $operation_id ),
				'progress'  => is_wp_error( $progress ) ? null : $progress,
			],
			200
		);
	}

	/**
	 * POST /operations/{id}/cancel — stop a cancellable operation safely.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function cancel( $request ): \WP_REST_Response {
		$operation = $this->operations->get( (string) $request['id'] );
		if ( null !== $operation && ! $this->may_access( $operation ) ) {
			return $this->error_response( $this->forbidden_error() );
		}
		$result = $this->runner->cancel( (string) $request['id'] );
		if ( is_wp_error( $result ) ) {
			return $this->error_response( $result );
		}
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /operations/{id}/run — drive one batch through the engine.
	 * 200 `{ done, counts }`; the JS loop calls repeatedly until done.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function run( $request ): \WP_REST_Response {
		$operation_id = (string) $request['id'];
		$operation    = $this->operations->get( $operation_id );
		// Unknown operation is a 404 HERE — the engine's own not-found error
		// (smc__operation_failed) is deliberately generic.
		if ( null === $operation ) {
			return $this->error_response( self::not_found_error() );
		}
		if ( ! $this->may_access( $operation ) ) {
			return $this->error_response( $this->forbidden_error() );
		}
		// Only the move and reference-rewrite engines own resumable journal
		// phases. Other operation types are rejected with a precise error.
		if ( ! $this->runner->can_run_type( (string) $operation->operation_type ) ) {
			return $this->error_response(
				new \WP_Error(
					'smc__operation_not_found',
					__( 'The requested operation cannot be driven by the run loop.', 'smcstylus-media-manager' )
				)
			);
		}

		$result = $this->runner->run( $operation_id, (int) $request['batch'], (int) $request['time_budget'] );
		if ( is_wp_error( $result ) ) {
			return $this->error_response( $result );
		}
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /operations/{id}/rollback — reverse-replay the completed rows.
	 * 200 `{ rolled_back, failed }`.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function rollback( $request ): \WP_REST_Response {
		$operation_id = (string) $request['id'];
		$operation    = $this->operations->get( $operation_id );
		if ( null === $operation ) {
			return $this->error_response( self::not_found_error() );
		}
		if ( ! $this->may_access( $operation ) ) {
			return $this->error_response( $this->forbidden_error() );
		}
		// Honest gate: a non-terminal operation may still have a live run
		// driver — reverse-replaying rows while it executes would interleave
		// with it, and a blanket 200 { rolled_back: 0 } would be a dishonest
		// no-op. Only terminal operations roll back.
		if ( ! in_array( (string) $operation->status, [ 'completed', 'failed', 'cancelled' ], true ) ) {
			return $this->error_response(
				new \WP_Error(
					'smc__operation_locked',
					__( 'This operation is still running. Wait for it to finish before rolling it back.', 'smcstylus-media-manager' )
				)
			);
		}

		$result = $this->rollback_engine->rollback_operation( $operation_id );
		if ( is_wp_error( $result ) ) {
			return $this->error_response( $result );
		}
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Operations row → wire shape. The payload column (lock names, dest
	 * path) is internal and NEVER serialized.
	 */
	private function serialize_operation( object $operation ): array {
		return [
			'operation_id'   => (string) $operation->operation_id,
			'operation_type' => (string) $operation->operation_type,
			'status'         => (string) $operation->status,
			'user_id'        => (int) $operation->user_id,
			'total_items'    => (int) $operation->total_items,
			'done_items'     => (int) $operation->done_items,
			'failed_items'   => (int) $operation->failed_items,
			'created_at'     => (string) $operation->created_at,
			'completed_at'   => null === $operation->completed_at ? null : (string) $operation->completed_at,
		];
	}

	/**
	 * Journal row → wire shape: id, attachment_id, source, destination,
	 * status, error_code — and NOTHING else. The payload (rollback
	 * snapshot, file manifest) stays server-side.
	 */
	private function serialize_row( object $row ): array {
		return [
			'id'            => (int) $row->id,
			'attachment_id' => null === $row->attachment_id ? null : (int) $row->attachment_id,
			'source'        => (string) $row->source_relative_path,
			'destination'   => (string) $row->destination_relative_path,
			'status'        => (string) $row->status,
			'error_code'    => null === $row->error_code ? null : (string) $row->error_code,
		];
	}

	/**
	 * counts_for_operation() with every lifecycle status defaulted to 0 —
	 * the same stable shape execute_next() returns, so consumers index
	 * freely.
	 *
	 * @return array<string,int>
	 */
	private function counts( string $operation_id ): array {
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

	/**
	 * Domain error → HTTP status (the folders-controller pattern, extended
	 * with the operation codes). Body is always `{ code, message }`.
	 */
	private function error_response( \WP_Error $error ): \WP_REST_Response {
		$status = match ( $error->get_error_code() ) {
			'smc__health_check_failed', 'smc__operation_locked', 'smc__rollback_failed', 'smc__operation_not_cancellable' => 409,
			'smc__insufficient_permissions'                                             => 403,
			'smc__folder_not_found', 'smc__operation_not_found'                         => 404,
			default                                                                     => 400,
		};
		return new \WP_REST_Response(
			[ 'code' => $error->get_error_code(), 'message' => $error->get_error_message() ],
			$status
		);
	}

	private static function not_found_error(): \WP_Error {
		return new \WP_Error(
			'smc__operation_not_found',
			__( 'The requested operation does not exist.', 'smcstylus-media-manager' )
		);
	}
}
