<?php
/**
 * SMCStylus Media Manager – Keeps the items index in sync with the attachment lifecycle: add_attachment → index, delete_attachment → forget.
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

use SMC__Media_Manager\Database\SMC__Items_Table;

/**
 * Keeps the items index in sync with the attachment lifecycle:
 * add_attachment → index, delete_attachment → forget. Every change funnels
 * through the `smc__media_manager_tree_changed` invalidation action so
 * cached tree counts never go stale.
 */
final class SMC__Attachment_Indexer {

	public function __construct(
		private SMC__Items_Table $items,
		private SMC__Folder_Resolver $resolver
	) {
	}

	public function register(): void {
		// Priority 20: after core has written `_wp_attached_file` (and after
		// any priority-10 plugin that rewrites the upload location).
		add_action( 'add_attachment', [ $this, 'index' ], 20 );
		add_action( 'delete_attachment', [ $this, 'remove' ] );
		// WPML fires this after duplicating an attachment for a translation.
		// Safe no-op when WPML is absent: the hook simply never fires.
		add_action( 'wpml_media_create_duplicate_attachment', [ $this, 'index_duplicate' ], 10, 2 );
	}

	public function index( int $attachment_id ): void {
		$attached_file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$this->items->set( $attachment_id, $this->resolver->folder_id_for_attached_file( $attached_file ) );
		do_action( 'smc__media_manager_tree_changed' );
	}

	public function remove( int $attachment_id ): void {
		$this->items->delete( $attachment_id );
		do_action( 'smc__media_manager_tree_changed' );
	}

	/** WPML duplicate: the copy shares the original's physical file. */
	public function index_duplicate( int $original_id, int $duplicate_id ): void {
		unset( $original_id );
		$this->index( $duplicate_id );
	}
}
