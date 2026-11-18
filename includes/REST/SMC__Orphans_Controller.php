<?php
/**
 * SMCStylus Media Manager – REST surface for unregistered files.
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

use SMC__Media_Manager\Media\SMC__Orphan_Registrar;
use SMC__Media_Manager\Security\SMC__Path_Validator;

final class SMC__Orphans_Controller extends \WP_REST_Controller {

	public function __construct( private SMC__Orphan_Registrar $registrar ) {
		$this->namespace = 'smcstylus-media-manager/v1';
		$this->rest_base = 'orphans';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/register',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'register_file' ],
				'permission_callback' => static fn () => current_user_can( 'smc__register_media_orphans' ) && current_user_can( 'upload_files' ),
				'args'                => [
					// No sanitize_text_field(): it strips `%XX` sequences, which are valid in file names.
					'path' => [
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static fn ( $value ): bool => is_string( $value ) && '' !== $value && ! is_wp_error( SMC__Path_Validator::normalize( $value ) ) && '' !== SMC__Path_Validator::normalize( $value ),
					],
				],
			]
		);
	}

	public function register_file( \WP_REST_Request $request ): \WP_REST_Response {
		$result = $this->registrar->register_file( (string) $request['path'] );
		if ( is_wp_error( $result ) ) {
			return new \WP_REST_Response( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ], 400 );
		}
		return new \WP_REST_Response( [ 'attachment_id' => $result, 'edit_url' => get_edit_post_link( $result, 'raw' ) ], 201 );
	}
}
