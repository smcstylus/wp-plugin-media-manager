<?php
/**
 * SMCStylus Media Manager – Safe thumbnail regeneration over WordPress' registered image sizes.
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

use SMC__Media_Manager\Operations\SMC__Operation_Locks;
use WP_Error;

/**
 * Safe thumbnail regeneration over WordPress' registered image sizes.
 *
 * While an attachment is regenerated its folder lock is held (the very lock a
 * move takes), and an attachment whose folder is locked by a running move or
 * rename is not touched: the caller gets `smc__thumbnail_locked` and tries
 * again later. Metadata is never written from a file path read before a move.
 */
final class SMC__Thumbnail_Regenerator {

	public const ERROR_LOCKED = 'smc__thumbnail_locked';

	/** A crashed run frees the folder after this many seconds. */
	private const LOCK_TTL = 180;

	private SMC__Operation_Locks $locks;

	public function __construct( ?SMC__Operation_Locks $locks = null ) {
		$this->locks = $locks ?? new SMC__Operation_Locks();
	}

	public function can_regenerate( int $attachment_id ): bool {
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type || (int) get_option( 'site_icon' ) === $attachment_id ) {
			return false;
		}
		$mime = (string) get_post_mime_type( $post );
		return str_starts_with( $mime, 'image/' ) && 'image/svg+xml' !== $mime && is_file( (string) get_attached_file( $attachment_id ) );
	}

	/**
	 * @return array{generated:int,skipped:int,deleted:int,metadata:array<string,mixed>}|WP_Error
	 */
	public function regenerate( int $attachment_id, bool $only_missing = true, bool $delete_unregistered = false ): array|WP_Error {
		if ( ! $this->can_regenerate( $attachment_id ) ) {
			return new WP_Error( 'smc__thumbnail_not_supported', __( 'This attachment cannot have thumbnails regenerated.', 'smcstylus-media-manager' ) );
		}

		$attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$lock     = SMC__Operation_Locks::NAME_PREFIX_FOLDER . $this->directory_of( $attached );
		$holder   = wp_generate_uuid4();
		if ( $this->structure_locked( $attached ) || ! $this->locks->acquire( $lock, $holder, self::LOCK_TTL ) ) {
			return $this->locked_error();
		}
		try {
			// A move that finished between the read above and the lock changes the file.
			wp_cache_delete( $attachment_id, 'post_meta' );
			if ( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) !== $attached ) {
				return $this->locked_error();
			}
			return $this->generate( $attachment_id, $attached, $only_missing, $delete_unregistered );
		} finally {
			$this->locks->release( $lock, $holder );
		}
	}

	/** @return array{generated:int,skipped:int,deleted:int,metadata:array<string,mixed>}|WP_Error */
	private function generate( int $attachment_id, string $attached, bool $only_missing, bool $delete_unregistered ): array|WP_Error {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$source       = (string) get_attached_file( $attachment_id );
		$old_metadata = wp_get_attachment_metadata( $attachment_id );
		$old_metadata = is_array( $old_metadata ) ? $old_metadata : [];
		$skipped      = [];
		$filter       = null;

		if ( $only_missing ) {
			$filter = function ( array $sizes, array $full_metadata ) use ( $source, $old_metadata, &$skipped ): array {
				$directory = dirname( $source );
				foreach ( $sizes as $name => $size ) {
					$old = $old_metadata['sizes'][ $name ] ?? null;
					if ( ! is_array( $old ) || empty( $old['file'] ) || ! is_file( $directory . '/' . wp_basename( (string) $old['file'] ) ) ) {
						continue;
					}
					$dimensions = image_resize_dimensions(
						(int) ( $full_metadata['width'] ?? 0 ),
						(int) ( $full_metadata['height'] ?? 0 ),
						(int) ( $size['width'] ?? 0 ),
						(int) ( $size['height'] ?? 0 ),
						$size['crop'] ?? false
					);
					if ( false === $dimensions
						|| ( (int) $old['width'] === (int) $dimensions[4] && (int) $old['height'] === (int) $dimensions[5] )
					) {
						$skipped[ $name ] = $old;
						unset( $sizes[ $name ] );
					}
				}
				return $sizes;
			};
			add_filter( 'intermediate_image_sizes_advanced', $filter, 10, 2 );
		}

		$new_metadata = wp_generate_attachment_metadata( $attachment_id, $source );
		if ( null !== $filter ) {
			remove_filter( 'intermediate_image_sizes_advanced', $filter, 10 );
		}
		if ( is_wp_error( $new_metadata ) ) {
			return $new_metadata;
		}
		if ( ! is_array( $new_metadata ) ) {
			return new WP_Error( 'smc__thumbnail_generation_failed', __( 'WordPress could not generate image metadata.', 'smcstylus-media-manager' ) );
		}

		$new_metadata['sizes'] = array_merge( (array) ( $new_metadata['sizes'] ?? [] ), $skipped );
		foreach ( [ 'original_image', 'smc_original_format', SMC__Image_Processor::SOURCE_COPY_KEY ] as $preserved_key ) {
			if ( isset( $old_metadata[ $preserved_key ] ) && ! isset( $new_metadata[ $preserved_key ] ) ) {
				$new_metadata[ $preserved_key ] = $old_metadata[ $preserved_key ];
			}
		}

		$deleted = $delete_unregistered
			? $this->delete_unregistered( $attachment_id, $source, $old_metadata, $new_metadata )
			: 0;
		// The lock makes a concurrent move impossible; this guards against one
		// whose lock expired: metadata computed for another location is never written.
		wp_cache_delete( $attachment_id, 'post_meta' );
		if ( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) !== $attached ) {
			return $this->locked_error();
		}
		wp_update_attachment_metadata( $attachment_id, $new_metadata );

		return [
			'generated' => max( 0, count( $new_metadata['sizes'] ) - count( $skipped ) ),
			'skipped'   => count( $skipped ),
			'deleted'   => $deleted,
			'metadata'  => $new_metadata,
		];
	}

	private function locked_error(): WP_Error {
		return new WP_Error( self::ERROR_LOCKED, __( 'The folder of this attachment is being moved or renamed. Try again in a few minutes.', 'smcstylus-media-manager' ) );
	}

	/** Uploads-relative directory of an attached file ('' for the uploads root). */
	private function directory_of( string $attached ): string {
		return str_contains( $attached, '/' ) ? dirname( $attached ) : '';
	}

	/** Whether a rename or delete holds the structure lock of the folder or any parent. */
	private function structure_locked( string $attached ): bool {
		$path = '';
		foreach ( explode( '/', $this->directory_of( $attached ) ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			$path = '' === $path ? $segment : $path . '/' . $segment;
			if ( $this->locks->is_locked( SMC__Operation_Locks::NAME_PREFIX_FOLDER_STRUCTURE . $path ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<string,mixed> $old @param array<string,mixed> $new */
	private function delete_unregistered( int $attachment_id, string $source, array $old, array $new ): int { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- Reads naturally next to $old.
		$registered = array_flip( get_intermediate_image_sizes() );
		$current    = wp_list_pluck( (array) ( $new['sizes'] ?? [] ), 'file' );
		$directory  = dirname( $source );
		$deleted    = 0;

		foreach ( (array) ( $old['sizes'] ?? [] ) as $name => $size ) {
			$filename = is_array( $size ) ? wp_basename( (string) ( $size['file'] ?? '' ) ) : '';
			if ( isset( $registered[ $name ] ) || '' === $filename || in_array( $filename, $current, true ) || $this->used_by_another_attachment( $attachment_id, $filename ) ) {
				continue;
			}
			$path = $directory . '/' . $filename;
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
				++$deleted;
			}
		}
		return $deleted;
	}

	private function used_by_another_attachment( int $attachment_id, string $filename ): bool {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND post_id <> %d AND meta_value LIKE %s",
				$attachment_id,
				'%' . $wpdb->esc_like( $filename ) . '%'
			)
		) > 0;
	}
}
