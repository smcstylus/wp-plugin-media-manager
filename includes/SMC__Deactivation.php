<?php
/**
 * SMCStylus Media Manager – Plugin deactivation.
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

use SMC__Media_Manager\Folders\SMC__Reconciliation_Scheduler;
use SMC__Media_Manager\Settings\SMC__Settings;
use SMC__Media_Manager\Media\SMC__Thumbnail_Queue;

final class SMC__Deactivation {

	/** @param bool $network_wide True when the plugin is deactivated for the whole network. */
	public static function deactivate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			SMC__Network::for_each_site( [ self::class, 'clear_scheduled_hooks' ] );
			return;
		}
		self::clear_scheduled_hooks();
	}

	/** Remove every event the plugin scheduled on the current site. */
	public static function clear_scheduled_hooks(): void {
		foreach ( [ SMC__Reconciliation_Scheduler::NIGHTLY_HOOK, SMC__Reconciliation_Scheduler::CHUNK_HOOK, Operations\SMC__Batch_Runner::RUN_HOOK, SMC__Settings::CLEANUP_HOOK, SMC__Thumbnail_Queue::HOOK ] as $hook ) {
			wp_unschedule_hook( $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions(
				'',
				[],
				Operations\SMC__Batch_Runner::ACTION_SCHEDULER_GROUP
			);
		}
	}
}
