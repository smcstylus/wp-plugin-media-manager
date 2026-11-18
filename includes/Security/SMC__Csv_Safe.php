<?php
/**
 * SMCStylus Media Manager – Spreadsheet-safe CSV values.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Neutralises CSV formula injection: file names come from uploads, so a value
 * such as "=HYPERLINK(...)" must not run when a report is opened in a
 * spreadsheet.
 */
final class SMC__Csv_Safe {

	/** Prefix a leading `= + - @ TAB CR` with a single quote. */
	public static function value( mixed $value ): mixed {
		return is_string( $value ) && 1 === preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * @param array<int|string,mixed> $values
	 * @return array<int|string,mixed>
	 */
	public static function row( array $values ): array {
		return array_map( [ self::class, 'value' ], $values );
	}
}
