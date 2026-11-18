<?php
/**
 * SMCStylus Media Manager – List-mode Media Library chrome: a "Folder" column with a breadcrumb filter link per attachment, and a folder dropdown in the tablenav (restrict_manage_posts) that feeds SMC__Attachment_Query_Filter via its query var.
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

use SMC__Media_Manager\Database\SMC__Items_Table;
use SMC__Media_Manager\Folders\SMC__Folder_Repository;
use SMC__Media_Manager\Folders\SMC__Folder_Tree_Service;
use SMC__Media_Manager\Media\SMC__Attachment_Query_Filter;
use SMC__Media_Manager\Operations\SMC__Batch_Runner;
use SMC__Media_Manager\Operations\SMC__Move_Engine;
use SMC__Media_Manager\Security\SMC__Capabilities;

/**
 * List-mode Media Library chrome: a "Folder" column with a breadcrumb
 * filter link per attachment, and a folder dropdown in the tablenav
 * (restrict_manage_posts) that feeds SMC__Attachment_Query_Filter via
 * its query var.
 *
 * The column resolves folder ids through a request-scoped primed cache:
 * the first manage_media_custom_column call bulk-fetches folder ids for
 * every attachment on the current page ($wp_query->posts) in ONE IN()
 * query; anything not covered (unindexed, or rendered outside the main
 * loop) falls back to a memoized per-id lookup.
 *
 * The tree service (dropdown options) is an OPTIONAL third constructor
 * dependency: tests construct with ( $repo, $items ) only, so when it is
 * absent it is resolved lazily from the booted plugin container inside
 * the dropdown renderer. Without either, the dropdown still renders its
 * All/Root options.
 */
final class SMC__Media_Library_UI {

	/** Column key — intentionally the same name as the filter query var. */
	private const COLUMN = SMC__Attachment_Query_Filter::QUERY_VAR;

	/** Bulk action key on the upload.php list table. */
	private const BULK_ACTION = 'smc__media_manager_move';

	/** Request field carrying the bulk-move destination folder id. */
	private const BULK_TARGET = 'smc__media_manager_bulk_target';

	/** Redirect query args this class owns (appended after a bulk move). */
	private const RESULT_ARGS = [
		'smc__media_manager_moved',
		'smc__media_manager_move_failed',
		'smc__media_manager_move_partial',
		'smc__media_manager_move_error',
		'smc__media_manager_operation',
		'smc__media_manager_move_queued',
	];

	/** @var array<int, int|null>|null attachment_id => folder_id; null once memoized as a miss. */
	private ?array $folder_id_cache = null;

	public function __construct(
		private SMC__Folder_Repository $folders,
		private SMC__Items_Table $items,
		private ?SMC__Folder_Tree_Service $tree = null,
		private ?SMC__Move_Engine $move_engine = null,
		private ?SMC__Batch_Runner $batch_runner = null
	) {
	}

	public function register(): void {
		add_action( 'restrict_manage_posts', [ $this, 'render_folder_dropdown' ], 10, 2 );
		add_filter( 'manage_media_columns', [ $this, 'add_folder_column' ] );
		add_action( 'manage_media_custom_column', [ $this, 'render_folder_column' ], 10, 2 );
		add_filter( 'bulk_actions-upload', [ $this, 'register_bulk_action' ] );
		add_filter( 'handle_bulk_actions-upload', [ $this, 'handle_bulk_action' ], 10, 3 );
		add_action( 'admin_notices', [ $this, 'render_move_notices' ] );
	}

	/**
	 * Tablenav filter dropdown on the attachment list table only.
	 *
	 * @param string $post_type Post type of the current list table.
	 * @param string $which     Tablenav location ('top'/'bottom'); unused.
	 */
	public function render_folder_dropdown( string $post_type, string $which = 'top' ): void {
		if ( 'attachment' !== $post_type ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only echo of the current filter on an admin listing URL.
		$current = isset( $_GET[ SMC__Attachment_Query_Filter::QUERY_VAR ] ) && is_scalar( $_GET[ SMC__Attachment_Query_Filter::QUERY_VAR ] )
			? sanitize_text_field( wp_unslash( (string) $_GET[ SMC__Attachment_Query_Filter::QUERY_VAR ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter of the Media Library list.
			: '-1';
		// Normalize to the folder id so both `N` and `N:recursive` mark the
		// right option as selected (option values are subtree-inclusive).
		$parsed     = SMC__Attachment_Query_Filter::parse_folder_param( $current );
		$current_id = null === $parsed ? -1 : $parsed['folder_id'];

		echo '<label class="screen-reader-text" for="smc__media_manager_folder-filter">';
		echo esc_html__( 'Filter by folder', 'smcstylus-media-manager' );
		echo '</label>';
		echo '<select name="' . esc_attr( SMC__Attachment_Query_Filter::QUERY_VAR ) . '" id="smc__media_manager_folder-filter">';
		printf(
			'<option value="-1"%s>%s</option>',
			selected( $current_id, -1, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() emits a fixed attribute.
			esc_html__( 'All folders', 'smcstylus-media-manager' )
		);
		// Root is EXACT ('0', never '0:recursive'): recursive Root would
		// collapse into "All folders". Matches the sidebar/modal pickers and
		// the Root badge (direct count).
		printf(
			'<option value="0"%s>%s</option>',
			selected( $current_id, 0, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() emits a fixed attribute.
			esc_html__( 'Root', 'smcstylus-media-manager' )
		);
		$tree = $this->tree_service();
		if ( null !== $tree ) {
			$this->render_options( $tree->get_tree()['children'] ?? [], 1, $current_id );
		}
		echo '</select>';

		$this->render_bulk_target_select();
	}

	/**
	 * Destination picker for the "Move to folder…" bulk action, rendered
	 * next to the filter dropdown. Cap-gated like the bulk action itself.
	 * The placeholder option is deliberately non-numeric: submitting the
	 * bulk action without picking a folder must error out, never silently
	 * move files to Root.
	 */
	private function render_bulk_target_select(): void {
		if ( ! current_user_can( 'smc__move_media_files' ) ) {
			return;
		}
		echo '<label class="screen-reader-text" for="smc__media_manager_bulk-target">';
		echo esc_html__( 'Destination folder for the Move to folder bulk action', 'smcstylus-media-manager' );
		echo '</label>';
		echo '<select name="' . esc_attr( self::BULK_TARGET ) . '" id="smc__media_manager_bulk-target">';
		printf(
			'<option value="">%s</option>',
			esc_html__( 'Move to folder…', 'smcstylus-media-manager' )
		);
		printf(
			'<option value="0">%s</option>',
			esc_html__( 'Root', 'smcstylus-media-manager' )
		);
		$tree = $this->tree_service();
		if ( null !== $tree ) {
			// Plain-id values: the target is ONE folder, never a subtree.
			$this->render_options( $tree->get_tree()['children'] ?? [], 1, -1, false );
		}
		echo '</select>';
	}

	/**
	 * Adds the Media Library list-table bulk action.
	 *
	 * @param array<string, string> $actions Existing bulk actions.
	 * @return array<string, string>
	 */
	public function register_bulk_action( array $actions ): array {
		if ( current_user_can( 'smc__move_media_files' ) ) {
			$actions[ self::BULK_ACTION ] = __( 'Move to folder', 'smcstylus-media-manager' );
		}

		return $actions;
	}

	/**
	 * Handles the upload.php bulk move action.
	 *
	 * @param string $redirect_url Current redirect URL.
	 * @param string $action       Selected bulk action.
	 * @param int[]  $post_ids     Selected attachment IDs.
	 * @return string
	 */
	public function handle_bulk_action( string $redirect_url, string $action, array $post_ids ): string {
		if ( self::BULK_ACTION !== $action ) {
			return $redirect_url;
		}

		$redirect_url = remove_query_arg( self::RESULT_ARGS, $redirect_url );

		if ( ! current_user_can( 'smc__move_media_files' ) ) {
			return $this->bulk_redirect_error( $redirect_url, 'smc__insufficient_permissions' );
		}

		$ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );
		if ( count( $ids ) > 1 && ! current_user_can( 'smc__bulk_move_media_files' ) ) {
			return $this->bulk_redirect_error( $redirect_url, 'smc__insufficient_permissions' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core validates the list-table bulk action nonce before this filter.
		$raw_target = isset( $_REQUEST[ self::BULK_TARGET ] ) && is_scalar( $_REQUEST[ self::BULK_TARGET ] )
			? sanitize_text_field( wp_unslash( (string) $_REQUEST[ self::BULK_TARGET ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter of the Media Library list.
			: '';
		if ( '' === (string) $raw_target || ! is_numeric( $raw_target ) ) {
			return $this->bulk_redirect_error( $redirect_url, 'missing_target' );
		}

		$engine = $this->move_engine();
		if ( null === $engine ) {
			return $this->bulk_redirect_error( $redirect_url, 'smc__operation_failed' );
		}

		if ( ! SMC__Capabilities::can_edit_attachments( $ids ) ) {
			return $this->bulk_redirect_error( $redirect_url, 'smc__insufficient_permissions' );
		}

		$operation_id = $engine->plan_move( $ids, absint( $raw_target ), [ 'authorize_ids' => [ SMC__Capabilities::class, 'can_edit_attachments' ] ] );
		if ( is_wp_error( $operation_id ) ) {
			return $this->bulk_redirect_error( $redirect_url, $operation_id->get_error_code() );
		}

		$runner = $this->batch_runner();
		if ( null === $runner || ! $runner->kick( $operation_id ) ) {
			$operation = $runner?->status( $operation_id, false );
			if ( is_wp_error( $operation ) || ! is_array( $operation ) || empty( $operation['done'] ) ) {
				return $this->bulk_redirect_error( $redirect_url, 'smc__operation_failed' );
			}
		}

		return add_query_arg(
			array(
				'smc__media_manager_operation' => $operation_id,
				'smc__media_manager_move_queued' => 1,
			),
			$redirect_url
		);
	}

	/**
	 * Adds one bulk-action error result to a redirect URL.
	 *
	 * @param string $redirect_url Current redirect URL.
	 * @param string $code         Error code.
	 * @return string
	 */
	private function bulk_redirect_error( string $redirect_url, string $code ): string {
		return add_query_arg(
			array( 'smc__media_manager_move_error' => sanitize_key( $code ) ),
			$redirect_url
		);
	}

	/**
	 * Depth-first flattened tree options, indented with em-dashes. Option
	 * values are subtree-inclusive (`id:recursive`) so selecting a branch
	 * folder surfaces the files living in its subfolders.
	 *
	 * @param array<int, array<string, mixed>> $nodes      Tree nodes at this depth.
	 * @param int                              $depth      1 = direct child of Root.
	 * @param int                              $current_id Currently selected folder id (-1 = none).
	 */
	private function render_options( array $nodes, int $depth, int $current_id, bool $recursive_values = true ): void {
		foreach ( $nodes as $node ) {
			$id = (int) ( $node['id'] ?? 0 );
			printf(
				'<option value="%s"%s>%s %s</option>',
				esc_attr( $recursive_values ? $id . ':recursive' : (string) $id ),
				selected( $current_id, $id, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() emits a fixed attribute.
				str_repeat( '&#8212;', $depth ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static em-dash entities, no user data.
				esc_html( (string) ( $node['name'] ?? '' ) )
			);
			$this->render_options( (array) ( $node['children'] ?? [] ), $depth + 1, $current_id, $recursive_values );
		}
	}

	/**
	 * @param array<string, string> $columns Media list table columns.
	 * @return array<string, string>
	 */
	public function add_folder_column( array $columns ): array {
		$columns[ self::COLUMN ] = __( 'Folder', 'smcstylus-media-manager' );
		return $columns;
	}

	/**
	 * Cell renderer: breadcrumb link to the folder-filtered list view, plain
	 * "Root" for root-dwelling attachments, or an em dash for attachments the
	 * index does not know about (never claim "Root" for unindexed files).
	 *
	 * @param string $column        Column being rendered.
	 * @param int    $attachment_id Attachment (post) id.
	 */
	public function render_folder_column( string $column, int $attachment_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$folder_id = $this->lookup_folder_id( $attachment_id );
		if ( null === $folder_id ) {
			// Unindexed: unknown location, not "Root". Static entity, no i18n.
			echo '&#8212;';
			return;
		}
		$folder = $folder_id > 0 ? $this->folders->get( $folder_id ) : null;
		if ( null === $folder ) {
			echo esc_html__( 'Root', 'smcstylus-media-manager' );
			return;
		}
		$url = add_query_arg(
			[
				'mode' => 'list',
				SMC__Attachment_Query_Filter::QUERY_VAR => $folder->id . ':recursive',
			],
			admin_url( 'upload.php' )
		);
		printf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( $folder->relative_path ) );
	}

	/**
	 * Folder id for one attachment via the primed page cache; per-id
	 * fallback (memoized) for anything the bulk query did not cover.
	 */
	private function lookup_folder_id( int $attachment_id ): ?int {
		if ( null === $this->folder_id_cache ) {
			$this->folder_id_cache = $this->prime_folder_id_cache();
		}
		if ( ! array_key_exists( $attachment_id, $this->folder_id_cache ) ) {
			$this->folder_id_cache[ $attachment_id ] = $this->items->get_folder_id( $attachment_id );
		}
		return $this->folder_id_cache[ $attachment_id ];
	}

	/**
	 * One IN() query for every attachment on the current list-table page.
	 *
	 * @return array<int, int> attachment_id => folder_id.
	 */
	private function prime_folder_id_cache(): array {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || empty( $wp_query->posts ) ) {
			return [];
		}
		$ids = [];
		foreach ( $wp_query->posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$ids[] = (int) $post->ID;
			}
		}
		return $this->items->get_folder_ids( $ids );
	}

	/**
	 * Admin notices emitted after the upload-list bulk move redirect.
	 */
	public function render_move_notices(): void {
		if ( ! $this->is_upload_list_screen() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- redirect result flags are read-only admin notices.
		$moved   = isset( $_GET['smc__media_manager_moved'] ) ? absint( $_GET['smc__media_manager_moved'] ) : 0;
		$failed  = isset( $_GET['smc__media_manager_move_failed'] ) ? absint( $_GET['smc__media_manager_move_failed'] ) : 0;
		$partial = isset( $_GET['smc__media_manager_move_partial'] ) ? absint( $_GET['smc__media_manager_move_partial'] ) : 0;
		$error   = isset( $_GET['smc__media_manager_move_error'] ) ? sanitize_key( wp_unslash( (string) $_GET['smc__media_manager_move_error'] ) ) : '';
		$queued  = isset( $_GET['smc__media_manager_move_queued'] ) ? absint( $_GET['smc__media_manager_move_queued'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $queued > 0 ) {
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				esc_html__( 'Bulk move queued. Progress appears in the folder panel.', 'smcstylus-media-manager' )
			);
			return;
		}

		if ( $moved > 0 && 0 === $failed ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of moved media files. */
						_n( '%d media file moved.', '%d media files moved.', $moved, 'smcstylus-media-manager' ),
						$moved
					)
				)
			);
			return;
		}

		if ( $partial > 0 || ( $moved > 0 && $failed > 0 ) ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: moved count, 2: failed count. */
						__( '%1$d media files moved; %2$d could not be moved.', 'smcstylus-media-manager' ),
						$moved,
						$failed
					)
				)
			);
			return;
		}

		if ( '' !== $error || $failed > 0 ) {
			$message = __( 'Media files could not be moved.', 'smcstylus-media-manager' );
			if ( 'missing_target' === $error ) {
				$message = __( 'Choose a destination folder before running the bulk move.', 'smcstylus-media-manager' );
			}
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html( $message )
			);
		}
	}

	/**
	 * Whether the current admin screen is the Media Library list table.
	 */
	private function is_upload_list_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen instanceof \WP_Screen && 'upload' === $screen->id;
	}

	/**
	 * Injected move engine, or lazy container fallback (memoized).
	 */
	private function move_engine(): ?SMC__Move_Engine {
		if ( null !== $this->move_engine ) {
			return $this->move_engine;
		}
		if ( function_exists( 'smc__media_manager_plugin' ) ) {
			$service = \smc__media_manager_plugin()->container()['move_engine'] ?? null;
			if ( $service instanceof SMC__Move_Engine ) {
				$this->move_engine = $service;
			}
		}
		return $this->move_engine;
	}

	/** Injected batch runner, or lazy container fallback (memoized). */
	private function batch_runner(): ?SMC__Batch_Runner {
		if ( null !== $this->batch_runner ) {
			return $this->batch_runner;
		}
		if ( function_exists( 'smc__media_manager_plugin' ) ) {
			$service = \smc__media_manager_plugin()->container()['batch_runner'] ?? null;
			if ( $service instanceof SMC__Batch_Runner ) {
				$this->batch_runner = $service;
			}
		}
		return $this->batch_runner;
	}

	/**
	 * Injected tree service, or lazy container fallback (memoized). The
	 * test seam constructs this class with two args; production wiring
	 * passes the service explicitly.
	 */
	private function tree_service(): ?SMC__Folder_Tree_Service {
		if ( null !== $this->tree ) {
			return $this->tree;
		}
		if ( function_exists( 'smc__media_manager_plugin' ) ) {
			$service = \smc__media_manager_plugin()->container()['tree_service'] ?? null;
			if ( $service instanceof SMC__Folder_Tree_Service ) {
				$this->tree = $service;
			}
		}
		return $this->tree;
	}
}
