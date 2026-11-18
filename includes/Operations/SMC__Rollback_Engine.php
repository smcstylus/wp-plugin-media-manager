<?php
/**
 * SMCStylus Media Manager – Reverse replay of a completed move, in the same careful order.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Operations;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Folders_Table;
use SMC__Media_Manager\Database\SMC__Items_Table;
use SMC__Media_Manager\Database\SMC__Journal_Table;
use SMC__Media_Manager\Database\SMC__Operations_Table;
use SMC__Media_Manager\Filesystem\SMC__File_Mover;
use SMC__Media_Manager\Media\SMC__Folder_Resolver;
use SMC__Media_Manager\Rewrite\SMC__Url_Map_Repository;
use SMC__Media_Manager\Rewrite\SMC__Reference_Rewriter;
use SMC__Media_Manager\Security\SMC__Path_Validator;
use WP_Error;

/**
 * Reverse replay of a completed move (spec 12.16, spec step 14) — the same
 * sacred ordering as the forward engine, MIRRORED: copy the destination
 * copies back home → re-verify them → restore the DB records → clean the
 * caches → delete the destination copies LAST. No file is ever deleted
 * before its replacement copy is verified at its restored path; a failure
 * at any point leaves duplicates, never missing files.
 *
 * PRECONDITIONS FIRST (spec 12.16), checked over the WHOLE manifest before
 * anything is touched — a refusal mutates NOTHING:
 *
 *   - the row is `completed`, or `failed` post-db_updated (its payload
 *     carries the Attachment_Db_Updater receipt — the delete-step failure
 *     the forward engine auto-rolls-back);
 *   - every destination copy still exists;
 *   - no source path has been reoccupied since the move. A source file
 *     IDENTICAL to its destination copy (size + md5) is the row's own
 *     leftover — a delete-step failure leaves exactly that — and is
 *     accepted as already home; ANY other occupant is a squatter and the
 *     rollback is refused (`smc__rollback_failed`, basename only).
 *
 * Reverse steps, in order: copy dest→source (never overwriting — leftovers
 * were verified identical and are skipped) and re-verify size + hash;
 * path-keyed `_wp_attached_file` UPDATE new→old (every same-file sharer in
 * one statement); metadata snapshot restore on the moved id (sharers get
 * their `file` key patched back — the faithful inverse of apply() step 9);
 * items re-pointed at the old path's folder; url_map chain collapse
 * INVERTED (repoint new→old per manifest pair, reverse order) BEFORE the
 * operation's own rows are removed via delete_for_paths(); caches cleaned;
 * a fresh post-clean read must show the old path again; ONLY THEN are the
 * destination copies deleted and the row moved to `rolled_back` +
 * rollback_status `completed`.
 *
 * Any failure mid-rollback: rollback_status `failed` + WP_Error, and the
 * destination copies are NOT deleted. Restored duplicates are left in
 * place — a retry recognizes them as identical leftovers and resumes.
 */
final class SMC__Rollback_Engine {

	/**
	 * Folder-row gateway for the folder_rename branch. It stays internal so
	 * existing constructor call sites remain compatible.
	 */
	private SMC__Folders_Table $folders_table;

	public function __construct(
		private SMC__Journal_Table $journal,
		private SMC__File_Mover $mover,
		private SMC__Url_Map_Repository $url_map,
		private SMC__Items_Table $items,
		private SMC__Folder_Resolver $resolver,
		private ?SMC__Operations_Table $operations = null,
		private ?SMC__Reference_Rewriter $reference_rewriter = null,
		private ?SMC__Operation_Locks $locks = null
	) {
		$this->locks       ??= new SMC__Operation_Locks();
		$this->operations  ??= new SMC__Operations_Table();
		$this->folders_table = new SMC__Folders_Table();
	}

	/**
	 * Reverse-replays ONE completed (or failed post-db_updated) row.
	 *
	 * @return bool|WP_Error True when the pre-move state is verifiably
	 *         restored; WP_Error `smc__rollback_failed` (messages name
	 *         basenames only, never paths) otherwise.
	 */
	public function rollback_row( int $row_id ): bool|WP_Error {
		$row = $this->journal->get( $row_id );
		if ( null === $row ) {
			return new WP_Error(
				'smc__rollback_failed',
				__( 'The journal row for this rollback could not be found.', 'smcstylus-media-manager' )
			);
		}

		$payload  = $this->journal->get_payload( $row );
		$manifest = is_array( $payload['manifest'] ?? null ) ? $payload['manifest'] : [];
		$old_rel  = (string) ( $payload['old_attached_file'] ?? '' );
		$new_rel  = (string) ( $payload['new_attached_file'] ?? '' );
		$affected = array_map( 'intval', is_array( $payload['affected_ids'] ?? null ) ? $payload['affected_ids'] : [] );

		// Eligibility: `completed`, or `failed` AFTER db_updated — only then
		// does the payload carry the receipt (affected_ids). Rows failed
		// earlier never mutated anything durable: nothing to roll back.
		$status   = (string) $row->status;
		$eligible = SMC__Journal_Table::STATUS_COMPLETED === $status
			|| ( SMC__Journal_Table::STATUS_FAILED === $status && [] !== $affected );
		if ( ! $eligible || [] === $manifest || '' === $old_rel || '' === $new_rel || [] === $affected ) {
			return $this->refuse( $row_id, __( 'This journal row is not in a state that can be rolled back.', 'smcstylus-media-manager' ) );
		}

		// The attachment must still be where this row left it (or already back, on a retried rollback). One that moved
		// on since, or a different attachment that now owns the destination name, would otherwise be re-pointed by the
		// path-keyed UPDATE below without any journal entry of its own.
		$current_file = (string) get_post_meta( (int) $row->attachment_id, '_wp_attached_file', true );
		if ( $current_file !== $new_rel && $current_file !== $old_rel ) {
			return $this->refuse( $row_id, __( 'This attachment has been moved or changed since the operation, so the operation cannot be rolled back.', 'smcstylus-media-manager' ) );
		}

		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );

		// ------------------------------------------------------------------
		// PRECONDITIONS over the WHOLE manifest first — refusal touches
		// NOTHING (spec 12.16): dest copies must exist, sources must be
		// free or the row's own identical leftovers.
		// ------------------------------------------------------------------
		$to_copy = [];
		foreach ( $manifest as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['missing'] ) ) {
				continue; // Missing at move time: never copied, nothing to reverse.
			}
			$rel      = isset( $entry['rel'] ) && is_string( $entry['rel'] ) ? $entry['rel'] : '';
			$dest_rel = isset( $entry['dest_rel'] ) && is_string( $entry['dest_rel'] ) ? $entry['dest_rel'] : '';
			if ( '' === $rel || '' === $dest_rel || SMC__Path_Validator::has_parent_segment( $rel ) || SMC__Path_Validator::has_parent_segment( $dest_rel ) ) {
				return $this->refuse( $row_id, __( 'A file path in this rollback is not valid.', 'smcstylus-media-manager' ) );
			}

			$basename = wp_basename( $rel );
			$dest_abs = $basedir . '/' . $dest_rel;
			$src_abs  = $basedir . '/' . $rel;

			if ( ! is_file( $dest_abs ) ) {
				return $this->refuse(
					$row_id,
					sprintf(
						/* translators: %s: file name. */
						__( 'The moved file "%s" is no longer at its destination and cannot be rolled back.', 'smcstylus-media-manager' ),
						$basename
					)
				);
			}

			if ( is_file( $src_abs ) ) {
				// Occupied source: the row's own leftover (identical to the
				// destination copy — the delete-step-failure shape) is
				// already home; anything else is a squatter → refuse.
				$src_hash  = md5_file( $src_abs );
				$dest_hash = md5_file( $dest_abs );
				if ( filesize( $src_abs ) !== filesize( $dest_abs )
					|| false === $src_hash || false === $dest_hash || $src_hash !== $dest_hash ) {
					return $this->refuse(
						$row_id,
						sprintf(
							/* translators: %s: file name. */
							__( 'The original location of "%s" has been overwritten since the move — rollback refused.', 'smcstylus-media-manager' ),
							$basename
						)
					);
				}
				continue; // Verified leftover: already home, no copy needed.
			}

			$to_copy[] = [
				'rel'  => $dest_rel, // The REVERSE move's source is the destination copy.
				'size' => null === ( $entry['size'] ?? null ) ? null : (int) $entry['size'],
			];
		}

		// ------------------------------------------------------------------
		// 1. Copy dest→source. The reverse move's destination dir is the old
		// path's dir (every manifest entry shares it). copy_manifest never
		// overwrites and cleans its own partials on failure; restored
		// duplicates are LEFT on any later failure — duplicates, never loss.
		// ------------------------------------------------------------------
		$source_dir = str_contains( $old_rel, '/' ) ? dirname( $old_rel ) : '';
		$copied     = $this->mover->copy_manifest( $to_copy, $source_dir );
		if ( is_wp_error( $copied ) ) {
			return $this->fail( $row_id, $copied->get_error_message() );
		}

		// 2. Re-verify the restored copies (existence + exact size ALWAYS,
		// md5 always — a rollback is a single-row operation).
		$verified = $this->mover->verify_manifest( $copied, true );
		if ( is_wp_error( $verified ) ) {
			return $this->fail( $row_id, $verified->get_error_message() );
		}

		// Belt-and-braces: every non-missing entry must now be AT ITS OLD
		// REL PATH with the recorded size — the definitive "every file is
		// home" check before any DB record is restored.
		foreach ( $manifest as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['missing'] ) ) {
				continue;
			}
			$rel     = (string) $entry['rel'];
			$src_abs = $basedir . '/' . $rel;
			$size    = null === ( $entry['size'] ?? null ) ? null : (int) $entry['size'];
			if ( ! is_file( $src_abs ) || ( null !== $size && filesize( $src_abs ) !== $size ) ) {
				return $this->fail(
					$row_id,
					sprintf(
						/* translators: %s: file name. */
						__( 'The file "%s" could not be verifiably restored to its original location.', 'smcstylus-media-manager' ),
						wp_basename( $rel )
					)
				);
			}
		}

		// ------------------------------------------------------------------
		// 3. DB restore — path-keyed `_wp_attached_file` UPDATE new→old
		// catches every same-file sharer in one statement. Zero rows is
		// acceptable (a retried rollback already restored the meta); only a
		// query FAILURE aborts. The end-check below is the real gate.
		// ------------------------------------------------------------------
		global $wpdb;
		$reversed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
				$old_rel,
				$new_rel
			)
		);
		if ( false === $reversed ) {
			return $this->fail( $row_id, __( 'The attachment records could not be restored.', 'smcstylus-media-manager' ) );
		}

		// 4. Metadata: the moved id gets its full pre-move snapshot back;
		// every other sharer gets its `file` key patched new→old — the
		// faithful inverse of apply() steps 9-10 (sizes carry no dir).
		$attachment_id = (int) $row->attachment_id;
		$old_metadata  = $payload['old_metadata'] ?? false;
		foreach ( $affected as $id ) {
			$current = wp_get_attachment_metadata( $id );
			if ( $id === $attachment_id && is_array( $old_metadata ) ) {
				$restore = $old_metadata;
			} elseif ( is_array( $current ) && ( $current['file'] ?? null ) === $new_rel ) {
				$restore         = $current;
				$restore['file'] = $old_rel;
			} else {
				continue; // No blob to restore, or nothing points at the new path.
			}
			if ( $current === $restore ) {
				continue; // Already restored (same-value update would report false).
			}
			if ( false === wp_update_attachment_metadata( $id, $restore ) ) {
				return $this->fail( $row_id, __( 'The attachment records could not be restored.', 'smcstylus-media-manager' ) );
			}
		}

		// 5. Items index: every affected id lives in the old path's folder
		// again (the physical dir exists — the files were just verified there).
		$old_folder_id = $this->resolver->folder_id_for_attached_file( $old_rel );
		foreach ( $affected as $id ) {
			$this->items->set( $id, $old_folder_id );
		}

		// 6. url_map: invert record()'s chain collapse BEFORE dropping the
		// operation's own rows (the Task 10 compensation pattern): every
		// pre-existing A→old row that record() re-pointed at the (dying)
		// destination aims back at the again-live old path; unwound in
		// reverse order, then the own rows — now self-referential — are
		// swept by hash via delete_for_paths().
		$pairs = [];
		foreach ( $manifest as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['missing'] ) ) {
				continue;
			}
			$entry_old = (string) ( $entry['rel'] ?? '' );
			$entry_new = (string) ( $entry['dest_rel'] ?? '' );
			if ( '' !== $entry_old && '' !== $entry_new && $entry_old !== $entry_new ) {
				$pairs[] = [
					'old' => $entry_old,
					'new' => $entry_new,
				];
			}
		}
		foreach ( array_reverse( $pairs ) as $pair ) {
			$this->url_map->repoint( $pair['new'], $pair['old'] );
		}
		$url_map_paths = is_array( $payload['url_map_paths'] ?? null )
			? array_map( 'strval', $payload['url_map_paths'] )
			: array_column( $pairs, 'old' );
		$this->url_map->delete_for_paths( $url_map_paths );

		// 7. Caches: the raw fanout UPDATE bypassed the meta cache on purpose.
		foreach ( $affected as $id ) {
			clean_attachment_cache( $id );
		}

		// End-check (mirror of forward step 12): a FRESH post-clean read
		// must show the old path before any destination copy may be deleted.
		if ( $old_rel !== get_post_meta( $attachment_id, '_wp_attached_file', true ) ) {
			return $this->fail( $row_id, __( 'The attachment records could not be restored.', 'smcstylus-media-manager' ) );
		}

		// ------------------------------------------------------------------
		// 8. Delete the destination copies LAST — the reverse move's
		// "sources". Only reached with every restored file verified home
		// and the DB provably pointing at the old path again.
		// ------------------------------------------------------------------
		$reverse_sources = [];
		foreach ( $manifest as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['missing'] ) ) {
				continue;
			}
			$dest_rel = (string) ( $entry['dest_rel'] ?? '' );
			if ( '' !== $dest_rel ) {
				$reverse_sources[] = [
					'rel'  => $dest_rel,
					'size' => null === ( $entry['size'] ?? null ) ? null : (int) $entry['size'],
				];
			}
		}
		$this->mover->delete_sources( $reverse_sources );

		// 9. Terminal bookkeeping + ONE tree invalidation for the row.
		$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_ROLLED_BACK );
		$this->journal->set_rollback_status( $row_id, 'completed' );
		do_action( 'smc__media_manager_tree_changed' );

		return true;
	}

	/**
	 * Rolls back every completed row of an operation, in REVERSE journal
	 * order (last moved, first restored). Rows in any other status are
	 * skipped: skipped/pending rows never mutated anything, failed rows are
	 * either pre-db_updated (nothing durable) or already auto-rolled-back
	 * by the forward engine.
	 *
	 * @return array{rolled_back: int, failed: int}|WP_Error
	 */
	public function rollback_operation( string $operation_id ): array|WP_Error {
		// Operation-specific rollback branches run before the default
		// per-row physical move replay.
		$operation = $this->operations->get( $operation_id );
		if ( null !== $operation && SMC__Reference_Rewriter::OPERATION_TYPE === (string) $operation->operation_type ) {
			if ( null === $this->reference_rewriter ) {
				return new WP_Error(
					'smc__rollback_failed',
					__( 'The reference rewrite rollback service is not available.', 'smcstylus-media-manager' )
				);
			}
			return $this->reference_rewriter->rollback_operation( $operation_id );
		}

		// A rollback moves files and rewrites records like the operation did: it takes the same locks, and a second
		// rollback of the same operation, a move into the folders or a rename of them waits for it.
		$holder = wp_generate_uuid4();
		$taken  = [];
		$busy   = new WP_Error(
			'smc__operation_locked',
			__( 'Another operation is currently working with one of the affected folders. Please try again in a few minutes.', 'smcstylus-media-manager' )
		);
		$names  = $this->rollback_lock_names( $operation_id, $operation );
		foreach ( $names as $name ) {
			if ( ! $this->locks->acquire( $name, $holder, self::LOCK_TTL ) ) {
				foreach ( $taken as $held ) {
					$this->locks->release( $held, $holder );
				}
				return $busy;
			}
			$taken[] = $name;
		}

		try {
			// Two-phase check, as when planning: no structure change on these folders or their parents.
			$is_rename = null !== $operation && 'folder_rename' === (string) $operation->operation_type;
			foreach ( $this->rollback_dirs( $operation_id, $operation ) as $dir ) {
				// A rename rollback holds the structure locks of its own two paths: only their parents are checked.
				if ( $this->locks->structure_locked_above( $is_rename ? ( str_contains( $dir, '/' ) ? dirname( $dir ) : '' ) : $dir ) ) {
					return $busy;
				}
			}
			return $this->rollback_locked( $operation_id, $operation );
		} finally {
			foreach ( $taken as $held ) {
				$this->locks->release( $held, $holder );
			}
		}
	}

	/** Lifetime of the locks a rollback holds; long rollbacks are bounded by the batch of rows they handle. */
	private const LOCK_TTL = 900;

	/**
	 * Lock names for a rollback: one per operation (two rollbacks of the same operation never interleave) and, for a
	 * move, the content locks of every folder the rows touch; for a folder rename, the structure locks of both paths.
	 *
	 * @param object|null $operation Operation row.
	 * @return string[]
	 */
	private function rollback_lock_names( string $operation_id, ?object $operation ): array {
		$names = [ 'rollback:' . $operation_id ];
		if ( null !== $operation && 'folder_rename' === (string) $operation->operation_type ) {
			$payload = json_decode( (string) ( $operation->payload ?? '' ), true );
			foreach ( [ 'old_path', 'new_path' ] as $key ) {
				if ( is_array( $payload ) && is_string( $payload[ $key ] ?? null ) && '' !== $payload[ $key ] ) {
					$names[] = SMC__Operation_Locks::NAME_PREFIX_FOLDER_STRUCTURE . $payload[ $key ];
				}
			}
			return $names;
		}
		foreach ( $this->rollback_dirs( $operation_id, $operation ) as $dir ) {
			$names[] = SMC__Operation_Locks::NAME_PREFIX_FOLDER . $dir;
		}
		sort( $names );
		return $names;
	}

	/**
	 * Folders a rollback reads or writes (move: source and destination folder of every row; rename: both paths).
	 *
	 * @param object|null $operation Operation row.
	 * @return string[]
	 */
	private function rollback_dirs( string $operation_id, ?object $operation ): array {
		if ( null !== $operation && 'folder_rename' === (string) $operation->operation_type ) {
			$payload = json_decode( (string) ( $operation->payload ?? '' ), true );
			return array_values( array_filter( [ (string) ( $payload['old_path'] ?? '' ), (string) ( $payload['new_path'] ?? '' ) ], static fn ( string $p ): bool => '' !== $p ) );
		}
		$dirs = [];
		foreach ( $this->journal->rows_for_operation( $operation_id ) as $row ) {
			foreach ( [ (string) $row->source_relative_path, (string) $row->destination_relative_path ] as $path ) {
				if ( '' !== $path ) {
					$dirs[ str_contains( $path, '/' ) ? dirname( $path ) : '' ] = true;
				}
			}
		}
		return array_keys( $dirs );
	}

	/** The rollback itself, with the locks held. */
	private function rollback_locked( string $operation_id, ?object $operation ): array|WP_Error {
		if ( null !== $operation && 'folder_rename' === (string) $operation->operation_type ) {
			return $this->rollback_folder_rename( $operation );
		}

		$rows = $this->journal->rows_for_operation( $operation_id );
		if ( [] === $rows ) {
			return new WP_Error(
				'smc__rollback_failed',
				__( 'The requested operation has no journal rows to roll back.', 'smcstylus-media-manager' )
			);
		}

		$rolled_back = 0;
		$failed      = 0;
		foreach ( array_reverse( $rows ) as $row ) {
			if ( SMC__Journal_Table::STATUS_COMPLETED !== (string) $row->status ) {
				continue;
			}
			$result = $this->rollback_row( (int) $row->id );
			if ( is_wp_error( $result ) ) {
				++$failed;
			} else {
				++$rolled_back;
			}
		}

		return [
			'rolled_back' => $rolled_back,
			'failed'      => $failed,
		];
	}

	/**
	 * Reverse a folder_rename operation — the forward structural phase
	 * MIRRORED, in the exact opposite order: per-row DB fanouts back FIRST
	 * (while the payload still knows both paths), then the atomic dir
	 * rename back, then the folder rows back.
	 *
	 * Supported ONLY while the payload's `dir_renamed` flag is set (before
	 * it, nothing durable ever happened) and every journal row is terminal
	 * — the REST gate already refuses non-terminal operations, but the
	 * engine re-checks: reversing rows while a driver runs would interleave.
	 *
	 * Failure semantics: the FIRST row that cannot be verifiably reversed
	 * aborts the whole rollback BEFORE the dir is renamed back — already
	 * reversed rows stay `rolled_back` and a retry skips them (their
	 * reverse fanout matches zero rows, tolerated) and resumes with the
	 * rest. The items index is intentionally NEVER touched: folder identity
	 * is stable under rename — only paths changed, in both directions.
	 *
	 * Refused — with nothing changed — when attachments now live in the renamed
	 * folder that this operation never touched (added or moved there after
	 * the rename): the dir rename back would leave them pointing at a path
	 * that no longer exists.
	 *
	 * After full success the payload's `dir_renamed` flag is cleared: the
	 * dir no longer sits at the new path, and a second rollback refuses
	 * instead of replaying against reality.
	 *
	 * @return array{rolled_back: int, failed: int}|WP_Error
	 */
	private function rollback_folder_rename( object $operation ): array|WP_Error {
		$operation_id = (string) $operation->operation_id;
		$payload      = json_decode( (string) ( $operation->payload ?? '' ), true );
		$payload      = is_array( $payload ) ? $payload : [];
		$old_path     = (string) ( $payload['old_path'] ?? '' );
		$new_path     = (string) ( $payload['new_path'] ?? '' );

		if ( empty( $payload['dir_renamed'] ) || '' === $old_path || '' === $new_path ) {
			return new WP_Error(
				'smc__rollback_failed',
				__( 'This operation is not in a state that can be rolled back.', 'smcstylus-media-manager' )
			);
		}

		$rows = $this->journal->rows_for_operation( $operation_id );
		foreach ( $rows as $row ) {
			if ( ! in_array( (string) $row->status, [
				SMC__Journal_Table::STATUS_COMPLETED,
				SMC__Journal_Table::STATUS_FAILED,
				SMC__Journal_Table::STATUS_ROLLED_BACK,
				SMC__Journal_Table::STATUS_SKIPPED,
			], true ) ) {
				return new WP_Error(
					'smc__rollback_failed',
					__( 'This operation still has unfinished items and cannot be rolled back.', 'smcstylus-media-manager' )
				);
			}
		}

		// 0. Attachments that joined the renamed folder after the rename are
		// not in the journal; nothing below could carry them back.
		$foreign = $this->attachments_outside_operation( $new_path, $rows );
		if ( [] !== $foreign ) {
			$count = count( $foreign );
			return new WP_Error(
				'smc__rollback_failed',
				sprintf(
					/* translators: 1: number of attachments, 2: list of up to ten attachment IDs. */
					_n(
						'%1$d attachment was added to the renamed folder after the rename (ID: %2$s), so the rename cannot be rolled back without breaking it. Nothing was changed. Move it out of the folder first.',
						'%1$d attachments were added to the renamed folder after the rename (IDs: %2$s), so the rename cannot be rolled back without breaking them. Nothing was changed. Move them out of the folder first.',
						$count,
						'smcstylus-media-manager'
					),
					$count,
					implode( ', ', array_slice( $foreign, 0, 10 ) ) . ( $count > 10 ? ', …' : '' )
				)
			);
		}

		// 0b. The old name must be free on disk before anything is reversed: a folder created there since (even with
		// files) would make the directory rename in step 2 fail AFTER every row pointed at the old path, leaving the
		// database naming paths that do not exist. An empty directory is fine (rename replaces it).
		$basedir_check = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$old_check     = $basedir_check . '/' . $old_path;
		if ( is_dir( $basedir_check . '/' . $new_path ) && file_exists( $old_check ) && ( ! is_dir( $old_check ) || [] !== array_diff( (array) scandir( $old_check ), [ '.', '..' ] ) ) ) {
			return new WP_Error(
				'smc__rollback_failed',
				__( 'A folder or file with the original name exists again, so the rename cannot be rolled back. Nothing was changed. Rename or remove it first.', 'smcstylus-media-manager' )
			);
		}

		// 1. Per-row DB fanouts back, reverse journal order. Only completed
		// rows carry a durable forward mutation (failed rows either never
		// reached apply() or were compensated by it).
		$rolled_back = 0;
		foreach ( array_reverse( $rows ) as $row ) {
			if ( SMC__Journal_Table::STATUS_COMPLETED !== (string) $row->status ) {
				continue;
			}
			$reversed = $this->reverse_rename_row( $row );
			if ( is_wp_error( $reversed ) ) {
				return $reversed; // Abort BEFORE the dir rename — retry-friendly.
			}
			++$rolled_back;
		}

		// 2. Atomic dir rename back. An absent new dir with the old dir
		// present is a retry after a crash past this point — already home.
		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$old_abs = $basedir . '/' . $old_path;
		$new_abs = $basedir . '/' . $new_path;
		if ( is_dir( $new_abs ) ) {
			if ( ! rename( $new_abs, $old_abs ) ) {
				return new WP_Error(
					'smc__rollback_failed',
					__( 'The folder could not be renamed back on the filesystem.', 'smcstylus-media-manager' )
				);
			}
		} elseif ( ! is_dir( $old_abs ) ) {
			return new WP_Error(
				'smc__rollback_failed',
				__( 'The renamed folder is no longer on the filesystem and cannot be rolled back.', 'smcstylus-media-manager' )
			);
		}

		// 3. Folder rows back — the forward prefix swaps inverted, each one
		// idempotent (skip rows already carrying the old path again).
		$folder_id = (int) ( $payload['folder_id'] ?? 0 );
		$folder    = $folder_id > 0 ? $this->folders_table->get( $folder_id ) : null;
		if ( null !== $folder && (string) $folder->relative_path !== $old_path ) {
			$this->folders_table->update(
				$folder_id,
				[
					'name'          => str_contains( $old_path, '/' ) ? substr( $old_path, strrpos( $old_path, '/' ) + 1 ) : $old_path,
					'relative_path' => $old_path,
					'path_hash'     => md5( $old_path ),
				]
			);
		}
		$descendant_map = is_array( $payload['descendant_map'] ?? null ) ? $payload['descendant_map'] : [];
		foreach ( $descendant_map as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$descendant_id  = (int) ( $entry['id'] ?? 0 );
			$descendant_old = (string) ( $entry['old'] ?? '' );
			if ( $descendant_id <= 0 || '' === $descendant_old ) {
				continue;
			}
			$descendant_row = $this->folders_table->get( $descendant_id );
			if ( null === $descendant_row || (string) $descendant_row->relative_path === $descendant_old ) {
				continue;
			}
			$this->folders_table->update(
				$descendant_id,
				[
					'relative_path' => $descendant_old,
					'path_hash'     => md5( $descendant_old ),
				]
			);
		}

		// 4. Honest bookkeeping: the dir no longer sits at the new path.
		$payload['dir_renamed'] = false;
		$this->operations->set_payload( $operation_id, $payload );
		do_action( 'smc__media_manager_tree_changed' );

		return [
			'rolled_back' => $rolled_back,
			'failed'      => 0,
		];
	}

	/**
	 * Attachment ids whose file lives under $path but that no completed (or
	 * already rolled back) row of the operation covers, directly or as a
	 * sharer of the moved file.
	 *
	 * @param object[] $rows Journal rows of the operation.
	 * @return int[]
	 */
	private function attachments_outside_operation( string $path, array $rows ): array {
		global $wpdb;

		$covered = [];
		foreach ( $rows as $row ) {
			if ( ! in_array( (string) $row->status, [ SMC__Journal_Table::STATUS_COMPLETED, SMC__Journal_Table::STATUS_ROLLED_BACK ], true ) ) {
				continue;
			}
			$covered[ (int) $row->attachment_id ] = true;
			$payload                             = $this->journal->get_payload( $row );
			foreach ( (array) ( $payload['affected_ids'] ?? [] ) as $id ) {
				$covered[ (int) $id ] = true;
			}
		}

		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s ORDER BY post_id ASC",
				$wpdb->esc_like( $path . '/' ) . '%'
			)
		);
		return array_values(
			array_filter(
				array_map( 'intval', $found ),
				static fn ( int $id ): bool => ! isset( $covered[ $id ] )
			)
		);
	}

	/**
	 * Reverse ONE completed folder_rename row: path-keyed
	 * `_wp_attached_file` UPDATE new→old (every sharer in one statement),
	 * metadata restored (full snapshot for the row's own id, `file` key
	 * patched back for sharers), url_map chain collapse inverted per
	 * manifest pair before the own rows are swept, caches cleaned, and a
	 * fresh post-clean read must show the old path again.
	 *
	 * NO filesystem step and NO items re-point — the bytes move back with
	 * the single dir rename that follows, and folder identity never changed.
	 *
	 * @return bool|WP_Error Literal true when verifiably reversed.
	 */
	private function reverse_rename_row( object $row ): bool|WP_Error {
		$row_id   = (int) $row->id;
		$payload  = $this->journal->get_payload( $row );
		$old_rel  = (string) ( $payload['old_attached_file'] ?? '' );
		$new_rel  = (string) ( $payload['new_attached_file'] ?? '' );
		$manifest = is_array( $payload['manifest'] ?? null ) ? $payload['manifest'] : [];
		$affected = array_map( 'intval', is_array( $payload['affected_ids'] ?? null ) ? $payload['affected_ids'] : [] );

		if ( '' === $old_rel || '' === $new_rel || [] === $affected ) {
			return $this->refuse( $row_id, __( 'This journal row is not in a state that can be rolled back.', 'smcstylus-media-manager' ) );
		}

		// Path-keyed fanout back. Zero rows is acceptable (a retried
		// rollback already restored the meta); only a query FAILURE aborts —
		// the end-check below is the real gate.
		global $wpdb;
		$reversed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
				$old_rel,
				$new_rel
			)
		);
		if ( false === $reversed ) {
			return $this->fail( $row_id, __( 'The attachment records could not be restored.', 'smcstylus-media-manager' ) );
		}

		// Metadata: full pre-rename snapshot for the row's own id, `file`
		// key patched back for every other sharer (sizes carry no dir).
		$attachment_id = (int) $row->attachment_id;
		$old_metadata  = $payload['old_metadata'] ?? false;
		foreach ( $affected as $id ) {
			$current = wp_get_attachment_metadata( $id );
			if ( $id === $attachment_id && is_array( $old_metadata ) ) {
				$restore = $old_metadata;
			} elseif ( is_array( $current ) && ( $current['file'] ?? null ) === $new_rel ) {
				$restore         = $current;
				$restore['file'] = $old_rel;
			} else {
				continue;
			}
			if ( $current === $restore ) {
				continue;
			}
			if ( false === wp_update_attachment_metadata( $id, $restore ) ) {
				return $this->fail( $row_id, __( 'The attachment records could not be restored.', 'smcstylus-media-manager' ) );
			}
		}

		// url_map: invert record()'s chain collapse per manifest pair in
		// reverse order, then sweep the operation's own rows by hash.
		$pairs = [];
		foreach ( $manifest as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['missing'] ) ) {
				continue;
			}
			$entry_old = (string) ( $entry['rel'] ?? '' );
			$entry_new = (string) ( $entry['dest_rel'] ?? '' );
			if ( '' !== $entry_old && '' !== $entry_new && $entry_old !== $entry_new ) {
				$pairs[] = [
					'old' => $entry_old,
					'new' => $entry_new,
				];
			}
		}
		foreach ( array_reverse( $pairs ) as $pair ) {
			$this->url_map->repoint( $pair['new'], $pair['old'] );
		}
		$url_map_paths = is_array( $payload['url_map_paths'] ?? null )
			? array_map( 'strval', $payload['url_map_paths'] )
			: array_column( $pairs, 'old' );
		$this->url_map->delete_for_paths( $url_map_paths );

		foreach ( $affected as $id ) {
			clean_attachment_cache( $id );
		}

		// End-check: a FRESH post-clean read must show the old path.
		if ( $old_rel !== get_post_meta( $attachment_id, '_wp_attached_file', true ) ) {
			return $this->fail( $row_id, __( 'The attachment records could not be restored.', 'smcstylus-media-manager' ) );
		}

		$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_ROLLED_BACK );
		$this->journal->set_rollback_status( $row_id, 'completed' );

		return true;
	}

	/**
	 * Failed-rollback bookkeeping, shared by BOTH failure shapes — the
	 * journal's rollback_status records the attempt either way, the row's
	 * own status stays untouched:
	 *
	 *   - precondition refusal ({@see refuse()} alias): nothing was mutated;
	 *   - mid-rollback failure: the destination copies were NOT deleted —
	 *     whatever was already restored stays as duplicates, never as
	 *     missing files.
	 */
	private function fail( int $row_id, string $message ): WP_Error {
		$this->journal->set_rollback_status( $row_id, 'failed' );
		return new WP_Error( 'smc__rollback_failed', $message );
	}

	/** Precondition refusal — same bookkeeping, named for the call sites. */
	private function refuse( int $row_id, string $message ): WP_Error {
		return $this->fail( $row_id, $message );
	}
}
