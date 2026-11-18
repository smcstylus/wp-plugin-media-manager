<?php
/**
 * SMCStylus Media Manager – Per-screen asset enqueuing.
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

use SMC__Media_Manager\Media\SMC__Attachment_Query_Filter;
use SMC__Media_Manager\Folders\SMC__Reconciliation;
use SMC__Media_Manager\Folders\SMC__Reconciliation_Scheduler;
use SMC__Media_Manager\Database\SMC__Operations_Table;
use SMC__Media_Manager\Rewrite\SMC__Reference_Rewriter;

/**
 * Per-screen asset enqueuing. Three surfaces, three hooks, nothing global:
 *
 *  - upload.php (admin_enqueue_scripts) -> media-library bundle + sidebar root.
 *  - wp_enqueue_media                   -> media-modal bundle (AttachmentsBrowser
 *                                          bridge + plupload target wiring).
 *  - enqueue_block_editor_assets        -> editor bundle (apiFetch upload middleware).
 *
 * The inline `SMC__MediaManagerConfig` is attached BEFORE both the library
 * and the modal handles: the modal bundle loads on editor/product screens
 * where the library handle does not exist, and its bridge guard reads
 * `SMC__MediaManagerConfig.modalUi` (the modal_ui_enabled kill-switch)
 * from its own handle's config.
 */
final class SMC__Assets {

	private const HANDLE_PREFIX = 'smcstylus-media-manager-';

	public function __construct( private ?SMC__Operations_Table $operations = null ) {
	}

	public function register(): void {
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
		add_action( 'wp_enqueue_media', [ $this, 'enqueue_media_modal_assets' ] );
		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_editor_assets' ] );
		add_action( 'all_admin_notices', [ $this, 'print_root_container' ] );
	}

	/**
	 * upload.php only — the media library sidebar bundle.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( 'upload.php' !== $hook_suffix ) {
			return;
		}
		$this->enqueue_bundle( 'media-library', true );
	}

	/**
	 * Anywhere core sets up the media modal (editor, product screens, ...).
	 * The extra media-views dependency makes the bridge's load-after-
	 * media-views ordering structural (wp.media.view must exist when the
	 * bundle evaluates), not incidental to head/footer placement.
	 */
	public function enqueue_media_modal_assets(): void {
		$this->enqueue_bundle( 'media-modal', true, [ 'media-views' ] );
	}

	/**
	 * Block editor screens — the apiFetch middleware that routes Gutenberg's
	 * direct REST uploads into the selected target folder. Needs no config:
	 * it only reads the shared store, which the modal UI populates.
	 */
	public function enqueue_editor_assets(): void {
		$this->enqueue_bundle( 'editor', false );
	}

	/**
	 * The React mount point for the upload.php sidebar. Printed via
	 * all_admin_notices so it lands inside #wpbody-content before .wrap.
	 * The media-library bundle relocates it below the full-width filters,
	 * beside either the list rows or the thumbnail region.
	 */
	public function print_root_container(): void {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'upload' !== $screen->id ) {
			return;
		}
		echo '<div id="smc__media-manager-root" class="smc__media-manager"></div>';
	}

	/**
	 * Enqueue one built bundle: script (footer) + optional extracted style,
	 * translations, and — for config-consuming bundles — the inline config.
	 *
	 * @param string   $bundle      Entry name (media-library|media-modal|editor).
	 * @param bool     $with_config Attach the inline SMC__MediaManagerConfig.
	 * @param string[] $extra_deps  Script handles merged into the generated
	 *                              .asset.php dependency list.
	 */
	private function enqueue_bundle( string $bundle, bool $with_config, array $extra_deps = [] ): void {
		$handle = self::HANDLE_PREFIX . $bundle;
		// Idempotency: core guards wp_enqueue_media() with did_action(), but a
		// direct repeat fire must not stack duplicate inline config blocks.
		if ( wp_script_is( $handle, 'enqueued' ) ) {
			return;
		}
		$asset_file = SMC__MEDIA_MANAGER_PATH . 'assets/build/' . $bundle . '.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;

		wp_enqueue_script(
			$handle,
			SMC__MEDIA_MANAGER_URL . 'assets/build/' . $bundle . '.js',
			array_values( array_unique( array_merge( $asset['dependencies'] ?? [], $extra_deps ) ) ),
			$asset['version'] ?? SMC__MEDIA_MANAGER_VERSION,
			true
		);

		if ( $with_config ) {
			wp_add_inline_script( $handle, $this->inline_config(), 'before' );
		}

		wp_set_script_translations(
			$handle,
			'smcstylus-media-manager',
			SMC__MEDIA_MANAGER_PATH . 'languages'
		);

		$style_file = SMC__MEDIA_MANAGER_PATH . 'assets/build/style-' . $bundle . '.css';
		if ( file_exists( $style_file ) ) {
			wp_enqueue_style(
				$handle,
				SMC__MEDIA_MANAGER_URL . 'assets/build/style-' . $bundle . '.css',
				[],
				$asset['version'] ?? SMC__MEDIA_MANAGER_VERSION
			);
		}
	}

	/**
	 * The shared JS config. Built per request so caps/settings are current.
	 */
	private function inline_config(): string {
		$settings = get_option( 'smc__media_manager_settings', [] );
		if ( ! is_array( $settings ) ) {
			$settings = [];
		}
		$config = [
			'restBase' => esc_url_raw( rest_url( 'smcstylus-media-manager/v1' ) ),
			'queryVar' => SMC__Attachment_Query_Filter::QUERY_VAR,
			'activeOperationId' => $this->active_rewrite_operation_id(),
			// Kill-switch defaults ON: only an explicit false disables the
			// modal UI. A missing option/key (e.g. plugin updated without
			// reactivation) must fail OPEN, matching the JS guard
			// (`modalUi !== false`).
			'modalUi'  => (bool) ( $settings['modal_ui_enabled'] ?? true ),
			'caps'     => [
				'create'   => current_user_can( 'smc__create_media_folders' ),
				'rename'   => current_user_can( 'smc__rename_media_folders' ),
				'delete'   => current_user_can( 'smc__delete_media_folders' ),
				'manage'   => current_user_can( 'smc__manage_media_folders' ),
				'move'     => current_user_can( 'smc__move_media_files' ),
				'bulkMove' => current_user_can( 'smc__bulk_move_media_files' ),
				'rollback' => current_user_can( 'smc__rollback_media_operations' ),
			],
			'reconciliation' => $this->reconciliation_config(),
		];

		return 'var SMC__MediaManagerConfig = ' . wp_json_encode( $config ) . ';';
	}

	private function active_rewrite_operation_id(): string {
		if ( null === $this->operations
			|| ! current_user_can( 'smc__view_media_operation_logs' )
			|| ! current_user_can( 'smc__move_media_files' )
		) {
			return '';
		}
		$operation = $this->operations->latest_active( SMC__Reference_Rewriter::OPERATION_TYPE );
		if ( null === $operation ) {
			return '';
		}
		// The operations API shows an operation only to its owner and to administrators: do not adopt one that would answer 403.
		$mine = (int) $operation->user_id > 0 && (int) $operation->user_id === get_current_user_id();
		return $mine || current_user_can( 'manage_options' ) ? (string) $operation->operation_id : '';
	}

	/** @return array<string,int|string> */
	private function reconciliation_config(): array {
		$report  = get_option( SMC__Reconciliation::LAST_REPORT_OPTION, [] );
		$summary = is_array( $report ) && is_array( $report['summary'] ?? null ) ? $report['summary'] : [];
		$status  = get_option( SMC__Reconciliation_Scheduler::STATUS_OPTION, [] );
		$status  = is_array( $status ) ? $status : [];

		return [
			'missing_files'      => (int) ( $summary['missing_files'] ?? 0 ),
			'unregistered_files' => (int) ( $summary['unregistered_files'] ?? 0 ),
			'total'              => (int) ( $summary['total'] ?? 0 ),
			'lastReconciled'     => (string) get_option( SMC__Reconciliation::LAST_RECONCILED_OPTION, '' ),
			'cronStatus'         => sanitize_key( (string) ( $status['status'] ?? 'idle' ) ),
			'downloadUrl'        => current_user_can( 'smc__view_media_operation_logs' ) && [] !== $summary
				? SMC__Reconciliation_Export::download_url()
				: '',
		];
	}
}
