<?php
/**
 * SMCStylus Media Manager – Immutable value object representing one folder index row.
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
 * Immutable value object representing one folder index row.
 *
 * The synthetic Root folder is represented as id 0 / parent_id -1 /
 * relative_path '' and never exists as a database row.
 */
final class SMC__Folder {

	public function __construct(
		public readonly int $id,
		public readonly int $parent_id,
		public readonly string $name,
		public readonly string $relative_path,
		public readonly string $status,
		public readonly int $child_count
	) {
	}

	public static function from_row( object $row ): self {
		return new self(
			(int) $row->id,
			(int) $row->parent_id,
			(string) $row->name,
			(string) $row->relative_path,
			(string) $row->status,
			(int) $row->child_count
		);
	}
}
