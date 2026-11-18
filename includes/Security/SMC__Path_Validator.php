<?php
/**
 * SMCStylus Media Manager – Path validator that keeps every operation inside the uploads directory.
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

final class SMC__Path_Validator {

	private const MAX_PATH_LENGTH    = 1024;
	private const MAX_SEGMENT_LENGTH = 255;

	public static function normalize( string $raw ): string|WP_Error {
		if ( str_contains( $raw, "\0" ) || str_contains( $raw, '://' ) ) {
			return self::error();
		}
		$path = str_replace( '\\', '/', $raw );
		if ( preg_match( '#^[A-Za-z]:#', $path ) || str_starts_with( $path, '/' ) ) {
			return self::error();
		}
		$path = trim( $path, '/' );
		if ( '' === $path ) {
			return '';
		}
		if ( strlen( $path ) > self::MAX_PATH_LENGTH ) {
			return self::error();
		}
		$segments = explode( '/', $path );
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return self::error();
			}
			if ( strlen( $segment ) > self::MAX_SEGMENT_LENGTH ) {
				return self::error();
			}
			if ( preg_match( '/[\x00-\x1f<>:"|?*]/', $segment ) ) {
				return self::error();
			}
		}
		return implode( '/', $segments );
	}

	/**
	 * Whether a path has a `..` segment (split on `/` and `\`). `..` inside a
	 * name (`scan..pdf`, `x..`, `..x`) is an ordinary file name and is fine.
	 */
	public static function has_parent_segment( string $path ): bool {
		$segments = preg_split( '#[/\\\\]#', $path );
		return false !== $segments && in_array( '..', $segments, true );
	}

	public static function validate_existing_dir( string $raw ): string|WP_Error {
		$path = self::normalize( $raw );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$basedir   = wp_upload_dir()['basedir'];
		$base_real = realpath( $basedir );
		if ( false === $base_real ) {
			return self::outside_error();
		}
		if ( '' === $path ) {
			return '';
		}
		$abs = $basedir . '/' . $path;
		if ( is_link( $abs ) ) {
			return self::outside_error();
		}
		$real = realpath( $abs );
		if ( false === $real || ! is_dir( $real ) ) {
			return self::error();
		}
		if ( ! str_starts_with( $real . '/', $base_real . '/' ) ) {
			return self::outside_error();
		}
		return $path;
	}

	public static function validate_new_dir_path( string $raw ): string|WP_Error {
		$path = self::normalize( $raw );
		if ( is_wp_error( $path ) || '' === $path ) {
			return is_wp_error( $path ) ? $path : self::error();
		}
		$parent    = str_contains( $path, '/' ) ? dirname( $path ) : '';
		$parent_ok = self::validate_existing_dir( $parent );
		if ( is_wp_error( $parent_ok ) ) {
			return $parent_ok;
		}
		return $path;
	}

	private static function error(): WP_Error {
		return new WP_Error(
			'smc__invalid_folder_path',
			__( 'The provided folder path is not valid.', 'smcstylus-media-manager' )
		);
	}

	private static function outside_error(): WP_Error {
		return new WP_Error(
			'smc__folder_outside_uploads',
			__( 'The folder must be located inside the uploads directory.', 'smcstylus-media-manager' )
		);
	}
}
