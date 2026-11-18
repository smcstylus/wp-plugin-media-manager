<?php
/**
 * SMCStylus Media Manager – Maps an attachment's `_wp_attached_file` meta value to a folder id, creating missing folder index rows for existing physical directories.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Media;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Folders\SMC__Folder_Repository;
use SMC__Media_Manager\Security\SMC__Path_Validator;

/**
 * Maps an attachment's `_wp_attached_file` meta value to a folder id,
 * creating missing folder index rows for existing physical directories.
 */
final class SMC__Folder_Resolver {

	public function __construct( private SMC__Folder_Repository $folders ) {
	}

	/**
	 * Resolve the folder id for an attached-file meta value.
	 *
	 * Root files, invalid paths and paths whose physical directory does not
	 * exist all resolve to 0 (Root) without creating any folder rows.
	 */
	public function folder_id_for_attached_file( string $attached_file ): int {
		$dir = dirname( $attached_file );
		if ( '.' === $dir ) {
			$dir = '';
		}

		$path = SMC__Path_Validator::normalize( $dir );
		if ( is_wp_error( $path ) || '' === $path ) {
			return 0;
		}

		// Only index directories that physically exist — the resolver never
		// creates folder rows for phantom paths.
		if ( ! is_dir( wp_upload_dir()['basedir'] . '/' . $path ) ) {
			return 0;
		}

		// ensure_path() returns 0 BOTH for Root ('') and as its hard-failure
		// sentinel (row insert failed mid-walk). Acceptable here: an item
		// mis-indexed to Root on a rare DB outage is repaired by the next sync.
		return $this->folders->ensure_path( $path );
	}
}
