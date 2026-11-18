<?php
/**
 * SMCStylus Media Manager – Plugin uninstall, honouring the per-site uninstall mode setting.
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

use SMC__Media_Manager\Database\SMC__Schema;
use SMC__Media_Manager\Security\SMC__Capabilities;
use SMC__Media_Manager\Rewrite\SMC__Reference_Rewriter;
use SMC__Media_Manager\Rewrite\SMC__Url_Map_Repository;
use SMC__Media_Manager\Folders\SMC__Reconciliation;
use SMC__Media_Manager\Folders\SMC__Reconciliation_Scheduler;
use SMC__Media_Manager\Folders\SMC__Sync_Ignore_List;
use SMC__Media_Manager\Media\SMC__Thumbnail_Queue;
use SMC__Media_Manager\Security\SMC__Role_Permissions;

/**
 * Plugin uninstall, honoring the per-site `uninstall_mode` setting.
 *
 * NEVER touches media files, `_wp_attached_file`, `_wp_attachment_metadata`,
 * or attachment posts (spec 12.22) — in ANY mode.
 */
final class SMC__Uninstaller {

	public static function run(): void {
		SMC__Network::for_each_site( [ self::class, 'run_single_site' ] );
	}

	public static function run_single_site(): void {
		// Scheduled events are never "data": removed in every mode, on every site.
		SMC__Deactivation::clear_scheduled_hooks();

		$settings = get_option( 'smc__media_manager_settings' );
		$mode     = is_array( $settings ) && isset( $settings['uninstall_mode'] )
			? (string) $settings['uninstall_mode']
			: 'keep';

		if ( 'remove_all' !== $mode ) {
			// 'keep' (default): tables, options and caps stay for reinstall.
			return;
		}

		global $wpdb;

		$tables = [
			SMC__Schema::folders_table(),
			SMC__Schema::items_table(),
			SMC__Schema::operations_table(),
			SMC__Schema::journal_table(),
			SMC__Schema::url_map_table(),
		];
		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from SMC__Schema, not user input.
			$wpdb->query( "DROP TABLE IF EXISTS $table" );
		}

		delete_option( 'smc__media_manager_settings' );
		delete_option( 'smc__media_manager_db_version' );
		delete_option( 'smc__media_manager_tree_version' );
		delete_option( 'smc__media_manager_health_check' );
		delete_option( SMC__Thumbnail_Queue::OPTION );
		delete_option( SMC__Role_Permissions::VERSION_OPTION );
		delete_option( SMC__Sync_Ignore_List::EXTRA_OPTION );
		delete_option( SMC__Reference_Rewriter::DRY_RUN_GATE_OPTION );
		delete_option( SMC__Url_Map_Repository::CURSOR_OPTION );
		delete_option( SMC__Reconciliation::LAST_REPORT_OPTION );
		delete_option( SMC__Reconciliation::LAST_RECONCILED_OPTION );
		delete_option( SMC__Reconciliation_Scheduler::STATUS_OPTION );

		SMC__Capabilities::remove_from_all_roles();

		$wildcard_option_names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_smc__media_manager_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_smc__media_manager_' ) . '%',
				$wpdb->esc_like( 'smc__media_manager_lock_' ) . '%'
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_smc__media_manager_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_smc__media_manager_' ) . '%',
				$wpdb->esc_like( 'smc__media_manager_lock_' ) . '%'
			)
		);

		foreach ( $wildcard_option_names as $option_name ) {
			wp_cache_delete( (string) $option_name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
	}
}
