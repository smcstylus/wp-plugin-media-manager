<?php
/**
 * SMCStylus Media Manager – Updates one attachment's database records after its files were copied and verified.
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

use SMC__Media_Manager\Database\SMC__Items_Table;
use SMC__Media_Manager\Media\SMC__Folder_Resolver;
use SMC__Media_Manager\Rewrite\SMC__Url_Map_Repository;
use WP_Error;

/**
 * Spec 12.8 steps 8-12 for ONE journal row, executed AFTER the copied files
 * are verified and BEFORE the sources are deleted:
 *
 *   8.  `_wp_attached_file` path-keyed fanout (every same-file sharer in
 *       one UPDATE — the shared-file invariant),
 *   9.  `_wp_attachment_metadata['file']` rewrite per affected id
 *       (step 10 rides along: size entries carry no directory, so the
 *       `file` key is the only path in the blob),
 *   11. cache/index invalidation (`clean_attachment_cache()`, items
 *       reindex, ONE `smc__media_manager_tree_changed`),
 *   plus the url_map rows the 404→301 net needs, and
 *   12. the generated-URL end-check.
 *
 * ATOMICITY CONTRACT (application-level compensation): if ANY step after
 * the fanout fails — the metadata write, the url_map write, the step-12
 * URL check — apply() REVERSES everything it did before returning the
 * WP_Error: path-keyed UPDATE new→old, metadata snapshots (taken for ALL
 * affected ids BEFORE any rewrite) restored, items re-pointed at the old
 * path's folder, url_map chain collapse inverted and own rows removed,
 * caches cleaned again. apply() is therefore observably all-or-nothing.
 *
 * COMPENSATION IS VERIFIED, NEVER ASSUMED: every smc__attachment_move_failed
 * carries `[ 'compensated' => bool ]` as error data — true ONLY when the
 * reverse fanout landed AND a fresh read of the moved attachment's
 * `_wp_attached_file` shows $old_rel again (or when nothing was mutated
 * to begin with). On compensated === false the
 * `smc__media_manager_compensation_failed` action fires and THE ENGINE
 * MUST NOT DELETE THE DESTINATION COPIES: `_wp_attached_file` may still
 * point into the destination, and removing the copies would strand every
 * affected attachment on deleted files — the exact outcome the sacred
 * ordering exists to prevent.
 *
 * A literal `$wpdb->query( 'START TRANSACTION' )` is FORBIDDEN here: the
 * test harness wraps every test in an open transaction, and a nested
 * START TRANSACTION implicitly COMMITs it — destroying the per-test
 * rollback isolation for the whole suite. Compensation stays in
 * application space on purpose.
 */
final class SMC__Attachment_Db_Updater {

	public function __construct(
		private SMC__Items_Table $items,
		private SMC__Folder_Resolver $resolver,
		private SMC__Url_Map_Repository $url_map
	) {
	}

	/**
	 * Executes spec steps 8-12 for ONE journal row after files are verified.
	 * Returns the update receipt for the rollback snapshot, or WP_Error.
	 *
	 * @param int    $attachment_id The moved attachment.
	 * @param string $old_rel       Attached-file path being vacated.
	 * @param string $new_rel       Attached-file path after the move.
	 * @param array  $manifest      Manifest entries WITH dest_rel (from copy).
	 * @return array{affected_ids: int[], old_attached_file: string, new_attached_file: string, old_metadata: array|false, url_map_paths: string[]}|WP_Error
	 */
	public function apply( int $attachment_id, string $old_rel, string $new_rel, array $manifest ): array|WP_Error {
		global $wpdb;

		// ------------------------------------------------------------------
		// Step 8 — path-keyed fanout. Sharers are SELECTed FIRST (the
		// affected_ids receipt), then ONE UPDATE catches every sharer
		// atomically. Zero affected rows means someone changed the meta
		// mid-flight: abort with NOTHING mutated.
		// ------------------------------------------------------------------
		$affected_ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
					$old_rel
				)
			)
		);
		if ( [] === $affected_ids ) {
			// A worker that died after this method committed but before the journal row advanced comes back here:
			// the attachment already points at the new path, the destination copies are the live files, and
			// "compensated" would make the engine delete them. Nothing may be deleted in that state.
			if ( get_post_meta( $attachment_id, '_wp_attached_file', true ) === $new_rel ) {
				return self::move_failed_error( false );
			}
			// Nothing was mutated — the pre-move state trivially holds.
			return self::move_failed_error( true );
		}

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
				$new_rel,
				$old_rel
			)
		);
		if ( false === $updated || (int) $updated < 1 ) {
			// A 0-row UPDATE mutated nothing — the pre-move state holds.
			return self::move_failed_error( true );
		}

		// ------------------------------------------------------------------
		// Steps 9-10 — metadata rewrite. Snapshots for ALL affected ids are
		// taken BEFORE the first rewrite so compensation always holds the
		// complete restore set. Sizes carry no directory; only the `file`
		// key needs the new path (`original_image` stays basename-only).
		// ------------------------------------------------------------------
		$snapshots = [];
		foreach ( $affected_ids as $id ) {
			$meta              = wp_get_attachment_metadata( $id );
			$snapshots[ $id ] = is_array( $meta ) ? $meta : false;
		}

		foreach ( $affected_ids as $id ) {
			$meta = $snapshots[ $id ];
			if ( ! is_array( $meta ) || ( $meta['file'] ?? null ) === $new_rel ) {
				continue; // No metadata blob to rewrite, or already current.
			}
			$meta['file'] = $new_rel;
			if ( false === wp_update_attachment_metadata( $id, $meta ) ) {
				return self::move_failed_error(
					$this->compensate( $attachment_id, $affected_ids, $old_rel, $new_rel, $snapshots, [] )
				);
			}
		}

		// Items reindex: every affected id now lives in the new path's folder.
		$new_folder_id = $this->resolver->folder_id_for_attached_file( $new_rel );
		foreach ( $affected_ids as $id ) {
			$this->items->set( $id, $new_folder_id );
		}

		// url_map: one row per NON-missing manifest entry (original + every
		// size + twins). Missing-flagged entries were never copied — they
		// get NO url_map rows. record() must never see identical old/new
		// (its 0 return is the house failure sentinel). The (old, new)
		// PAIRS are kept — compensation needs both sides to invert
		// record()'s chain collapse, not just the own-row origin paths.
		$url_map_pairs = [];
		foreach ( $manifest as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['missing'] ) ) {
				continue;
			}
			$entry_old = isset( $entry['rel'] ) && is_string( $entry['rel'] ) ? $entry['rel'] : '';
			$entry_new = isset( $entry['dest_rel'] ) && is_string( $entry['dest_rel'] ) ? $entry['dest_rel'] : '';
			if ( '' === $entry_old || '' === $entry_new || $entry_old === $entry_new ) {
				continue;
			}
			if ( $this->url_map->record( $attachment_id, $entry_old, $entry_new ) <= 0 ) {
				return self::move_failed_error(
					$this->compensate( $attachment_id, $affected_ids, $old_rel, $new_rel, $snapshots, $url_map_pairs )
				);
			}
			$url_map_pairs[] = [
				'old' => $entry_old,
				'new' => $entry_new,
			];
		}

		// Step 11 — invalidate every affected attachment's caches (the raw
		// fanout UPDATE bypassed the meta cache on purpose), then ONE tree
		// invalidation for the whole row.
		foreach ( $affected_ids as $id ) {
			clean_attachment_cache( $id );
		}
		do_action( 'smc__media_manager_tree_changed' );

		// ------------------------------------------------------------------
		// Step 12 — the generated URL must resolve under the new path before
		// any source file may be deleted. Failure compensates: the sources
		// still exist, so restoring the old records loses nothing.
		// ------------------------------------------------------------------
		$url = wp_get_attachment_url( $attachment_id );
		if ( ! is_string( $url ) || ! str_ends_with( $url, '/' . ltrim( $new_rel, '/' ) ) ) {
			return self::move_failed_error(
				$this->compensate( $attachment_id, $affected_ids, $old_rel, $new_rel, $snapshots, $url_map_pairs )
			);
		}

		return [
			'affected_ids'      => $affected_ids,
			'old_attached_file' => $old_rel,
			'new_attached_file' => $new_rel,
			'old_metadata'      => $snapshots[ $attachment_id ] ?? false,
			'url_map_paths'     => array_column( $url_map_pairs, 'old' ),
		];
	}

	/**
	 * Application-level compensation (see the class docblock for why a SQL
	 * transaction is forbidden): path-keyed fanout reversed new→old, ALL
	 * metadata snapshots restored, items re-pointed at the old path's
	 * folder, record()'s chain collapse inverted per recorded pair, own
	 * url_map rows removed, caches cleaned so the restored state is what
	 * every observer reads.
	 *
	 * Returns whether the reversal is VERIFIED: the reverse fanout UPDATE
	 * landed (>= 1 row) AND a fresh post-cache-clean read of the moved
	 * attachment's `_wp_attached_file` equals $old_rel. On failure the
	 * `smc__media_manager_compensation_failed` action fires — the
	 * operator's audit seam — and the caller's WP_Error carries
	 * `compensated => false`: THE ENGINE MUST NOT DELETE THE DESTINATION
	 * COPIES IN THAT CASE (`_wp_attached_file` may still point into the
	 * destination; deleting the copies would strand the attachments on
	 * files that no longer exist).
	 *
	 * @param int                     $attachment_id The moved attachment (verification target).
	 * @param int[]                   $affected_ids  Ids the fanout touched.
	 * @param string                  $old_rel       Path to restore.
	 * @param string                  $new_rel       Path being backed out.
	 * @param array<int, array|false> $snapshots     Pre-rewrite metadata per id.
	 * @param array<int, array{old: string, new: string}> $url_map_pairs Mappings this call recorded.
	 * @return bool Whether the pre-move state is verifiably restored.
	 */
	private function compensate( int $attachment_id, array $affected_ids, string $old_rel, string $new_rel, array $snapshots, array $url_map_pairs ): bool {
		global $wpdb;

		$reversed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
				$old_rel,
				$new_rel
			)
		);

		foreach ( $affected_ids as $id ) {
			if ( is_array( $snapshots[ $id ] ?? null ) ) {
				wp_update_attachment_metadata( $id, $snapshots[ $id ] );
			}
		}

		$old_folder_id = $this->resolver->folder_id_for_attached_file( $old_rel );
		foreach ( $affected_ids as $id ) {
			$this->items->set( $id, $old_folder_id );
		}

		// Invert record()'s chain collapse BEFORE dropping own rows: every
		// pre-existing A→old row it re-pointed at the (dying) destination
		// aims back at the again-live old path. Unwound in reverse order;
		// own rows turn self-referential and are then swept by hash.
		foreach ( array_reverse( $url_map_pairs ) as $pair ) {
			$this->url_map->repoint( $pair['new'], $pair['old'] );
		}
		$this->url_map->delete_for_paths( array_column( $url_map_pairs, 'old' ) );

		foreach ( $affected_ids as $id ) {
			clean_attachment_cache( $id );
		}
		do_action( 'smc__media_manager_tree_changed' );

		$verified = false !== $reversed && (int) $reversed >= 1
			&& $old_rel === get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( ! $verified ) {
			/**
			 * Fires when move compensation could not verifiably restore the
			 * pre-move state — the audit seam for operator repair. The
			 * engine must NOT delete destination copies for this row.
			 *
			 * @param int    $attachment_id The moved attachment.
			 * @param string $old_rel       The path apply() tried to restore.
			 * @param string $new_rel       The path being backed out.
			 */
			do_action( 'smc__media_manager_compensation_failed', $attachment_id, $old_rel, $new_rel );
		}
		return $verified;
	}

	/**
	 * @param bool $compensated Whether the pre-move state is verifiably
	 *                          restored — attached as error data; the engine
	 *                          MUST NOT delete destination copies when false.
	 */
	private static function move_failed_error( bool $compensated ): WP_Error {
		return new WP_Error(
			'smc__attachment_move_failed',
			__( 'The attachment records could not be updated and the move was aborted.', 'smcstylus-media-manager' ),
			[ 'compensated' => $compensated ]
		);
	}
}
