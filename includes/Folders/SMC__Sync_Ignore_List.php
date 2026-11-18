<?php
/**
 * SMCStylus Media Manager – The one list of directories and files that sync, reconciliation and folder renames leave alone.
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

/**
 * Top-level uploads directories that are not media (caches, generated assets,
 * import/export spools, other sites of a network) and housekeeping files that
 * are never media. Folder_Sync, Reconciliation and the rename safety check
 * read the same list, so they cannot drift apart.
 *
 * Only generic WordPress and well-known plugin directories are built in.
 * Site-specific ones are added with the `smc__media_manager_extra_ignored_dirs`
 * option (an array of names or glob patterns such as `theme_cache_*`, matched
 * against top-level directory names) or the `smc__media_manager_sync_denylist`
 * filter.
 */
final class SMC__Sync_Ignore_List {

	public const EXTRA_OPTION = 'smc__media_manager_extra_ignored_dirs';

	private const DIRECTORIES = [
		'cache',
		'js_composer',
		'redux',
		'wc-logs',
		'woocommerce_uploads',
		'wpallexport',
		'wpallimport',
		'wpcf7_uploads',
		'wpforms',
		'wpml',
	];

	private const FILES = [ '.DS_Store', '.htaccess', 'index.php', 'web.config' ];

	/**
	 * Top-level directory names or glob patterns to skip (filter:
	 * smc__media_manager_sync_denylist).
	 *
	 * @return string[]
	 */
	public static function directories(): array {
		return array_map(
			'strval',
			(array) apply_filters(
				'smc__media_manager_sync_denylist',
				array_merge( self::directories_for( is_multisite() && is_main_site() ), self::extra_directories() )
			)
		);
	}

	/**
	 * Default directory list. On the main site of a network the uploads root
	 * also holds `sites/<id>/` — the other sites' media, not ours.
	 *
	 * @return string[]
	 */
	public static function directories_for( bool $main_site_of_network ): array {
		return $main_site_of_network ? array_merge( self::DIRECTORIES, [ 'sites' ] ) : self::DIRECTORIES;
	}

	/**
	 * Site-specific names or patterns from the option; anything that is not a
	 * plain string without a slash is ignored.
	 *
	 * @return string[]
	 */
	public static function extra_directories(): array {
		$value = get_option( self::EXTRA_OPTION, [] );
		return is_array( $value )
			? array_values( array_filter( array_map( 'trim', array_filter( $value, 'is_string' ) ), static fn ( string $name ): bool => '' !== $name && ! str_contains( $name, '/' ) ) )
			: [];
	}

	/**
	 * Whether a top-level directory name is on the list (exact name or glob).
	 *
	 * @param string[] $patterns Result of directories().
	 */
	public static function matches( string $name, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			if ( $pattern === $name || fnmatch( $pattern, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * File names that are never media (filter: smc__media_manager_reconcile_ignored_files).
	 *
	 * @return string[]
	 */
	public static function files(): array {
		return array_map( 'strval', (array) apply_filters( 'smc__media_manager_reconcile_ignored_files', self::FILES ) );
	}
}
