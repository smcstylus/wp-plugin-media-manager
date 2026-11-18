<?php
/**
 * SMCStylus Media Manager – 404→301 safety net: front-end requests for a vacated uploads path are permanently redirected to where the file lives now (via the url map).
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
 * 404→301 safety net: front-end requests for a vacated uploads path are
 * permanently redirected to where the file lives now (via the url map).
 *
 * Runs on EVERY front-end 404, so cost discipline is the design driver —
 * a strict triple guard, cheapest first:
 *  1. is_404()                — in-memory check, zero queries;
 *  2. uploads-path prefix     — string compare against the request path,
 *                               zero queries (uploads baseurl comes from
 *                               autoloaded options, no dir creation);
 *  3. negative cache → lookup — only a 404 UNDER uploads pays the transient
 *                               check; only an uncached one pays lookup().
 *
 * Unmapped misses are negative-cached for 5 minutes so hammering a dead
 * URL costs one url-map query per window, not one per request. On a hit,
 * the redirect is counted (record_hit) and served as a 301. wp_redirect()
 * returning false (a 'wp_redirect' filter canceled the location — how the
 * tests capture it) returns without exit; the real path exits.
 */
final class SMC__Redirect_Handler {

	public function __construct( private SMC__Url_Map_Repository $map ) {
	}

	public function register(): void {
		// Priority 5: ahead of canonical/redirect noise at the default 10.
		add_action( 'template_redirect', [ $this, 'maybe_redirect' ], 5 );
	}

	public function maybe_redirect(): void {
		// Guard 1 — front-end 404 only (zero queries).
		if ( ! is_404() ) {
			return;
		}

		// Guard 2 — request path must sit under the uploads base path
		// (zero queries: string work on autoloaded option values only).
		$uploads   = wp_get_upload_dir();
		$base_path = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
		// Query string stripped via PHP_URL_PATH; decode AFTER parsing so an
		// encoded '?' or '#' inside a filename cannot truncate the path.
		$request_uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$request_path = rawurldecode( (string) wp_parse_url( $request_uri, PHP_URL_PATH ) );
		$prefix       = $base_path . '/';
		if ( '' === $base_path || ! str_starts_with( $request_path, $prefix ) ) {
			return;
		}
		$rel = substr( $request_path, strlen( $prefix ) );
		if ( '' === $rel ) {
			return;
		}

		// Guard 3 — negative cache first: a cached miss never hits the map.
		$miss_key = 'smc__media_manager_url_miss_' . md5( $rel );
		if ( false !== wp_cache_get( $miss_key, 'smc__media_manager' ) ) {
			return;
		}

		$new_path = $this->map->lookup( $rel );
		if ( null === $new_path ) {
			// Object cache only: a transient would add two options rows per unique 404 (a flood of random
			// URLs would fill wp_options). Without a persistent cache the indexed lookup is cheap anyway.
			wp_cache_set( $miss_key, 1, 'smc__media_manager', 5 * MINUTE_IN_SECONDS );
			return;
		}

		$this->map->record_hit( $rel );
		// The path is stored decoded: encode each segment so a legacy file name with '#', '?', '%' or a space cannot turn into a different URL.
		$new_url = $uploads['baseurl'] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $new_path ) ) );
		if ( ! headers_sent() ) {
			// Bounded cache: after a rollback removes the mapping, browsers and CDNs must stop sending the old URL on.
			header( 'Cache-Control: public, max-age=86400' );
		}
		if ( ! wp_safe_redirect( $new_url, 301 ) ) {
			return; // A redirect filter canceled it (tests do) — no exit.
		}
		exit;
	}
}
