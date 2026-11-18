<?php
/**
 * SMCStylus Media Manager – Full-library synchronisation of folders and the attachment index, in three passes.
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
use SMC__Media_Manager\Database\SMC__Items_Table;
use SMC__Media_Manager\Media\SMC__Folder_Resolver;
use SMC__Media_Manager\Operations\SMC__Operation_Locks;
use SMC__Media_Manager\Security\SMC__Path_Validator;

/**
 * Full-library synchronisation, in three passes:
 *
 * 1. discover_directories() — walk the physical uploads tree and ensure a
 *    folder row exists for every real directory (cursor-batched).
 * 2. index_attachments() — re-project EVERY attachment's `_wp_attached_file`
 *    into the items table (keyset-batched). This pass IS the rebuild and
 *    the drift repair: stale rows are simply overwritten.
 *
 * 3. SMC__Reconciliation — report missing and unregistered files.
 *
 * Plus mark_missing_folders() for rows whose physical directory vanished.
 */
final class SMC__Folder_Sync {

	public function __construct(
		private SMC__Folder_Repository $repo,
		private SMC__Items_Table $items,
		private SMC__Folder_Resolver $resolver,
		private SMC__Folders_Table $folders_table,
		private ?SMC__Reconciliation $reconciliation = null,
		private ?SMC__Operation_Locks $locks = null
	) {
		$this->locks ??= new SMC__Operation_Locks();
	}

	/**
	 * Phase 1 chunk: index physical directories into folder rows.
	 *
	 * @param ?string $cursor Opaque resume token of the previous chunk (see
	 *                        SMC__Directory_Walker), or null to start from the top.
	 * @param int     $limit  Maximum directories to process this chunk.
	 * @return array{cursor: ?string, indexed: int, skipped: int} cursor is
	 *                        null when the walk is complete.
	 */
	public function discover_directories( ?string $cursor, int $limit = 500 ): array {
		$walk = ( new SMC__Directory_Walker( SMC__Sync_Ignore_List::directories() ) )
			->step( SMC__Directory_Walker::KIND_DIRS, $cursor, $limit );
		$indexed = 0;
		foreach ( $walk['items'] as $path ) {
			// A folder being renamed is half old, half new on disk: leave it to the rename (the next scan picks it up).
			if ( $this->locks->structure_locked_above( $path ) ) {
				continue;
			}
			++$indexed;
			// ensure_path() returning 0 (hard DB failure mid-walk) is
			// tolerated here: the next sync run repairs it.
			$this->repo->ensure_path( $path );
		}

		if ( $indexed > 0 ) {
			do_action( 'smc__media_manager_tree_changed' );
		}

		return [
			'cursor'  => $walk['cursor'],
			'indexed' => $indexed,
			'skipped' => $walk['skipped'],
		];
	}

	/**
	 * Phase 2 chunk: re-project attachments into the items table via keyset
	 * pagination. Every row is set() — that IS the rebuild/repair.
	 *
	 * @param string $under Only attachments whose file lives under this
	 *                      uploads-relative folder ('' = every attachment).
	 * @return array{after_id: ?int, indexed: int} after_id is null when done.
	 */
	public function index_attachments( int $after_id, int $limit = 500, string $under = '' ): array {
		global $wpdb;
		$limit = max( 1, $limit );

		$like = '' === $under ? '%' : $wpdb->esc_like( trailingslashit( $under ) ) . '%';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, pm.meta_value
				 FROM {$wpdb->posts} p
				 JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
				 WHERE p.post_type = 'attachment' AND p.ID > %d AND pm.meta_value LIKE %s
				 ORDER BY p.ID ASC
				 LIMIT %d",
				$after_id,
				$like,
				$limit
			)
		);

		foreach ( $rows as $row ) {
			$this->items->set(
				(int) $row->ID,
				$this->resolver->folder_id_for_attached_file( (string) $row->meta_value )
			);
		}

		$indexed = count( $rows );

		return [
			'after_id' => $indexed < $limit ? null : (int) end( $rows )->ID,
			'indexed'  => $indexed,
		];
	}

	/**
	 * Phases 1 and 2 for ONE folder subtree: index every real directory under
	 * it and re-project the attachments whose file lives in it. Used right
	 * before a folder rename, so the plan sees the folders and items that are
	 * really there. Symlinks are never followed.
	 *
	 * @param string $relative_path Uploads-relative path of the subtree root.
	 * @return array{dirs: int, attachments: int}
	 */
	public function sync_subtree( string $relative_path ): array {
		$path = SMC__Path_Validator::normalize( $relative_path );
		if ( is_wp_error( $path ) || '' === $path ) {
			return [ 'dirs' => 0, 'attachments' => 0 ];
		}

		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$dirs    = 0;
		$queue   = [ $path ];
		while ( [] !== $queue ) {
			$relative = array_shift( $queue );
			$abs      = $basedir . '/' . $relative;
			$entries  = is_readable( $abs ) ? scandir( $abs ) : false;
			if ( false === $entries ) {
				continue;
			}
			$this->repo->ensure_path( $relative );
			++$dirs;
			foreach ( $entries as $entry ) {
				$child = $abs . '/' . $entry;
				if ( '.' !== $entry && '..' !== $entry && ! is_link( $child ) && is_dir( $child ) ) {
					$queue[] = $relative . '/' . $entry;
				}
			}
		}

		$attachments = 0;
		$after_id    = 0;
		do {
			$result       = $this->index_attachments( $after_id, 500, $path );
			$attachments += $result['indexed'];
			$after_id     = $result['after_id'];
		} while ( null !== $after_id );

		do_action( 'smc__media_manager_tree_changed' );

		return [ 'dirs' => $dirs, 'attachments' => $attachments ];
	}

	/**
	 * Flip folder rows whose physical directory no longer exists to
	 * status `missing`, and rows marked missing whose directory is back to
	 * `active`.
	 *
	 * @return int Number of rows changed.
	 */
	public function mark_missing_folders(): int {
		$basedir = wp_upload_dir()['basedir'];
		$count   = 0;

		// An uploads directory that cannot be read at all (an unmounted disk, a broken link) says nothing about the
		// folders inside it: mark nothing rather than flag every folder.
		if ( ! is_dir( $basedir ) || ! is_readable( $basedir ) ) {
			return 0;
		}

		foreach ( $this->folders_table->all() as $row ) {
			if ( $this->locks->structure_locked_above( (string) $row->relative_path ) ) {
				continue; // Mid-rename: the old path is gone on purpose.
			}
			$exists = is_dir( $basedir . '/' . $row->relative_path );
			if ( 'missing' === (string) $row->status ) {
				// A folder that is back on disk (restored, remounted, created again) is active again.
				if ( $exists ) {
					$this->folders_table->update( (int) $row->id, [ 'status' => 'active' ] );
					++$count;
				}
				continue;
			}
			if ( $exists ) {
				continue;
			}
			$this->folders_table->update( (int) $row->id, [ 'status' => 'missing' ] );
			++$count;
		}

		if ( $count > 0 ) {
			do_action( 'smc__media_manager_tree_changed' );
		}

		return $count;
	}

	/**
	 * Run all phases to completion + mark_missing_folders() + tree
	 * invalidation. For CLI use — no time limit there.
	 *
	 * @return array{dirs:int,attachments:int,missing:int,reconciliation?:array<string,int|string>}
	 */
	public function run_full(): array {
		$dirs   = 0;
		$cursor = null;
		do {
			$result = $this->discover_directories( $cursor );
			$dirs  += $result['indexed'];
			$cursor = $result['cursor'];
		} while ( null !== $cursor );

		$attachments = 0;
		$after_id    = 0;
		do {
			$result       = $this->index_attachments( $after_id );
			$attachments += $result['indexed'];
			$after_id     = $result['after_id'];
		} while ( null !== $after_id );

		$missing = $this->mark_missing_folders();
		$reconciliation = null === $this->reconciliation ? null : $this->reconciliation->run_full();

		// The attachment pass repairs drift without creating any dirs, so the
		// server-side tree cache must be invalidated unconditionally here.
		do_action( 'smc__media_manager_tree_changed' );

		$result = [
			'dirs'        => $dirs,
			'attachments' => $attachments,
			'missing'     => $missing,
		];
		if ( null !== $reconciliation ) {
			$result['reconciliation'] = $reconciliation;
		}
		return $result;
	}
}
