<?php
/**
 * SMCStylus Media Manager – Finds URL/path references that would be rewritten from url_map rows.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Rewrite;

defined( 'ABSPATH' ) || exit;

/**
 * Finds URL/path references that would be rewritten from url_map rows.
 *
 * SQL LIKE only locates candidate rows. Values are then loaded as PHP
 * structures, transformed by SMC__Serialized_Replacer, and encoded exactly
 * as the corresponding WordPress core API would store them. A byte-for-byte
 * round trip is required before a candidate may become writable.
 *
 * A pass looks at one page of url_map rows (at most MAX_PAIRS_PER_PASS, in id
 * order, after the persisted cursor of SMC__Url_Map_Repository), so a long
 * mapping table is covered by successive passes.
 *
 * Memory and time are bounded: candidate rows are located by id windows with
 * the LIKE conditions split into small groups, fetched a few at a time, and a
 * scan chunk stops early (resumable through its cursor) when its time or byte
 * budget is spent. A dry-run keeps only a value-free summary of each candidate.
 */
final class SMC__Reference_Locator {

	public const MAX_PAIRS_PER_PASS = 200;

	/** Candidate rows fetched together while scanning (posts can be large). */
	private const FETCH_BATCH = 5;
	/** Rows examined per id window and LIKE conditions per query (many ORs in one query are slow, many queries re-read each row). */
	private const WINDOW_ROWS    = 1000;
	private const NEEDLES_PER_QUERY = 100;
	/** A scan chunk stops once its candidates hold this many bytes of before/after images (filter smc__media_manager_rewrite_scan_max_bytes). */
	private const MAX_CHUNK_BYTES = 8 * MB_IN_BYTES;
	/** Candidates kept in a dry-run report; the totals always cover all of them. */
	private const REPORT_ITEM_CAP = 1000;

	private const TARGET_POSTS    = 'post_content';
	private const TARGET_POSTMETA = 'postmeta';
	private const TARGET_OPTIONS  = 'option';
	private const TARGETS         = [
		self::TARGET_POSTS,
		self::TARGET_POSTMETA,
		self::TARGET_OPTIONS,
	];
	private const MANAGED_ATTACHMENT_META_KEYS = [
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'_wp_attachment_backup_sizes',
	];

	/**
	 * Upload-URL prefixes (plain, JSON-escaped, URL-encoded) that may precede
	 * a path in content; refreshed with every replacement map.
	 *
	 * @var string[]
	 */
	private array $prefixes = [];

	public function __construct(
		private SMC__Url_Map_Repository $url_map,
		private SMC__Serialized_Replacer $replacer
	) {
	}

	/** Mapping id the next pass starts after. */
	public function cursor(): int {
		return $this->url_map->cursor();
	}

	/** Record a finished pass: advance only if the cursor is still where the pass began. */
	public function advance_cursor( int $expected, int $to ): void {
		$this->url_map->advance_cursor( $expected, $to );
	}

	/** After a rewrite rollback, make the next pass cover that operation's mappings again. */
	public function rewind_to( int $after_id ): void {
		$this->url_map->rewind_to( $after_id );
	}

	/** Whether mappings remain beyond the cursor. */
	public function has_more(): bool {
		return [] !== $this->url_map->mappings( 1, $this->url_map->cursor() );
	}

	/**
	 * Public, value-free report suitable for CLI/UI output.
	 *
	 * @return array{pairs:int,after_id:int,last_mapping_id:int,mapping_fingerprint:string,fingerprint:string,total_replacements:int,eligible_replacements:int,candidate_items:int,eligible_items:int,skipped:int,unsafe_mappings:int,items_truncated:bool,items:array<int,array<string,mixed>>}
	 */
	public function dry_run( int $pair_limit = self::MAX_PAIRS_PER_PASS, int $after_id = 0 ): array {
		$plan   = $this->plan( $pair_limit, $after_id );
		$totals = $plan['totals'];

		return [
			'pairs'                 => (int) $plan['pairs'],
			'after_id'              => $after_id,
			'last_mapping_id'       => (int) $plan['last_mapping_id'],
			'mapping_fingerprint'   => (string) $plan['mapping_fingerprint'],
			'fingerprint'           => (string) $plan['fingerprint'],
			'total_replacements'    => $totals['replacements'],
			'eligible_replacements' => $totals['eligible_replacements'],
			'candidate_items'       => $totals['items'],
			'eligible_items'        => $totals['eligible_items'],
			'skipped'               => $totals['skipped'],
			'unsafe_mappings'       => (int) $plan['unsafe_mappings'],
			'items_truncated'       => $totals['items'] > count( $plan['items'] ),
			'items'                 => $plan['items'],
		];
	}

	/**
	 * Internal rewrite plan. Raw values never leave the rewrite service, and
	 * not even the planner keeps them: each scan chunk is folded into the
	 * rolling fingerprint and reduced to a value-free summary straight away,
	 * so memory does not grow with the number of candidates.
	 *
	 * @return array{pairs:int,last_mapping_id:int,mapping_fingerprint:string,fingerprint:string,unsafe_mappings:int,totals:array{items:int,eligible_items:int,skipped:int,replacements:int,eligible_replacements:int},items:array<int,array<string,mixed>>}
	 */
	public function plan( int $pair_limit = self::MAX_PAIRS_PER_PASS, int $after_id = 0 ): array {
		$pair_limit           = min( self::MAX_PAIRS_PER_PASS, max( 1, $pair_limit ) );
		$mappings             = $this->url_map->mappings( $pair_limit, $after_id );
		$mapping_fingerprint  = $this->fingerprint_for_mappings( $mappings );
		$replacements         = $this->replacement_map( $mappings );
		$cursor               = $this->initial_cursor();
		$fingerprint          = $this->fingerprint_seed( $mapping_fingerprint );
		$items                = [];
		$totals               = [ 'items' => 0, 'eligible_items' => 0, 'skipped' => 0, 'replacements' => 0, 'eligible_replacements' => 0 ];
		$chunk_size           = max( 1, (int) apply_filters( 'smc__media_manager_rewrite_scan_chunk_size', 500 ) );

		do {
			$chunk       = $this->scan_with_replacements( $replacements, $cursor, $chunk_size );
			$fingerprint = $this->advance_fingerprint( $fingerprint, $chunk['items'] );
			foreach ( $chunk['items'] as $item ) {
				++$totals['items'];
				$totals['replacements'] += (int) $item['replacements'];
				if ( $item['skipped'] ) {
					++$totals['skipped'];
				} else {
					++$totals['eligible_items'];
					$totals['eligible_replacements'] += (int) $item['replacements'];
				}
				if ( count( $items ) < self::REPORT_ITEM_CAP ) {
					$items[] = $this->report_item( $item );
				}
			}
			$cursor = $chunk['cursor'];
		} while ( ! $chunk['done'] );

		return [
			'pairs'               => count( $mappings ),
			'last_mapping_id'     => $this->last_id( $mappings ),
			'mapping_fingerprint' => $mapping_fingerprint,
			'fingerprint'         => $fingerprint,
			'unsafe_mappings'     => count( $this->unsafe_mappings_in( $mappings ) ),
			'totals'              => $totals,
			'items'               => $items,
		];
	}

	/** @param array<string,mixed> $item @return array<string,mixed> */
	private function report_item( array $item ): array {
		$report_item = [
			'type'         => (string) $item['type'],
			'id'           => (int) $item['id'],
			'name'         => (string) $item['name'],
			'replacements' => (int) $item['replacements'],
			'skipped'      => (bool) $item['skipped'],
		];
		if ( isset( $item['post_id'] ) ) {
			$report_item['post_id'] = (int) $item['post_id'];
		}
		if ( ! empty( $item['skip_reason'] ) ) {
			$report_item['skip_reason'] = (string) $item['skip_reason'];
		}
		return $report_item;
	}

	/** @return array{target:string,after_id:int} */
	public function initial_cursor(): array {
		return [
			'target'   => self::TARGET_POSTS,
			'after_id' => 0,
		];
	}

	/**
	 * Scans at most $chunk_size candidate DB rows using a persistent keyset
	 * cursor, and stops early (still resumable) once $time_budget seconds or
	 * the byte budget are spent. The mapping state lets a background planner
	 * abort before any mutation if url_map changes between requests.
	 *
	 * @param array{target?:string,after_id?:int} $cursor
	 * @param float                               $time_budget Seconds; 0 = unlimited.
	 * @return array{pairs:int,mapping_fingerprint:string,items:array<int,array<string,mixed>>,cursor:array{target:string,after_id:int},done:bool}
	 */
	public function scan_chunk( int $pair_limit, array $cursor, int $chunk_size = 500, int $after_id = 0, float $time_budget = 0.0 ): array {
		$mappings = $this->url_map->mappings( min( self::MAX_PAIRS_PER_PASS, max( 1, $pair_limit ) ), $after_id );
		$result   = $this->scan_with_replacements(
			$this->replacement_map( $mappings ),
			$cursor,
			max( 1, $chunk_size ),
			$time_budget > 0 ? microtime( true ) + $time_budget : 0.0
		);

		return [
			'pairs'               => count( $mappings ),
			'mapping_fingerprint' => $this->fingerprint_for_mappings( $mappings ),
			'items'               => $result['items'],
			'cursor'              => $result['cursor'],
			'done'                => $result['done'],
		];
	}

	public function mapping_fingerprint( int $pair_limit = self::MAX_PAIRS_PER_PASS, int $after_id = 0 ): string {
		return $this->fingerprint_for_mappings( $this->url_map->mappings( min( self::MAX_PAIRS_PER_PASS, max( 1, $pair_limit ) ), $after_id ) );
	}

	/**
	 * Mappings of a pass whose NEW path is not rewritten into content (see
	 * is_safe_new_path()). The file move and the redirect still work for them.
	 *
	 * @return object[] url_map rows.
	 */
	public function unsafe_mappings( int $pair_limit, int $after_id ): array {
		return $this->unsafe_mappings_in( $this->url_map->mappings( min( self::MAX_PAIRS_PER_PASS, max( 1, $pair_limit ) ), $after_id ) );
	}

	/** @param object[] $mappings @return object[] */
	private function unsafe_mappings_in( array $mappings ): array {
		return array_values(
			array_filter(
				$mappings,
				static fn ( object $row ): bool => ! self::is_safe_new_path( trim( (string) $row->new_path, '/' ) )
			)
		);
	}

	/**
	 * A destination path is written into post content, post meta and options
	 * as-is, so it may only hold letters, numbers, combining marks, space and
	 * `. _ ~ ( ) - ,` plus `/` separators. Quotes, angle brackets, `= & ; # % +`,
	 * a backtick, a backslash and invisible characters make the mapping unsafe:
	 * a legacy folder called `a'onload=x` must never inject markup.
	 */
	public static function is_safe_new_path( string $path ): bool {
		return 1 === preg_match( '~^[\p{L}\p{N}\p{M} ._\~()\-,/]+$~u', $path );
	}

	/** @param object[] $mappings url_map rows. */
	private function last_id( array $mappings ): int {
		return [] === $mappings ? 0 : (int) end( $mappings )->id;
	}

	public function fingerprint_seed( string $mapping_fingerprint ): string {
		return hash( 'sha256', "smc-reference-rewrite-plan-v2\n" . $mapping_fingerprint );
	}

	/**
	 * Rolling fingerprint: serializable between requests, independent of the
	 * chosen chunk boundaries, and sensitive to order, identity and bytes.
	 *
	 * @param array<int,array<string,mixed>> $items
	 */
	public function advance_fingerprint( string $fingerprint, array $items ): string {
		foreach ( $items as $item ) {
			$row = [
				'type'          => (string) $item['type'],
				'id'            => (int) $item['id'],
				'name'          => (string) $item['name'],
				'post_id'       => isset( $item['post_id'] ) ? (int) $item['post_id'] : null,
				'before_sha256' => hash( 'sha256', (string) $item['before_raw'] ),
				'after_sha256'  => hash( 'sha256', (string) $item['after_raw'] ),
				'skipped'       => (bool) $item['skipped'],
				'skip_reason'   => (string) ( $item['skip_reason'] ?? '' ),
			];
			$json        = wp_json_encode( $row );
			$fingerprint = hash( 'sha256', $fingerprint . "\n" . ( is_string( $json ) ? $json : '' ) );
		}
		return $fingerprint;
	}

	/**
	 * @param object[] $mappings url_map rows.
	 * @return array<string,string> search => replacement.
	 */
	private function replacement_map( array $mappings ): array {
		$map            = [];
		$this->prefixes = $this->upload_prefixes();

		foreach ( $mappings as $row ) {
			$old = trim( (string) $row->old_path, '/' );
			$new = trim( (string) $row->new_path, '/' );
			if ( '' === $old || '' === $new || $old === $new || ! self::is_safe_new_path( $new ) ) {
				continue;
			}

			foreach ( $this->variants( $old, $new ) as $search => $replace ) {
				$map[ $search ] = $replace;
			}
		}

		uksort( $map, static fn ( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $map;
	}

	/**
	 * The relative path as it appears in plain, URL-encoded and JSON-escaped
	 * content. Whether a hit counts is decided by the replacer, which only
	 * accepts a whole path (see SMC__Serialized_Replacer).
	 *
	 * @return array<string,string> search => replacement.
	 */
	private function variants( string $old, string $new ): array { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- Reads naturally next to $old.
		$pairs = [];
		foreach (
			[
				[ $old, $new ],
				[ rawurlencode( $old ), rawurlencode( $new ) ],
				[ str_replace( '/', '\\/', $old ), str_replace( '/', '\\/', $new ) ],
				// Page builders store JSON with non-ASCII characters as \uXXXX (with or without escaped slashes).
				[ $this->json_text( $old, 0 ), $this->json_text( $new, 0 ) ],
				[ $this->json_text( $old, JSON_UNESCAPED_SLASHES ), $this->json_text( $new, JSON_UNESCAPED_SLASHES ) ],
			] as [ $search, $replace ]
		) {
			// A root-level basename is unchanged by encoding/escaping. Preserve
			// the canonical path replacement instead of overwriting it with an
			// encoded destination under the same array key.
			if ( ! array_key_exists( $search, $pairs ) ) {
				$pairs[ $search ] = $replace;
			}
		}

		return array_filter(
			$pairs,
			static fn ( string $replace, string $search ): bool => '' !== $search && $search !== $replace,
			ARRAY_FILTER_USE_BOTH
		);
	}

	/** The text as it appears inside a JSON string literal (quotes stripped). */
	private function json_text( string $text, int $flags ): string {
		$encoded = wp_json_encode( $text, $flags );
		return is_string( $encoded ) && strlen( $encoded ) >= 2 ? substr( $encoded, 1, -1 ) : $text;
	}

	/**
	 * What may legitimately sit right before an uploads-relative path: the
	 * uploads base URL, its path, and `wp-content/uploads/`, each in plain,
	 * JSON-escaped and URL-encoded form.
	 *
	 * @return string[]
	 */
	private function upload_prefixes(): array {
		$baseurl = untrailingslashit( (string) ( wp_upload_dir()['baseurl'] ?? '' ) );
		$bases   = [ 'wp-content/uploads' ];
		if ( '' !== $baseurl ) {
			$bases[] = $baseurl;
			$path    = trim( (string) wp_parse_url( $baseurl, PHP_URL_PATH ), '/' );
			if ( '' !== $path ) {
				$bases[] = $path;
			}
		}

		$prefixes = [];
		foreach ( array_unique( $bases ) as $base ) {
			$plain = $base . '/';
			foreach ( [ $plain, str_replace( '/', '\\/', $plain ), rawurlencode( $plain ) ] as $prefix ) {
				$prefixes[ $prefix ] = $prefix;
			}
		}
		return array_values( $prefixes );
	}

	/**
	 * @param array<string,string>                $replacements
	 * @param array{target?:string,after_id?:int} $cursor
	 * @param float                               $deadline microtime() after which the chunk stops; 0 = never.
	 * @return array{items:array<int,array<string,mixed>>,cursor:array{target:string,after_id:int},done:bool}
	 */
	private function scan_with_replacements( array $replacements, array $cursor, int $chunk_size, float $deadline = 0.0 ): array {
		$target_index = array_search( (string) ( $cursor['target'] ?? '' ), self::TARGETS, true );
		$target_index = false === $target_index ? 0 : (int) $target_index;
		$after_id     = max( 0, (int) ( $cursor['after_id'] ?? 0 ) );
		$items        = [];
		$scanned      = 0;
		$bytes        = 0;
		$stopped      = false;

		if ( [] === $replacements ) {
			return [
				'items'  => [],
				'cursor' => [ 'target' => self::TARGET_OPTIONS, 'after_id' => 0 ],
				'done'   => true,
			];
		}

		$needles   = array_keys( $replacements );
		$max_bytes = max( 65536, (int) apply_filters( 'smc__media_manager_rewrite_scan_max_bytes', self::MAX_CHUNK_BYTES ) );
		while ( $target_index < count( self::TARGETS ) && $scanned < $chunk_size && ! $stopped ) {
			$target    = self::TARGETS[ $target_index ];
			// One id search per chunk (it reads each window once); the rows themselves
			// are fetched a few at a time below.
			$found = $this->candidate_ids( $target, $needles, $after_id, $chunk_size - $scanned, $deadline );

			foreach ( array_chunk( $found['ids'], self::FETCH_BATCH ) as $id_batch ) {
				foreach ( $this->rows_by_ids( $target, $id_batch ) as $row ) {
					$after_id = $this->row_id( $target, $row );
					++$scanned;
					$item = $this->candidate_from_row( $target, $row, $replacements );
					if ( null !== $item ) {
						$items[] = $item;
						$bytes  += strlen( (string) $item['before_raw'] ) + strlen( (string) $item['after_raw'] );
					}
					if ( $bytes >= $max_bytes || ( $deadline > 0 && microtime( true ) >= $deadline ) ) {
						$stopped = true;
						break 2;
					}
				}
			}

			if ( $stopped ) {
				break;
			}
			// Nothing of this target is left unless the id list was cut at the
			// requested size; a window search that ran out of time resumes later.
			$after_id = max( $after_id, $found['scanned_to'] );
			if ( $found['exhausted'] ) {
				++$target_index;
				$after_id = 0;
			} elseif ( $deadline > 0 && microtime( true ) >= $deadline ) {
				$stopped = true;
			}
		}

		$done   = $target_index >= count( self::TARGETS );
		$target = $done ? self::TARGET_OPTIONS : self::TARGETS[ $target_index ];
		return [
			'items'  => $items,
			'cursor' => [ 'target' => $target, 'after_id' => $after_id ],
			'done'   => $done,
		];
	}

	/**
	 * Ids (ascending, after $after_id) of the rows of one target whose column
	 * contains any needle. The table is searched in windows of WINDOW_ROWS
	 * rows and the LIKE conditions in groups of NEEDLES_PER_QUERY, so no single
	 * query carries hundreds of OR'd conditions or reads the whole table.
	 *
	 * @param string[] $needles
	 * @return array{ids:int[],scanned_to:int,exhausted:bool} scanned_to is the
	 *         highest id the search is complete up to; exhausted means no
	 *         further row of the target can match.
	 */
	private function candidate_ids( string $target, array $needles, int $after_id, int $limit, float $deadline ): array {
		global $wpdb;
		[ $table, $column, $id_column ] = match ( $target ) {
			self::TARGET_POSTS    => [ $wpdb->posts, 'post_content', 'ID' ],
			self::TARGET_POSTMETA => [ $wpdb->postmeta, 'meta_value', 'meta_id' ],
			default               => [ $wpdb->options, 'option_value', 'option_id' ],
		};
		$needles = array_values( array_filter( array_unique( $needles ), static fn ( string $needle ): bool => '' !== $needle ) );
		$groups  = array_chunk( $needles, self::NEEDLES_PER_QUERY );
		$ids     = [];
		$low     = $after_id;

		while ( [] !== $groups ) {
			// Upper end of this window: the id WINDOW_ROWS rows further on (none: the tail).
			$high = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT {$id_column} FROM {$table} WHERE {$id_column} > %d ORDER BY {$id_column} ASC LIMIT 1 OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed identifiers.
					$low,
					self::WINDOW_ROWS - 1
				)
			);
			$bound  = null === $high ? '' : " AND {$id_column} <= " . (int) $high;

			$window = [];
			foreach ( $groups as $group ) {
				$likes = [];
				$args  = [ $low ];
				foreach ( $group as $needle ) {
					$likes[] = "{$column} LIKE %s";
					$args[]  = '%' . $wpdb->esc_like( $needle ) . '%';
				}
				$args[] = max( 1, $limit );
				$sql    = "SELECT {$id_column} FROM {$table} WHERE {$id_column} > %d{$bound} AND (" . implode( ' OR ', $likes ) . ") ORDER BY {$id_column} ASC LIMIT %d";
				foreach ( $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed identifiers; values are prepared.
					$window[ (int) $id ] = true;
				}
			}
			ksort( $window );
			foreach ( array_keys( $window ) as $id ) {
				$ids[] = $id;
			}
			// The first $limit of the union are right even when a group was cut at $limit.
			if ( count( $ids ) >= $limit ) {
				$ids = array_slice( $ids, 0, $limit );
				return [ 'ids' => $ids, 'scanned_to' => (int) end( $ids ), 'exhausted' => false ];
			}
			if ( null === $high ) {
				return [ 'ids' => $ids, 'scanned_to' => $low, 'exhausted' => true ];
			}
			$low = (int) $high;
			if ( $deadline > 0 && microtime( true ) >= $deadline ) {
				return [ 'ids' => $ids, 'scanned_to' => $low, 'exhausted' => false ];
			}
		}

		return [ 'ids' => [], 'scanned_to' => $low, 'exhausted' => true ];
	}

	/**
	 * Full rows for a few ids, in id order.
	 *
	 * @param int[] $ids
	 * @return object[]
	 */
	private function rows_by_ids( string $target, array $ids ): array {
		global $wpdb;
		if ( [] === $ids ) {
			return [];
		}
		$list = implode( ',', array_map( 'intval', $ids ) );
		return match ( $target ) {
			self::TARGET_POSTS    => $wpdb->get_results( "SELECT ID, post_title, post_content FROM {$wpdb->posts} WHERE ID IN ({$list}) ORDER BY ID ASC" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
			self::TARGET_POSTMETA => $wpdb->get_results( "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_id IN ({$list}) ORDER BY meta_id ASC" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::TARGET_OPTIONS  => $wpdb->get_results( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_id IN ({$list}) ORDER BY option_id ASC" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			default               => [],
		};
	}

	private function row_id( string $target, object $row ): int {
		return match ( $target ) {
			self::TARGET_POSTS    => (int) $row->ID,
			self::TARGET_POSTMETA => (int) $row->meta_id,
			self::TARGET_OPTIONS  => (int) $row->option_id,
			default               => 0,
		};
	}

	/** @param array<string,string> $replacements */
	private function candidate_from_row( string $target, object $row, array $replacements ): ?array {
		return match ( $target ) {
			self::TARGET_POSTS => $this->make_candidate(
				self::TARGET_POSTS,
				(int) $row->ID,
				(string) $row->post_title,
				(string) $row->post_content,
				(string) $row->post_content,
				$replacements
			),
			self::TARGET_POSTMETA => in_array( (string) $row->meta_key, self::MANAGED_ATTACHMENT_META_KEYS, true )
				? null
				: $this->make_candidate(
					self::TARGET_POSTMETA,
					(int) $row->meta_id,
					(string) $row->meta_key,
					(string) $row->meta_value,
					$this->unserialize_value( (string) $row->meta_value ),
					$replacements,
					[ 'post_id' => (int) $row->post_id ]
				),
			self::TARGET_OPTIONS => $this->make_candidate(
				self::TARGET_OPTIONS,
				(int) $row->option_id,
				(string) $row->option_name,
				(string) $row->option_value,
				$this->unserialize_value( (string) $row->option_value ),
				$replacements
			),
			default => null,
		};
	}

	/**
	 * @param mixed                $value        Core-API value before rewrite.
	 * @param array<string,string> $replacements Search => replacement.
	 * @param array<string,mixed>  $extra        Target identity fields.
	 * @return array<string,mixed>|null
	 */
	private function make_candidate(
		string $type,
		int $id,
		string $name,
		string $raw,
		mixed $value,
		array $replacements,
		array $extra = []
	): ?array {
		$result = $this->replacer->replace_value( $value, $replacements, $this->prefixes );
		if ( 0 === $result['count'] && ! $result['skipped'] ) {
			return null;
		}

		$round_trip = $this->encode_for_storage( $type, $value );
		$skipped    = (bool) $result['skipped'] || ! hash_equals( $raw, $round_trip );
		$reason     = '';
		if ( $result['skipped'] ) {
			$reason = 'opaque_value';
		} elseif ( $skipped ) {
			$reason = 'round_trip_mismatch';
		}

		return array_merge(
			[
				'type'         => $type,
				'id'           => $id,
				'name'         => $name,
				'before_raw'   => $raw,
				'after_raw'    => $this->encode_for_storage( $type, $result['value'] ),
				'replacements' => (int) $result['count'],
				'skipped'      => $skipped,
				'skip_reason'  => $reason,
			],
			$extra
		);
	}

	/**
	 * Like maybe_unserialize(), but never instantiates a class: objects come
	 * back as __PHP_Incomplete_Class, which serialize() writes out unchanged,
	 * so the round-trip check still decides whether the row is rewritable (an
	 * object the replacer cannot edit makes the row `opaque_value`, skipped).
	 * A value that does not unserialize is left as the plain string, which the
	 * round-trip check then compares byte for byte.
	 */
	private function unserialize_value( string $raw ): mixed {
		if ( ! is_serialized( $raw ) ) {
			return $raw;
		}
		$value = unserialize( trim( $raw ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- allowed_classes disabled; this replaces maybe_unserialize().
		return false === $value && 'b:0;' !== trim( $raw ) ? $raw : $value;
	}

	private function encode_for_storage( string $type, mixed $value ): string {
		if ( self::TARGET_POSTS === $type ) {
			return (string) $value;
		}
		return (string) maybe_serialize( $value );
	}

	/** @param object[] $mappings url_map rows. */
	private function fingerprint_for_mappings( array $mappings ): string {
		$rows = array_map(
			static fn ( object $row ): array => [
				'attachment_id' => (int) $row->attachment_id,
				'old_path'      => (string) $row->old_path,
				'new_path'      => (string) $row->new_path,
			],
			$mappings
		);
		$json = wp_json_encode( $rows );
		return hash( 'sha256', is_string( $json ) ? $json : '' );
	}
}
