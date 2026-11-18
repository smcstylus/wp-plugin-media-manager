<?php
/**
 * SMCStylus Media Manager – The single translator from the folder query var to SQL.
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

use SMC__Media_Manager\Database\SMC__Schema;
use SMC__Media_Manager\Folders\SMC__Folder_Repository;

/**
 * The single translator from the folder query var to SQL. One posts_clauses
 * JOIN against the items table serves every attachment surface: the grid and
 * the media modal (ajax_query_attachments_args), the list table
 * (pre_get_posts on upload.php), and REST (/wp/v2/media).
 *
 * Filtering is a convenience, never a security boundary: malformed params
 * fail open to "all". Capability checks live on the REST/admin surfaces.
 */
final class SMC__Attachment_Query_Filter {

	public const QUERY_VAR = 'smc__media_manager_folder';

	public function __construct( private SMC__Folder_Repository $folders ) {
	}

	public function register(): void {
		add_filter( 'ajax_query_attachments_args', [ $this, 'filter_ajax_query_args' ] );
		add_action( 'pre_get_posts', [ $this, 'filter_list_mode_query' ] );
		add_filter( 'posts_clauses', [ $this, 'filter_posts_clauses' ], 10, 2 );
		add_filter( 'rest_attachment_collection_params', [ $this, 'register_rest_param' ] );
		add_filter( 'rest_attachment_query', [ $this, 'filter_rest_query' ], 10, 2 );
	}

	/**
	 * Parse the raw folder param into a filter spec, or null for "no filtering"
	 * (absent, '', '-1'/-1, or anything malformed — fail open).
	 *
	 * Accepted: `0` (Root), `N` (exact folder), `'N:recursive'` (folder + descendants).
	 *
	 * @param mixed $raw Raw query var value.
	 * @return array{recursive: bool, folder_id: int}|null
	 */
	public static function parse_folder_param( mixed $raw ): ?array {
		if ( ! is_scalar( $raw ) ) {
			return null;
		}
		$value = (string) $raw;
		if ( '' === $value || '-1' === $value ) {
			return null;
		}
		if ( 1 !== preg_match( '/^(\d+)(:recursive)?$/', $value, $matches ) ) {
			return null;
		}
		return [
			'recursive' => isset( $matches[2] ),
			'folder_id' => (int) $matches[1],
		];
	}

	/**
	 * Grid mode + media modal: pass the folder param from the AJAX payload
	 * through as a WP_Query var (consumed by filter_posts_clauses).
	 *
	 * @param array<string, mixed> $args WP_Query args for query-attachments.
	 * @return array<string, mixed>
	 */
	public function filter_ajax_query_args( array $args ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only convenience filter; core verifies the query-attachments nonce.
		if ( isset( $_REQUEST['query'][ self::QUERY_VAR ] ) && is_scalar( $_REQUEST['query'][ self::QUERY_VAR ] ) ) {
			$args[ self::QUERY_VAR ] = sanitize_text_field( wp_unslash( (string) $_REQUEST['query'][ self::QUERY_VAR ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter of the Media Library list.
		}
		return $args;
	}

	/**
	 * List mode: copy ?smc__media_manager_folder from upload.php's URL into
	 * the main query's vars (consumed by filter_posts_clauses).
	 */
	public function filter_list_mode_query( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || 'attachment' !== $query->get( 'post_type' ) ) {
			return;
		}
		if ( ! function_exists( 'get_current_screen' ) || 'upload' !== get_current_screen()?->id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only convenience filter on an admin listing URL.
		if ( isset( $_GET[ self::QUERY_VAR ] ) && is_scalar( $_GET[ self::QUERY_VAR ] ) ) {
			$query->set( self::QUERY_VAR, sanitize_text_field( wp_unslash( (string) $_GET[ self::QUERY_VAR ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter of the Media Library list.
		}
	}

	/**
	 * The one translation point: query var → INNER JOIN on the items table.
	 * Keyed off the query object's OWN var — safe for nested/multiple queries.
	 *
	 * @param array<string, string> $clauses SQL clauses.
	 * @param \WP_Query             $query   The query being built.
	 * @return array<string, string>
	 */
	public function filter_posts_clauses( array $clauses, \WP_Query $query ): array {
		$parsed = self::parse_folder_param( $query->get( self::QUERY_VAR, null ) );
		if ( null === $parsed ) {
			return $clauses;
		}
		// Idempotency guard: the booted instance AND a test-constructed instance
		// may both be hooked; the JOIN must be emitted exactly once per query.
		if ( str_contains( $clauses['join'], 'smc__mm_items' ) ) {
			return $clauses;
		}
		global $wpdb;
		$ids = [ $parsed['folder_id'] ];
		if ( $parsed['recursive'] ) {
			$ids = array_merge( $ids, $this->folders->descendant_ids( $parsed['folder_id'] ) );
		}
		$ids_sql = implode( ',', array_map( 'intval', $ids ) );
		$items   = SMC__Schema::items_table();
		$clauses['join']  .= " INNER JOIN $items AS smc__mm_items ON smc__mm_items.attachment_id = {$wpdb->posts}.ID";
		$clauses['where'] .= " AND smc__mm_items.folder_id IN ($ids_sql)"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids_sql is int-cast and imploded above.
		return $clauses;
	}

	/**
	 * REST: declare the collection param on /wp/v2/media (string because of
	 * the ':recursive' suffix).
	 *
	 * @param array<string, array<string, mixed>> $params Collection params.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_rest_param( array $params ): array {
		$params[ self::QUERY_VAR ] = [
			'type'              => 'string',
			'description'       => __( 'Limit results to attachments in a media manager folder. Accepts a folder id (0 = Root), or "id:recursive" to include descendants.', 'smcstylus-media-manager' ),
			'sanitize_callback' => 'sanitize_text_field',
		];
		return $params;
	}

	/**
	 * REST: copy the request param into the WP_Query args (consumed by
	 * filter_posts_clauses).
	 *
	 * @param array<string, mixed> $args    WP_Query args.
	 * @param \WP_REST_Request     $request The current REST request.
	 * @return array<string, mixed>
	 */
	public function filter_rest_query( array $args, \WP_REST_Request $request ): array {
		$raw = $request->get_param( self::QUERY_VAR );
		if ( is_scalar( $raw ) ) {
			$args[ self::QUERY_VAR ] = (string) $raw;
		}
		return $args;
	}
}
