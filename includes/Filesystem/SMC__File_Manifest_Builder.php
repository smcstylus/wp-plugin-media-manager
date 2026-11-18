<?php
/**
 * SMCStylus Media Manager – Enumerates EVERY file belonging to an attachment so the move engine never leaves a file behind and never sweeps a stranger's file.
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

use SMC__Media_Manager\Media\SMC__Image_Processor;
use SMC__Media_Manager\Security\SMC__Path_Validator;
use WP_Error;

/**
 * Enumerates EVERY file belonging to an attachment so the move engine
 * never leaves a file behind and never sweeps a stranger's file.
 *
 * Coverage sources (spec 12.8 step 4, spec 12.25):
 *   1. the original file (`_wp_attached_file`),
 *   2. `metadata['original_image']` when present (same dir as the scaled file),
 *   3. every `metadata['sizes'][*]['file']` (same dir as the original),
 *   4. same-basename twins on disk: `{stem}.{twin-ext}` and
 *      `{stem}-{scaled|WxH}.{ext}` files not already covered by metadata,
 *      with twin extensions restricted by the
 *      `smc__media_manager_manifest_variants` filter (default webp/avif).
 *      Stems come from the attached file AND, when present, from
 *      `original_image` — so `-scaled` attachments keep the optimizer
 *      twins of their true original and sizes (stone.webp,
 *      stone-300x200.webp).
 *
 * CRITICAL boundary: the twin regex is anchored on the FULL basename, so
 * `stone.jpg` never matches `stone2.jpg` or `stonewall.jpg` — only the
 * exact stem, optionally followed by `-scaled` or a `-WxH` suffix. A file
 * that is the attached file, a registered size or the original image of
 * ANOTHER attachment is never a twin (`stone-300x200.jpg` uploaded as its
 * own attachment is not swept along with `stone.jpg`).
 *
 * Missing-file semantics: a missing SIZE (or original_image) file yields a
 * `[ 'rel' => …, 'size' => null, 'missing' => true ]` entry — the engine
 * skips copying those but records them. A missing ORIGINAL is fatal
 * (`smc__file_missing`).
 */
final class SMC__File_Manifest_Builder {

	/**
	 * Default twin extensions (next-gen copies produced by optimizers).
	 *
	 * @var string[]
	 */
	private const DEFAULT_TWIN_EXTENSIONS = [ 'webp', 'avif' ];

	/**
	 * Build the file manifest for one attachment.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array<int, array{rel: string, size: int|null, missing?: bool}>|WP_Error
	 *         Entries with paths relative to the uploads basedir, or a
	 *         WP_Error (`smc__attachment_invalid`, `smc__file_missing`).
	 */
	public function build( int $attachment_id ): array|WP_Error {
		$attached = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( ! is_string( $attached ) || '' === $attached ) {
			return new WP_Error(
				'smc__attachment_invalid',
				__( 'This attachment has no attached file.', 'smcstylus-media-manager' )
			);
		}

		$rel = SMC__Path_Validator::normalize( $attached );
		if ( is_wp_error( $rel ) || '' === $rel ) {
			return new WP_Error(
				'smc__attachment_invalid',
				__( 'The attached file path recorded for this attachment is not valid.', 'smcstylus-media-manager' )
			);
		}

		$basedir      = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		$original_abs = $basedir . '/' . $rel;
		if ( ! is_file( $original_abs ) ) {
			return new WP_Error(
				'smc__file_missing',
				sprintf(
					/* translators: %s: file name. */
					__( 'The original file "%s" for this attachment is missing from disk.', 'smcstylus-media-manager' ),
					wp_basename( $rel )
				)
			);
		}

		$dir_rel    = str_contains( $rel, '/' ) ? dirname( $rel ) : '';
		$rel_prefix = '' === $dir_rel ? '' : $dir_rel . '/';
		$dir_abs    = '' === $dir_rel ? $basedir : $basedir . '/' . $dir_rel;

		// Keyed by rel path for O(1) dedupe; flattened on return.
		$entries         = [];
		$entries[ $rel ] = [
			'rel'  => $rel,
			'size' => (int) filesize( $original_abs ),
		];

		$meta = wp_get_attachment_metadata( $attachment_id );
		$meta = is_array( $meta ) ? $meta : [];

		// 2. Pre-scaled original (big images): lives beside the scaled file.
		$original_image = null;
		if ( isset( $meta['original_image'] ) && is_string( $meta['original_image'] ) && '' !== $meta['original_image'] ) {
			$basename       = wp_basename( $meta['original_image'] );
			$original_image = '' === $basename ? null : $basename;
		}
		if ( null !== $original_image ) {
			$this->add_sibling( $entries, $rel_prefix, $dir_abs, $original_image );
		}
		// Pre-conversion source copy kept beside a -scaled image.
		if ( is_string( $meta[ SMC__Image_Processor::SOURCE_COPY_KEY ] ?? null ) && '' !== wp_basename( $meta[ SMC__Image_Processor::SOURCE_COPY_KEY ] ) ) {
			$this->add_sibling( $entries, $rel_prefix, $dir_abs, wp_basename( $meta[ SMC__Image_Processor::SOURCE_COPY_KEY ] ) );
		}

		// 3. Every registered size (same dir as the original; sizes carry no dir).
		if ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( is_array( $size ) && isset( $size['file'] ) && is_string( $size['file'] ) && '' !== $size['file'] ) {
					$this->add_sibling( $entries, $rel_prefix, $dir_abs, wp_basename( $size['file'] ) );
				}
			}
		}

		// 4. Same-basename twins on disk not covered by metadata. For a
		// `-scaled` attachment the TRUE stem comes from original_image
		// (stone.jpg vs stone-scaled.jpg) — its replace-extension twins
		// (stone.webp, stone-300x200.webp) would slip past the attached
		// file's stem alone. ONLY the explicit original_image value may
		// supply the second stem: stripping `-WxH` from stems blindly
		// would let a user-uploaded photo-300x200.jpg sweep a stranger
		// photo.jpg.
		$twin_basenames = [ wp_basename( $rel ) ];
		if ( null !== $original_image ) {
			$twin_basenames[] = $original_image;
		}
		$this->scan_twins( $entries, $rel_prefix, $dir_abs, $twin_basenames, $attachment_id );

		return array_values( $entries );
	}

	/**
	 * Add a metadata-declared sibling file (size or original_image).
	 *
	 * Present on disk → entry with its byte size; absent → entry flagged
	 * `missing` (skipped by the copier, recorded per spec 12.25).
	 *
	 * @param array<string, array{rel: string, size: int|null, missing?: bool}> $entries Manifest keyed by rel.
	 * @param string                                                            $rel_prefix Dir prefix ('' or 'dir/').
	 * @param string                                                            $dir_abs Absolute dir of the original.
	 * @param string                                                            $filename Basename of the sibling.
	 */
	private function add_sibling( array &$entries, string $rel_prefix, string $dir_abs, string $filename ): void {
		$entry_rel = $rel_prefix . $filename;
		if ( isset( $entries[ $entry_rel ] ) ) {
			return;
		}
		$abs                   = $dir_abs . '/' . $filename;
		$entries[ $entry_rel ] = is_file( $abs )
			? [
				'rel'  => $entry_rel,
				'size' => (int) filesize( $abs ),
			]
			: [
				'rel'     => $entry_rel,
				'size'    => null,
				'missing' => true,
			];
	}

	/**
	 * Scan the original's dir ONCE for same-basename twins.
	 *
	 * One anchored pattern per supplied basename:
	 * `^{stem}(-(scaled|WxH))?\.{ext-alternation}$` where the alternation is
	 * that basename's own extension plus the filtered twin extensions. A
	 * candidate is accepted iff ANY pattern matches. Everything else in the
	 * directory is a stranger and is never swept.
	 *
	 * Basenames are the attached file's, plus — for `-scaled` attachments —
	 * the metadata's explicit `original_image`, whose stem covers the
	 * replace-extension twins of the true original and of every size.
	 *
	 * @param array<string, array{rel: string, size: int|null, missing?: bool}> $entries Manifest keyed by rel.
	 * @param string                                                            $rel_prefix Dir prefix ('' or 'dir/').
	 * @param string                                                            $dir_abs Absolute dir of the original.
	 * @param string[]                                                          $original_basenames Basenames supplying twin stems.
	 * @param int                                                               $attachment_id The attachment the manifest is built for.
	 */
	private function scan_twins( array &$entries, string $rel_prefix, string $dir_abs, array $original_basenames, int $attachment_id ): void {
		/**
		 * Filters the twin extensions the manifest may sweep alongside the
		 * original's own extension (default next-gen copies: webp/avif).
		 *
		 * @param string[] $extensions Twin extensions without the leading dot.
		 */
		$twin_exts = apply_filters( 'smc__media_manager_manifest_variants', self::DEFAULT_TWIN_EXTENSIONS );
		$twin_exts = is_array( $twin_exts ) ? $twin_exts : self::DEFAULT_TWIN_EXTENSIONS;

		$patterns = [];
		foreach ( array_unique( $original_basenames ) as $basename ) {
			$dot  = strrpos( $basename, '.' );
			$stem = false === $dot ? $basename : substr( $basename, 0, $dot );
			$ext  = false === $dot ? '' : substr( $basename, $dot + 1 );

			$exts = [];
			foreach ( array_merge( [ $ext ], $twin_exts ) as $candidate_ext ) {
				if ( is_string( $candidate_ext ) && '' !== $candidate_ext ) {
					$exts[ strtolower( $candidate_ext ) ] = preg_quote( strtolower( $candidate_ext ), '/' );
				}
			}
			// An empty stem (dotfile original) would turn the anchored
			// pattern into a bare-extension match and sweep strangers —
			// never build a pattern from one.
			if ( '' === $stem || [] === $exts ) {
				continue;
			}

			$pattern              = '/^' . preg_quote( $stem, '/' ) . '(-(scaled|\d+x\d+))?\.(' . implode( '|', $exts ) . ')$/i';
			$patterns[ $pattern ] = $pattern;
		}
		if ( [] === $patterns ) {
			return;
		}

		$candidates = is_dir( $dir_abs ) ? scandir( $dir_abs ) : false;
		if ( ! is_array( $candidates ) ) {
			return;
		}

		foreach ( $candidates as $candidate ) {
			if ( '.' === $candidate || '..' === $candidate ) {
				continue;
			}
			$matched = false;
			foreach ( $patterns as $pattern ) {
				if ( 1 === preg_match( $pattern, $candidate ) ) {
					$matched = true;
					break;
				}
			}
			if ( ! $matched ) {
				continue;
			}
			$entry_rel = $rel_prefix . $candidate;
			$abs       = $dir_abs . '/' . $candidate;
			if ( isset( $entries[ $entry_rel ] ) || ! is_file( $abs ) || $this->belongs_to_other_attachment( $attachment_id, $entry_rel ) ) {
				continue;
			}
			$entries[ $entry_rel ] = [
				'rel'  => $entry_rel,
				'size' => (int) filesize( $abs ),
			];
		}
	}

	/**
	 * Whether a file on disk is registered by an attachment other than
	 * $attachment_id: as its attached file, as one of its sizes or as its
	 * `original_image`.
	 */
	private function belongs_to_other_attachment( int $attachment_id, string $entry_rel ): bool {
		global $wpdb;

		$owner = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d LIMIT 1",
				$entry_rel,
				$attachment_id
			)
		);
		if ( $owner > 0 ) {
			return true;
		}

		// Sizes and original_image are stored in the serialized metadata
		// without a directory; the LIKE only finds candidates, the PHP check
		// below decides.
		$basename = wp_basename( $entry_rel );
		$dir      = str_contains( $entry_rel, '/' ) ? dirname( $entry_rel ) : '';
		$rows     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND post_id <> %d AND meta_value LIKE %s LIMIT 50",
				$attachment_id,
				'%' . $wpdb->esc_like( '"' . $basename . '"' ) . '%'
			)
		);
		foreach ( $rows as $raw ) {
			$meta = maybe_unserialize( $raw );
			if ( ! is_array( $meta ) || ! is_string( $meta['file'] ?? null ) ) {
				continue;
			}
			$other_dir = str_contains( $meta['file'], '/' ) ? dirname( $meta['file'] ) : '';
			if ( $other_dir !== $dir ) {
				continue;
			}
			if ( ( $meta['original_image'] ?? null ) === $basename ) {
				return true;
			}
			foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
				if ( is_array( $size ) && ( $size['file'] ?? null ) === $basename ) {
					return true;
				}
			}
		}
		return false;
	}
}
