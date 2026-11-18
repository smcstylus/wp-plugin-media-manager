<?php
/**
 * SMCStylus Media Manager – Request-scoped upload_dir routing: when an upload request carries a target folder id, and the full gate passes, the 'upload_dir' filter is attached for the remainder of the request so the file lands inside that folder.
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

use SMC__Media_Manager\Folders\SMC__Folder_Repository;
use SMC__Media_Manager\Security\SMC__Path_Validator;
use WP_REST_Request;

/**
 * Request-scoped upload_dir routing: when an upload request carries a target
 * folder id, and the full gate passes, the 'upload_dir' filter is attached
 * for the remainder of the request so the file lands inside that folder.
 *
 * Two ingress paths:
 * 1. Plupload/async (async-upload.php) and the browser uploader (media-new.php)
 *    via admin_init — gated by login + upload_files + the 'media-form' nonce +
 *    folder resolution + physical path validation.
 * 2. REST POST /wp/v2/media via rest_request_before_callbacks — core has
 *    already authenticated and nonce-verified by then; we still require
 *    upload_files + folder resolution + path validation.
 *
 * Target folder id 0 (Root) is valid: the gate passes and filter_upload_dir()
 * is a no-op for '' (upload to the uploads root = default behavior).
 *
 * The filter is removed on wp_handle_upload (belt-and-braces per spec 12.4 —
 * the request ends right after anyway).
 */
final class SMC__Upload_Dir_Router {

	public const FIELD  = 'smc__media_manager_target_folder';
	public const HEADER = 'X-SMC-Media-Manager-Folder';

	/** Validated uploads-relative target path ('' = Root), null = not routing. */
	private ?string $target = null;

	public function __construct( private SMC__Folder_Repository $folders ) {
	}

	public function register(): void {
		add_action( 'admin_init', [ $this, 'maybe_route_admin_upload' ] );
		add_filter( 'rest_request_before_callbacks', [ $this, 'maybe_route_rest_upload' ], 10, 3 );
		add_filter( 'wp_handle_upload', [ $this, 'detach_after_upload' ] );
	}

	/**
	 * Plupload/async ingress: async-upload.php or media-new.php POST carrying
	 * the target folder field. Full gate incl. the 'media-form' media nonce.
	 */
	public function maybe_route_admin_upload(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence check only; the nonce is verified below before anything is trusted.
		if ( ! isset( $_POST[ self::FIELD ] ) ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			return;
		}
		global $pagenow;
		if ( ! in_array( (string) $pagenow, [ 'async-upload.php', 'media-new.php' ], true ) ) {
			return;
		}
		if ( false === check_ajax_referer( 'media-form', '_wpnonce', false ) ) {
			return;
		}
		if ( ! $this->gate_from_post() ) {
			return;
		}
		add_filter( 'upload_dir', [ $this, 'filter_upload_dir' ] );
	}

	/**
	 * REST ingress: POST /wp/v2/media with the X-SMC-Media-Manager-Folder
	 * header (or the body param). Core has already authenticated and verified
	 * the REST nonce before rest_request_before_callbacks fires; the gate
	 * still requires upload_files + folder resolution + path validation.
	 *
	 * @param mixed $response Result to send (usually null at this point).
	 * @param mixed $handler  Route handler used for the request.
	 * @param mixed $request  Request used to generate the response.
	 * @return mixed Unmodified $response — this hook is used for its timing only.
	 */
	public function maybe_route_rest_upload( mixed $response, mixed $handler, mixed $request ): mixed {
		if ( ! $request instanceof WP_REST_Request ) {
			return $response;
		}
		if ( 'POST' !== $request->get_method() || '/wp/v2/media' !== $request->get_route() ) {
			return $response;
		}
		$raw = $request->get_header( self::HEADER );
		if ( null === $raw ) {
			$raw = $request->get_param( self::FIELD );
		}
		if ( ! is_scalar( $raw ) || '' === (string) $raw ) {
			return $response;
		}
		if ( ! $this->gate( absint( $raw ) ) ) {
			return $response;
		}
		add_filter( 'upload_dir', [ $this, 'filter_upload_dir' ] );
		return $response;
	}

	/**
	 * Reroute uploads into the validated target folder. No-op while no target
	 * is set (or the target is Root '').
	 *
	 * @param array<string, mixed> $dirs upload_dir() values.
	 * @return array<string, mixed>
	 */
	public function filter_upload_dir( array $dirs ): array {
		if ( null === $this->target || '' === $this->target ) {
			return $dirs;
		}
		$dirs['subdir'] = '/' . $this->target;
		$dirs['path']   = $dirs['basedir'] . '/' . $this->target;
		$dirs['url']    = $dirs['baseurl'] . '/' . $this->target;
		return $dirs;
	}

	/**
	 * Belt-and-braces removal right after the file lands (spec 12.4): the
	 * filter is request-scoped and must never outlive its one upload.
	 *
	 * @param array<string, mixed> $upload wp_handle_upload() result.
	 * @return array<string, mixed> Unmodified.
	 */
	public function detach_after_upload( array $upload ): array {
		remove_filter( 'upload_dir', [ $this, 'filter_upload_dir' ] );
		$this->target = null;
		return $upload;
	}

	/**
	 * Test seam (inert unless SMC_MEDIA_MANAGER_TESTING is defined): force the
	 * routing target without running the gate.
	 */
	public function set_target_for_testing( string $path ): void {
		if ( defined( 'SMC_MEDIA_MANAGER_TESTING' ) && constant( 'SMC_MEDIA_MANAGER_TESTING' ) ) {
			$this->target = $path;
		}
	}

	/**
	 * Test seam (inert unless SMC_MEDIA_MANAGER_TESTING is defined): run the gate minus the nonce check — login +
	 * capability + folder resolution + physical path validation. Nonce
	 * behavior itself is covered by core; the real request paths keep it.
	 */
	public function gate_passes_for_testing(): bool {
		return defined( 'SMC_MEDIA_MANAGER_TESTING' ) && constant( 'SMC_MEDIA_MANAGER_TESTING' ) && $this->gate_from_post();
	}

	/**
	 * Gate using the folder id posted in the plupload/browser-uploader field.
	 */
	private function gate_from_post(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the nonce before trusting the routed target; the id is absint()-cast and only ever resolved against our own index.
		if ( ! isset( $_POST[ self::FIELD ] ) || ! is_scalar( $_POST[ self::FIELD ] ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return $this->gate( absint( wp_unslash( (string) $_POST[ self::FIELD ] ) ) );
	}

	/**
	 * The gate: login + upload_files + folder resolves via the repository +
	 * its relative_path passes validate_existing_dir(). On full pass the
	 * validated relative path is stored as the routing target.
	 */
	private function gate( int $folder_id ): bool {
		if ( ! is_user_logged_in() || ! current_user_can( 'upload_files' ) ) {
			return false;
		}
		$folder = $this->folders->get( $folder_id );
		if ( null === $folder ) {
			return false;
		}
		$path = SMC__Path_Validator::validate_existing_dir( $folder->relative_path );
		if ( is_wp_error( $path ) ) {
			return false;
		}
		$this->target = $path;
		return true;
	}
}
