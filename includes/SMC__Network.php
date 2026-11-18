<?php
/**
 * SMCStylus Media Manager – Runs a callback on every site of a network.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager;

defined( 'ABSPATH' ) || exit;

/** Activation, deactivation and uninstall must reach every site, not just the first page of get_sites(). */
final class SMC__Network {

	private const PAGE = 100;

	/** Run $callback once on the current site, or on every site of a network (paged). */
	public static function for_each_site( callable $callback ): void {
		if ( ! is_multisite() ) {
			$callback();
			return;
		}
		$offset = 0;
		do {
			$site_ids = get_sites( [ 'fields' => 'ids', 'number' => self::PAGE, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC' ] );
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					$callback();
				} finally {
					restore_current_blog();
				}
			}
			$offset += self::PAGE;
		} while ( count( $site_ids ) === self::PAGE );
	}
}
