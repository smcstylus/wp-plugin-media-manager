<?php
/**
 * SMCStylus Media Manager – Builds the nested folder tree (with per-folder attachment counts) and caches it in a version-keyed transient.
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
use SMC__Media_Manager\Media\SMC__Wpml_Bridge_Interface;

/**
 * Builds the nested folder tree (with per-folder attachment counts) and
 * caches it in a version-keyed transient. Invalidation only bumps the
 * version option — old transients expire naturally (TTL), so there is no
 * delete stampede and concurrent readers never see a half-built cache.
 */
final class SMC__Folder_Tree_Service {

	private const VERSION_OPTION   = 'smc__media_manager_tree_version';
	private const TRANSIENT_PREFIX = 'smc__media_manager_folder_tree_';

	public function __construct(
		private SMC__Folders_Table $folders,
		private SMC__Items_Table $items,
		private SMC__Wpml_Bridge_Interface $wpml
	) {
	}

	public function register(): void {
		add_action( 'smc__media_manager_tree_changed', [ $this, 'invalidate' ] );
	}

	/**
	 * Full nested tree, Root (id 0) at the top:
	 * `[ 'id', 'name', 'relative_path', 'count', 'total_count', 'children' ]`
	 * where `count` = direct attachments and `total_count` includes all
	 * descendants. Children sorted natural-case-insensitively by name.
	 */
	public function get_tree(): array {
		$version = (int) get_option( self::VERSION_OPTION );
		$key     = self::TRANSIENT_PREFIX . $version . $this->wpml->cache_suffix();

		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$tree = $this->build();
		set_transient( $key, $tree, HOUR_IN_SECONDS );

		return $tree;
	}

	/**
	 * Version bump ONLY — never deletes transients. WPML-suffixed variants
	 * of the old version all die together because the version is part of
	 * every cache key.
	 */
	public function invalidate(): void {
		update_option( self::VERSION_OPTION, (int) get_option( self::VERSION_OPTION ) + 1, false );
	}

	private function build(): array {
		$by_parent = [];
		foreach ( $this->folders->all() as $row ) {
			$by_parent[ (int) $row->parent_id ][] = $row;
		}

		$counts = $this->wpml->is_active()
			? $this->wpml->filter_counts( $this->items->counts() )
			: $this->items->counts();

		return $this->assemble( 0, 'Root', '', $by_parent, $counts );
	}

	/**
	 * Recursive assembler: computes total_count bottom-up. Every row has
	 * exactly one parent_id, so each node reachable from Root is visited
	 * exactly once — corrupted cycles are unreachable from Root and are
	 * simply omitted, never looped over.
	 *
	 * @param array<int, object[]>  $by_parent Adjacency map keyed by parent_id.
	 * @param array<int, int>       $counts    Direct attachment count per folder id.
	 */
	private function assemble( int $id, string $name, string $relative_path, array $by_parent, array $counts ): array {
		$count    = $counts[ $id ] ?? 0;
		$total    = $count;
		$children = [];

		foreach ( $by_parent[ $id ] ?? [] as $row ) {
			$child      = $this->assemble( (int) $row->id, (string) $row->name, (string) $row->relative_path, $by_parent, $counts );
			$total     += $child['total_count'];
			$children[] = $child;
		}

		usort( $children, static fn ( array $a, array $b ): int => strnatcasecmp( $a['name'], $b['name'] ) );

		return [
			'id'            => $id,
			'name'          => $name,
			'relative_path' => $relative_path,
			'count'         => $count,
			'total_count'   => $total,
			'children'      => $children,
		];
	}
}
