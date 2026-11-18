<?php
/**
 * SMCStylus Media Manager – Hand-wired composition root.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Hand-wired composition root. Constructors do no work; every service
 * exposes register() which adds its hooks. No DI container.
 */
final class SMC__Plugin {

	/** @var array<string, object> */
	private array $services = [];

	private bool $booted = false;

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		Settings\SMC__Settings::ensure_defaults();
		Database\SMC__Schema::maybe_upgrade();
		// Services are appended here task by task. Order matters only
		// where noted; each register() is independent.
		$folder_repository = new Folders\SMC__Folder_Repository();
		$folders_table     = new Database\SMC__Folders_Table();
		$items_table       = new Database\SMC__Items_Table();
		$folder_resolver   = new Media\SMC__Folder_Resolver( $folder_repository );
		// Null-object factory: callers never test for WPML — they call the bridge.
		// BOTH signals are required for the real bridge: Polylang's WPML compat
		// shim registers the 'wpml_current_language' filter too, but has no
		// icl_translations table — the filter alone would wire a bridge whose
		// queries silently return zero counts. ICL_SITEPRESS_VERSION is defined
		// by WPML core only.
		$wpml = ( defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_current_language' ) )
			? new Media\SMC__Wpml_Bridge()
			: new Media\SMC__Null_Wpml_Bridge();

		$this->services['folder_repository']  = $folder_repository;
		$this->services['items_table']        = $items_table;
		$this->services['folder_resolver']    = $folder_resolver;
		$this->services['attachment_indexer'] = new Media\SMC__Attachment_Indexer( $items_table, $folder_resolver );
		$this->services['wpml_bridge']        = $wpml;
		$this->services['tree_service']       = new Folders\SMC__Folder_Tree_Service( $folders_table, $items_table, $wpml );
		$this->services['query_filter']       = new Media\SMC__Attachment_Query_Filter( $folder_repository );
		$operations_table                     = new Database\SMC__Operations_Table();
		$journal_table                        = new Database\SMC__Journal_Table();
		$this->services['operations_table']   = $operations_table;
		$this->services['journal_table']      = $journal_table;
		$reconciliation                       = new Folders\SMC__Reconciliation( $folder_repository, $items_table, $journal_table, $operations_table );
		$this->services['reconciliation']     = $reconciliation;
		$this->services['reconciliation_scheduler'] = new Folders\SMC__Reconciliation_Scheduler( $reconciliation, $operations_table );
		$this->services['reconciliation_export'] = new Admin\SMC__Reconciliation_Export( $journal_table );
		$this->services['folder_sync']        = new Folders\SMC__Folder_Sync( $folder_repository, $items_table, $folder_resolver, $folders_table, $reconciliation );
		$this->services['upload_router']      = new Media\SMC__Upload_Dir_Router( $folder_repository );
		$this->services['image_processor']    = new Media\SMC__Image_Processor();
		$thumbnail_regenerator                = new Media\SMC__Thumbnail_Regenerator();
		$this->services['thumbnail_regenerator'] = $thumbnail_regenerator;
		$thumbnail_queue                      = new Media\SMC__Thumbnail_Queue( $thumbnail_regenerator );
		$this->services['thumbnail_queue']    = $thumbnail_queue;
		$this->services['thumbnails_page']    = new Admin\SMC__Thumbnails_Page( $thumbnail_regenerator, $thumbnail_queue );
		$orphan_registrar                     = new Media\SMC__Orphan_Registrar();
		$this->services['orphan_registrar']   = $orphan_registrar;
		$this->services['orphans_page']       = new Admin\SMC__Orphans_Page( $journal_table, $orphan_registrar );
		$url_map                              = new Rewrite\SMC__Url_Map_Repository();
		$this->services['url_map']            = $url_map;
		$this->services['settings']           = new Settings\SMC__Settings( $url_map, $operations_table );
		$this->services['role_permissions']   = new Security\SMC__Role_Permissions();
		$this->services['settings_page']      = new Admin\SMC__Settings_Page();
		$this->services['serialized_replacer'] = new Rewrite\SMC__Serialized_Replacer();
		$this->services['reference_locator']  = new Rewrite\SMC__Reference_Locator( $url_map, $this->services['serialized_replacer'] );
		$this->services['redirect_handler']   = new Rewrite\SMC__Redirect_Handler( $url_map );
		$health_check                         = new Rewrite\SMC__Health_Check( $url_map );
		$this->services['health_check']       = $health_check;
		$operation_locks                      = new Operations\SMC__Operation_Locks();
		$reference_rewriter                    = new Rewrite\SMC__Reference_Rewriter( $this->services['reference_locator'], $operations_table, $journal_table, $operation_locks );
		$this->services['reference_rewriter']  = $reference_rewriter;
		$this->services['operation_locks']    = $operation_locks;
		$file_mover                           = new Filesystem\SMC__File_Mover();
		$rollback_engine                      = new Operations\SMC__Rollback_Engine(
			$journal_table,
			$file_mover,
			$url_map,
			$items_table,
			$folder_resolver,
			$operations_table,
			$reference_rewriter
		);
		$this->services['rollback_engine']    = $rollback_engine;
		$move_engine                         = new Operations\SMC__Move_Engine(
			$folder_repository,
			$operations_table,
			$journal_table,
			$operation_locks,
			$wpml,
			$health_check,
			$items_table,
			new Filesystem\SMC__File_Manifest_Builder(),
			$file_mover,
			new Operations\SMC__Attachment_Db_Updater( $items_table, $folder_resolver, $url_map ),
			$rollback_engine,
			$this->services['folder_sync']
		);
		$this->services['move_engine']        = $move_engine;
		$batch_runner                         = new Operations\SMC__Batch_Runner( $move_engine, $reference_rewriter, $operations_table, $journal_table );
		$this->services['batch_runner']       = $batch_runner;
		$operation_report                     = new Operations\SMC__Operation_Report( $operations_table, $journal_table );
		$this->services['operation_report']   = $operation_report;
		$this->services['assets']             = new Admin\SMC__Assets( $operations_table );
		$this->services['media_library_ui']   = new Admin\SMC__Media_Library_UI(
			$folder_repository,
			$items_table,
			$this->services['tree_service'],
			$this->services['move_engine'],
			$this->services['batch_runner']
		);
		$this->services['help_page']          = new Admin\SMC__Help_Page();

		foreach ( $this->services as $service ) {
			if ( method_exists( $service, 'register' ) ) {
				$service->register();
			}
		}

		add_filter( 'wpmu_drop_tables', [ Database\SMC__Schema::class, 'drop_with_site' ], 10, 2 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command(
				'smcstylus-media-manager',
				new CLI\SMC__Commands(
					$this->services['folder_sync'],
					$folders_table,
					$this->services['reference_locator'],
					$this->services['reference_rewriter'],
					$this->services['batch_runner'],
					$this->services['move_engine'],
					$this->services['rollback_engine'],
					$this->services['operation_report'],
					$thumbnail_queue,
					$orphan_registrar
				)
			);
		}

		add_action( 'rest_api_init', function (): void {
			( new REST\SMC__Folders_Controller( $this->services['folder_repository'], $this->services['tree_service'], $this->services['move_engine'] ) )->register_routes();
			( new REST\SMC__Sync_Controller(
				$this->services['folder_sync'],
				$this->services['operations_table'],
				$this->services['reconciliation']
			) )->register_routes();
			( new REST\SMC__Attachments_Controller(
				$this->services['move_engine'],
				$this->services['operations_table'],
				$this->services['batch_runner']
			) )->register_routes();
			( new REST\SMC__Operations_Controller(
				$this->services['batch_runner'],
				$this->services['rollback_engine'],
				$this->services['operations_table'],
				$this->services['journal_table']
			) )->register_routes();
			( new REST\SMC__Thumbnails_Controller( $this->services['thumbnail_regenerator'], $this->services['thumbnail_queue'] ) )->register_routes();
			( new REST\SMC__Orphans_Controller( $this->services['orphan_registrar'] ) )->register_routes();
		} );
	}

	/** The wired services, for classes that cannot take them by injection. @return array<string, object> */
	public function container(): array {
		return $this->services;
	}
}
