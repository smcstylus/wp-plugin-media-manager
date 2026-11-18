<?php
/**
 * SMCStylus Media Manager – Typed access and runtime wiring for the plugin's single settings option.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Settings;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Operations_Table;
use SMC__Media_Manager\Folders\SMC__Reconciliation;
use SMC__Media_Manager\Operations\SMC__Batch_Runner;
use SMC__Media_Manager\Rewrite\SMC__Url_Map_Repository;

/**
 * Typed access and runtime wiring for the plugin's single settings option.
 */
final class SMC__Settings {

	public const OPTION = 'smc__media_manager_settings';
	public const CLEANUP_HOOK = 'smc__media_manager_cleanup_redirects';

	public function __construct( private ?SMC__Url_Map_Repository $url_map = null, private ?SMC__Operations_Table $operations = null ) {
	}

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return [
			'uninstall_mode'                    => 'keep',
			'verification_level'                => 'balanced',
			'redirect_retention_days'           => 0,
			'operation_retention_days'          => 90,
			'batch_size'                        => 100,
			'modal_ui_enabled'                  => true,
			'wpml_move_translations_default'    => true,
			'image_output_format'               => 'original',
			'image_quality'                     => 82,
			'image_keep_original'               => true,
			'svg_enabled'                       => true,
			'regenerate_only_missing'           => true,
			'regenerate_delete_unregistered'    => false,
			'role_capabilities'                 => [],
		];
	}

	/** @return array<string, mixed> */
	public static function all(): array {
		$value = get_option( self::OPTION, [] );
		return array_merge( self::defaults(), is_array( $value ) ? $value : [] );
	}

	public static function get( string $key, mixed $fallback = null ): mixed {
		$settings = self::all();
		return $settings[ $key ] ?? $fallback;
	}

	public static function ensure_defaults(): void {
		$current = get_option( self::OPTION, [] );
		$current = is_array( $current ) ? $current : [];
		$merged  = array_merge( self::defaults(), $current );
		if ( $merged !== $current ) {
			update_option( self::OPTION, $merged, true );
		}
	}

	/** @param mixed $input Raw Settings API value. */
	public static function sanitize( mixed $input ): array {
		$input = is_array( $input ) ? $input : [];

		$roles = [];
		foreach ( (array) ( $input['role_capabilities'] ?? [] ) as $role => $caps ) {
			$role = sanitize_key( (string) $role );
			if ( 'administrator' === $role || ! get_role( $role ) || ! is_array( $caps ) ) {
				continue;
			}
			$roles[ $role ] = array_values( array_intersect(
				array_map( 'sanitize_key', array_keys( array_filter( $caps ) ) ),
				\SMC__Media_Manager\Security\SMC__Capabilities::CAPS
			) );
		}

		$result = [
			'uninstall_mode'                 => in_array( $input['uninstall_mode'] ?? '', [ 'keep', 'remove_all' ], true )
				? (string) $input['uninstall_mode']
				: 'keep',
			'verification_level'             => in_array( $input['verification_level'] ?? '', [ 'size', 'balanced', 'full' ], true )
				? (string) $input['verification_level']
				: 'balanced',
			'redirect_retention_days'        => min( 3650, max( 0, absint( $input['redirect_retention_days'] ?? 0 ) ) ),
			'operation_retention_days'       => min( 3650, max( 0, absint( $input['operation_retention_days'] ?? 90 ) ) ),
			'batch_size'                     => min( SMC__Batch_Runner::MAX_BATCH_SIZE, max( 1, absint( $input['batch_size'] ?? 100 ) ) ),
			'modal_ui_enabled'               => ! empty( $input['modal_ui_enabled'] ),
			'wpml_move_translations_default' => ! empty( $input['wpml_move_translations_default'] ),
			'image_output_format'            => in_array( $input['image_output_format'] ?? '', [ 'original', 'jpeg', 'png', 'webp', 'avif' ], true )
				? (string) $input['image_output_format']
				: 'original',
			'image_quality'                  => min( 100, max( 1, absint( $input['image_quality'] ?? 82 ) ) ),
			'image_keep_original'            => ! empty( $input['image_keep_original'] ),
			'svg_enabled'                    => ! empty( $input['svg_enabled'] ),
			'regenerate_only_missing'        => ! empty( $input['regenerate_only_missing'] ),
			'regenerate_delete_unregistered' => ! empty( $input['regenerate_delete_unregistered'] ),
			'role_capabilities'              => $roles,
		];

		// A user who only holds the plugin's settings capability (see the option_page_capability filter) must not change
		// the admin-level settings: who gets which capability, what the uninstall deletes, retention and the
		// destructive/unsafe switches. Those keep their stored values unless the saving user can manage_options.
		if ( is_user_logged_in() && ! current_user_can( 'manage_options' ) ) {
			$stored = get_option( self::OPTION, [] );
			$stored = is_array( $stored ) ? $stored : [];
			foreach ( [ 'role_capabilities', 'uninstall_mode', 'redirect_retention_days', 'operation_retention_days', 'regenerate_delete_unregistered', 'svg_enabled' ] as $key ) {
				if ( array_key_exists( $key, $stored ) ) {
					$result[ $key ] = $stored[ $key ];
				}
			}
		}

		return $result;
	}

	public function register(): void {
		add_filter( 'smc__media_manager_runner_batch_size', [ $this, 'runner_batch_size' ] );
		add_action( self::CLEANUP_HOOK, [ $this, 'cleanup_redirects' ] );
		add_action( 'init', [ $this, 'ensure_cleanup_scheduled' ] );
	}

	public function runner_batch_size(): int {
		return (int) self::get( 'batch_size', 100 );
	}

	public function ensure_cleanup_scheduled(): void {
		if ( false === wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	public function cleanup_redirects(): void {
		$days = (int) self::get( 'redirect_retention_days', 0 );
		if ( $days > 0 && null !== $this->url_map ) {
			$this->url_map->prune_older_than( $days );
		}
		$this->purge_operations();
	}

	/** Nightly retention of finished operations (setting `operation_retention_days`, 0 = keep). */
	public function purge_operations(): int {
		$days = (int) self::get( 'operation_retention_days', 90 );
		if ( $days <= 0 || null === $this->operations ) {
			return 0;
		}
		$report = get_option( SMC__Reconciliation::LAST_REPORT_OPTION, [] );
		return $this->operations->purge_finished( $days, is_array( $report ) ? (string) ( $report['operation_id'] ?? '' ) : '' );
	}
}
