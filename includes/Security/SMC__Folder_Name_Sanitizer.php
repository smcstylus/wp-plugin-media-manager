<?php
/**
 * SMCStylus Media Manager – Folder name sanitizer.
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

use WP_Error;

final class SMC__Folder_Name_Sanitizer {

	private const RESERVED = [
		'con', 'prn', 'aux', 'nul',
		'com1', 'com2', 'com3', 'com4', 'com5', 'com6', 'com7', 'com8', 'com9',
		'lpt1', 'lpt2', 'lpt3', 'lpt4', 'lpt5', 'lpt6', 'lpt7', 'lpt8', 'lpt9',
	];

	/**
	 * Letters, numbers and combining marks of any script, plus space and
	 * `. _ - ( ) ,`. Everything else (quotes, `= # % & ; +`, backtick, angle
	 * brackets, backslash, control, zero-width and bidi characters) is refused:
	 * a folder name ends up in URLs, in post content and in attribute values.
	 * Names that already exist on disk are never sanitised, only new ones.
	 */
	private const ALLOWED = '/^[\p{L}\p{N}_()\-,][\p{L}\p{N}\p{M} ._()\-,]*$/u';

	public static function sanitize( string $name ): string|WP_Error {
		$clean = trim( preg_replace( '/\s+/u', ' ', $name ) ?? '' );
		if ( '' === $clean || strlen( $clean ) > 200 ) {
			return self::error();
		}
		// Not in the allowed set, a trailing dot or space (Windows), or a `..` run.
		if ( 1 !== preg_match( self::ALLOWED, $clean ) || preg_match( '/[. ]$/', $clean ) || str_contains( $clean, '..' ) ) {
			return self::error();
		}
		if ( in_array( strtolower( $clean ), self::RESERVED, true ) ) {
			return self::error();
		}
		return $clean;
	}

	private static function error(): WP_Error {
		return new WP_Error(
			'smc__invalid_folder_name',
			__( 'Folder names may only contain letters, numbers, spaces and the characters . - _ ( ) , and cannot end with a dot or a space.', 'smcstylus-media-manager' )
		);
	}
}
