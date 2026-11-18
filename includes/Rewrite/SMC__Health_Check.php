<?php
/**
 * SMCStylus Media Manager – Loopback probe of the 404 to 301 safety net that every move operation depends on.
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
 * Loopback probe of the 404→301 net — the gate every move operation stands
 * behind (spec decision #7).
 *
 * A move is only safe when a request for the OLD path of a moved file
 * actually reaches our redirect handler. On servers where the web server
 * answers missing static files itself (nginx `try_files` without the WP
 * fallback, aggressive CDN 404s), the net silently does not exist — so the
 * verdict must be earned, never assumed: `green` only when a probe request
 * provably round-tripped through the redirect handler as a 301 pointing at
 * the mapped target.
 *
 * Probe lifecycle (cleanup runs on EVERY verdict path):
 *  1. write a tiny real PNG target file into the uploads root;
 *  2. record a sentinel url-map row: random missing name → target;
 *  3. GET uploads_baseurl/sentinel with redirection:0 (we must SEE the 301,
 *     not follow it);
 *  4. delete the sentinel row and the target file;
 *  5. evaluate: 301 + Location ending in the target path → green, anything
 *     else (200/404/timeout/foreign redirect) → red with a translated,
 *     path-free detail.
 *
 * The verdict persists to the `smc__media_manager_health_check` option
 * (autoload false — it is read on demand, not on every request). `unknown`
 * (option absent or malformed) gates moves exactly like `red`.
 */
final class SMC__Health_Check {

	public const OPTION = 'smc__media_manager_health_check';

	private const TARGET_FILENAME = 'smc__media_manager-probe-target.png';

	/** Smallest valid PNG: 1×1 transparent pixel — real image bytes, base64. */
	private const PROBE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

	public function __construct( private SMC__Url_Map_Repository $map ) {
	}

	public function register(): void {
		// Settings changes re-probe (per spec): accepted_args 0 — run_probe()
		// takes none of the update_option hook's arguments.
		add_action( 'update_option_smc__media_manager_settings', [ $this, 'run_scheduled_probe' ], 10, 0 );
	}

	public function run_scheduled_probe(): void {
		$this->run_probe();
	}

	/**
	 * Run the loopback probe and persist the verdict.
	 *
	 * @return array{status: string, checked_at: int, detail: string}
	 */
	public function run_probe(): array {
		$uploads    = wp_upload_dir();
		$target_rel = self::TARGET_FILENAME;
		$target_abs = trailingslashit( (string) $uploads['basedir'] ) . $target_rel;
		wp_mkdir_p( (string) $uploads['basedir'] );
		file_put_contents( $target_abs, base64_decode( self::PROBE_PNG_BASE64 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode 

		$sentinel = 'smc__media_manager-probe-' . wp_generate_uuid4() . '.png';
		$this->map->record( 0, $sentinel, $target_rel );

		// redirection:0 — the 301 itself is the evidence; following it would
		// hide who answered. NOTE: loopback TLS trust for local development
		// setups belongs in the environment (for example a mu-plugin or CA
		// bundle); never hardcode `sslverify => false` here.
		$response = wp_remote_get(
			(string) $uploads['baseurl'] . '/' . $sentinel,
			[
				'redirection' => 0,
				'timeout'     => 5,
			]
		);

		// Cleanup BEFORE evaluation so every verdict path — green, red,
		// transport error — leaves no sentinel row and no probe file behind.
		$this->map->delete_for_paths( [ $sentinel ] );
		if ( file_exists( $target_abs ) ) {
			unlink( $target_abs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}

		$result = $this->evaluate( $response, $target_rel );
		update_option( self::OPTION, $result, false );
		return $result;
	}

	/** `green` | `red` | `unknown` (option absent or malformed). */
	public function status(): string {
		$value = get_option( self::OPTION );
		if ( ! is_array( $value ) || ! isset( $value['status'] ) ) {
			return 'unknown';
		}
		$status = (string) $value['status'];
		return in_array( $status, [ 'green', 'red' ], true ) ? $status : 'unknown';
	}

	/** Only an earned `green` passes — `unknown` blocks moves like `red`. */
	public function is_green(): bool {
		return 'green' === $this->status();
	}

	/**
	 * Turn the raw HTTP outcome into a persisted verdict. Details are
	 * translated and never contain server paths.
	 *
	 * @param array|\WP_Error $response wp_remote_get() result.
	 * @return array{status: string, checked_at: int, detail: string}
	 */
	private function evaluate( $response, string $target_rel ): array {
		$checked_at = time();

		if ( is_wp_error( $response ) ) {
			return [
				'status'     => 'red',
				'checked_at' => $checked_at,
				'detail'     => sprintf(
					/* translators: %s: HTTP transport error message. */
					__( 'The loopback probe request failed: %s', 'smcstylus-media-manager' ),
					$response->get_error_message()
				),
			];
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( is_array( $location ) ) {
			$location = (string) end( $location ); // Multiple Location headers: the last one wins.
		}
		$location = (string) $location;

		if ( 301 === $code && str_ends_with( $location, '/' . $target_rel ) ) {
			return [
				'status'     => 'green',
				'checked_at' => $checked_at,
				'detail'     => __( 'The 404→301 redirect net answered the probe correctly.', 'smcstylus-media-manager' ),
			];
		}

		if ( 301 === $code ) {
			return [
				'status'     => 'red',
				'checked_at' => $checked_at,
				'detail'     => __( 'A permanent redirect was returned, but it did not point at the probe target — another redirect layer answered instead of the media manager.', 'smcstylus-media-manager' ),
			];
		}

		return [
			'status'     => 'red',
			'checked_at' => $checked_at,
			'detail'     => sprintf(
				/* translators: %d: HTTP status code the probe received. */
				__( 'Requests for missing upload files do not reach the redirect handler (HTTP %d) — the web server answers them directly, so old URLs would break after a move.', 'smcstylus-media-manager' ),
				$code
			),
		];
	}
}
