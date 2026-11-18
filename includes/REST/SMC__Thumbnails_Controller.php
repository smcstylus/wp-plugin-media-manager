<?php
/**
 * SMCStylus Media Manager – REST surface for the thumbnail regeneration queue.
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

use SMC__Media_Manager\Media\SMC__Thumbnail_Regenerator;
use SMC__Media_Manager\Media\SMC__Thumbnail_Queue;
use SMC__Media_Manager\Security\SMC__Capabilities;

final class SMC__Thumbnails_Controller extends \WP_REST_Controller {

	public function __construct( private SMC__Thumbnail_Regenerator $regenerator, private SMC__Thumbnail_Queue $queue ) {
		$this->namespace = 'smcstylus-media-manager/v1';
		$this->rest_base = 'thumbnails';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_items' ],
				'permission_callback' => static fn () => current_user_can( 'smc__regenerate_media_thumbnails' ),
				'args'                => [
					'page'     => [ 'type' => 'integer', 'default' => 1, 'minimum' => 1, 'sanitize_callback' => 'absint', 'validate_callback' => 'rest_validate_request_arg' ],
					'per_page' => [ 'type' => 'integer', 'default' => 100, 'minimum' => 1, 'maximum' => 500, 'sanitize_callback' => 'absint', 'validate_callback' => 'rest_validate_request_arg' ],
				],
			]
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'regenerate' ],
				'permission_callback' => static fn ( \WP_REST_Request $request ) => current_user_can( 'smc__regenerate_media_thumbnails' ) && current_user_can( 'edit_post', (int) $request['id'] ),
				'args'                => [
					'id'                  => [ 'type' => 'integer', 'minimum' => 1, 'sanitize_callback' => 'absint', 'validate_callback' => 'rest_validate_request_arg' ],
					'only_missing'        => [ 'type' => 'boolean', 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean', 'validate_callback' => 'rest_validate_request_arg' ],
					'delete_unregistered' => [ 'type' => 'boolean', 'default' => false, 'sanitize_callback' => 'rest_sanitize_boolean', 'validate_callback' => 'rest_validate_request_arg' ],
				],
			]
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/queue',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => fn () => new \WP_REST_Response( $this->queue->status(), 200 ),
					'permission_callback' => static fn () => current_user_can( 'smc__regenerate_media_thumbnails' ),
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'start_queue' ],
					'permission_callback' => static fn () => current_user_can( 'smc__regenerate_media_thumbnails' ),
					'args'                => [
						'ids'                 => [ 'type' => 'array', 'default' => [], 'items' => [ 'type' => 'integer' ] ],
						'only_missing'        => [ 'type' => 'boolean', 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ],
						'delete_unregistered' => [ 'type' => 'boolean', 'default' => false, 'sanitize_callback' => 'rest_sanitize_boolean' ],
					],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'cancel_queue' ],
					'permission_callback' => static fn () => current_user_can( 'smc__regenerate_media_thumbnails' ),
				],
			]
		);
	}

	/**
	 * Per-object authorization for a regeneration request: the plugin
	 * capability is not enough. Regenerating the whole library (no ids) and
	 * deleting files no longer registered both need `manage_options`; named
	 * ids each need `edit_post`. Returns a 403 response, or null when allowed.
	 *
	 * @param int[] $ids Requested attachment ids; empty means the whole library.
	 */
	private function refuse( array $ids, bool $delete_unregistered, bool $whole_library ): ?\WP_REST_Response {
		$admin = current_user_can( 'manage_options' );
		if ( ( $whole_library && ! $admin ) || ( $delete_unregistered && ! $admin ) || ! SMC__Capabilities::can_edit_attachments( $ids ) ) {
			return new \WP_REST_Response(
				[
					'code'    => 'smc__insufficient_permissions',
					'message' => __( 'You are not allowed to regenerate thumbnails for these items, or to delete unregistered sizes.', 'smcstylus-media-manager' ),
				],
				403
			);
		}
		return null;
	}

	/** A queue that needed manage_options, or that another user started, is only cancelled by an administrator. */
	public function cancel_queue(): \WP_REST_Response {
		if ( ! $this->queue->can_cancel( get_current_user_id(), current_user_can( 'manage_options' ) ) ) {
			return new \WP_REST_Response(
				[
					'code'    => 'smc__insufficient_permissions',
					'message' => __( 'Only an administrator, or the user who started it, may cancel this regeneration queue.', 'smcstylus-media-manager' ),
				],
				403
			);
		}
		return new \WP_REST_Response( $this->queue->cancel(), 200 );
	}

	public function start_queue( \WP_REST_Request $request ): \WP_REST_Response {
		$ids     = array_values( array_unique( array_filter( array_map( 'absint', (array) $request['ids'] ) ) ) );
		$refused = $this->refuse( $ids, (bool) $request['delete_unregistered'], [] === $ids );
		if ( null !== $refused ) {
			return $refused;
		}
		$result = $this->queue->start( $ids, (bool) $request['only_missing'], (bool) $request['delete_unregistered'], get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return new \WP_REST_Response( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ], 409 );
		}
		return new \WP_REST_Response( $result, 202 );
	}

	public function get_items( $request ): \WP_REST_Response {
		$query = new \WP_Query(
			[
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => [ 'image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/gif' ],
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'posts_per_page'         => (int) $request['per_page'],
				'paged'                  => (int) $request['page'],
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);
		$ids = array_values( array_filter( array_map( 'intval', $query->posts ), [ $this->regenerator, 'can_regenerate' ] ) );
		return new \WP_REST_Response(
			[
				'ids'         => $ids,
				'total'       => (int) $query->found_posts,
				'total_pages' => (int) $query->max_num_pages,
			],
			200
		);
	}

	public function regenerate( \WP_REST_Request $request ): \WP_REST_Response {
		$refused = $this->refuse( [ (int) $request['id'] ], (bool) $request['delete_unregistered'], false );
		if ( null !== $refused ) {
			return $refused;
		}
		$result = $this->regenerator->regenerate(
			(int) $request['id'],
			(bool) $request['only_missing'],
			(bool) $request['delete_unregistered']
		);
		if ( is_wp_error( $result ) ) {
			return new \WP_REST_Response(
				[ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ],
				SMC__Thumbnail_Regenerator::ERROR_LOCKED === $result->get_error_code() ? 409 : 400
			);
		}
		unset( $result['metadata'] );
		return new \WP_REST_Response( array_merge( [ 'id' => (int) $request['id'] ], $result ), 200 );
	}
}
