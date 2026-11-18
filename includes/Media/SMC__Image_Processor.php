<?php
/**
 * SMCStylus Media Manager – Upload-time raster conversion/compression and sanitized SVG support.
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

use SMC__Media_Manager\Settings\SMC__Settings;
use WP_Error;

/**
 * Upload-time raster conversion/compression and sanitized SVG support.
 */
final class SMC__Image_Processor {

	private const FORMATS = [
		'jpeg' => [ 'extension' => 'jpg', 'mime' => 'image/jpeg' ],
		'png'  => [ 'extension' => 'png', 'mime' => 'image/png' ],
		'webp' => [ 'extension' => 'webp', 'mime' => 'image/webp' ],
		'avif' => [ 'extension' => 'avif', 'mime' => 'image/avif' ],
	];

	private const RASTER_MIMES = [ 'image/jpeg', 'image/png', 'image/webp', 'image/avif' ];

	/** @var array<string,string> Converted absolute path => original basename. */
	private array $pending_originals = [];

	/**
	 * Metadata key for the pre-conversion source copy when WordPress already
	 * uses `original_image` for the unscaled version of a big (-scaled) image.
	 */
	public const SOURCE_COPY_KEY = 'smc_original_source';

	public function __construct( private ?SMC__Svg_Sanitizer $svg = null ) {
		$this->svg ??= new SMC__Svg_Sanitizer();
	}

	public function register(): void {
		add_filter( 'upload_mimes', [ $this, 'allow_mimes' ] );
		add_filter( 'wp_check_filetype_and_ext', [ $this, 'recognize_svg' ], 10, 5 );
		add_filter( 'wp_handle_upload', [ $this, 'process_upload' ], 30 );
		add_action( 'add_attachment', [ $this, 'sanitize_added_svg' ] );
		add_filter( 'wp_generate_attachment_metadata', [ $this, 'record_original' ], 20, 3 );
		add_action( 'delete_attachment', [ $this, 'delete_source_copy' ], 10, 1 );
	}

	/** @param array<string,string> $mimes */
	public function allow_mimes( array $mimes ): array {
		$mimes['webp'] = 'image/webp';
		$mimes['avif'] = 'image/avif';
		if ( SMC__Settings::get( 'svg_enabled', true ) ) {
			$mimes['svg'] = 'image/svg+xml';
		}
		return $mimes;
	}

	/** @param array<string,mixed> $data @param array<string,string>|null $mimes */
	public function recognize_svg( array $data, string $file, string $filename, ?array $mimes, string|false $real_mime = false ): array {
		if ( SMC__Settings::get( 'svg_enabled', true ) && 'svg' === strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
			$data['ext']             = 'svg';
			$data['type']            = 'image/svg+xml';
			$data['proper_filename'] = false;
		}
		return $data;
	}

	/**
	 * Sanitise the stored SVG in place; an unsafe or invalid one is deleted
	 * and the upload fails.
	 *
	 * @param array<string,mixed> $upload
	 * @return array<string,mixed>
	 */
	private function sanitize_svg_upload( array $upload ): array {
		$result = $this->svg->sanitize_file( (string) $upload['file'] );
		if ( is_wp_error( $result ) ) {
			wp_delete_file( (string) $upload['file'] );
			return [ 'error' => $result->get_error_message() ];
		}
		return $upload;
	}

	/**
	 * Files that reach the uploads folder without passing wp_handle_upload (wp_upload_bits(): XML-RPC, importers)
	 * are sanitised once the attachment exists; an unsafe one is removed with its attachment.
	 */
	public function sanitize_added_svg( int $attachment_id ): void {
		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || '' === $file ) {
			return;
		}
		// The caller sets post_mime_type, but the web server serves the file by its extension: decide by both.
		$is_svg = 'image/svg+xml' === get_post_mime_type( $attachment_id )
			|| in_array( strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ), [ 'svg', 'svgz' ], true );
		if ( ! $is_svg ) {
			return;
		}
		if ( is_wp_error( $this->svg->sanitize_file( $file ) ) ) {
			wp_delete_attachment( $attachment_id, true );
		}
	}

	/** Animated WebP (ANIM chunk) and APNG (acTL chunk): both name the animation in the first bytes. */
	private function is_animated( string $path, string $mime ): bool {
		$marker = match ( $mime ) {
			'image/webp' => 'ANIM',
			'image/png'  => 'acTL',
			default      => null,
		};
		if ( null === $marker ) {
			return false;
		}
		$head = file_get_contents( $path, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file header.
		return is_string( $head ) && str_contains( $head, $marker );
	}

	/** @param array<string,mixed> $upload */
	public function process_upload( array $upload ): array {
		if ( isset( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['type'] ) ) {
			return $upload;
		}

		if ( 'image/svg+xml' === $upload['type'] ) {
			return $this->sanitize_svg_upload( $upload );
		}

		if ( ! in_array( $upload['type'], self::RASTER_MIMES, true ) ) {
			return $upload;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		$format = (string) SMC__Settings::get( 'image_output_format', 'original' );
		$target = 'original' === $format
			? $this->format_for_mime( (string) $upload['type'] )
			: ( self::FORMATS[ $format ] ?? null );
		if ( null === $target || ! wp_image_editor_supports( [ 'mime_type' => $target['mime'] ] ) ) {
			return $upload;
		}

		$source = (string) $upload['file'];
		if ( $this->is_animated( $source, (string) $upload['type'] ) ) {
			return $upload; // The editors keep one frame only: converting would flatten it.
		}
		$editor = wp_get_image_editor( $source );
		if ( is_wp_error( $editor ) ) {
			return $upload;
		}
		if ( 'image/jpeg' === $upload['type'] && method_exists( $editor, 'maybe_exif_rotate' ) ) {
			$editor->maybe_exif_rotate(); // Re-encoding drops the EXIF orientation: apply it to the pixels first.
		}
		$editor->set_quality( (int) SMC__Settings::get( 'image_quality', 82 ) );

		$directory     = dirname( $source );
		$source_ext    = strtolower( pathinfo( $source, PATHINFO_EXTENSION ) );
		if ( 'original' === $format ) {
			$target['extension'] = $source_ext;
		}
		$source_stem   = pathinfo( $source, PATHINFO_FILENAME );
		$same_format   = $source_ext === $target['extension'] || ( 'jpeg' === $format && in_array( $source_ext, [ 'jpg', 'jpeg', 'jpe' ], true ) );
		$keep_original = (bool) SMC__Settings::get( 'image_keep_original', true );
		$original_copy = '';

		if ( $keep_original ) {
			$original_copy = wp_unique_filename( $directory, $source_stem . '-original.' . $source_ext );
			if ( ! copy( $source, $directory . '/' . $original_copy ) ) {
				return $upload;
			}
		}

		$target_name = $same_format
			? '.smc-' . wp_generate_uuid4() . '.' . $target['extension']
			: wp_unique_filename( $directory, $source_stem . '.' . $target['extension'] );
		$target_path = $directory . '/' . $target_name;
		$saved       = $editor->save( $target_path, $target['mime'] );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_file( $saved['path'] ) ) {
			wp_delete_file( $target_path ); // A half-written temporary file must not stay in uploads.
			if ( '' !== $original_copy ) {
				wp_delete_file( $directory . '/' . $original_copy );
			}
			return $upload;
		}

		$final_path = (string) $saved['path'];
		if ( $same_format ) {
			if ( ! $this->replace_file( $final_path, $source ) ) {
				wp_delete_file( $final_path );
				if ( '' !== $original_copy ) {
					wp_delete_file( $directory . '/' . $original_copy );
				}
				return $upload;
			}
			$final_path = $source;
		} else {
			// The converted file becomes the attachment. When recovery is
			// enabled, $original_copy is the one metadata-managed source copy;
			// the temporary upload path must not remain as an orphan duplicate.
			wp_delete_file( $source );
			$upload['file'] = $final_path;
			$upload['url']  = trailingslashit( dirname( (string) $upload['url'] ) ) . wp_basename( $final_path );
			$upload['type'] = $target['mime'];
		}

		if ( '' !== $original_copy ) {
			$this->pending_originals[ $final_path ] = $original_copy;
		}
		return $upload;
	}

	/** @param array<string,mixed> $metadata */
	public function record_original( array $metadata, int $attachment_id, string $context = 'create' ): array {
		$path = get_attached_file( $attachment_id );
		if ( ! is_string( $path ) ) {
			return $metadata;
		}

		// Normal case: the attached file is the converted upload itself.
		$pending_key = isset( $this->pending_originals[ $path ] ) ? $path : null;
		// Big image: WordPress attached "<name>-scaled.<ext>" and kept the
		// converted upload as `original_image`; the pending key is that file.
		if ( null === $pending_key && is_string( $metadata['original_image'] ?? null ) ) {
			$candidate = dirname( $path ) . '/' . wp_basename( $metadata['original_image'] );
			if ( isset( $this->pending_originals[ $candidate ] ) ) {
				$pending_key = $candidate;
			}
		}
		if ( null === $pending_key ) {
			return $metadata;
		}

		$copy = $this->pending_originals[ $pending_key ];
		if ( isset( $metadata['original_image'] ) ) {
			$metadata[ self::SOURCE_COPY_KEY ] = $copy;
		} else {
			$metadata['original_image'] = $copy;
		}
		$metadata['smc_original_format'] = strtolower( pathinfo( $copy, PATHINFO_EXTENSION ) );
		unset( $this->pending_originals[ $pending_key ] );
		return $metadata;
	}

	/** Core only deletes `original_image`; remove our separate source copy too. */
	public function delete_source_copy( int $attachment_id ): void {
		$meta = wp_get_attachment_metadata( $attachment_id );
		$path = get_attached_file( $attachment_id );
		if ( ! is_array( $meta ) || ! is_string( $path ) || ! is_string( $meta[ self::SOURCE_COPY_KEY ] ?? null ) ) {
			return;
		}
		$name = wp_basename( $meta[ self::SOURCE_COPY_KEY ] );
		if ( '' !== $name ) {
			wp_delete_file( dirname( $path ) . '/' . $name );
		}
	}

	/** @return array{extension:string,mime:string}|null */
	private function format_for_mime( string $mime ): ?array {
		foreach ( self::FORMATS as $format ) {
			if ( $mime === $format['mime'] ) {
				return $format;
			}
		}
		return null;
	}

	private function replace_file( string $temporary, string $destination ): bool {
		if ( @rename( $temporary, $destination ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The failure is handled right after.
			return true;
		}
		if ( copy( $temporary, $destination ) ) {
			wp_delete_file( $temporary );
			return true;
		}
		return false;
	}
}
