<?php
/**
 * SMCStylus Media Manager – Folder domain operations: physical dirs + index rows, kept in sync.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Folders;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Folders_Table;
use SMC__Media_Manager\Database\SMC__Schema;
use SMC__Media_Manager\Security\SMC__Folder_Name_Sanitizer;
use SMC__Media_Manager\Security\SMC__Path_Validator;
use WP_Error;

/**
 * Folder domain operations: physical dirs + index rows, kept in sync.
 *
 * v0.5 safety rule: no code path here moves or deletes an existing media
 * file — delete/rename operate on EMPTY folders only.
 */
final class SMC__Folder_Repository {

	private SMC__Folders_Table $table;

	public function __construct( ?SMC__Folders_Table $table = null ) {
		$this->table = $table ?? new SMC__Folders_Table();
	}

	/**
	 * Create a folder: physical directory first, then the index row.
	 */
	public function create( int $parent_id, string $name ): SMC__Folder|WP_Error {
		$clean = SMC__Folder_Name_Sanitizer::sanitize( $name );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$parent = $this->get( $parent_id );
		if ( null === $parent ) {
			return self::invalid_path_error();
		}
		$path = '' === $parent->relative_path ? $clean : $parent->relative_path . '/' . $clean;

		$path = SMC__Path_Validator::validate_new_dir_path( $path );
		if ( is_wp_error( $path ) ) {
			return $path;
		}

		if ( null !== $this->table->get_by_hash( md5( $path ) ) ) {
			return new WP_Error(
				'smc__folder_exists',
				__( 'A folder with this name already exists here.', 'smcstylus-media-manager' )
			);
		}

		if ( ! wp_mkdir_p( wp_upload_dir()['basedir'] . '/' . $path ) ) {
			return new WP_Error(
				'smc__filesystem_error',
				__( 'The folder could not be created on the filesystem.', 'smcstylus-media-manager' )
			);
		}

		$id = $this->table->insert(
			[
				'parent_id'     => $parent_id,
				'name'          => $clean,
				'relative_path' => $path,
				'path_hash'     => md5( $path ),
				'status'        => 'active',
			]
		);

		if ( $id <= 0 ) {
			// Insert failed. Do NOT remove the physical dir (it may have
			// pre-existed or belong to a concurrent creator), do NOT bump
			// the parent, do NOT fire the actions. If a row for this path
			// now exists, a concurrent create won the path_hash UNIQUE race.
			if ( null !== $this->table->get_by_hash( md5( $path ) ) ) {
				return new WP_Error(
					'smc__folder_exists',
					__( 'A folder with this name already exists here.', 'smcstylus-media-manager' )
				);
			}
			return new WP_Error(
				'smc__filesystem_error',
				__( 'The folder could not be saved to the index.', 'smcstylus-media-manager' )
			);
		}

		if ( $parent_id > 0 ) {
			$this->table->bump_child_count( $parent_id, 1 );
		}

		$folder = $this->get( $id );

		do_action( 'smc__media_manager_tree_changed' );
		do_action( 'smc__media_manager_after_folder_create', $folder );

		return $folder;
	}

	/**
	 * Fetch one folder. Id 0 returns the synthetic Root folder.
	 */
	public function get( int $id ): ?SMC__Folder {
		if ( 0 === $id ) {
			return new SMC__Folder( 0, -1, 'Root', '', 'active', 0 );
		}
		$row = $this->table->get( $id );
		return null === $row ? null : SMC__Folder::from_row( $row );
	}

	public function get_by_path( string $relative_path ): ?SMC__Folder {
		$path = SMC__Path_Validator::normalize( $relative_path );
		if ( is_wp_error( $path ) ) {
			return null;
		}
		if ( '' === $path ) {
			return $this->get( 0 );
		}
		$row = $this->table->get_by_hash( md5( $path ) );
		return null === $row ? null : SMC__Folder::from_row( $row );
	}

	/** @return SMC__Folder[] */
	public function children( int $parent_id ): array {
		return array_map( [ SMC__Folder::class, 'from_row' ], $this->table->children( $parent_id ) );
	}

	/**
	 * All descendant folder ids (children, grandchildren, ...) of a folder.
	 * Single table read; adjacency walk happens in PHP.
	 *
	 * @return int[]
	 */
	public function descendant_ids( int $folder_id ): array {
		$by_parent = [];
		foreach ( $this->table->all() as $row ) {
			$by_parent[ (int) $row->parent_id ][] = (int) $row->id;
		}

		$ids   = [];
		$queue = [ $folder_id ];
		$seen  = [ $folder_id => true ];
		while ( [] !== $queue ) {
			$current = array_shift( $queue );
			foreach ( $by_parent[ $current ] ?? [] as $child_id ) {
				if ( isset( $seen[ $child_id ] ) ) {
					continue; // Corrupted parent cycle — never loop forever.
				}
				$seen[ $child_id ] = true;
				$ids[]             = $child_id;
				$queue[]           = $child_id;
			}
		}
		return $ids;
	}

	/**
	 * Delete an EMPTY folder: rmdir + row delete. Refuses Root, folders with
	 * items rows, child folders, or any stray physical file.
	 *
	 * @return true|WP_Error Literal true on success. (`bool` in the declaration
	 *                       only because the `true` literal type is PHP 8.2+.)
	 */
	public function delete_empty( int $id ): bool|WP_Error {
		if ( $id <= 0 ) {
			return self::invalid_path_error();
		}
		$folder = $this->get( $id );
		if ( null === $folder ) {
			return self::invalid_path_error();
		}

		$not_empty = $this->assert_empty( $folder );
		if ( is_wp_error( $not_empty ) ) {
			return $not_empty;
		}

		$abs = wp_upload_dir()['basedir'] . '/' . $folder->relative_path;
		if ( is_dir( $abs ) && ! rmdir( $abs ) ) {
			return new WP_Error(
				'smc__filesystem_error',
				__( 'The folder could not be removed from the filesystem.', 'smcstylus-media-manager' )
			);
		}

		$this->table->delete( $id );
		if ( $folder->parent_id > 0 ) {
			$this->table->bump_child_count( $folder->parent_id, -1 );
		}

		do_action( 'smc__media_manager_tree_changed' );

		return true;
	}

	/**
	 * Rename an EMPTY folder (v0.5 restriction — non-empty rename arrives
	 * with the move engine): rename() the dir + update the index row.
	 */
	public function rename_empty( int $id, string $new_name ): SMC__Folder|WP_Error {
		if ( $id <= 0 ) {
			return self::invalid_path_error();
		}
		$folder = $this->get( $id );
		if ( null === $folder ) {
			return self::invalid_path_error();
		}

		$clean = SMC__Folder_Name_Sanitizer::sanitize( $new_name );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$not_empty = $this->assert_empty( $folder );
		if ( is_wp_error( $not_empty ) ) {
			return $not_empty;
		}

		$parent_path = str_contains( $folder->relative_path, '/' ) ? dirname( $folder->relative_path ) : '';
		$new_path    = '' === $parent_path ? $clean : $parent_path . '/' . $clean;
		if ( $new_path === $folder->relative_path ) {
			return $folder;
		}

		$new_path = SMC__Path_Validator::validate_new_dir_path( $new_path );
		if ( is_wp_error( $new_path ) ) {
			return $new_path;
		}

		$basedir = wp_upload_dir()['basedir'];
		$new_abs = $basedir . '/' . $new_path;
		if ( null !== $this->table->get_by_hash( md5( $new_path ) ) || file_exists( $new_abs ) ) {
			return new WP_Error(
				'smc__folder_exists',
				__( 'A folder with this name already exists here.', 'smcstylus-media-manager' )
			);
		}

		$old_abs = $basedir . '/' . $folder->relative_path;
		if ( ! is_dir( $old_abs ) || ! rename( $old_abs, $new_abs ) ) {
			return new WP_Error(
				'smc__filesystem_error',
				__( 'The folder could not be renamed on the filesystem.', 'smcstylus-media-manager' )
			);
		}

		$this->table->update(
			$id,
			[
				'name'          => $clean,
				'relative_path' => $new_path,
				'path_hash'     => md5( $new_path ),
			]
		);

		do_action( 'smc__media_manager_tree_changed' );

		return $this->get( $id );
	}

	/**
	 * Index an EXISTING physical directory path (for the indexer/sync):
	 * walks the segments and creates any missing folder rows. Idempotent.
	 *
	 * @param string $relative_path Normalized uploads-relative path of an existing dir.
	 * @return int Leaf folder id (0 for '').
	 */
	public function ensure_path( string $relative_path ): int {
		$path = SMC__Path_Validator::normalize( $relative_path );
		if ( is_wp_error( $path ) || '' === $path ) {
			return 0;
		}

		$parent_id = 0;
		$prefix    = '';
		$created   = false;

		foreach ( explode( '/', $path ) as $segment ) {
			$prefix = '' === $prefix ? $segment : $prefix . '/' . $segment;
			$row    = $this->table->get_by_hash( md5( $prefix ) );
			if ( null !== $row ) {
				$parent_id = (int) $row->id;
				continue;
			}
			$id = $this->table->insert(
				[
					'parent_id'     => $parent_id,
					'name'          => $segment,
					'relative_path' => $prefix,
					'path_hash'     => md5( $prefix ),
					'status'        => 'active',
				]
			);
			if ( $id <= 0 ) {
				// Insert failed — a concurrent indexer may have won the
				// path_hash UNIQUE race; adopt its row. Never fall through
				// with id 0: subsequent segments would silently re-parent
				// to Root and corrupt the tree.
				$row = $this->table->get_by_hash( md5( $prefix ) );
				if ( null === $row ) {
					// Hard failure: stop the walk, report unresolved (0).
					if ( $created ) {
						do_action( 'smc__media_manager_tree_changed' );
					}
					return 0;
				}
				$parent_id = (int) $row->id;
				continue;
			}
			if ( $parent_id > 0 ) {
				$this->table->bump_child_count( $parent_id, 1 );
			}
			$parent_id = $id;
			$created   = true;
		}

		if ( $created ) {
			do_action( 'smc__media_manager_tree_changed' );
		}

		return $parent_id;
	}

	/**
	 * Shared emptiness gate for delete_empty()/rename_empty(): items rows,
	 * child folders, then any physical directory entry.
	 *
	 * @return true|WP_Error Literal true when empty. (`bool` in the declaration
	 *                       only because the `true` literal type is PHP 8.2+.)
	 */
	private function assert_empty( SMC__Folder $folder ): bool|WP_Error {
		global $wpdb;
		$items = SMC__Schema::items_table();
		if ( (bool) $wpdb->get_var(
			$wpdb->prepare( "SELECT attachment_id FROM {$items} WHERE folder_id = %d LIMIT 1", $folder->id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		) ) {
			return self::not_empty_error();
		}

		if ( [] !== $this->table->children( $folder->id ) ) {
			return self::not_empty_error();
		}

		$abs = wp_upload_dir()['basedir'] . '/' . $folder->relative_path;
		if ( is_link( $abs ) ) {
			return self::invalid_path_error();
		}
		if ( is_dir( $abs ) ) {
			$entries = scandir( $abs );
			// An unreadable folder is not known to be empty.
			if ( false === $entries || [] !== array_diff( $entries, [ '.', '..' ] ) ) {
				return self::not_empty_error();
			}
		}

		return true;
	}

	private static function not_empty_error(): WP_Error {
		return new WP_Error(
			'smc__folder_not_empty',
			__( 'Only empty folders can be deleted or renamed in this version; handling non-empty folders arrives with the move engine.', 'smcstylus-media-manager' )
		);
	}

	private static function invalid_path_error(): WP_Error {
		return new WP_Error(
			'smc__invalid_folder_path',
			__( 'The provided folder path is not valid.', 'smcstylus-media-manager' )
		);
	}
}
