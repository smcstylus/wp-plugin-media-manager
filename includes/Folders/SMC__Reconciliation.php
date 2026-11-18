<?php
/**
 * SMCStylus Media Manager – Reconciliation: compares attachment manifests with the uploads filesystem without registering anything.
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

use SMC__Media_Manager\Media\SMC__Image_Processor;
use SMC__Media_Manager\Database\SMC__Items_Table;
use SMC__Media_Manager\Database\SMC__Journal_Table;
use SMC__Media_Manager\Database\SMC__Operations_Table;
use SMC__Media_Manager\Security\SMC__Path_Validator;

/**
 * Phase-3 reconciliation: compare attachment manifests with the uploads
 * filesystem without registering, moving, or deleting anything.
 *
 * Discrepancies are journal rows owned by the sync operation. Stable
 * relative-path labels make replay after a lost REST response idempotent.
 */
final class SMC__Reconciliation {

	public const ERROR_MISSING_FILE      = 'smc__reconcile_missing_file';
	public const ERROR_UNREGISTERED_FILE = 'smc__reconcile_unregistered_file';
	public const LAST_REPORT_OPTION      = 'smc__media_manager_reconciliation_report';
	public const LAST_RECONCILED_OPTION  = 'smc__media_manager_last_reconciled';

	/** Attachments whose metadata is read at once while checking a chunk of files (bounds memory). */
	private const CONTEXT_BATCH = 500;

	public function __construct(
		private SMC__Folder_Repository $folders,
		private SMC__Items_Table $items,
		private SMC__Journal_Table $journal,
		private SMC__Operations_Table $operations
	) {
	}

	/**
	 * Check one attachment keyset chunk for metadata-declared files missing
	 * from disk.
	 *
	 * @return array{after_id:?int,checked:int,reported:int}
	 */
	public function missing_chunk( string $operation_id, int $after_id, int $limit = 500 ): array {
		global $wpdb;
		$limit = max( 1, $limit );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, attached.meta_value AS attached_file
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} attached
					ON attached.post_id = p.ID AND attached.meta_key = '_wp_attached_file'
				 WHERE p.post_type = 'attachment' AND p.ID > %d
				 ORDER BY p.ID ASC
				 LIMIT %d",
				$after_id,
				$limit
			)
		);
		$ids = array_map( static fn ( object $row ): int => (int) $row->ID, $rows );
		if ( [] !== $ids ) {
			update_meta_cache( 'post', $ids );
		}

		$missing = [];
		$basedir = rtrim( (string) wp_upload_dir()['basedir'], '/' );
		foreach ( $rows as $row ) {
			foreach ( $this->expected_paths( (int) $row->ID, (string) $row->attached_file ) as $path ) {
				if ( ! is_file( $basedir . '/' . $path ) || is_link( $basedir . '/' . $path ) ) {
					$missing[ $path ] ??= (int) $row->ID;
				}
			}
		}

		return [
			'after_id' => count( $rows ) < $limit ? null : (int) end( $rows )->ID,
			'checked'  => count( $rows ),
			'reported' => $this->journal_report( $operation_id, $missing, self::ERROR_MISSING_FILE ),
		];
	}

	/**
	 * Check one resumable filesystem chunk (see SMC__Directory_Walker) for
	 * files not represented by an attachment manifest.
	 *
	 * @return array{cursor:?string,checked:int,reported:int}
	 */
	public function files_chunk( string $operation_id, ?string $cursor, int $limit = 500 ): array {
		$walk  = ( new SMC__Directory_Walker( SMC__Sync_Ignore_List::directories(), SMC__Sync_Ignore_List::files() ) )
			->step( SMC__Directory_Walker::KIND_FILES, $cursor, $limit );
		$chunk = $walk['items'];
		$dirs  = [];
		foreach ( $chunk as $path ) {
			$dirs[ str_contains( $path, '/' ) ? dirname( $path ) : '' ] = true;
		}
		[ $registered, $twin_patterns ] = $this->registered_context( array_keys( $dirs ), $chunk );

		$unregistered = [];
		foreach ( $chunk as $path ) {
			if ( isset( $registered[ $path ] ) || $this->matches_twin( $path, $twin_patterns ) ) {
				continue;
			}
			$unregistered[ $path ] = null;
		}

		return [
			'cursor'   => $walk['cursor'],
			'checked'  => count( $chunk ),
			'reported' => $this->journal_report( $operation_id, $unregistered, self::ERROR_UNREGISTERED_FILE ),
		];
	}

	/** @return array{missing_files:int,unregistered_files:int,total:int} */
	public function summary( string $operation_id ): array {
		$counts       = $this->journal->counts_by_error_code(
			$operation_id,
			[ self::ERROR_MISSING_FILE, self::ERROR_UNREGISTERED_FILE ]
		);
		$missing      = (int) ( $counts[ self::ERROR_MISSING_FILE ] ?? 0 );
		$unregistered = (int) ( $counts[ self::ERROR_UNREGISTERED_FILE ] ?? 0 );
		return [
			'missing_files'      => $missing,
			'unregistered_files' => $unregistered,
			'total'              => $missing + $unregistered,
		];
	}

	/**
	 * Finish and persist the latest value-safe summary.
	 *
	 * @return array{missing_files:int,unregistered_files:int,total:int}
	 */
	public function complete( string $operation_id ): array {
		$summary = $this->summary( $operation_id );
		$now     = current_time( 'mysql', true );
		$this->operations->set_payload(
			$operation_id,
			[
				'phase'          => 'completed',
				'reconciliation' => $summary,
			]
		);
		$this->operations->finish( $operation_id, 'completed' );
		update_option(
			self::LAST_REPORT_OPTION,
			[
				'operation_id' => $operation_id,
				'completed_at' => $now,
				'summary'      => $summary,
			],
			false
		);
		update_option( self::LAST_RECONCILED_OPTION, $now, false );
		return $summary;
	}

	/**
	 * CLI-compatible full run under its own operation.
	 *
	 * @return array{operation_id:string,missing_files:int,unregistered_files:int,total:int}
	 */
	public function run_full(): array {
		$operation_id = $this->operations->create( 'reconcile' );
		$after_id     = 0;
		do {
			$result   = $this->missing_chunk( $operation_id, $after_id );
			$after_id = $result['after_id'];
		} while ( null !== $after_id );

		$cursor = null;
		do {
			$result = $this->files_chunk( $operation_id, $cursor );
			$cursor = $result['cursor'];
		} while ( null !== $cursor );

		return [ 'operation_id' => $operation_id ] + $this->complete( $operation_id );
	}

	/** @return string[] Metadata-declared paths, normalized and deduplicated. */
	private function expected_paths( int $attachment_id, string $attached_file ): array {
		$attached = SMC__Path_Validator::normalize( $attached_file );
		if ( is_wp_error( $attached ) || '' === $attached ) {
			return [];
		}
		$paths = [ $attached => true ];
		$meta  = wp_get_attachment_metadata( $attachment_id );
		$meta  = is_array( $meta ) ? $meta : [];
		$file  = is_string( $meta['file'] ?? null ) ? SMC__Path_Validator::normalize( $meta['file'] ) : $attached;
		$file  = is_wp_error( $file ) || '' === $file ? $attached : $file;
		$paths[ $file ] = true;
		$dir   = str_contains( $file, '/' ) ? dirname( $file ) : '';

		foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
			if ( is_array( $size ) && is_string( $size['file'] ?? null ) ) {
				$this->add_sibling_path( $paths, $dir, $size['file'] );
			}
		}
		foreach ( [ 'original_image', SMC__Image_Processor::SOURCE_COPY_KEY ] as $key ) {
			if ( is_string( $meta[ $key ] ?? null ) ) {
				$this->add_sibling_path( $paths, $dir, $meta[ $key ] );
			}
		}
		return array_keys( $paths );
	}

	/** @param array<string,bool> $paths */
	private function add_sibling_path( array &$paths, string $dir, string $filename ): void {
		$basename = wp_basename( $filename );
		$path     = SMC__Path_Validator::normalize( '' === $dir ? $basename : $dir . '/' . $basename );
		if ( ! is_wp_error( $path ) && '' !== $path ) {
			$paths[ $path ] = true;
		}
	}

	/**
	 * Build expected paths and optimizer-twin patterns for the attachments indexed into the directories of one
	 * filesystem chunk. Only what can matter for THIS chunk is kept (the chunk's own paths, and twin patterns whose
	 * stem one of its files can match), and the attachments are read in batches whose caches are dropped, so a
	 * folder holding tens of thousands of attachments does not exhaust memory.
	 *
	 * @param string[] $directories
	 * @param string[] $chunk Paths of the files being checked.
	 * @return array{0:array<string,bool>,1:array<string,string[]>}
	 */
	private function registered_context( array $directories, array $chunk ): array {
		$ids = [];
		foreach ( $directories as $directory ) {
			$folder_id = 0;
			if ( '' !== $directory ) {
				$folder = $this->folders->get_by_path( $directory );
				if ( null === $folder ) {
					continue;
				}
				$folder_id = $folder->id;
			}
			foreach ( $this->items->attachment_ids_in( $folder_id ) as $attachment_id ) {
				$ids[ $attachment_id ] = true;
			}
		}

		$wanted = array_fill_keys( $chunk, true );
		$stems  = $this->chunk_stems( $chunk );

		$registered = [];
		$patterns   = [];
		foreach ( array_chunk( array_keys( $ids ), self::CONTEXT_BATCH ) as $batch ) {
			update_meta_cache( 'post', $batch );
			foreach ( $batch as $attachment_id ) {
				$attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
				foreach ( $this->expected_paths( $attachment_id, $attached ) as $path ) {
					if ( isset( $wanted[ $path ] ) ) {
						$registered[ $path ] = true;
					}
				}
				$this->add_twin_patterns( $patterns, $attached, wp_get_attachment_metadata( $attachment_id ), $stems );
				wp_cache_delete( $attachment_id, 'post_meta' );
			}
		}
		return [ $registered, $patterns ];
	}

	/**
	 * Per directory, the stems a twin pattern could match for the files of the chunk: the name without its
	 * extension, with and without a `-scaled` or `-WxH` suffix, lower-cased (the patterns are case-insensitive).
	 *
	 * @param string[] $chunk
	 * @return array<string,array<string,bool>>
	 */
	private function chunk_stems( array $chunk ): array {
		$stems = [];
		foreach ( $chunk as $path ) {
			$dir  = str_contains( $path, '/' ) ? dirname( $path ) : '';
			$name = strtolower( wp_basename( $path ) );
			$dot  = strrpos( $name, '.' );
			$stem = false === $dot ? $name : substr( $name, 0, $dot );
			$stems[ $dir ][ $stem ] = true;
			$bare = preg_replace( '/-(?:scaled|\d+x\d+)$/', '', $stem );
			if ( is_string( $bare ) && '' !== $bare ) {
				$stems[ $dir ][ $bare ] = true;
			}
		}
		return $stems;
	}

	/**
	 * @param array<string,string[]>        $patterns
	 * @param array<string,array<string,bool>> $stems Stems the chunk's files can match, per directory.
	 */
	private function add_twin_patterns( array &$patterns, string $attached, mixed $metadata, array $stems ): void {
		$attached = SMC__Path_Validator::normalize( $attached );
		if ( is_wp_error( $attached ) || '' === $attached ) {
			return;
		}
		$dir       = str_contains( $attached, '/' ) ? dirname( $attached ) : '';
		$basenames = [ wp_basename( $attached ) ];
		foreach ( [ 'original_image', SMC__Image_Processor::SOURCE_COPY_KEY ] as $key ) {
			if ( is_array( $metadata ) && is_string( $metadata[ $key ] ?? null ) ) {
				$basenames[] = wp_basename( $metadata[ $key ] );
			}
		}
		$twin_exts = apply_filters( 'smc__media_manager_manifest_variants', [ 'webp', 'avif' ] );
		$twin_exts = is_array( $twin_exts )
			? array_values( array_filter( $twin_exts, 'is_string' ) )
			: [ 'webp', 'avif' ];

		foreach ( array_unique( $basenames ) as $basename ) {
			$dot  = strrpos( $basename, '.' );
			$stem = false === $dot ? $basename : substr( $basename, 0, $dot );
			$ext  = false === $dot ? '' : substr( $basename, $dot + 1 );
			if ( '' === $stem || ! isset( $stems[ $dir ][ strtolower( $stem ) ] ) ) {
				continue; // No file of this chunk can match this stem.
			}
			$extensions = array_values( array_filter( array_unique( array_merge( [ strtolower( $ext ) ], array_map( 'strtolower', $twin_exts ) ) ) ) );
			if ( [] === $extensions ) {
				continue;
			}
			$patterns[ $dir ][] = '/^' . preg_quote( $stem, '/' ) . '(-(scaled|\d+x\d+))?\.('
				. implode( '|', array_map( static fn ( string $value ): string => preg_quote( $value, '/' ), $extensions ) )
				. ')$/i';
		}
	}

	/** @param array<string,string[]> $patterns */
	private function matches_twin( string $path, array $patterns ): bool {
		$dir      = str_contains( $path, '/' ) ? dirname( $path ) : '';
		$basename = wp_basename( $path );
		foreach ( $patterns[ $dir ] ?? [] as $pattern ) {
			if ( 1 === preg_match( $pattern, $basename ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,int|null> $paths Relative path => attachment id.
	 */
	private function journal_report( string $operation_id, array $paths, string $error_code ): int {
		if ( [] === $paths ) {
			return 0;
		}
		$existing = $this->journal->rows_by_operation_sources( $operation_id, array_keys( $paths ) );
		$reported = 0;
		$new      = [];
		foreach ( $paths as $path => $attachment_id ) {
			if ( ! isset( $existing[ $path ] ) ) {
				$new[ (string) $path ] = $attachment_id;
			}
		}
		// A finding that was already reported by the previous run (an unregistered file, or a file an attachment
		// still lacks) keeps its row (moved to this operation) instead of getting a new one: only NEW findings add
		// rows, so a library with many of them does not grow the journal every night.
		if ( [] !== $new ) {
			$report   = get_option( self::LAST_REPORT_OPTION, [] );
			$previous = is_array( $report ) ? (string) ( $report['operation_id'] ?? '' ) : '';
			$by_id    = self::ERROR_MISSING_FILE === $error_code ? $new : null;
			foreach ( $this->journal->adopt_report_rows( $previous, $operation_id, array_keys( $new ), $error_code, $by_id ) as $path ) {
				unset( $new[ $path ] );
				++$reported;
			}
		}
		foreach ( $new as $path => $attachment_id ) {
			if ( $this->journal->insert_report_row( $operation_id, $attachment_id, (string) $path, $error_code ) > 0 ) {
				++$reported;
			}
		}
		return $reported;
	}
}
