<?php
/**
 * SMCStylus Media Manager – Database schema creation and upgrades.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Database;

defined( 'ABSPATH' ) || exit;

final class SMC__Schema {

	public const DB_VERSION = '3'; // 2: journal key (operation_id, status) for the claim queries; 3: url map key on new_path.

	/** Table names without the site prefix (kept in step with the *_table() helpers below). */
	public const TABLE_SUFFIXES = [ 'folders', 'items', 'operations', 'journal', 'url_map' ];

	/** Deleting a site of a network must take this plugin's tables along. */
	public static function drop_with_site( array $tables, int $site_id ): array {
		global $wpdb;
		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$table            = $wpdb->get_blog_prefix( $site_id ) . 'smc__media_manager_' . $suffix;
			$tables[ $table ] = $table;
		}
		return $tables;
	}

	public static function folders_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'smc__media_manager_folders';
	}

	public static function items_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'smc__media_manager_items';
	}

	public static function operations_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'smc__media_manager_operations';
	}

	public static function journal_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'smc__media_manager_journal';
	}

	public static function url_map_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'smc__media_manager_url_map';
	}

	public static function install(): void {
		self::install_and_report();
		// Autoload the version row: maybe_upgrade() reads it on EVERY request,
		// so a non-autoloaded row costs one extra query per page load.
		// update_option() will not touch the autoload flag when the value is
		// unchanged, so pre-0.5.1 installs (autoload=no) are migrated by
		// delete + re-add — install() only runs on activation/upgrade, so the
		// churn is a non-issue.
		delete_option( 'smc__media_manager_db_version' );
		update_option( 'smc__media_manager_db_version', self::DB_VERSION, true );
	}

	/** @return string[] dbDelta change report (empty when schema is current). */
	public static function install_and_report(): array {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$folders    = self::folders_table();
		$items      = self::items_table();
		$operations = self::operations_table();
		$journal    = self::journal_table();
		$url_map    = self::url_map_table();

		$sql = "CREATE TABLE $folders (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
	name varchar(255) NOT NULL,
	relative_path varchar(1024) NOT NULL,
	path_hash char(32) NOT NULL,
	child_count int(10) unsigned NOT NULL DEFAULT 0,
	created_by bigint(20) unsigned NOT NULL DEFAULT 0,
	created_at datetime NOT NULL,
	updated_at datetime NOT NULL,
	status varchar(20) NOT NULL DEFAULT 'active',
	PRIMARY KEY  (id),
	UNIQUE KEY path_hash (path_hash),
	KEY parent_id (parent_id),
	KEY status (status)
) $charset;
CREATE TABLE $items (
	attachment_id bigint(20) unsigned NOT NULL,
	folder_id bigint(20) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (attachment_id),
	KEY folder_attachment (folder_id,attachment_id)
) $charset;
CREATE TABLE $operations (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	operation_id char(36) NOT NULL,
	operation_type varchar(32) NOT NULL,
	user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	total_items int(10) unsigned NOT NULL DEFAULT 0,
	done_items int(10) unsigned NOT NULL DEFAULT 0,
	failed_items int(10) unsigned NOT NULL DEFAULT 0,
	status varchar(20) NOT NULL DEFAULT 'pending',
	payload longtext NULL,
	created_at datetime NOT NULL,
	completed_at datetime NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY operation_id (operation_id),
	KEY status (status)
) $charset;
CREATE TABLE $journal (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	operation_id char(36) NOT NULL,
	attachment_id bigint(20) unsigned NULL,
	source_relative_path varchar(1024) NULL,
	destination_relative_path varchar(1024) NULL,
	payload longtext NULL,
	status varchar(20) NOT NULL DEFAULT 'pending',
	claim_token char(36) NULL,
	claimed_at datetime NULL,
	error_code varchar(64) NULL,
	created_at datetime NOT NULL,
	completed_at datetime NULL,
	rollback_status varchar(20) NULL,
	PRIMARY KEY  (id),
	KEY operation_id (operation_id),
	KEY attachment_id (attachment_id),
	KEY status_created (status,created_at),
	KEY operation_status (operation_id,status)
) $charset;
CREATE TABLE $url_map (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	attachment_id bigint(20) unsigned NOT NULL,
	old_path varchar(1024) NOT NULL,
	old_path_hash char(32) NOT NULL,
	new_path varchar(1024) NOT NULL,
	hits bigint(20) unsigned NOT NULL DEFAULT 0,
	created_at datetime NOT NULL,
	last_hit_at datetime NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY old_path_hash (old_path_hash),
	KEY attachment_id (attachment_id),
	KEY new_path (new_path(191))
) $charset;";

		$report = dbDelta( $sql );
		return array_values( $report );
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'smc__media_manager_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}
}
