<?php
/**
 * SMCStylus Media Manager – The hands that touch bytes: copy, tiered verify, delete-last.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Filesystem;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use SMC__Media_Manager\Security\SMC__Path_Validator;
use SMC__Media_Manager\Settings\SMC__Settings;

/**
 * The hands that touch bytes: copy, tiered verify, delete-last.
 *
 * The sacred ordering (spec 12.8: copy → verify → DB update → url_map →
 * delete source LAST) is the ENGINE's contract — this class only makes it
 * possible by keeping each primitive honest:
 *
 *   - {@see copy_manifest()} NEVER overwrites (spec 12.25 name collisions)
 *     and NEVER touches sources; both of its error paths (collision at any
 *     entry, copy failure mid-manifest) clean up the partial copies already
 *     made — destination only — before returning.
 *   - {@see verify_manifest()} is tiered (spec decision #6): existence +
 *     exact filesize ALWAYS; md5 additionally when hashing everything is
 *     requested or the file is below `smc__media_manager_hash_threshold`.
 *   - {@see delete_sources()} must only ever run AFTER `verified` +
 *     `db_updated` exist in the journal. Ordering is enforced by the
 *     engine, not here — a crash at any point leaves duplicates, never
 *     missing files.
 *
 * NOT implemented in v0.7: `rename_manifest()` — the same-filesystem
 * `rename()` fast path behind the `smc__media_manager_use_rename` flag is
 * v0.9 scope (the flag defaults OFF and nothing reads it in v0.7).
 *
 * All paths are built as `basedir . '/' . $rel` from ALREADY-validated
 * relative paths (callers validate); the mover still refuses any rel
 * containing `..` defensively.
 */
final class SMC__File_Mover {

	/**
	 * The error copy_manifest() would return for a name collision, found WITHOUT copying anything: asked before a row
	 * is marked as "copy started", so a file that was already there is never mistaken for the row's own partial copy.
	 *
	 * @param array<int, array{rel: string, size: int|null, missing?: bool}> $manifest     Manifest entries.
	 * @param string                                                         $dest_dir_rel Destination folder.
	 * @return WP_Error|null
	 */
	public function find_collision( array $manifest, string $dest_dir_rel ): ?WP_Error {
		$basedir     = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$dest_prefix = '' === trim( $dest_dir_rel, '/' ) ? '' : trim( $dest_dir_rel, '/' ) . '/';
		foreach ( $manifest as $entry ) {
			if ( ! empty( $entry['missing'] ) ) {
				continue;
			}
			$basename = wp_basename( (string) $entry['rel'] );
			if ( file_exists( $basedir . '/' . $dest_prefix . $basename ) ) {
				return new WP_Error(
					'smc__name_collision',
					sprintf(
						/* translators: %s: file name. */
						__( 'A file named "%s" already exists in the destination folder.', 'smcstylus-media-manager' ),
						$basename
					)
				);
			}
		}
		return null;
	}

	/**
	 * Copy every non-missing manifest entry into a destination folder.
	 *
	 * Sources are NEVER modified or removed by this method. Entries flagged
	 * `missing` are skipped (recorded by the engine, nothing to copy) and
	 * returned unchanged, without a `dest_rel`.
	 *
	 * @param array<int, array{rel: string, size: int|null, missing?: bool}> $manifest Manifest entries (Task 3 shape).
	 * @param string                                                         $dest_dir_rel Destination dir relative to uploads basedir.
	 * @return array<int, array{rel: string, size: int|null, missing?: bool, dest_rel?: string}>|WP_Error
	 *         The manifest augmented with `dest_rel` per copied entry, or a
	 *         WP_Error (`smc__invalid_path`, `smc__name_collision`,
	 *         `smc__copy_failed`). On EVERY error path the partial copies
	 *         already made are removed from the destination first — a
	 *         collision at entry N leaves no entries 0..N-1 orphaned.
	 */
	public function copy_manifest( array $manifest, string $dest_dir_rel, bool $resume = false ): array|WP_Error {
		if ( SMC__Path_Validator::has_parent_segment( $dest_dir_rel ) ) {
			return $this->invalid_path_error();
		}

		$basedir      = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$dest_dir_rel = trim( $dest_dir_rel, '/' );
		$dest_prefix  = '' === $dest_dir_rel ? '' : $dest_dir_rel . '/';

		if ( ! wp_mkdir_p( '' === $dest_dir_rel ? $basedir : $basedir . '/' . $dest_dir_rel ) ) {
			return new WP_Error(
				'smc__copy_failed',
				__( 'The destination folder could not be created.', 'smcstylus-media-manager' )
			);
		}

		/** @var string[] $copied_abs Destination files created by THIS call, for cleanup on error. */
		$copied_abs = [];

		foreach ( $manifest as $index => $entry ) {
			if ( ! empty( $entry['missing'] ) ) {
				continue;
			}

			$rel = (string) $entry['rel'];
			if ( SMC__Path_Validator::has_parent_segment( $rel ) ) {
				$this->cleanup_partials( $copied_abs );
				return $this->invalid_path_error();
			}

			$basename = wp_basename( $rel );
			$dest_rel = $dest_prefix . $basename;
			$dest_abs = $basedir . '/' . $dest_rel;
			$src_abs  = $basedir . '/' . $rel;

			// Resuming a copy that an earlier worker of THIS row started (the journal says so, and the destination had
			// no such file when it began): a file left here is that worker's, either complete (same size and md5 as
			// the source: adopt it) or cut short (remove it and copy again). Never a link, never anything else.
			if ( $resume && file_exists( $dest_abs ) ) {
				$complete = is_file( $dest_abs ) && ! is_link( $dest_abs ) && is_file( $src_abs )
					&& filesize( $dest_abs ) === filesize( $src_abs ) && md5_file( $dest_abs ) === md5_file( $src_abs );
				if ( $complete ) {
					$copied_abs[]                   = $dest_abs;
					$manifest[ $index ]['dest_rel'] = $dest_rel;
					continue;
				}
				if ( ! is_file( $dest_abs ) || is_link( $dest_abs ) || ! unlink( $dest_abs ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The worker's own partial file.
					$this->cleanup_partials( $copied_abs );
					return $this->invalid_path_error();
				}
			}

			// Spec 12.25: a pre-existing destination file with the same name
			// is a refusal, never an overwrite.
			if ( file_exists( $dest_abs ) ) {
				$this->cleanup_partials( $copied_abs );
				return new WP_Error(
					'smc__name_collision',
					sprintf(
						/* translators: %s: file name. */
						__( 'A file named "%s" already exists in the destination folder.', 'smcstylus-media-manager' ),
						$basename
					)
				);
			}

			if ( ! is_file( $src_abs ) || ! copy( $src_abs, $dest_abs ) ) {
				// The destination did not exist a moment ago (checked above), so anything there now is this call's
				// truncated copy: left behind it would collide with every retry.
				if ( file_exists( $dest_abs ) ) {
					@unlink( $dest_abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort removal of this call's own partial file.
				}
				$this->cleanup_partials( $copied_abs );
				return new WP_Error(
					'smc__copy_failed',
					sprintf(
						/* translators: %s: file name. */
						__( 'The file "%s" could not be copied to the destination folder.', 'smcstylus-media-manager' ),
						$basename
					)
				);
			}

			$copied_abs[]                   = $dest_abs;
			$manifest[ $index ]['dest_rel'] = $dest_rel;
		}

		return $manifest;
	}

	/**
	 * Tiered integrity verification of copied files (spec decision #6).
	 *
	 * Per non-missing entry: destination existence + exact filesize match
	 * against the manifest's recorded source size ALWAYS; additionally an
	 * md5 comparison between source and destination when `$hash_all` is
	 * requested (single-item moves) OR the entry is smaller than the
	 * `smc__media_manager_hash_threshold` filter (default 10 MB).
	 *
	 * @param array<int, array{rel: string, size: int|null, missing?: bool, dest_rel?: string}> $manifest_with_dest Manifest as returned by copy_manifest().
	 * @param bool                                                                              $hash_all Hash every entry regardless of size.
	 * @return bool|WP_Error True when every entry verifies; WP_Error
	 *         (`smc__invalid_path`, `smc__verify_failed` naming the failing
	 *         basename only) otherwise.
	 */
	public function verify_manifest( array $manifest_with_dest, bool $hash_all ): bool|WP_Error {
		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$level   = (string) SMC__Settings::get( 'verification_level', 'balanced' );
		$hash_all = 'full' === $level || ( 'size' !== $level && $hash_all );

		/**
		 * Filters the size (in bytes) below which copied files are md5-hashed
		 * even when a full-hash verification was not requested.
		 *
		 * @param int $threshold Hash threshold in bytes. Default 10 MB.
		 */
		$threshold = (int) apply_filters( 'smc__media_manager_hash_threshold', 10 * MB_IN_BYTES );

		foreach ( $manifest_with_dest as $entry ) {
			if ( ! empty( $entry['missing'] ) ) {
				continue;
			}

			$rel      = (string) $entry['rel'];
			$dest_rel = isset( $entry['dest_rel'] ) ? (string) $entry['dest_rel'] : '';
			if ( SMC__Path_Validator::has_parent_segment( $rel ) || SMC__Path_Validator::has_parent_segment( $dest_rel ) ) {
				return $this->invalid_path_error();
			}

			$basename = wp_basename( $rel );

			// A non-missing entry without a destination was never copied —
			// an honest verify refuses it rather than vacuously passing.
			if ( '' === $dest_rel ) {
				return $this->verify_error( $basename );
			}

			$size     = (int) $entry['size'];
			$dest_abs = $basedir . '/' . $dest_rel;

			// Tier 1 (ALWAYS): existence + exact filesize.
			if ( ! is_file( $dest_abs ) || filesize( $dest_abs ) !== $size ) {
				return $this->verify_error( $basename );
			}

			// Tier 2: md5, when hashing all or below the size threshold.
			// The source must still exist here — delete-last (spec 12.8
			// step 13) has not run yet; a vanished source is a failure.
			if ( 'size' !== $level && ( $hash_all || $size < $threshold ) ) {
				$src_abs = $basedir . '/' . $rel;
				if ( ! is_file( $src_abs ) ) {
					return $this->verify_error( $basename );
				}
				$src_hash  = md5_file( $src_abs );
				$dest_hash = md5_file( $dest_abs );
				if ( false === $src_hash || false === $dest_hash || $src_hash !== $dest_hash ) {
					return $this->verify_error( $basename );
				}
			}
		}

		return true;
	}

	/**
	 * Delete the SOURCE file of every non-missing manifest entry.
	 *
	 * ORDERING CONTRACT (engine's job, spec 12.8 step 13): this must only
	 * ever be called after the journal row carries `verified` AND
	 * `db_updated` — never earlier. The mover does not re-check that here;
	 * the engine's sacred ordering is the guarantee that a crash leaves
	 * duplicates, never missing files.
	 *
	 * Entries whose rel contains `..` are refused (skipped), matching the
	 * defensive path rule of the other primitives.
	 *
	 * @param array<int, array{rel: string, size: int|null, missing?: bool, dest_rel?: string}> $manifest Manifest entries.
	 * @return string[] Rel paths actually deleted (unlink succeeded).
	 */
	public function delete_sources( array $manifest ): array {
		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$deleted = [];

		foreach ( $manifest as $entry ) {
			if ( ! empty( $entry['missing'] ) ) {
				continue;
			}
			$rel = (string) $entry['rel'];
			if ( SMC__Path_Validator::has_parent_segment( $rel ) ) {
				continue;
			}
			$abs = $basedir . '/' . $rel;
			if ( is_file( $abs ) && unlink( $abs ) ) {
				$deleted[] = $rel;
			}
		}

		return $deleted;
	}

	/**
	 * Remove destination files created by a partially completed copy pass.
	 *
	 * Destination only — sources are never touched by the copy path.
	 *
	 * @param string[] $copied_abs Absolute destination paths created so far.
	 */
	private function cleanup_partials( array $copied_abs ): void {
		foreach ( $copied_abs as $abs ) {
			if ( is_file( $abs ) ) {
				unlink( $abs );
			}
		}
	}

	/**
	 * Defensive refusal for rel paths containing `..` (callers validate;
	 * this is the mover's last line).
	 */
	private function invalid_path_error(): WP_Error {
		return new WP_Error(
			'smc__invalid_path',
			__( 'A file path in this operation is not valid.', 'smcstylus-media-manager' )
		);
	}

	/**
	 * Verification failure naming the failing basename ONLY (never paths).
	 *
	 * @param string $basename Failing file's basename.
	 */
	private function verify_error( string $basename ): WP_Error {
		return new WP_Error(
			'smc__verify_failed',
			sprintf(
				/* translators: %s: file name. */
				__( 'The copied file "%s" failed integrity verification.', 'smcstylus-media-manager' ),
				$basename
			)
		);
	}
}
