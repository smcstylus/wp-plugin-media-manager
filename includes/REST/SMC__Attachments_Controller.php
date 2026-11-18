<?php
/**
 * SMCStylus Media Manager – REST surface for attachment moves.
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
use SMC__Media_Manager\Operations\SMC__Batch_Runner;
use SMC__Media_Manager\Operations\SMC__Move_Engine;
use SMC__Media_Manager\Security\SMC__Capabilities;

/**
 * REST surface for attachment moves. Both routes only PLAN an operation
 * (validate, expand, journal — nothing is executed here); execution is
 * driven row by row through POST /operations/{id}/run.
 *
 * /move and /bulk-move share schema and handler but NOT capability:
 * the spec separates smc__move_media_files from smc__bulk_move_media_files
 * while large operations are handled by the shared background runner.
 *
 * Thin transport layer: every WP_Error from the engine is mapped to an
 * HTTP status here, body `{ code, message }` (same shape as the folders
 * controller). Cookie-auth nonces are enforced by core's REST
 * authentication; nothing custom below.
 */
final class SMC__Attachments_Controller extends \WP_REST_Controller {

	public function __construct(
		private SMC__Move_Engine $engine,
		private SMC__Operations_Table $operations,
		private SMC__Batch_Runner $runner
	) {
		$this->namespace = 'smcstylus-media-manager/v1';
		$this->rest_base = 'attachments';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/move',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'move' ],
					'permission_callback' => static fn () => current_user_can( 'smc__move_media_files' ),
					'args'                => $this->move_args(),
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/bulk-move',
			[
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'bulk_move' ],
					'permission_callback' => static fn () => current_user_can( 'smc__bulk_move_media_files' ),
					'args'                => $this->move_args(),
				],
			]
		);
	}

	/**
	 * Shared schema for /move and /bulk-move.
	 *
	 * The explicit validate_callback on EVERY arg carrying constraints is
	 * LOAD-BEARING (v0.5 lesson): core applies its schema-enforcing
	 * fallback only to args WITHOUT an explicit sanitize_callback — without
	 * rest_validate_request_arg, `minItems`/`minimum` would silently never
	 * be evaluated. Empty arrays and non-positive ids MUST die here as
	 * 400 rest_invalid_param: the REST layer is the mandated guard against
	 * planning a pointless auto-completed operation for zero ids.
	 */
	private function move_args(): array {
		return [
			'attachment_ids'    => [
				'description'       => __( 'Ids of the attachments to move.', 'smcstylus-media-manager' ),
				'type'              => 'array',
				'items'             => [
					'type'    => 'integer',
					'minimum' => 1,
				],
				'required'          => true,
				'minItems'          => 1,
				'validate_callback' => 'rest_validate_request_arg',
			],
			'folder_id'         => [
				'description'       => __( 'Id of the destination folder (0 = uploads root).', 'smcstylus-media-manager' ),
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 0,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			],
			'move_translations' => [
				'description'       => __( 'Whether translations of the selected attachments move along. Defaults to the plugin setting.', 'smcstylus-media-manager' ),
				'type'              => 'boolean',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'rest_sanitize_boolean',
			],
		];
	}

	/**
	 * POST /attachments/move — plan a move operation.
	 *
	 * The move/bulk capability separation is enforced HERE — the engine
	 * does no authz by design (no current_user_can anywhere in it). The
	 * distinction is CAPABILITY, not arity: /move stays usable for
	 * multi-item requests by users who ALSO hold the bulk cap; without it,
	 * more than one id requires /bulk-move's capability and 403s.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function move( $request ): \WP_REST_Response {
		if ( count( (array) $request['attachment_ids'] ) > 1 && ! current_user_can( 'smc__bulk_move_media_files' ) ) {
			return $this->error_response(
				new \WP_Error(
					'smc__insufficient_permissions',
					__( 'Moving more than one attachment at once requires the bulk move permission.', 'smcstylus-media-manager' )
				)
			);
		}
		return $this->plan( $request );
	}

	/**
	 * POST /attachments/bulk-move — plan a bulk move operation (the route's
	 * permission_callback already requires the bulk capability).
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function bulk_move( $request ): \WP_REST_Response {
		return $this->plan( $request );
	}

	/**
	 * Shared planning path for both routes. 201 `{ operation_id, total }`
	 * on success.
	 */
	private function plan( \WP_REST_Request $request ): \WP_REST_Response {
		$ids  = array_map( 'intval', (array) $request['attachment_ids'] );
		$opts = [ 'authorize_ids' => [ SMC__Capabilities::class, 'can_edit_attachments' ] ];
		if ( null !== $request['move_translations'] ) {
			$opts['move_translations'] = (bool) $request['move_translations'];
		}

		// Per-object authorization: the requested ids here, the WPML-expanded
		// ones inside the engine (before any lock or journal row exists).
		if ( ! SMC__Capabilities::can_edit_attachments( $ids ) ) {
			return $this->error_response( SMC__Capabilities::not_allowed_error() );
		}
		$operation_id = $this->engine->plan_move( $ids, (int) $request['folder_id'], $opts );
		if ( is_wp_error( $operation_id ) ) {
			return $this->error_response( $operation_id );
		}

		// total_items is exact at create() (in-memory classification first),
		// so the freshly planned row is the authoritative total.
		$operation = $this->operations->get( $operation_id );
		$this->runner->kick( $operation_id );

		return new \WP_REST_Response(
			[
				'operation_id' => $operation_id,
				'total'        => null === $operation ? 0 : (int) $operation->total_items,
				'type'         => null === $operation ? null : (string) $operation->operation_type,
				'status'       => null === $operation ? null : (string) $operation->status,
				'cancellable'  => null !== $operation
					&& 'bulk_move' === (string) $operation->operation_type
					&& 'in_progress' === (string) $operation->status,
			],
			201
		);
	}

	/**
	 * Domain error → HTTP status (the folders-controller pattern, extended
	 * with the move-engine codes). Body is always `{ code, message }`.
	 * smc__invalid_folder_path falls through to the 400 default.
	 */
	private function error_response( \WP_Error $error ): \WP_REST_Response {
		$status = match ( $error->get_error_code() ) {
			'smc__health_check_failed', 'smc__operation_locked' => 409,
			'smc__insufficient_permissions'                     => 403,
			'smc__folder_not_found', 'smc__operation_not_found' => 404,
			default                                             => 400,
		};
		return new \WP_REST_Response(
			[ 'code' => $error->get_error_code(), 'message' => $error->get_error_message() ],
			$status
		);
	}
}
