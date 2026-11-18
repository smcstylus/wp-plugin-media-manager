<?php
/**
 * SMCStylus Media Manager – Plugin activation.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager;

defined( 'ABSPATH' ) || exit;

use SMC__Media_Manager\Database\SMC__Schema;
use SMC__Media_Manager\Folders\SMC__Reconciliation_Scheduler;
use SMC__Media_Manager\Security\SMC__Capabilities;
use SMC__Media_Manager\Security\SMC__Role_Permissions;
use SMC__Media_Manager\Settings\SMC__Settings;

final class SMC__Activation {

	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			SMC__Network::for_each_site( [ self::class, 'activate_single_site' ] );
			return;
		}
		self::activate_single_site();
	}

	public static function activate_single_site(): void {
		SMC__Schema::install();
		SMC__Capabilities::add_to_administrator();
		update_option( SMC__Role_Permissions::VERSION_OPTION, SMC__Role_Permissions::matrix_version(), true );
		add_option( SMC__Settings::OPTION, SMC__Settings::defaults(), '', true );
		SMC__Settings::ensure_defaults();
		add_option( 'smc__media_manager_tree_version', 1, '', false );
		// Seed the health check as 'unknown' — the probe is NOT run here
		// (loopback during activation is fragile); the first plan_move or a
		// settings save triggers it, and 'unknown' blocks moves like 'red'.
		update_option( 'smc__media_manager_health_check', [ 'status' => 'unknown', 'checked_at' => 0, 'detail' => '' ], false );
		SMC__Reconciliation_Scheduler::activate();
		// NO synchronous media scan here (spec 12.20): sync is explicit.
	}
}
