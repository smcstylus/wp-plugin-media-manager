<?php
/**
 * SMCStylus Media Manager – Refuses a move before the first byte is copied when the disk cannot hold a full duplicate of the manifest (the sacred ordering keeps source AND copy on disk simultaneously until delete-last).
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

/**
 * Refuses a move before the first byte is copied when the disk cannot hold
 * a full duplicate of the manifest (the sacred ordering keeps source AND
 * copy on disk simultaneously until delete-last).
 */
final class SMC__Free_Space_Preflight {

	/**
	 * Headroom multiplier: the copy itself needs 1×; we demand 2× so the
	 * operation never lands the disk on exactly zero.
	 */
	private const HEADROOM = 2;

	/**
	 * Check that the uploads volume can absorb a full copy of the manifest.
	 *
	 * Sums the non-missing entry sizes and compares against
	 * `disk_free_space()` on the uploads basedir with 2× headroom.
	 *
	 * NOTE: some hosts disable `disk_free_space()` entirely (or it returns
	 * false). Missing information must not block moves — the check returns
	 * true in that case and the copy step's own failure handling remains
	 * the backstop.
	 *
	 * @param array<int, array{rel: string, size: int|null, missing?: bool}> $manifest Manifest entries (Task 3 shape).
	 * @return bool|WP_Error True when there is room (or free space cannot
	 *         be determined); WP_Error `smc__insufficient_space` (message
	 *         carries no server paths) otherwise.
	 */
	public static function check( array $manifest ): bool|WP_Error {
		$required = 0;
		foreach ( $manifest as $entry ) {
			if ( empty( $entry['missing'] ) && isset( $entry['size'] ) ) {
				$required += (int) $entry['size'];
			}
		}
		$required *= self::HEADROOM;

		if ( ! function_exists( 'disk_free_space' ) ) {
			return true;
		}

		$free = @disk_free_space( (string) wp_upload_dir()['basedir'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The failure is handled right after.
		if ( false === $free ) {
			return true;
		}

		if ( $free < $required ) {
			return new WP_Error(
				'smc__insufficient_space',
				sprintf(
					/* translators: %s: human-readable size, e.g. "24 MB". */
					__( 'There is not enough free disk space for this operation: it needs approximately %s free (the files are copied before the originals are removed).', 'smcstylus-media-manager' ),
					size_format( $required )
				)
			);
		}

		return true;
	}
}
