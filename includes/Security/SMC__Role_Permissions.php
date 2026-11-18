<?php
/**
 * SMCStylus Media Manager – Applies the settings role/capability matrix.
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

use SMC__Media_Manager\Folders\SMC__Reconciliation_Scheduler;
use SMC__Media_Manager\Settings\SMC__Settings;

/**
 * Applies the settings role/capability matrix.
 *
 * Capabilities live in the roles option, so granting them is a database write
 * per capability and role: it happens when the capability list changes (this
 * option holds a hash of it), on activation and when the matrix is saved, not
 * on every request.
 */
final class SMC__Role_Permissions {

	public const VERSION_OPTION = 'smc__media_manager_caps_version';

	public function register(): void {
		self::ensure_administrator();
		add_action( 'update_option_' . SMC__Settings::OPTION, [ $this, 'settings_updated' ], 10, 2 );
	}

	/** Hash of the capability list: changes when a release adds or renames a capability. */
	public static function matrix_version(): string {
		return md5( implode( ',', SMC__Capabilities::CAPS ) );
	}

	/**
	 * Give the administrator role every capability, once per matrix version.
	 * ponytail: a role editor that strips the capabilities is only undone by
	 * re-activating the plugin or changing the capability list.
	 */
	public static function ensure_administrator(): void {
		if ( self::matrix_version() === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		SMC__Capabilities::add_to_administrator();
		update_option( self::VERSION_OPTION, self::matrix_version(), true );
		// The settings and the reconciliation status are read on every request,
		// so they are autoloaded; installs from before 1.3.0 stored them as 'no'.
		foreach ( [ SMC__Settings::OPTION, SMC__Reconciliation_Scheduler::STATUS_OPTION ] as $option ) {
			if ( false !== get_option( $option, false ) ) {
				wp_set_option_autoload( $option, true );
			}
		}
	}

	public function settings_updated( mixed $old_value, mixed $new_value ): void {
		unset( $old_value );
		$this->apply( is_array( $new_value['role_capabilities'] ?? null ) ? $new_value['role_capabilities'] : [] );
	}

	/** @param array<string,string[]> $matrix */
	public function apply( array $matrix ): void {
		foreach ( wp_roles()->role_objects as $slug => $role ) {
			if ( 'administrator' === $slug ) {
				foreach ( SMC__Capabilities::CAPS as $cap ) {
					$role->add_cap( $cap );
				}
				continue;
			}
			$enabled = array_flip( is_array( $matrix[ $slug ] ?? null ) ? $matrix[ $slug ] : [] );
			foreach ( SMC__Capabilities::CAPS as $cap ) {
				isset( $enabled[ $cap ] ) ? $role->add_cap( $cap ) : $role->remove_cap( $cap );
			}
		}
	}
}
