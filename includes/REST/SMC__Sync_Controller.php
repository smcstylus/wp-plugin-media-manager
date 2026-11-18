<?php
/**
 * SMCStylus Media Manager – REST driver for the three-phase library sync: each POST /sync runs ONE chunk and returns the resume state; the JS loop calls repeatedly until `done: true`.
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

use SMC__Media_Manager\Database\SMC__Operations_Table;
use SMC__Media_Manager\Folders\SMC__Folder_Sync;
use SMC__Media_Manager\Folders\SMC__Reconciliation;

/**
 * REST driver for the three-phase library sync: each POST /sync runs ONE
 * chunk and returns the resume state; the JS loop calls repeatedly until
 * `done: true`. Progress is tracked in an operations row created on the
 * first call.
 */
final class SMC__Sync_Controller extends \WP_REST_Controller {

	private const CHUNK = 500;

	public function __construct(
		private SMC__Folder_Sync $sync,
		private SMC__Operations_Table $operations,
		private SMC__Reconciliation $reconciliation
	) {
		$this->namespace = 'smcstylus-media-manager/v1';
		$this->rest_base = 'sync';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'run_chunk' ],
					'permission_callback' => static fn () => current_user_can( 'smc__manage_media_folders' ),
					'args'                => [
						'phase'        => [
							'description' => __( 'Sync phase to run: directory discovery or attachment indexing.', 'smcstylus-media-manager' ),
							'type'        => 'string',
							'enum'        => [ 'dirs', 'attachments', 'reconcile' ],
						],
						'cursor'       => [
							'description'       => __( 'Resume cursor for the directory discovery phase.', 'smcstylus-media-manager' ),
							'type'              => 'string',
							'sanitize_callback' => static fn ( $value ) => (string) $value,
						],
						'after_id'     => [
							'description'       => __( 'Resume keyset id for the attachment indexing phase.', 'smcstylus-media-manager' ),
							'type'              => 'integer',
							'minimum'           => 0,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						],
						'operation_id' => [
							'description'       => __( 'Identifier of the running sync operation.', 'smcstylus-media-manager' ),
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						],
						'reconcile_stage' => [
							'description' => __( 'Reconciliation subphase: missing attachment files or unregistered disk files.', 'smcstylus-media-manager' ),
							'type'        => 'string',
							'enum'        => [ 'missing', 'files' ],
						],
					],
				],
			]
		);
	}

	/**
	 * POST /sync — run one chunk and return the next resume state.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function run_chunk( $request ): \WP_REST_Response {
		// First call (no usable operation) creates the operations row. A
		// supplied id is only continued when it is a running sync/reconcile
		// operation of this user (or any, for `manage_options`): the id comes
		// from the request, so it must not let a caller feed progress into
		// someone else's or an unrelated operation.
		$operation_id = (string) ( $request['operation_id'] ?? '' );
		if ( ! $this->is_continuable( $operation_id ) ) {
			$operation_id = $this->operations->create( 'sync' );
			$this->operations->set_payload( $operation_id, [ 'phase' => 'dirs' ] );
		}

		return match ( (string) ( $request['phase'] ?? 'dirs' ) ) {
			'attachments' => $this->run_attachments_chunk( $request, $operation_id ),
			'reconcile'   => $this->run_reconcile_chunk( $request, $operation_id ),
			default       => $this->run_dirs_chunk( $request, $operation_id ),
		};
	}

	private function is_continuable( string $operation_id ): bool {
		$operation = '' === $operation_id ? null : $this->operations->get( $operation_id );
		return null !== $operation
			&& in_array( (string) $operation->operation_type, [ 'sync', 'reconcile' ], true )
			&& 'in_progress' === (string) $operation->status
			&& ( current_user_can( 'manage_options' ) || ( (int) $operation->user_id > 0 && (int) $operation->user_id === get_current_user_id() ) );
	}

	private function run_dirs_chunk( \WP_REST_Request $request, string $operation_id ): \WP_REST_Response {
		$cursor = $request['cursor'];
		$cursor = ( null === $cursor || '' === $cursor ) ? null : (string) $cursor;

		$result = $this->sync->discover_directories( $cursor, self::CHUNK );
		$this->bump_progress( $operation_id, $result['indexed'] );

		if ( null !== $result['cursor'] ) {
			return new \WP_REST_Response(
				[
					'phase'        => 'dirs',
					'cursor'       => $result['cursor'],
					'done'         => false,
					'indexed'      => $result['indexed'],
					'operation_id' => $operation_id,
				],
				200
			);
		}

		// Directory phase complete — chain into the attachment phase.
		return new \WP_REST_Response(
			[
				'phase'        => 'attachments',
				'after_id'     => 0,
				'done'         => false,
				'indexed'      => $result['indexed'],
				'operation_id' => $operation_id,
			],
			200
		);
	}

	private function run_attachments_chunk( \WP_REST_Request $request, string $operation_id ): \WP_REST_Response {
		$result = $this->sync->index_attachments( (int) ( $request['after_id'] ?? 0 ), self::CHUNK );
		$this->bump_progress( $operation_id, $result['indexed'] );

		if ( null !== $result['after_id'] ) {
			return new \WP_REST_Response(
				[
					'phase'        => 'attachments',
					'after_id'     => $result['after_id'],
					'done'         => false,
					'indexed'      => $result['indexed'],
					'operation_id' => $operation_id,
				],
				200
			);
		}

		// Attachment indexing is followed by phase 3 reconciliation.
		return new \WP_REST_Response(
			[
				'phase'           => 'reconcile',
				'reconcile_stage' => 'missing',
				'after_id'        => 0,
				'done'            => false,
				'indexed'      => $result['indexed'],
				'operation_id' => $operation_id,
			],
			200
		);
	}

	private function run_reconcile_chunk( \WP_REST_Request $request, string $operation_id ): \WP_REST_Response {
		$stage = (string) ( $request['reconcile_stage'] ?? 'missing' );
		if ( 'files' !== $stage ) {
			$result = $this->reconciliation->missing_chunk(
				$operation_id,
				(int) ( $request['after_id'] ?? 0 ),
				self::CHUNK
			);
			$this->bump_progress( $operation_id, $result['checked'] );
			if ( null !== $result['after_id'] ) {
				return new \WP_REST_Response(
					[
						'phase'           => 'reconcile',
						'reconcile_stage' => 'missing',
						'after_id'        => $result['after_id'],
						'done'            => false,
						'checked'         => $result['checked'],
						'reported'        => $result['reported'],
						'operation_id'    => $operation_id,
					],
					200
				);
			}
			return new \WP_REST_Response(
				[
					'phase'           => 'reconcile',
					'reconcile_stage' => 'files',
					'done'            => false,
					'checked'         => $result['checked'],
					'reported'        => $result['reported'],
					'operation_id'    => $operation_id,
				],
				200
			);
		}

		$cursor = $request['cursor'];
		$cursor = null === $cursor || '' === $cursor ? null : (string) $cursor;
		$result = $this->reconciliation->files_chunk( $operation_id, $cursor, self::CHUNK );
		$this->bump_progress( $operation_id, $result['checked'] );
		if ( null !== $result['cursor'] ) {
			return new \WP_REST_Response(
				[
					'phase'           => 'reconcile',
					'reconcile_stage' => 'files',
					'cursor'          => $result['cursor'],
					'done'            => false,
					'checked'         => $result['checked'],
					'reported'        => $result['reported'],
					'operation_id'    => $operation_id,
				],
				200
			);
		}

		$this->sync->mark_missing_folders();
		do_action( 'smc__media_manager_tree_changed' );
		$summary = $this->reconciliation->complete( $operation_id );
		return new \WP_REST_Response(
			[
				'phase'           => 'reconcile',
				'reconcile_stage' => 'files',
				'done'            => true,
				'checked'         => $result['checked'],
				'reported'        => $result['reported'],
				'reconciliation'  => $summary,
				'last_reconciled' => (string) get_option( SMC__Reconciliation::LAST_RECONCILED_OPTION, '' ),
				'operation_id'    => $operation_id,
			],
			200
		);
	}

	/** Accumulate chunk progress onto the operations row. */
	private function bump_progress( string $operation_id, int $indexed ): void {
		$row = $this->operations->get( $operation_id );
		if ( null === $row ) {
			return;
		}
		$this->operations->update_progress( $operation_id, (int) $row->done_items + $indexed, (int) $row->failed_items );
	}
}
