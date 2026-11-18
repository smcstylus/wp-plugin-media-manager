<?php
/**
 * SMCStylus Media Manager – Custom capability definitions.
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

final class SMC__Capabilities {

	public const CAPS = [
		'smc__manage_media_folders',
		'smc__create_media_folders',
		'smc__rename_media_folders',
		'smc__delete_media_folders',
		'smc__move_media_files',
		'smc__bulk_move_media_files',
		'smc__rollback_media_operations',
		'smc__view_media_operation_logs',
		'smc__manage_media_manager_settings',
		'smc__regenerate_media_thumbnails',
		'smc__register_media_orphans',
	];

	/**
	 * Per-object check for operations on attachments: the plugin capability
	 * only says the user may use a feature, not that they may touch every
	 * attachment. Ids that are not posts are left to the caller to reject.
	 *
	 * @param int[] $attachment_ids
	 */
	public static function can_edit_attachments( array $attachment_ids ): bool {
		foreach ( $attachment_ids as $attachment_id ) {
			if ( get_post( (int) $attachment_id ) && ! current_user_can( 'edit_post', (int) $attachment_id ) ) {
				return false;
			}
		}
		return true;
	}

	public static function not_allowed_error(): \WP_Error {
		return new \WP_Error(
			'smc__insufficient_permissions',
			__( 'You are not allowed to do this with one or more of the selected items.', 'smcstylus-media-manager' )
		);
	}

	public static function add_to_administrator(): void {
		$role = get_role( 'administrator' );
		if ( ! $role ) {
			return;
		}
		foreach ( self::CAPS as $cap ) {
			$role->add_cap( $cap );
		}
	}

	public static function remove_from_all_roles(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( self::CAPS as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}
}
