<?php
/**
 * SMCStylus Media Manager – Move engine: plans a move, then executes it one journal row at a time.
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
use SMC__Media_Manager\Filesystem\SMC__File_Manifest_Builder;
use SMC__Media_Manager\Filesystem\SMC__File_Mover;
use SMC__Media_Manager\Filesystem\SMC__Free_Space_Preflight;
use SMC__Media_Manager\Folders\SMC__Folder_Repository;
use SMC__Media_Manager\Folders\SMC__Folder_Sync;
use SMC__Media_Manager\Folders\SMC__Sync_Ignore_List;
use SMC__Media_Manager\Media\SMC__Folder_Resolver;
use SMC__Media_Manager\Media\SMC__Wpml_Bridge_Interface;
use SMC__Media_Manager\Rewrite\SMC__Health_Check;
use SMC__Media_Manager\Rewrite\SMC__Url_Map_Repository;
use SMC__Media_Manager\Security\SMC__Capabilities;
use SMC__Media_Manager\Security\SMC__Folder_Name_Sanitizer;
use SMC__Media_Manager\Security\SMC__Path_Validator;
use WP_Error;

/**
 * Move engine (spec 12.8): plan_move() plans, execute_next() executes.
 *
 * SACRED ORDERING, non-negotiable (execute_row() state machine): for every
 * moved file copy → verify → DB update (incl. url_map) → delete source
 * LAST. No path deletes a source before the row carries `verified` AND
 * `db_updated`; a crash at any point leaves duplicates, never missing
 * files. Failure at verify or db_update (with VERIFIED compensation)
 * additionally removes the destination copies already made — otherwise a
 * retry of the same move would hit `smc__name_collision` forever. When the
 * DB updater reports `compensated => false` the engine deletes NOTHING:
 * `_wp_attached_file` may still point into the destination, and removing
 * the copies would strand every affected attachment on missing files.
 *
 * STRICT execution order inside plan_move() — nothing persistent may exist
 * before every lock is held:
 *
 *   1. health gate (404→301 net must be green, spec decision #7);
 *   2. destination validation (folder row + physical dir);
 *   3. WPML expansion — entirely in memory;
 *   4. classification — entirely in memory (pending / skipped), so the
 *      operation row can be created with an EXACT total_items
 *      (SMC__Operations_Table intentionally has no way to change totals
 *      after create());
 *   5. acquire ALL folder locks under a pre-generated UUID that becomes
 *      the operation_id — any refusal releases only the locks taken by
 *      THIS call and aborts with nothing persisted;
 *   6. only now: operation row → journal rows → payload.
 *
 * All-skipped plans finish immediately (`completed`) and release their
 * locks — the skipped rows remain journaled as the audit trail.
 */
final class SMC__Move_Engine {

	/**
	 * Lock lifetime for move operations, in seconds. THE TTL IS THE
	 * CONTRACT (see SMC__Operation_Locks): once elapsed the lock is
	 * reclaimable by anyone. Long operations refresh this lease between
	 * claim rounds and periodically while writing a large plan.
	 */
	private const LOCK_TTL = 900;

	/** Operation types this engine's execute_next() drives. */
	private const RUNNABLE_TYPES = [ 'move', 'bulk_move', 'folder_rename' ];

	/**
	 * Folder-row gateway for the folder_rename structural phase. Not a
	 * constructor dependency ON PURPOSE: the 12-dep signature is pinned by
	 * every manual engine construction (tests, wiring), and the gateway is
	 * stateless — the repository itself defaults-constructs the same class.
	 */
	private SMC__Folders_Table $folders_table;

	public function __construct(
		private SMC__Folder_Repository $folders,
		private SMC__Operations_Table $operations,
		private SMC__Journal_Table $journal,
		private SMC__Operation_Locks $locks,
		private SMC__Wpml_Bridge_Interface $wpml,
		private SMC__Health_Check $health,
		private SMC__Items_Table $items,
		private SMC__File_Manifest_Builder $manifests,
		private SMC__File_Mover $mover,
		private SMC__Attachment_Db_Updater $db_updater,
		private SMC__Rollback_Engine $rollback,
		private ?SMC__Folder_Sync $sync = null
	) {
		$this->folders_table = new SMC__Folders_Table();
		// Optional like the folders gateway: the sync that runs before a
		// rename is stateless, so the engine can build its own.
		$this->sync ??= new SMC__Folder_Sync( $folders, $items, new SMC__Folder_Resolver( $folders ), $this->folders_table );
	}

	/** The wired rollback engine — REST/CLI reach it through the move engine. */
	public function rollback(): SMC__Rollback_Engine {
		return $this->rollback;
	}

	/**
	 * Validates, expands, journals. Returns operation_id (UUID) or WP_Error.
	 *
	 * A failed operation-row insert (create() returns its '' sentinel) aborts
	 * exactly like a failed journal insert: locks released, nothing persisted.
	 *
	 * @param int[]                          $attachment_ids Attachment ids to move.
	 * @param int                            $dest_folder_id Destination folder id (0 = Root).
	 * @param array{move_translations?: bool, authorize_ids?: callable} $opts Options. `authorize_ids`
	 *        receives the ids AFTER WPML expansion and returns false to refuse the whole plan
	 *        (nothing is locked or journaled): the engine does no authorization of its own.
	 */
	public function plan_move( array $attachment_ids, int $dest_folder_id, array $opts = [] ): string|WP_Error {
		// 1. Health gate: moves are refused until the 404→301 net is verified.
		if ( ! $this->health->is_green() && ! apply_filters( 'smc__media_manager_allow_moves_without_fallback', false ) ) {
			return new WP_Error(
				'smc__health_check_failed',
				__( 'The redirect safety net is not verified. Run the health check from the settings before moving files.', 'smcstylus-media-manager' )
			);
		}

		// 2. Destination must be an indexed folder (0 = Root is valid) AND a
		// real directory inside uploads.
		$dest = $this->folders->get( $dest_folder_id );
		if ( null === $dest ) {
			return self::invalid_destination_error();
		}
		$dest_path = SMC__Path_Validator::validate_existing_dir( $dest->relative_path );
		if ( is_wp_error( $dest_path ) ) {
			return self::invalid_destination_error();
		}

		// 3. WPML expansion — in memory only.
		$move_translations = isset( $opts['move_translations'] )
			? (bool) $opts['move_translations']
			: $this->move_translations_default();
		$ids               = $this->expand_ids( $attachment_ids, $move_translations );
		if ( isset( $opts['authorize_ids'] ) && is_callable( $opts['authorize_ids'] ) && ! $opts['authorize_ids']( $ids ) ) {
			return SMC__Capabilities::not_allowed_error();
		}

		// 4. Classification — in memory only, so total_items is exact at create().
		$rows          = $this->classify( $ids, $dest_path );
		$pending_count = count( array_filter( $rows, static fn ( array $row ): bool => SMC__Journal_Table::STATUS_PENDING === $row['status'] ) );

		// 5. Locks FIRST — nothing persistent may exist before all succeed.
		// The holder is a pre-generated UUID that becomes the operation_id.
		$operation_id = wp_generate_uuid4();
		$lock_names   = $this->lock_names( $rows, $dest_path );
		$acquired     = [];
		foreach ( $lock_names as $name ) {
			if ( ! $this->locks->acquire( $name, $operation_id, self::LOCK_TTL ) ) {
				// Partial rollback: release ONLY the locks THIS call took.
				$this->release_locks( $acquired, $operation_id );
				return new WP_Error(
					'smc__operation_locked',
					__( 'Another operation is currently working with one of the affected folders. Please try again in a few minutes.', 'smcstylus-media-manager' )
				);
			}
			$acquired[] = $name;
		}

		// 5b. Two-phase check against folder renames and deletes: this move holds its content locks now, so a rename
		// that takes its structure lock from here on sees them; one that already holds a structure lock on any
		// folder involved (or a parent of it) is seen here. Either way the two can never run together.
		foreach ( array_keys( array_flip( array_merge( [ $dest_path ], array_column( $rows, 'source_dir' ) ) ) ) as $dir ) {
			if ( $this->locks->structure_locked_above( (string) $dir ) ) {
				$this->release_locks( $acquired, $operation_id );
				return self::folder_busy_error();
			}
		}

		// 6. Persist: operation row (exact totals), journal rows, payload.
		$created = $this->operations->create(
			count( $ids ) > 1 ? 'bulk_move' : 'move',
			$pending_count,
			$operation_id
		);
		if ( '' === $created ) {
			// Operation row insert failed ('' sentinel) — no row exists to
			// finish; free the folders and abort with nothing persisted.
			// Defensive path, code-inspected.
			$this->release_locks( $acquired, $operation_id );
			return new WP_Error(
				'smc__operation_failed',
				__( 'The move operation could not be recorded. No files were changed.', 'smcstylus-media-manager' )
			);
		}

		foreach ( $rows as $index => $row ) {
			if ( $index > 0 && 0 === $index % 100 && ! $this->refresh_locks( $lock_names, $operation_id ) ) {
				$this->operations->finish( $operation_id, 'failed' );
				$this->release_locks( $acquired, $operation_id );
				return new WP_Error(
					'smc__operation_locked',
					__( 'The move operation lost its folder lock while being recorded. No files were changed.', 'smcstylus-media-manager' )
				);
			}
			$row_id = $this->journal->insert_row( $operation_id, $row['id'], $row['source'], $row['destination'] );
			if ( $row_id <= 0 ) {
				// Journal write failed — the plan is unusable. Close the
				// operation and free the folders instead of wedging them.
				$this->operations->finish( $operation_id, 'failed' );
				$this->release_locks( $acquired, $operation_id );
				return new WP_Error(
					'smc__operation_failed',
					__( 'The move operation could not be recorded. No files were changed.', 'smcstylus-media-manager' )
				);
			}
			if ( SMC__Journal_Table::STATUS_SKIPPED === $row['status'] ) {
				$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_SKIPPED, $row['error_code'] );
			}
		}

		$this->operations->set_payload(
			$operation_id,
			[
				'dest_folder_id'    => $dest_folder_id,
				'dest_path'         => $dest_path,
				'locks'             => $lock_names,
				'move_translations' => $move_translations,
			]
		);

		// Nothing left to execute? Finish now and free the folders — the
		// skipped rows stay journaled as the audit trail.
		if ( 0 === $pending_count ) {
			$this->operations->finish( $operation_id, 'completed' );
			$this->release_locks( $acquired, $operation_id );
		}

		return $operation_id;
	}

	/**
	 * Plan a rename of a NON-EMPTY folder (spec 12.28: never a bare
	 * recursive dir rename without per-attachment updates). Returns the
	 * operation_id (UUID) or WP_Error.
	 *
	 * Same STRICT ordering as plan_move(): health gate → validation →
	 * in-memory classification → locks (folder-structure:{old} +
	 * folder-structure:{new}, under the pre-generated UUID) → only then the
	 * operation row, journal rows and payloads. Nothing persistent exists
	 * before every lock is held; a lock refusal aborts with nothing taken.
	 *
	 * BEFORE the plan is built the folder subtree is synced (folder rows and
	 * items index brought in line with disk), and the plan is REFUSED — with
	 * nothing changed — when any file under the folder is not covered by an
	 * attachment manifest of the plan (unregistered image, non-media file,
	 * symlink): the rename would break that file's URL and no url_map row
	 * could redirect it. Housekeeping files (SMC__Sync_Ignore_List::files())
	 * do not count.
	 *
	 * Journal rows: one per CONTAINED attachment at ANY depth (items of the
	 * folder plus every descendant folder), source = current
	 * `_wp_attached_file`, destination = prefix-swapped. Each pending row's
	 * payload carries its manifest UP FRONT, built from METADATA ONLY
	 * (file + sizes + original_image — journal-before-mutation: the
	 * snapshot exists before the structural phase moves a single byte, and
	 * the execute phase never globs the disk). Items whose attached file
	 * does not live under the folder's path are journaled `skipped`
	 * (`smc__attachment_invalid`) — the audit trail keeps them visible.
	 *
	 * NO auto-finish for a zero-pending plan (unlike plan_move): the
	 * structural phase — the dir rename + folder-row swaps — still has to
	 * run through execute_next() even when no attachment row exists.
	 */
	public function plan_folder_rename( int $folder_id, string $new_name ): string|WP_Error {
		// 1. Health gate — a rename changes every contained URL.
		if ( ! $this->health->is_green() && ! apply_filters( 'smc__media_manager_allow_moves_without_fallback', false ) ) {
			return new WP_Error(
				'smc__health_check_failed',
				__( 'The redirect safety net is not verified. Run the health check from the settings before renaming folders that contain files.', 'smcstylus-media-manager' )
			);
		}

		// 2. The folder must be a real indexed folder — Root is not renameable.
		$folder = $folder_id > 0 ? $this->folders->get( $folder_id ) : null;
		if ( null === $folder ) {
			return self::invalid_destination_error();
		}

		// 3. New name → new path, collision-checked against BOTH the index
		// and the filesystem (the rename_empty() rule).
		$clean = SMC__Folder_Name_Sanitizer::sanitize( $new_name );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$old_path    = $folder->relative_path;
		$parent_path = str_contains( $old_path, '/' ) ? dirname( $old_path ) : '';
		$new_path    = SMC__Path_Validator::validate_new_dir_path( '' === $parent_path ? $clean : $parent_path . '/' . $clean );
		if ( is_wp_error( $new_path ) ) {
			return $new_path;
		}
		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		if ( null !== $this->folders->get_by_path( $new_path ) || file_exists( $basedir . '/' . $new_path ) ) {
			return new WP_Error(
				'smc__folder_exists',
				__( 'A folder with this name already exists here.', 'smcstylus-media-manager' )
			);
		}

		// 3b. Sync the subtree first: folder rows and items rows must match
		// what is really on disk before anything is planned from them.
		$this->sync->sync_subtree( $old_path );

		// 4. Descendant map — every subtree folder with its prefix-swapped
		// path (the structural phase and the rollback both replay this).
		$descendant_map = [];
		$subtree_ids    = [ $folder_id ];
		foreach ( $this->folders->descendant_ids( $folder_id ) as $descendant_id ) {
			$descendant = $this->folders->get( $descendant_id );
			$subtree_ids[] = $descendant_id;
			if ( null === $descendant || ! str_starts_with( $descendant->relative_path, $old_path . '/' ) ) {
				continue; // Corrupt index row — its path is not ours to swap.
			}
			$descendant_map[] = [
				'id'  => $descendant_id,
				'old' => $descendant->relative_path,
				'new' => $new_path . substr( $descendant->relative_path, strlen( $old_path ) ),
			];
		}

		// 5. Classification — in memory only, exact totals at create().
		$rows = $this->classify_rename( $subtree_ids, $old_path, $new_path );

		// 5b. Every file on disk under the folder must be covered by the plan.
		$uncovered = $this->uncovered_files( $old_path, $rows );
		if ( is_wp_error( $uncovered ) ) {
			return $uncovered;
		}
		if ( [] !== $uncovered ) {
			$count = count( $uncovered );
			return new WP_Error(
				'smc__rename_uncovered_files',
				sprintf(
					/* translators: 1: number of files, 2: list of up to ten file paths. */
					_n(
						'This folder contains %1$d file that does not belong to a Media Library attachment, so renaming the folder would break its URL: %2$s. Nothing was changed. Register or move that file first.',
						'This folder contains %1$d files that do not belong to a Media Library attachment, so renaming the folder would break their URLs: %2$s. Nothing was changed. Register or move those files first.',
						$count,
						'smcstylus-media-manager'
					),
					$count,
					implode( ', ', array_slice( $uncovered, 0, 10 ) ) . ( $count > 10 ? ', …' : '' )
				)
			);
		}

		$pending_count = count( array_filter( $rows, static fn ( array $row ): bool => SMC__Journal_Table::STATUS_PENDING === $row['status'] ) );

		// 6. Locks FIRST: the folder's structure at BOTH paths.
		$operation_id = wp_generate_uuid4();
		$lock_names   = [
			SMC__Operation_Locks::NAME_PREFIX_FOLDER_STRUCTURE . $old_path,
			SMC__Operation_Locks::NAME_PREFIX_FOLDER_STRUCTURE . $new_path,
		];
		$acquired = [];
		foreach ( $lock_names as $name ) {
			if ( ! $this->locks->acquire( $name, $operation_id, self::LOCK_TTL ) ) {
				$this->release_locks( $acquired, $operation_id );
				return new WP_Error(
					'smc__operation_locked',
					__( 'Another operation is currently working with one of the affected folders. Please try again in a few minutes.', 'smcstylus-media-manager' )
				);
			}
			$acquired[] = $name;
		}

		// 6b. Two-phase check against moves and other structure changes: nothing may be moving files in or out of
		// the subtree (content locks on it), and no parent or descendant may be renamed or deleted right now.
		$subtree_paths = array_merge( [ $old_path ], array_column( $descendant_map, 'old' ) );
		$conflict      = $this->locks->structure_locked_above( $parent_path ); // The new path has the same parent.
		foreach ( $subtree_paths as $path ) {
			if ( $this->locks->is_locked( SMC__Operation_Locks::NAME_PREFIX_FOLDER . $path ) || ( $path !== $old_path && $this->locks->is_locked( SMC__Operation_Locks::NAME_PREFIX_FOLDER_STRUCTURE . $path ) ) ) {
				$conflict = true;
				break;
			}
		}
		if ( $conflict ) {
			$this->release_locks( $acquired, $operation_id );
			return self::folder_busy_error();
		}

		// 7. Persist: operation row, journal rows (+ per-row manifest
		// payloads — the rollback snapshot BEFORE any mutation), payload.
		$created = $this->operations->create( 'folder_rename', $pending_count, $operation_id );
		if ( '' === $created ) {
			$this->release_locks( $acquired, $operation_id );
			return self::rename_not_recorded_error();
		}

		foreach ( $rows as $row ) {
			$row_id = $this->journal->insert_row( $operation_id, $row['id'], $row['source'], $row['destination'] );
			if ( $row_id <= 0 ) {
				$this->operations->finish( $operation_id, 'failed' );
				$this->release_locks( $acquired, $operation_id );
				return self::rename_not_recorded_error();
			}
			if ( SMC__Journal_Table::STATUS_SKIPPED === $row['status'] ) {
				$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_SKIPPED, $row['error_code'] );
				continue;
			}
			$this->journal->set_payload(
				$row_id,
				[
					'old_attached_file' => $row['source'],
					'new_attached_file' => $row['destination'],
					'old_metadata'      => wp_get_attachment_metadata( $row['id'] ),
					'manifest'          => $row['manifest'],
				]
			);
		}

		$this->operations->set_payload(
			$operation_id,
			[
				'folder_id'      => $folder_id,
				'old_path'       => $old_path,
				'new_path'       => $new_path,
				'descendant_map' => $descendant_map,
				'locks'          => $lock_names,
			]
		);

		return $operation_id;
	}

	/**
	 * Claims up to $batch rows and drives each through the state machine.
	 * Returns progress: counts per status + done flag.
	 *
	 * One claim round per loop iteration under a FRESH UUID token (tokens
	 * are never reused); the time budget is checked between rows and
	 * between claim rounds. Rows re-claimed via the stale predicate RESUME
	 * from their recorded status (see execute_row()).
	 *
	 * When NO row remains in ANY non-terminal status (pending, claimed,
	 * copied, verified, db_updated — a row stranded mid-machine keeps the
	 * operation open until the stale re-claim resumes it) the operation is
	 * finished, its locks (named in the operation payload) released, and
	 * `smc__media_manager_tree_changed` fired.
	 *
	 * @return array{done: bool, counts: array<string,int>}|WP_Error
	 */
	public function execute_next( string $operation_id, int $batch = 5, int $time_budget_s = 20 ): array|WP_Error {
		$operation = $this->operations->get( $operation_id );
		if ( null === $operation || ! in_array( (string) $operation->operation_type, self::RUNNABLE_TYPES, true ) ) {
			return new WP_Error(
				'smc__operation_failed',
				__( 'The requested move operation could not be found.', 'smcstylus-media-manager' )
			);
		}
		if ( ! in_array( (string) $operation->status, [ 'in_progress', 'cancel_requested' ], true ) ) {
			// Already terminal (e.g. an all-skipped plan): never re-finish,
			// never re-release locks another operation may hold by now.
			return [
				'done'   => true,
				'counts' => $this->status_counts( $operation_id ),
			];
		}

		$operation_type = (string) $operation->operation_type;
		$payload        = json_decode( (string) ( $operation->payload ?? '' ), true );
		$payload        = is_array( $payload ) ? $payload : [];
		$lock_names     = is_array( $payload['locks'] ?? null ) ? array_map( 'strval', $payload['locks'] ) : [];
		if ( ! $this->refresh_locks( $lock_names, $operation_id ) ) {
			return new WP_Error(
				'smc__operation_locked',
				__( 'The move operation no longer owns every required folder lock.', 'smcstylus-media-manager' )
			);
		}

		// folder_rename: the STRUCTURAL phase (atomic dir rename +
		// idempotent folder-row prefix swaps) runs BEFORE any row drains —
		// the per-attachment machine relies on the folder rows already
		// carrying their new paths. Idempotent on every call: a re-run
		// after a crash at any point self-heals. A non-null return is the
		// operation-failed terminal shape.
		if ( 'folder_rename' === $operation_type ) {
			$structural = $this->folder_rename_structural( $operation );
			if ( null !== $structural ) {
				return $structural;
			}
		}

		$deadline  = microtime( true ) + max( 1, $time_budget_s );
		$exhausted = false;
		$counts    = $this->status_counts( $operation_id );

		do {
			if ( ! $this->refresh_locks( $lock_names, $operation_id ) ) {
				return new WP_Error(
					'smc__operation_locked',
					__( 'The move operation no longer owns every required folder lock.', 'smcstylus-media-manager' )
				);
			}
			$token = wp_generate_uuid4(); // Fresh per claim call — never reused.
			$rows  = $this->journal->claim_batch( $operation_id, $token, max( 1, $batch ) );

			// Resumed intermediates first: if the budget dies mid-batch,
			// only fresh `claimed` rows remain unprocessed — and those can
			// be requeued to `pending` (nothing was done to them yet).
			usort(
				$rows,
				static fn ( object $a, object $b ): int =>
					(int) ( SMC__Journal_Table::STATUS_CLAIMED === (string) $a->status )
					<=> (int) ( SMC__Journal_Table::STATUS_CLAIMED === (string) $b->status )
			);

			foreach ( $rows as $index => $row ) {
				$current = $this->operations->get( $operation_id );
				if ( null !== $current
					&& 'cancel_requested' === (string) $current->status
					&& SMC__Journal_Table::STATUS_CLAIMED === (string) $row->status
				) {
					$exhausted = true;
					$this->cancel_unstarted( array_slice( $rows, $index ) );
					break;
				}
				if ( microtime( true ) >= $deadline ) {
					$exhausted = true;
					$this->requeue_unstarted( array_slice( $rows, $index ) );
					break;
				}
				$this->execute_row( $row, $operation_type );
			}

			$current = $this->operations->get( $operation_id );
			if ( null !== $current && 'cancel_requested' === (string) $current->status ) {
				$this->journal->cancel_pending( $operation_id );
			}
			$counts = $this->status_counts( $operation_id );
			$this->operations->update_progress( $operation_id, $counts['completed'], $counts['failed'] );
		} while ( ! $exhausted && [] !== $rows && microtime( true ) < $deadline );

		$current = $this->operations->get( $operation_id );
		if ( null !== $current && 'cancel_requested' === (string) $current->status ) {
			$this->journal->cancel_pending( $operation_id );
			$counts = $this->status_counts( $operation_id );
		}
		$open = $counts['pending'] + $counts['claimed'] + $counts['copied']
			+ $counts['verified'] + $counts['db_updated'];

		if ( 0 === $open ) {
			// A rolled_back row is a move that did NOT happen (delete-step
			// failure, auto-rolled-back) — the operation must not report
			// success for it.
			$current        = $this->operations->get( $operation_id );
			$current_status = null === $current ? '' : (string) $current->status;
			$final_status   = 'cancel_requested' === $current_status
				? 'cancelled'
				: ( ( $counts['failed'] + $counts['rolled_back'] ) > 0 ? 'failed' : 'completed' );
			if ( in_array( $current_status, [ 'in_progress', 'cancel_requested' ], true )
				&& $this->operations->finish_if_status( $operation_id, $current_status, $final_status )
			) {
				$this->release_locks( $lock_names, $operation_id );
				do_action( 'smc__media_manager_tree_changed' );
			}
		}

		$current = $this->operations->get( $operation_id );
		$done    = null === $current || ! in_array( (string) $current->status, [ 'in_progress', 'cancel_requested' ], true );
		return [
			'done'   => $done,
			'counts' => $counts,
		];
	}

	/**
	 * The per-row state machine (spec 12.8 steps 4-13). Each `if` block is
	 * one transition; a row RESUMES from its recorded status, so a stale
	 * re-claimed row never repeats a finished step:
	 *
	 *   claimed    → manifest, preflight, snapshot, copy   → copied
	 *   copied     → tiered verify                         → verified
	 *   verified   → DB update (spec steps 8-12)           → db_updated
	 *   db_updated → pre-delete assertion, delete sources  → completed
	 *
	 * Before EVERY transition the fault seam fires:
	 * `smc__media_manager_move_step_override` with (null, step_name, row) —
	 * a WP_Error return forces that step to fail. Step names: manifest,
	 * preflight, snapshot, copy, verify, db_update, delete.
	 *
	 * FAILURE RULES (sacred ordering): sources are still on disk at every
	 * pre-delete failure — no failure path below removes a source, ever.
	 * Failures at verify and at db_update remove the DESTINATION copies
	 * already made (DB still points at the source in both cases; leaving
	 * the copies would make every retry collide) — EXCEPT when the DB
	 * updater reports `compensated => false`: then NOTHING is deleted,
	 * because `_wp_attached_file` may still point into the destination.
	 * A failure at the DELETE step (post-db_updated: the DB points at the
	 * destination, sources still on disk) triggers an immediate
	 * auto-rollback via the Rollback_Engine — spec step 14.
	 */
	private function execute_row( object $row, string $operation_type ): void {
		if ( 'folder_rename' === $operation_type ) {
			$this->execute_rename_row( $row );
			return;
		}

		$row_id  = (int) $row->id;
		$status  = (string) $row->status;
		$payload = $this->journal->get_payload( $row );

		// ---- claimed → copied (spec steps 4-6) --------------------------
		if ( SMC__Journal_Table::STATUS_CLAIMED === $status ) {
			// A worker that began copying this row and died leaves `copy_started` in the payload (written below, only
			// after the destination was seen free): its files at the destination are its own to adopt or replace.
			$resume_copy = ! empty( $payload['copy_started'] );

			// Step: manifest (spec step 4 — every file must be enumerable).
			$manifest = $this->step_override( 'manifest', $row )
				?? $this->manifests->build( (int) $row->attachment_id );
			if ( is_wp_error( $manifest ) ) {
				$this->fail_row( $row_id, $manifest );
				return;
			}

			// Step: preflight (disk must hold source + copy simultaneously).
			$space = $this->step_override( 'preflight', $row )
				?? SMC__Free_Space_Preflight::check( $manifest );
			if ( is_wp_error( $space ) ) {
				$this->fail_row( $row_id, $space );
				return;
			}

			// Step: snapshot — journal-before-mutation. The rollback
			// snapshot MUST be on the row before the first byte is copied.
			$fault = $this->step_override( 'snapshot', $row );
			if ( $fault instanceof WP_Error ) {
				$this->fail_row( $row_id, $fault );
				return;
			}
			$payload = [
				'old_attached_file' => (string) $row->source_relative_path,
				'new_attached_file' => (string) $row->destination_relative_path,
				'old_metadata'      => wp_get_attachment_metadata( (int) $row->attachment_id ),
				'manifest'          => $manifest,
			];
			$this->journal->set_payload( $row_id, $payload );

			// Step: copy (spec step 6; copy_manifest self-cleans partials).
			$destination = (string) $row->destination_relative_path;
			$dest_dir    = str_contains( $destination, '/' ) ? dirname( $destination ) : '';
			$copy_fault  = $this->step_override( 'copy', $row );
			if ( ! $resume_copy && null === $copy_fault ) {
				$collision = $this->mover->find_collision( $manifest, $dest_dir );
				if ( null !== $collision ) {
					$this->fail_row( $row_id, $collision );
					return;
				}
			}
			// Journal-before-mutation: from here on a file at the destination is this row's.
			$payload['copy_started'] = true;
			$this->journal->set_payload( $row_id, $payload );
			$with_dest = $copy_fault ?? $this->mover->copy_manifest( $manifest, $dest_dir, $resume_copy );
			if ( is_wp_error( $with_dest ) ) {
				$this->fail_row( $row_id, $with_dest );
				return;
			}
			// The dest_rel-augmented manifest is what verify/db_update/delete
			// resume from — persist it before the transition.
			$payload['manifest'] = $with_dest;
			$this->journal->set_payload( $row_id, $payload );
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_COPIED );
			$status = SMC__Journal_Table::STATUS_COPIED;
		}

		$manifest = is_array( $payload['manifest'] ?? null ) ? $payload['manifest'] : [];

		// ---- copied → verified (spec step 7, tiered) --------------------
		if ( SMC__Journal_Table::STATUS_COPIED === $status ) {
			// Hash-all for single-item moves; bulk relies on the size tiers.
			$verified = $this->step_override( 'verify', $row )
				?? $this->mover->verify_manifest( $manifest, 'move' === $operation_type );
			if ( is_wp_error( $verified ) ) {
				// Destination hygiene: DB still points at the source; the
				// unverified copies must go or every retry collides.
				$this->delete_destination_copies( $manifest );
				$this->fail_row( $row_id, $verified );
				return;
			}
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_VERIFIED );
			$status = SMC__Journal_Table::STATUS_VERIFIED;
		}

		// ---- verified → db_updated (spec steps 8-12) --------------------
		if ( SMC__Journal_Table::STATUS_VERIFIED === $status ) {
			$fault = $this->step_override( 'db_update', $row );
			if ( $fault instanceof WP_Error ) {
				// The seam fired BEFORE apply(): nothing was mutated, the
				// DB still points at the source — hygiene applies.
				$this->delete_destination_copies( $manifest );
				$this->fail_row( $row_id, $fault );
				return;
			}
			$receipt = $this->db_updater->apply(
				(int) $row->attachment_id,
				(string) ( $payload['old_attached_file'] ?? $row->source_relative_path ),
				(string) ( $payload['new_attached_file'] ?? $row->destination_relative_path ),
				$manifest
			);
			if ( is_wp_error( $receipt ) ) {
				$data = $receipt->get_error_data();
				if ( is_array( $data ) && ! empty( $data['compensated'] ) ) {
					// VERIFIED compensation: the DB provably points at the
					// source again — the destination copies may go.
					$this->delete_destination_copies( $manifest );
				}
				// compensated absent/false: DELETE NOTHING — the DB may
				// still point into the destination; removing the copies
				// would strand every affected attachment on missing files.
				$this->fail_row( $row_id, $receipt );
				return;
			}
			// Receipt (affected_ids, url_map_paths, old/new attached file,
			// old_metadata) joins the rollback snapshot.
			$payload = array_merge( $payload, $receipt );
			$this->journal->set_payload( $row_id, $payload );
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_DB_UPDATED );
			$status = SMC__Journal_Table::STATUS_DB_UPDATED;
		}

		// ---- db_updated → completed (spec step 13, delete LAST) ---------
		if ( SMC__Journal_Table::STATUS_DB_UPDATED === $status ) {
			$fault = $this->step_override( 'delete', $row );
			if ( $fault instanceof WP_Error ) {
				// Sources AND destination survive, but the DB already points
				// at the destination — the ONLY failure shape that leaves a
				// durable half-state. Immediate auto-rollback restores the
				// exact pre-move state (the payload carries the receipt; the
				// intact sources are recognized as identical leftovers). The
				// journal records the outcome either way: `rolled_back` +
				// rollback_status `completed` on success, `failed` +
				// rollback_status `failed` when the rollback itself dies.
				$this->fail_row( $row_id, $fault );
				$this->rollback->rollback_row( $row_id );
				return;
			}

			// Pre-delete global assertion (spec risk-3 mitigation): nothing
			// anywhere may still reference the old path — a row materialized
			// mid-operation would be stranded by the delete.
			global $wpdb;
			$old_rel    = (string) ( $payload['old_attached_file'] ?? $row->source_relative_path );
			$references = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
					$old_rel
				)
			);
			if ( $references > 0 ) {
				$this->fail_row( $row_id, new WP_Error( 'smc__attachment_move_failed', 'pre-delete assertion' ) );
				$this->rollback->rollback_row( $row_id );
				return;
			}

			$payload['deleted'] = $this->mover->delete_sources( $manifest );
			$this->journal->set_payload( $row_id, $payload );
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_COMPLETED );
		}
	}

	/**
	 * The STRUCTURAL phase of a folder_rename operation — crash-recoverable
	 * and IDEMPOTENT BY CONSTRUCTION, safe to re-run on every driver call:
	 *
	 *   (a) `dir_renamed` payload flag unset AND the old dir exists →
	 *       `rename( old, new )` (atomic, same filesystem) and the flag is
	 *       written IMMEDIATELY after the successful rename, before any
	 *       folder-row update — the narrowest possible crash window;
	 *   (b) old dir ABSENT and new dir PRESENT → the crash happened between
	 *       the rename and the flag write: adopt the rename as done, set
	 *       the flag, proceed;
	 *   (c) then the folder rows: the folder itself (name + relative_path +
	 *       path_hash) and every descendant (prefix swap + hash recompute),
	 *       each swap IDEMPOTENT — rows already carrying their new path are
	 *       skipped, so a re-run after a crash mid-swap self-heals.
	 *
	 * A GENUINE rename failure — old dir present, rename() returns false —
	 * (or neither dir existing with the flag unset: an externally broken
	 * state) terminates the operation: every non-terminal row fails, the
	 * operation finishes `failed`, the locks are released, nothing else runs.
	 *
	 * @param object $operation The operations row (fetched THIS call).
	 * @return array{done: bool, counts: array<string,int>}|null The terminal
	 *         failed shape, or null to proceed to the row machine.
	 */
	private function folder_rename_structural( object $operation ): ?array {
		$operation_id = (string) $operation->operation_id;
		$payload      = json_decode( (string) ( $operation->payload ?? '' ), true );
		$payload      = is_array( $payload ) ? $payload : [];
		$old_path     = (string) ( $payload['old_path'] ?? '' );
		$new_path     = (string) ( $payload['new_path'] ?? '' );
		if ( '' === $old_path || '' === $new_path ) {
			return $this->fail_folder_rename( $operation_id, $payload ); // Defensive: unusable payload.
		}

		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$old_abs = $basedir . '/' . $old_path;
		$new_abs = $basedir . '/' . $new_path;

		if ( empty( $payload['dir_renamed'] ) ) {
			if ( is_dir( $old_abs ) ) {
				// (a) The one real mutation: atomic dir rename. The flag
				// write follows IMMEDIATELY — before any row update.
				if ( ! rename( $old_abs, $new_abs ) ) {
					return $this->fail_folder_rename( $operation_id, $payload );
				}
				$payload['dir_renamed'] = true;
				$this->operations->set_payload( $operation_id, $payload );
			} elseif ( is_dir( $new_abs ) ) {
				// (b) Crash between rename and flag write — adopt as done.
				$payload['dir_renamed'] = true;
				$this->operations->set_payload( $operation_id, $payload );
			} else {
				// Neither dir exists: externally broken, nothing to run.
				return $this->fail_folder_rename( $operation_id, $payload );
			}
		}

		// (c) Idempotent folder-row prefix swaps — skip already-new rows.
		$changed   = false;
		$folder_id = (int) ( $payload['folder_id'] ?? 0 );
		$row       = $folder_id > 0 ? $this->folders_table->get( $folder_id ) : null;
		if ( null !== $row && (string) $row->relative_path !== $new_path ) {
			$this->folders_table->update(
				$folder_id,
				[
					'name'          => str_contains( $new_path, '/' ) ? substr( $new_path, strrpos( $new_path, '/' ) + 1 ) : $new_path,
					'relative_path' => $new_path,
					'path_hash'     => md5( $new_path ),
				]
			);
			$changed = true;
		}
		$descendant_map = is_array( $payload['descendant_map'] ?? null ) ? $payload['descendant_map'] : [];
		foreach ( $descendant_map as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$descendant_id  = (int) ( $entry['id'] ?? 0 );
			$descendant_new = (string) ( $entry['new'] ?? '' );
			if ( $descendant_id <= 0 || '' === $descendant_new ) {
				continue;
			}
			$descendant_row = $this->folders_table->get( $descendant_id );
			if ( null === $descendant_row || (string) $descendant_row->relative_path === $descendant_new ) {
				continue; // Already swapped (or gone) — idempotent re-run.
			}
			$this->folders_table->update(
				$descendant_id,
				[
					'relative_path' => $descendant_new,
					'path_hash'     => md5( $descendant_new ),
				]
			);
			$changed = true;
		}
		if ( $changed ) {
			do_action( 'smc__media_manager_tree_changed' );
		}

		return null;
	}

	/**
	 * Terminal bookkeeping for a failed folder_rename structural phase:
	 * every non-terminal journal row fails (`smc__filesystem_error`), the
	 * operation finishes `failed`, the structure locks are released.
	 *
	 * @return array{done: bool, counts: array<string,int>}
	 */
	private function fail_folder_rename( string $operation_id, array $payload ): array {
		foreach ( $this->journal->rows_for_operation( $operation_id ) as $row ) {
			if ( in_array( (string) $row->status, [
				SMC__Journal_Table::STATUS_PENDING,
				SMC__Journal_Table::STATUS_CLAIMED,
				SMC__Journal_Table::STATUS_COPIED,
				SMC__Journal_Table::STATUS_VERIFIED,
				SMC__Journal_Table::STATUS_DB_UPDATED,
			], true ) ) {
				$this->journal->set_status( (int) $row->id, SMC__Journal_Table::STATUS_FAILED, 'smc__filesystem_error' );
			}
		}
		$counts = $this->status_counts( $operation_id );
		$this->operations->update_progress( $operation_id, $counts['completed'], $counts['failed'] );
		$this->operations->finish( $operation_id, 'failed' );
		$names = is_array( $payload['locks'] ?? null ) ? array_map( 'strval', $payload['locks'] ) : [];
		$this->release_locks( $names, $operation_id );
		return [
			'done'   => true,
			'counts' => $counts,
		];
	}

	/**
	 * The REDUCED per-attachment machine for folder_rename rows:
	 *
	 *   claimed    → DB update (spec steps 8-12)  → db_updated
	 *   db_updated → bookkeeping only             → completed
	 *
	 * No copy, no verify, no delete — the atomic dir rename already moved
	 * the bytes, so there is exactly ONE copy of every file and NO failure
	 * path here may touch the filesystem. The manifest (rel + prefix-swapped
	 * dest_rel) was built from metadata at PLAN time and stored in the row
	 * payload; apply() re-uses it verbatim for the url_map rows, and its
	 * step-12 end-check still holds — the meta now points at the new path,
	 * where the file physically lives.
	 */
	private function execute_rename_row( object $row ): void {
		$row_id  = (int) $row->id;
		$status  = (string) $row->status;
		$payload = $this->journal->get_payload( $row );

		// ---- claimed → db_updated (spec steps 8-12) ---------------------
		if ( SMC__Journal_Table::STATUS_CLAIMED === $status ) {
			$fault    = $this->step_override( 'db_update', $row );
			$manifest = is_array( $payload['manifest'] ?? null ) ? $payload['manifest'] : [];
			$receipt  = $fault ?? $this->db_updater->apply(
				(int) $row->attachment_id,
				(string) ( $payload['old_attached_file'] ?? $row->source_relative_path ),
				(string) ( $payload['new_attached_file'] ?? $row->destination_relative_path ),
				$manifest
			);
			if ( is_wp_error( $receipt ) ) {
				// apply() compensated (or mutated nothing). NOTHING on disk
				// is deleted either way — these are the only copies.
				$this->fail_row( $row_id, $receipt );
				return;
			}
			$payload = array_merge( $payload, $receipt );
			$this->journal->set_payload( $row_id, $payload );
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_DB_UPDATED );
			$status = SMC__Journal_Table::STATUS_DB_UPDATED;
		}

		// ---- db_updated → completed (nothing left to delete) ------------
		if ( SMC__Journal_Table::STATUS_DB_UPDATED === $status ) {
			$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_COMPLETED );
		}
	}

	/**
	 * In-memory classification of a rename plan: every attachment indexed
	 * anywhere in the folder's subtree. Attached files not living under the
	 * folder's path (mis-indexed rows) → skipped (`smc__attachment_invalid`);
	 * a manifest-build failure (e.g. `smc__file_missing`) skips THAT row
	 * with its error code — mirroring plan_move's invalid-attachment
	 * handling — instead of failing the whole plan.
	 *
	 * Manifests come from the FULL disk-globbing builder (original + sizes
	 * + original_image + optimizer twins): plan time is PRE-rename, so
	 * every file — including webp/avif twins metadata never mentions — is
	 * still on disk to enumerate, and each one needs its url_map row or its
	 * published URL 404s after the rename. Each entry's `dest_rel` is the
	 * prefix-swapped rel. The execute phase never globs — after the dir
	 * rename the old paths no longer exist; it consumes exactly this
	 * snapshot.
	 *
	 * @param int[] $subtree_ids The folder id + every descendant folder id.
	 * @return array<int, array{id: int, source: string, destination: string, status: string, error_code: ?string, manifest: array}>
	 */
	private function classify_rename( array $subtree_ids, string $old_path, string $new_path ): array {
		$ids = [];
		foreach ( $subtree_ids as $subtree_id ) {
			foreach ( $this->items->attachment_ids_in( (int) $subtree_id ) as $attachment_id ) {
				$ids[ $attachment_id ] = true;
			}
		}

		$rows   = [];
		$prefix = $old_path . '/';
		foreach ( array_keys( $ids ) as $id ) {
			$rel_file = (string) get_post_meta( $id, '_wp_attached_file', true );
			if ( '' === $rel_file || ! str_starts_with( $rel_file, $prefix ) ) {
				$rows[] = [
					'id'          => $id,
					'source'      => $rel_file,
					'destination' => '',
					'status'      => SMC__Journal_Table::STATUS_SKIPPED,
					'error_code'  => 'smc__attachment_invalid',
					'manifest'    => [],
				];
				continue;
			}

			$manifest = $this->manifests->build( $id );
			if ( is_wp_error( $manifest ) ) {
				$rows[] = [
					'id'          => $id,
					'source'      => $rel_file,
					'destination' => '',
					'status'      => SMC__Journal_Table::STATUS_SKIPPED,
					'error_code'  => (string) $manifest->get_error_code(),
					'manifest'    => [],
				];
				continue;
			}
			foreach ( $manifest as $index => $entry ) {
				$rel = isset( $entry['rel'] ) && is_string( $entry['rel'] ) ? $entry['rel'] : '';
				// Defensive: every builder entry shares the attached file's
				// dir and is therefore under the prefix; anything else keeps
				// rel === dest_rel and is ignored by apply() and rollback.
				$manifest[ $index ]['dest_rel'] = str_starts_with( $rel, $prefix )
					? $new_path . substr( $rel, strlen( $old_path ) )
					: $rel;
			}

			$rows[] = [
				'id'          => $id,
				'source'      => $rel_file,
				'destination' => $new_path . substr( $rel_file, strlen( $old_path ) ),
				'status'      => SMC__Journal_Table::STATUS_PENDING,
				'error_code'  => null,
				'manifest'    => $manifest,
			];
		}
		return $rows;
	}

	/**
	 * Real glob of the whole subtree: every file under the folder that no
	 * pending row's manifest covers (symlinks always count as uncovered).
	 *
	 * @param array<int, array{status: string, manifest: array}> $rows Classified rename rows.
	 * @return string[]|WP_Error Uploads-relative paths, sorted.
	 */
	private function uncovered_files( string $old_path, array $rows ): array|WP_Error {
		$covered = [];
		foreach ( $rows as $row ) {
			foreach ( $row['manifest'] as $entry ) {
				if ( isset( $entry['rel'] ) && is_string( $entry['rel'] ) ) {
					$covered[ $entry['rel'] ] = true;
				}
			}
		}

		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$ignored = array_flip( SMC__Sync_Ignore_List::files() );
		$found   = [];
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $basedir . '/' . $old_path, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);
			foreach ( $iterator as $item ) {
				$rel = substr( $item->getPathname(), strlen( $basedir ) + 1 );
				if ( $item->isLink() || ( $item->isFile() && ! isset( $ignored[ $item->getFilename() ] ) ) ) {
					if ( ! isset( $covered[ $rel ] ) ) {
						$found[] = $rel;
					}
				}
			}
		} catch ( \UnexpectedValueException ) {
			return new WP_Error(
				'smc__filesystem_error',
				__( 'The folder contents could not be read, so the folder was not renamed.', 'smcstylus-media-manager' )
			);
		}

		sort( $found, SORT_STRING );
		return $found;
	}

	private static function rename_not_recorded_error(): WP_Error {
		return new WP_Error(
			'smc__operation_failed',
			__( 'The rename operation could not be recorded. No files were changed.', 'smcstylus-media-manager' )
		);
	}

	/**
	 * The fault-injection seam: fires before every transition.
	 *
	 * @param string $step One of manifest, preflight, snapshot, copy,
	 *                     verify, db_update, delete.
	 * @param object $row  The journal row being driven.
	 * @return WP_Error|null WP_Error to force the step to fail; null to
	 *                       run the real step (`??` chains on null).
	 */
	private function step_override( string $step, object $row ): ?WP_Error {
		// Test seam only: without SMC_MEDIA_MANAGER_TESTING no filter can force a step to fail.
		if ( ! ( defined( 'SMC_MEDIA_MANAGER_TESTING' ) && constant( 'SMC_MEDIA_MANAGER_TESTING' ) ) ) {
			return null;
		}
		/**
		 * Filters the outcome of a move-engine step BEFORE it runs.
		 * Returning a WP_Error forces that step to fail (test seam).
		 *
		 * @param WP_Error|null $override Non-null WP_Error forces failure.
		 * @param string        $step     Step name.
		 * @param object        $row      Journal row being driven.
		 */
		$override = apply_filters( 'smc__media_manager_move_step_override', null, $step, $row );
		return $override instanceof WP_Error ? $override : null;
	}

	/** Terminal `failed` transition carrying the failure's error code. */
	private function fail_row( int $row_id, WP_Error $error ): void {
		$this->journal->set_status( $row_id, SMC__Journal_Table::STATUS_FAILED, (string) $error->get_error_code() );
	}

	/**
	 * Destination hygiene after a verify/db_update failure: remove the
	 * copies this row already made. DESTINATION ONLY — sources are sacred
	 * until `verified` + `db_updated` + the pre-delete assertion.
	 *
	 * @param array<int, array{rel?: string, dest_rel?: string, missing?: bool}> $manifest Dest-augmented manifest.
	 */
	private function delete_destination_copies( array $manifest ): void {
		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		foreach ( $manifest as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['missing'] ) ) {
				continue;
			}
			$dest_rel = isset( $entry['dest_rel'] ) && is_string( $entry['dest_rel'] ) ? $entry['dest_rel'] : '';
			if ( '' === $dest_rel || SMC__Path_Validator::has_parent_segment( $dest_rel ) ) {
				continue;
			}
			$abs = $basedir . '/' . $dest_rel;
			if ( is_file( $abs ) ) {
				unlink( $abs );
			}
		}
	}

	/**
	 * Rows claimed by this call but never started, released on budget
	 * exhaustion. `claimed` rows go back to `pending` — nothing has been
	 * done to them, and requeueing spares the next driver call the stale
	 * cutoff wait. Re-claimed intermediate rows keep their status AND
	 * their fresh claim; the stale predicate frees them after the cutoff
	 * (they sit at the front of the batch, so stranding one here takes a
	 * budget death inside a resumed batch — the rare case).
	 *
	 * @param object[] $rows Unprocessed claimed rows.
	 */
	private function requeue_unstarted( array $rows ): void {
		foreach ( $rows as $row ) {
			if ( SMC__Journal_Table::STATUS_CLAIMED === (string) $row->status ) {
				$this->journal->set_status( (int) $row->id, SMC__Journal_Table::STATUS_PENDING );
			}
		}
	}

	/**
	 * Cancellation only skips fresh claimed rows. Intermediate rows already
	 * copied or DB-updated must reach a safe terminal state.
	 *
	 * @param object[] $rows Unprocessed rows owned by this worker.
	 */
	private function cancel_unstarted( array $rows ): void {
		foreach ( $rows as $row ) {
			if ( SMC__Journal_Table::STATUS_CLAIMED === (string) $row->status ) {
				$this->journal->set_status( (int) $row->id, SMC__Journal_Table::STATUS_SKIPPED, 'smc__operation_cancelled' );
			}
		}
	}

	/**
	 * counts_for_operation() with every lifecycle status defaulted to 0 —
	 * consumers (REST progress, the done-check) index freely.
	 *
	 * @return array<string,int>
	 */
	private function status_counts( string $operation_id ): array {
		$counts = $this->journal->counts_for_operation( $operation_id );
		foreach ( [
			SMC__Journal_Table::STATUS_PENDING,
			SMC__Journal_Table::STATUS_CLAIMED,
			SMC__Journal_Table::STATUS_COPIED,
			SMC__Journal_Table::STATUS_VERIFIED,
			SMC__Journal_Table::STATUS_DB_UPDATED,
			SMC__Journal_Table::STATUS_COMPLETED,
			SMC__Journal_Table::STATUS_FAILED,
			SMC__Journal_Table::STATUS_ROLLED_BACK,
			SMC__Journal_Table::STATUS_SKIPPED,
		] as $status ) {
			$counts[ $status ] ??= 0;
		}
		return $counts;
	}

	/**
	 * Dedupe the requested ids and, when translations move together, add
	 * every trid sibling whose `_wp_attached_file` DIFFERS from its
	 * original's (own-file translations). Same-file sharers must NOT join:
	 * they are covered by the path-keyed fanout during execution, and
	 * adding them would double-move one physical file.
	 *
	 * @param int[] $attachment_ids Raw requested ids.
	 * @return int[] Deduped, expanded ids.
	 */
	private function expand_ids( array $attachment_ids, bool $move_translations ): array {
		$ids = [];
		foreach ( $attachment_ids as $raw ) {
			$id = (int) $raw;
			if ( $id > 0 ) {
				$ids[ $id ] = true;
			}
		}

		if ( ! $move_translations ) {
			return array_keys( $ids );
		}

		foreach ( array_keys( $ids ) as $id ) {
			$own_file = (string) get_post_meta( $id, '_wp_attached_file', true );
			foreach ( $this->wpml->trid_siblings( $id ) as $sibling ) {
				$sibling = (int) $sibling;
				if ( $sibling <= 0 || isset( $ids[ $sibling ] ) ) {
					continue;
				}
				$sibling_file = (string) get_post_meta( $sibling, '_wp_attached_file', true );
				if ( '' === $sibling_file || $sibling_file === $own_file ) {
					continue;
				}
				$ids[ $sibling ] = true;
			}
		}

		return array_keys( $ids );
	}

	/**
	 * In-memory classification — NOTHING is persisted here. Missing
	 * `_wp_attached_file` → skipped (`smc__attachment_invalid`); already in
	 * the destination dir → skipped (no error); else pending.
	 *
	 * @param int[] $ids Expanded, deduped attachment ids.
	 * @return array<int, array{id: int, source: string, destination: string, source_dir: string, status: string, error_code: ?string}>
	 */
	private function classify( array $ids, string $dest_path ): array {
		$rows = [];
		foreach ( $ids as $id ) {
			$rel_file = (string) get_post_meta( $id, '_wp_attached_file', true );

			if ( '' === $rel_file ) {
				$rows[] = [
					'id'          => $id,
					'source'      => '',
					'destination' => '',
					'source_dir'  => '',
					'status'      => SMC__Journal_Table::STATUS_SKIPPED,
					'error_code'  => 'smc__attachment_invalid',
				];
				continue;
			}

			$source_dir  = str_contains( $rel_file, '/' ) ? dirname( $rel_file ) : '';
			$destination = '' === $dest_path ? basename( $rel_file ) : $dest_path . '/' . basename( $rel_file );

			if ( $source_dir === $dest_path ) {
				// Same-dir no-op: journaled for the audit trail, no error.
				$rows[] = [
					'id'          => $id,
					'source'      => $rel_file,
					'destination' => $destination,
					'source_dir'  => $source_dir,
					'status'      => SMC__Journal_Table::STATUS_SKIPPED,
					'error_code'  => null,
				];
				continue;
			}

			$rows[] = [
				'id'          => $id,
				'source'      => $rel_file,
				'destination' => $destination,
				'source_dir'  => $source_dir,
				'status'      => SMC__Journal_Table::STATUS_PENDING,
				'error_code'  => null,
			];
		}
		return $rows;
	}

	/**
	 * Lock set for a classified plan: the destination dir plus every
	 * distinct source dir of the PENDING rows (skipped rows touch nothing).
	 * Destination first, sources sorted — deterministic order.
	 *
	 * @param array<int, array{source_dir: string, status: string}> $rows Classified rows.
	 * @return string[] Lock names.
	 */
	private function lock_names( array $rows, string $dest_path ): array {
		$dirs = [];
		foreach ( $rows as $row ) {
			if ( SMC__Journal_Table::STATUS_PENDING === $row['status'] && $row['source_dir'] !== $dest_path ) {
				$dirs[ $row['source_dir'] ] = true;
			}
		}
		$dirs = array_keys( $dirs );
		sort( $dirs );

		$names = [ SMC__Operation_Locks::NAME_PREFIX_FOLDER . $dest_path ];
		foreach ( $dirs as $dir ) {
			$names[] = SMC__Operation_Locks::NAME_PREFIX_FOLDER . $dir;
		}
		return $names;
	}

	/** @param string[] $names Lock names to release for $holder. */
	private function release_locks( array $names, string $holder ): void {
		foreach ( $names as $name ) {
			$this->locks->release( $name, $holder );
		}
	}

	/**
	 * Renew every lease. If a lease expired without being replaced, acquire()
	 * reclaims it for the same operation; a different holder always wins.
	 *
	 * @param string[] $names Lock names.
	 */
	private function refresh_locks( array $names, string $holder ): bool {
		foreach ( $names as $name ) {
			if ( ! $this->locks->refresh( $name, $holder, self::LOCK_TTL )
				&& ! $this->locks->acquire( $name, $holder, self::LOCK_TTL )
			) {
				return false;
			}
		}
		return true;
	}

	private static function folder_busy_error(): WP_Error {
		return new WP_Error(
			'smc__operation_locked',
			__( 'Another operation is currently working with one of the affected folders. Please try again in a few minutes.', 'smcstylus-media-manager' )
		);
	}

	/**
	 * Runs a structural change that is not a journaled operation (renaming or deleting an EMPTY folder) under the same
	 * structure lock a non-empty rename takes, so it can never overlap a move into or out of the folder, or a rename of a
	 * parent. Returns what the action returns, or a locked error without running it.
	 *
	 * @param string   $path   Folder path relative to uploads.
	 * @param callable $action The change.
	 * @return mixed
	 */
	public function guard_structure_change( string $path, callable $action ): mixed {
		$holder = wp_generate_uuid4();
		$name   = SMC__Operation_Locks::NAME_PREFIX_FOLDER_STRUCTURE . $path;
		if ( ! $this->locks->acquire( $name, $holder, self::LOCK_TTL ) ) {
			return self::folder_busy_error();
		}
		try {
			$parent = str_contains( $path, '/' ) ? dirname( $path ) : '';
			if ( $this->locks->structure_locked_above( $parent ) || $this->locks->is_locked( SMC__Operation_Locks::NAME_PREFIX_FOLDER . $path ) ) {
				return self::folder_busy_error();
			}
			return $action();
		} finally {
			$this->locks->release( $name, $holder );
		}
	}

	/** Settings default for moving translations along; true when absent. */
	private function move_translations_default(): bool {
		$settings = get_option( 'smc__media_manager_settings', [] );
		if ( ! is_array( $settings ) || ! array_key_exists( 'wpml_move_translations_default', $settings ) ) {
			return true;
		}
		return (bool) $settings['wpml_move_translations_default'];
	}

	private static function invalid_destination_error(): WP_Error {
		return new WP_Error(
			'smc__invalid_folder_path',
			__( 'The provided folder path is not valid.', 'smcstylus-media-manager' )
		);
	}
}
