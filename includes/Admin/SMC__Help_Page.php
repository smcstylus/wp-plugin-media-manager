<?php
/**
 * SMCStylus Media Manager – Read-only Help/API reference under Media.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 * @package   SMCStylusMediaManager
 */

declare( strict_types=1 );

namespace SMC__Media_Manager\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only Help/API reference under Media.
 */
final class SMC__Help_Page {

	private const SLUG = 'smc__media-manager-help';

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
	}

	public function register_menu(): void {
		add_submenu_page(
			'upload.php',
			__( 'SMCStylus Media Manager Help', 'smcstylus-media-manager' ),
			__( 'Media Manager Help', 'smcstylus-media-manager' ),
			'upload_files',
			self::SLUG,
			[ $this, 'render' ]
		);
	}

	public function render(): void {
		?>
		<div class="wrap smc__media-manager-help">
			<h1><?php echo esc_html__( 'SMCStylus Media Manager', 'smcstylus-media-manager' ); ?></h1>

			<h2><?php echo esc_html__( 'About', 'smcstylus-media-manager' ); ?></h2>
			<table class="widefat striped" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Version', 'smcstylus-media-manager' ); ?></th>
						<td><?php echo esc_html( SMC__MEDIA_MANAGER_VERSION ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Author', 'smcstylus-media-manager' ); ?></th>
						<td><?php echo esc_html( 'Mihai Calin SIMION' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Website', 'smcstylus-media-manager' ); ?></th>
						<td><a href="<?php echo esc_url( 'https://smcstylus.com' ); ?>"><?php echo esc_html( 'https://smcstylus.com' ); ?></a></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Support', 'smcstylus-media-manager' ); ?></th>
						<td><a href="<?php echo esc_url( 'mailto:simion.mihai.calin@gmail.com' ); ?>"><?php echo esc_html( 'simion.mihai.calin@gmail.com' ); ?></a></td>
					</tr>
				</tbody>
			</table>
			<p>
				<?php
				echo esc_html__(
					'Provides physical media folder management under the WordPress uploads directory, Magento-style, with indexed folder filtering, upload routing, journaled moves, rollback, and URL redirects for moved media.',
					'smcstylus-media-manager'
				);
				?>
			</p>

			<h2><?php echo esc_html__( 'Shortcuts', 'smcstylus-media-manager' ); ?></h2>
			<ul>
				<li><?php echo esc_html__( 'Media Library: use the folder sidebar for filtering, drag-and-drop moves, and operation progress.', 'smcstylus-media-manager' ); ?></li>
				<li><?php echo esc_html__( 'List view: use the folder filter dropdown and the Move to folder bulk action.', 'smcstylus-media-manager' ); ?></li>
				<li><?php echo esc_html__( 'Upload destination: select a folder before uploading; without a selection, WordPress uses its normal uploads destination.', 'smcstylus-media-manager' ); ?></li>
				<li><?php echo esc_html__( 'Media Manager Settings: configure operations, upload processing, SVG support, thumbnail defaults, and uninstall behavior.', 'smcstylus-media-manager' ); ?></li>
				<li><?php echo esc_html__( 'Regenerate Thumbnails: rebuild all images or only selected Media Library attachments with resumable progress.', 'smcstylus-media-manager' ); ?></li>
			</ul>

			<?php $this->render_workflows(); ?>

			<h2><?php echo esc_html__( 'API for developers', 'smcstylus-media-manager' ); ?></h2>
			<?php $this->render_reference_tables(); ?>
		</div>
		<?php
	}

	private function render_workflows(): void {
		?>
		<h2><?php echo esc_html__( 'Scan library', 'smcstylus-media-manager' ); ?></h2>
		<p>
			<?php
			echo esc_html__(
				'Scan library discovers upload directories, refreshes attachment-to-folder assignments, and creates a reconciliation report for missing or unregistered files. It does not move or delete media files.',
				'smcstylus-media-manager'
			);
			?>
		</p>

		<h2><?php echo esc_html__( 'Operations and recovery', 'smcstylus-media-manager' ); ?></h2>
		<ul>
			<li><?php echo esc_html__( 'Moves and non-empty folder renames are journaled operations with persistent progress.', 'smcstylus-media-manager' ); ?></li>
			<li><?php echo esc_html__( 'Cancel stops unclaimed work; completed rows remain recorded and can be rolled back.', 'smcstylus-media-manager' ); ?></li>
			<li><?php echo esc_html__( 'Resume continues pending or interrupted work from its journal instead of starting over.', 'smcstylus-media-manager' ); ?></li>
			<li><?php echo esc_html__( 'Rollback restores supported completed operations from their recorded pre-change state.', 'smcstylus-media-manager' ); ?></li>
			<li><?php echo esc_html__( 'Download CSV exports the latest reconciliation findings for operational review.', 'smcstylus-media-manager' ); ?></li>
		</ul>

		<h2><?php echo esc_html__( 'Image uploads', 'smcstylus-media-manager' ); ?></h2>
		<ul>
			<li><?php echo esc_html__( 'Raster uploads can keep their format or be converted to JPEG, PNG, WebP, or AVIF, subject to server image-library support.', 'smcstylus-media-manager' ); ?></li>
			<li><?php echo esc_html__( 'Quality is applied during upload processing; the optional recovery copy preserves the uploaded source beside the processed file.', 'smcstylus-media-manager' ); ?></li>
			<li><?php echo esc_html__( 'SVG uploads pass through a strict sanitizer that removes scripts, event handlers, external references, and unsupported markup.', 'smcstylus-media-manager' ); ?></li>
		</ul>

		<h2><?php echo esc_html__( 'Regenerate Thumbnails', 'smcstylus-media-manager' ); ?></h2>
		<p>
			<?php
			echo esc_html__(
				'The built-in tool uses the image sizes registered by WordPress and the active theme/plugins. It supports individual, bulk-selected, or full-library runs, missing-or-changed-only mode, pause, resume, cancel, and interrupted-run recovery.',
				'smcstylus-media-manager'
			);
			?>
		</p>
		<?php
	}

	private function render_reference_tables(): void {
		$reference = $this->api_reference();
		$this->render_table(
			__( 'REST API', 'smcstylus-media-manager' ),
			[ __( 'Method', 'smcstylus-media-manager' ), __( 'Path', 'smcstylus-media-manager' ), __( 'Capability', 'smcstylus-media-manager' ), __( 'Purpose', 'smcstylus-media-manager' ) ],
			$reference['rest']
		);
		$this->render_table(
			__( 'WP-CLI', 'smcstylus-media-manager' ),
			[ __( 'Command', 'smcstylus-media-manager' ), __( 'Purpose', 'smcstylus-media-manager' ) ],
			$reference['cli']
		);
		$this->render_table(
			__( 'Filters', 'smcstylus-media-manager' ),
			[ __( 'Filter', 'smcstylus-media-manager' ), __( 'Purpose', 'smcstylus-media-manager' ) ],
			$reference['filters']
		);
		$this->render_table(
			__( 'Actions', 'smcstylus-media-manager' ),
			[ __( 'Action', 'smcstylus-media-manager' ), __( 'Purpose', 'smcstylus-media-manager' ) ],
			$reference['actions']
		);
		?>
		<p>
			<?php
			echo esc_html__(
				'REST requests use the WordPress REST cookie and nonce flow; send X-WP-Nonce or use apiFetch in authenticated admin screens.',
				'smcstylus-media-manager'
			);
			?>
		</p>
		<?php
	}

	/**
	 * @param string[]                $headers Table headers.
	 * @param array<int, string[]>    $rows    Escaped at output time.
	 */
	private function render_table( string $title, array $headers, array $rows ): void {
		echo '<h3>' . esc_html( $title ) . '</h3>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $headers as $header ) {
			echo '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( $row as $cell ) {
				echo '<td><code>' . esc_html( $cell ) . '</code></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private function api_reference(): array {
		return [
			'rest'    => [
				[ 'GET', '/smcstylus-media-manager/v1/folders', 'upload_files', __( 'Read the folder tree.', 'smcstylus-media-manager' ) ],
				[ 'POST', '/smcstylus-media-manager/v1/folders', 'smc__create_media_folders', __( 'Create a folder.', 'smcstylus-media-manager' ) ],
				[ 'PATCH', '/smcstylus-media-manager/v1/folders/{id}', 'smc__rename_media_folders', __( 'Rename a folder; non-empty folders become operations.', 'smcstylus-media-manager' ) ],
				[ 'DELETE', '/smcstylus-media-manager/v1/folders/{id}', 'smc__delete_media_folders', __( 'Delete an empty folder.', 'smcstylus-media-manager' ) ],
				[ 'POST', '/smcstylus-media-manager/v1/sync', 'smc__manage_media_folders', __( 'Run one directory, attachment, or reconciliation sync chunk.', 'smcstylus-media-manager' ) ],
				[ 'POST', '/smcstylus-media-manager/v1/attachments/move', 'smc__move_media_files', __( 'Plan an attachment move operation.', 'smcstylus-media-manager' ) ],
				[ 'POST', '/smcstylus-media-manager/v1/attachments/bulk-move', 'smc__bulk_move_media_files', __( 'Plan a bulk move operation.', 'smcstylus-media-manager' ) ],
				[ 'GET', '/smcstylus-media-manager/v1/operations', 'smc__view_media_operation_logs', __( 'List recent operations.', 'smcstylus-media-manager' ) ],
				[ 'GET', '/smcstylus-media-manager/v1/operations/{id}', 'smc__view_media_operation_logs', __( 'Read operation status and journal rows.', 'smcstylus-media-manager' ) ],
				[ 'POST', '/smcstylus-media-manager/v1/operations/{id}/run', 'smc__move_media_files', __( 'Drive the next operation batch.', 'smcstylus-media-manager' ) ],
				[ 'POST', '/smcstylus-media-manager/v1/operations/{id}/cancel', 'smc__bulk_move_media_files', __( 'Cancel a running bulk move or reference rewrite safely.', 'smcstylus-media-manager' ) ],
				[ 'POST', '/smcstylus-media-manager/v1/operations/{id}/rollback', 'smc__rollback_media_operations', __( 'Rollback a supported operation.', 'smcstylus-media-manager' ) ],
				[ 'GET', '/smcstylus-media-manager/v1/thumbnails', 'manage_options', __( 'List regenerable image attachment IDs.', 'smcstylus-media-manager' ) ],
				[ 'POST', '/smcstylus-media-manager/v1/thumbnails/{id}', 'manage_options + edit_post', __( 'Regenerate one attachment using the selected safety options.', 'smcstylus-media-manager' ) ],
			],
			'cli'     => [
				[ 'wp smcstylus-media-manager sync', __( 'Discover folders, rebuild assignments, and reconcile the library.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager rebuild-index', __( 'Rebuild attachment folder assignments.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager export', __( 'Export the indexed folder and attachment inventory.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager move', __( 'Plan, queue, or execute a journaled move tranche.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager operations', __( 'List operations with status and progress filters.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager operation-status', __( 'Read persistent progress for one operation.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager operation-run', __( 'Run or resume the next operation batch.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager operation-cancel', __( 'Cancel unclaimed rows in a running operation.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager operation-rollback', __( 'Rollback a supported completed or cancelled operation.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager operation-report', __( 'Export operation detail as a table, JSON, or CSV.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager rewrite-dry-run', __( 'Report reference changes without writing them.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager rewrite-plan', __( 'Create a journaled reference rewrite operation.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager rewrite-apply', __( 'Apply a validated reference rewrite directly.', 'smcstylus-media-manager' ) ],
				[ 'wp smcstylus-media-manager rewrite-rollback', __( 'Restore references from a rewrite journal.', 'smcstylus-media-manager' ) ],
			],
			'filters' => [
				[ 'smc__media_manager_hash_threshold', __( 'Change the md5 verification threshold for moved files.', 'smcstylus-media-manager' ) ],
				[ 'smc__media_manager_use_rename', __( 'Enable the same-filesystem rename fast path.', 'smcstylus-media-manager' ) ],
				[ 'smc__media_manager_allow_moves_without_fallback', __( 'Allow moves when the 404 redirect health check is not green.', 'smcstylus-media-manager' ) ],
				[ 'smc__media_manager_manifest_variants', __( 'Change optimizer twin extensions included in move manifests.', 'smcstylus-media-manager' ) ],
				[ 'smc__media_manager_enable_meta_mirror', __( 'Enable the optional attachment meta mirror for interoperability.', 'smcstylus-media-manager' ) ],
			],
			'actions' => [
				[ 'smc__media_manager_tree_changed', __( 'Fires after folder tree-affecting changes.', 'smcstylus-media-manager' ) ],
				[ 'admin_enqueue_scripts', __( 'Enqueues the upload.php media library bundle only on the media screen.', 'smcstylus-media-manager' ) ],
				[ 'wp_enqueue_media', __( 'Enqueues the media modal bridge when core prepares the media modal.', 'smcstylus-media-manager' ) ],
			],
		];
	}
}
