<?php
/**
 * SMCStylus Media Manager – Registers an existing uploads file as a WordPress attachment without moving it.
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

use SMC__Media_Manager\Folders\SMC__Sync_Ignore_List;
use SMC__Media_Manager\Security\SMC__Path_Validator;
use WP_Error;

/** Registers an existing uploads file as a WordPress attachment without moving it. */
final class SMC__Orphan_Registrar {

	public function __construct( private ?SMC__Svg_Sanitizer $svg = null ) {
		$this->svg ??= new SMC__Svg_Sanitizer();
	}

	public function register_file( string $relative_path ): int|WP_Error {
		$relative_path = SMC__Path_Validator::normalize( $relative_path );
		if ( is_wp_error( $relative_path ) || '' === $relative_path ) {
			return is_wp_error( $relative_path ) ? $relative_path : new WP_Error( 'smc__invalid_orphan_path', __( 'Provide a file path inside uploads.', 'smcstylus-media-manager' ) );
		}
		// Files in the top-level folders that scans skip (other plugins' private uploads, caches, logs, WooCommerce downloads)
		// are not this plugin's to put in the Media Library, whoever asks.
		if ( str_contains( $relative_path, '/' ) && SMC__Sync_Ignore_List::matches( (string) strtok( $relative_path, '/' ), SMC__Sync_Ignore_List::directories() ) ) {
			return new WP_Error( 'smc__orphan_ignored_dir', __( 'Files in this folder belong to WordPress or to another plugin and are not registered.', 'smcstylus-media-manager' ) );
		}
		$uploads = wp_upload_dir();
		$base    = realpath( $uploads['basedir'] );
		$real    = realpath( trailingslashit( $uploads['basedir'] ) . $relative_path );
		if ( false === $base || false === $real || ! is_file( $real ) || is_link( trailingslashit( $uploads['basedir'] ) . $relative_path ) || ! str_starts_with( $real, trailingslashit( $base ) ) ) {
			return new WP_Error( 'smc__orphan_file_missing', __( 'The file does not exist inside the uploads directory.', 'smcstylus-media-manager' ) );
		}
		// One base for everything stored: the relative path comes from the resolved
		// base, and WordPress is handed the path under the uploads directory as it
		// knows it. Mixing the two (a symlinked uploads directory) makes core store
		// an absolute path as the attachment file.
		$relative_path = substr( $real, strlen( trailingslashit( $base ) ) );
		$file          = trailingslashit( $uploads['basedir'] ) . $relative_path;

		global $wpdb;
		$existing = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $relative_path )
		);
		if ( $existing > 0 ) {
			return new WP_Error( 'smc__orphan_already_registered', __( 'This file is already registered in the Media Library.', 'smcstylus-media-manager' ), [ 'attachment_id' => $existing ] );
		}

		$type = wp_check_filetype_and_ext( $real, wp_basename( $real ) );
		$mime = (string) ( $type['type'] ?? '' );
		if ( '' === $mime || ! str_starts_with( $mime, 'image/' ) ) {
			return new WP_Error( 'smc__orphan_unsupported_type', __( 'Only supported image files can be registered.', 'smcstylus-media-manager' ) );
		}

		// An SVG is markup that runs in the browser: it is sanitised in place
		// first, and one that cannot be made safe is not registered at all.
		if ( 'image/svg+xml' === $mime ) {
			$clean = $this->svg->sanitize_file( $real );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
		}

		$id = wp_insert_attachment(
			[
				'post_title'     => sanitize_text_field( pathinfo( wp_basename( $relative_path ), PATHINFO_FILENAME ) ),
				'post_mime_type' => $mime,
				'post_status'    => 'inherit',
				'guid'           => trailingslashit( $uploads['baseurl'] ) . str_replace( '%2F', '/', rawurlencode( $relative_path ) ),
			],
			$file,
			0,
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_attached_file( $id, $relative_path );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$metadata = wp_generate_attachment_metadata( $id, $file );
		if ( is_array( $metadata ) ) {
			wp_update_attachment_metadata( $id, $metadata );
		}
		do_action( 'smc__media_manager_tree_changed' );
		return $id;
	}
}
