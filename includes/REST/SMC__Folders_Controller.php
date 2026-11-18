<?php
/**
 * SMCStylus Media Manager – REST surface for folder CRUD + the nested tree.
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

use SMC__Media_Manager\Folders\SMC__Folder;
use SMC__Media_Manager\Folders\SMC__Folder_Repository;
use SMC__Media_Manager\Folders\SMC__Folder_Tree_Service;
use SMC__Media_Manager\Operations\SMC__Move_Engine;
use SMC__Media_Manager\Security\SMC__Capabilities;

/**
 * REST surface for folder CRUD + the nested tree.
 *
 * Thin transport layer: all domain rules (name sanitizing, path validation,
 * empty-only delete) live in the repository — every WP_Error it returns is
 * mapped to an HTTP status here, body `{ code, message }`. The ONE
 * exception is PATCH on a NON-empty folder, which falls through to the
 * move engine's plan_folder_rename() (see update_item()). Cookie-auth
 * nonces are enforced by core's REST authentication
 * (rest_cookie_check_errors); nothing custom below.
 */
final class SMC__Folders_Controller extends \WP_REST_Controller {

	public function __construct(
		private SMC__Folder_Repository $repository,
		private SMC__Folder_Tree_Service $tree,
		private SMC__Move_Engine $engine
	) {
		$this->namespace = 'smcstylus-media-manager/v1';
		$this->rest_base = 'folders';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => static fn () => current_user_can( 'upload_files' ),
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_item' ],
					'permission_callback' => static fn () => current_user_can( 'smc__create_media_folders' ),
					'args'                => [
						'parent_id' => [
							'description'       => __( 'Id of the parent folder (0 = uploads root).', 'smcstylus-media-manager' ),
							'type'              => 'integer',
							'required'          => true,
							'minimum'           => 0,
							// Explicit validate_callback is LOAD-BEARING: core
							// applies its schema-enforcing fallback only to args
							// WITHOUT an explicit sanitize_callback, so with
							// absint present, `minimum` would silently never be
							// evaluated. Attaching rest_validate_request_arg
							// makes validation (400 rest_invalid_param) run
							// before sanitization folds the sign.
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						],
						'name'      => [
							'description' => __( 'Name of the new folder.', 'smcstylus-media-manager' ),
							'type'        => 'string',
							'required'    => true,
							'maxLength'   => 200,
						],
					],
				],
				'schema' => [ $this, 'get_public_item_schema' ],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			[
				[
					'methods'             => 'PATCH',
					'callback'            => [ $this, 'update_item' ],
					'permission_callback' => static fn () => current_user_can( 'smc__rename_media_folders' ),
					'args'                => [
						'name' => [
							'description' => __( 'New name for the folder.', 'smcstylus-media-manager' ),
							'type'        => 'string',
							'required'    => true,
							'maxLength'   => 200,
						],
					],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete_item' ],
					'permission_callback' => static fn () => current_user_can( 'smc__delete_media_folders' ),
				],
				'schema' => [ $this, 'get_public_item_schema' ],
			]
		);
	}

	/**
	 * GET /folders — the full nested tree.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function get_items( $request ): \WP_REST_Response {
		return new \WP_REST_Response( [ 'tree' => $this->tree->get_tree() ], 200 );
	}

	/**
	 * POST /folders — create a folder under parent_id.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function create_item( $request ): \WP_REST_Response {
		$folder = $this->repository->create( (int) $request['parent_id'], (string) $request['name'] );
		if ( is_wp_error( $folder ) ) {
			return $this->error_response( $folder );
		}
		return new \WP_REST_Response( $this->serialize( $folder ), 201 );
	}

	/**
	 * PATCH /folders/{id} — rename a folder. TWO response shapes:
	 *
	 *   - EMPTY folder: the v0.5 fast path (repository rename_empty(), the
	 *     dir is renamed inline) → 200 with the updated folder object.
	 *   - NON-empty folder: rename_empty() refuses (`smc__folder_not_empty`)
	 *     and the request FALLS THROUGH to the move engine's
	 *     plan_folder_rename() → 202 Accepted `{ operation_id }` — the
	 *     async contract: nothing has moved yet, the client drives the
	 *     operation to completion via POST /operations/{operation_id}/run
	 *     (same driver loop as attachment moves).
	 *
	 * This fall-through is the SINGLE entry point for non-empty renames —
	 * the repository intentionally has no non-empty rename method.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function update_item( $request ): \WP_REST_Response {
		$id = (int) $request['id'];
		// Root (id 0) is synthetic and cannot be renamed — 404 before the repo.
		if ( $id <= 0 || null === $this->repository->get( $id ) ) {
			return $this->error_response( self::not_found_error() );
		}
		$current = $this->repository->get( $id );
		$folder  = $this->engine->guard_structure_change(
			(string) $current->relative_path,
			fn () => $this->repository->rename_empty( $id, (string) $request['name'] )
		);
		if ( is_wp_error( $folder ) ) {
			if ( 'smc__folder_not_empty' === $folder->get_error_code() ) {
				return $this->plan_rename_operation( $id, (string) $request['name'] );
			}
			return $this->error_response( $folder );
		}
		return new \WP_REST_Response( $this->serialize( $folder ), 200 );
	}

	/**
	 * The non-empty PATCH fall-through: plan (never execute) a
	 * folder_rename operation through the engine. 202 `{ operation_id }`.
	 */
	private function plan_rename_operation( int $id, string $name ): \WP_REST_Response {
		// Renaming a non-empty folder changes the URL of every file inside it, including files of other users: it is an
		// administrator action (the per-attachment check of a move cannot be expressed on a whole subtree), and it must be
		// refused before the engine syncs the subtree or takes any lock.
		if ( ! current_user_can( 'manage_options' ) ) {
			return $this->error_response( SMC__Capabilities::not_allowed_error() );
		}
		$operation_id = $this->engine->plan_folder_rename( $id, $name );
		if ( is_wp_error( $operation_id ) ) {
			return $this->error_response( $operation_id );
		}
		return new \WP_REST_Response( [ 'operation_id' => $operation_id ], 202 );
	}

	/**
	 * DELETE /folders/{id} — delete an EMPTY folder.
	 *
	 * @param \WP_REST_Request $request Current request.
	 */
	public function delete_item( $request ): \WP_REST_Response {
		$id = (int) $request['id'];
		// Root (id 0) is synthetic and cannot be deleted — 404 before the repo.
		if ( $id <= 0 || null === $this->repository->get( $id ) ) {
			return $this->error_response( self::not_found_error() );
		}
		$deleted = $this->engine->guard_structure_change(
			(string) $this->repository->get( $id )->relative_path,
			fn () => $this->repository->delete_empty( $id )
		);
		if ( is_wp_error( $deleted ) ) {
			return $this->error_response( $deleted );
		}
		return new \WP_REST_Response( [ 'deleted' => true ], 200 );
	}

	public function get_item_schema(): array {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$this->schema = [
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'smc__folder',
			'type'       => 'object',
			'properties' => [
				'id'            => [
					'description' => __( 'Unique identifier for the folder.', 'smcstylus-media-manager' ),
					'type'        => 'integer',
					'readonly'    => true,
				],
				'parent_id'     => [
					'description' => __( 'Id of the parent folder (0 = uploads root, -1 for Root itself).', 'smcstylus-media-manager' ),
					'type'        => 'integer',
				],
				'name'          => [
					'description' => __( 'Folder name (single path segment).', 'smcstylus-media-manager' ),
					'type'        => 'string',
				],
				'relative_path' => [
					'description' => __( 'Path relative to the uploads directory, forward slashes, no leading or trailing slash.', 'smcstylus-media-manager' ),
					'type'        => 'string',
					'readonly'    => true,
				],
				'status'        => [
					'description' => __( 'Folder status.', 'smcstylus-media-manager' ),
					'type'        => 'string',
					'readonly'    => true,
				],
				'child_count'   => [
					'description' => __( 'Number of direct child folders.', 'smcstylus-media-manager' ),
					'type'        => 'integer',
					'readonly'    => true,
				],
			],
		];

		return $this->add_additional_fields_schema( $this->schema );
	}

	/** Folder value object → response shape (mirrors get_item_schema()). */
	private function serialize( SMC__Folder $folder ): array {
		return [
			'id'            => $folder->id,
			'parent_id'     => $folder->parent_id,
			'name'          => $folder->name,
			'relative_path' => $folder->relative_path,
			'status'        => $folder->status,
			'child_count'   => $folder->child_count,
		];
	}

	/** Domain error → HTTP status. Body is always `{ code, message }`. */
	private function error_response( \WP_Error $error ): \WP_REST_Response {
		$status = match ( $error->get_error_code() ) {
			'smc__folder_exists', 'smc__folder_not_empty', 'smc__rename_uncovered_files',
			'smc__health_check_failed', 'smc__operation_locked' => 409,
			'smc__insufficient_permissions'                     => 403,
			'smc__folder_not_found'                             => 404,
			default                                             => 400,
		};
		return new \WP_REST_Response(
			[ 'code' => $error->get_error_code(), 'message' => $error->get_error_message() ],
			$status
		);
	}

	private static function not_found_error(): \WP_Error {
		return new \WP_Error(
			'smc__folder_not_found',
			__( 'The requested folder does not exist.', 'smcstylus-media-manager' )
		);
	}
}
