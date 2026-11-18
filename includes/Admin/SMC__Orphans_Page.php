<?php
/**
 * SMCStylus Media Manager – Review and explicitly register files reported as unregistered.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Admin;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Journal_Table;
use SMC__Media_Manager\Folders\SMC__Reconciliation;
use SMC__Media_Manager\Media\SMC__Orphan_Registrar;

/** Review and explicitly register files reported as unregistered. */
final class SMC__Orphans_Page {

	private const SLUG   = 'smc__media-manager-orphans';
	private const ACTION = 'smc__register_media_orphan';

	public function __construct( private SMC__Journal_Table $journal, private SMC__Orphan_Registrar $registrar ) {
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle_register' ] );
	}

	public function register_menu(): void {
		add_submenu_page( 'upload.php', __( 'Unregistered Media', 'smcstylus-media-manager' ), __( 'Unregistered Media', 'smcstylus-media-manager' ), 'smc__register_media_orphans', self::SLUG, [ $this, 'render' ] );
	}

	public function render(): void {
		if ( ! current_user_can( 'smc__register_media_orphans' ) ) {
			wp_die( esc_html__( 'You are not allowed to register media files.', 'smcstylus-media-manager' ) );
		}
		$rows = $this->rows();
		echo '<div class="wrap"><h1>' . esc_html__( 'Unregistered Media', 'smcstylus-media-manager' ) . '</h1>';
		if ( isset( $_GET['registered'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- status message only.
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The file was registered in the Media Library.', 'smcstylus-media-manager' ) . '</p></div>';
		}
		if ( [] === $rows ) {
			echo '<p>' . esc_html__( 'The latest library scan did not report unregistered image files.', 'smcstylus-media-manager' ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html__( 'Registering creates a Media Library attachment and thumbnails. The original file stays in its current folder.', 'smcstylus-media-manager' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Relative path', 'smcstylus-media-manager' ) . '</th><th>' . esc_html__( 'Detected', 'smcstylus-media-manager' ) . '</th><th>' . esc_html__( 'Action', 'smcstylus-media-manager' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$path = (string) $row->source_relative_path;
			echo '<tr><td><code>' . esc_html( $path ) . '</code></td><td>' . esc_html( (string) $row->completed_at ) . '</td><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="path" value="' . esc_attr( $path ) . '">';
			wp_nonce_field( self::ACTION . ':' . $path );
			submit_button( __( 'Register', 'smcstylus-media-manager' ), 'secondary small', 'submit', false );
			echo '</form></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public function handle_register(): void {
		if ( ! current_user_can( 'smc__register_media_orphans' ) || ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You are not allowed to register media files.', 'smcstylus-media-manager' ) );
		}
		// Not sanitize_text_field(): it strips `%XX` sequences that are valid in file names. The nonce is bound to this exact value and the registrar validates it as a path.
		$path = isset( $_POST['path'] ) && is_scalar( $_POST['path'] ) ? wp_unslash( (string) $_POST['path'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		check_admin_referer( self::ACTION . ':' . $path );
		$result = $this->registrar->register_file( $path );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
		wp_safe_redirect( add_query_arg( [ 'page' => self::SLUG, 'registered' => $result ], admin_url( 'upload.php' ) ) );
		exit;
	}

	/** @return object[] */
	private function rows(): array {
		$report = get_option( SMC__Reconciliation::LAST_REPORT_OPTION, [] );
		$id     = is_array( $report ) ? (string) ( $report['operation_id'] ?? '' ) : '';
		if ( '' === $id ) {
			return [];
		}
		return array_values( array_filter( $this->journal->reconciliation_rows( $id ), static fn ( object $row ): bool => SMC__Reconciliation::ERROR_UNREGISTERED_FILE === $row->error_code ) );
	}
}
