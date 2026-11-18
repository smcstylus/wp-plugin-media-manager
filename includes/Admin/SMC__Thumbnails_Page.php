<?php
/**
 * SMCStylus Media Manager – Thumbnail regeneration admin page.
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

use SMC__Media_Manager\Media\SMC__Thumbnail_Regenerator;
use SMC__Media_Manager\Media\SMC__Thumbnail_Queue;
use SMC__Media_Manager\Settings\SMC__Settings;

final class SMC__Thumbnails_Page {

	private const SLUG = 'smc__media-manager-thumbnails';
	private const BULK_ACTION = 'smc__regenerate_thumbnails';

	public function __construct( private SMC__Thumbnail_Regenerator $regenerator, private SMC__Thumbnail_Queue $queue ) {
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_filter( 'media_row_actions', [ $this, 'row_action' ], 10, 2 );
		add_filter( 'bulk_actions-upload', [ $this, 'bulk_action' ] );
		add_filter( 'handle_bulk_actions-upload', [ $this, 'handle_bulk_action' ], 20, 3 );
		add_filter( 'attachment_fields_to_edit', [ $this, 'modal_action' ], 20, 2 );
	}

	public function register_menu(): void {
		add_submenu_page( 'upload.php', __( 'Regenerate Thumbnails', 'smcstylus-media-manager' ), __( 'Regenerate Thumbnails', 'smcstylus-media-manager' ), 'smc__regenerate_media_thumbnails', self::SLUG, [ $this, 'render' ] );
	}

	public function enqueue( string $hook ): void {
		if ( 'media_page_' . self::SLUG !== $hook ) {
			return;
		}
		$asset_file = SMC__MEDIA_MANAGER_PATH . 'assets/build/thumbnail-regenerator.asset.php';
		if ( ! is_file( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		wp_enqueue_script( 'smcstylus-media-manager-thumbnail-regenerator', SMC__MEDIA_MANAGER_URL . 'assets/build/thumbnail-regenerator.js', $asset['dependencies'] ?? [], $asset['version'] ?? SMC__MEDIA_MANAGER_VERSION, true );
		wp_set_script_translations( 'smcstylus-media-manager-thumbnail-regenerator', 'smcstylus-media-manager', SMC__MEDIA_MANAGER_PATH . 'languages' );
		wp_add_inline_script(
			'smcstylus-media-manager-thumbnail-regenerator',
			'var SMC__ThumbnailRegeneratorConfig = ' . wp_json_encode(
				[
					'restBase'            => esc_url_raw( rest_url( 'smcstylus-media-manager/v1/thumbnails' ) ),
					'initialIds'          => $this->request_ids(),
					'onlyMissing'         => (bool) SMC__Settings::get( 'regenerate_only_missing', true ),
					'deleteUnregistered'  => (bool) SMC__Settings::get( 'regenerate_delete_unregistered', false ),
					'queue'               => $this->queue->status(),
				]
			) . ';',
			'before'
		);
	}

	public function render(): void {
		echo '<div class="wrap"><h1>' . esc_html__( 'Regenerate Thumbnails', 'smcstylus-media-manager' ) . '</h1><div id="smc__thumbnail-regenerator-root"><p>' . esc_html__( 'Loading…', 'smcstylus-media-manager' ) . '</p></div></div>';
	}

	/** @param array<string,string> $actions */
	public function row_action( array $actions, \WP_Post $post ): array {
		if ( current_user_can( 'smc__regenerate_media_thumbnails' ) && $this->regenerator->can_regenerate( $post->ID ) ) {
			$actions['smc__regenerate_thumbnails'] = '<a href="' . esc_url( $this->tool_url( [ $post->ID ] ) ) . '">' . esc_html__( 'Regenerate thumbnails', 'smcstylus-media-manager' ) . '</a>';
		}
		return $actions;
	}

	/** @param array<string,string> $actions */
	public function bulk_action( array $actions ): array {
		if ( current_user_can( 'smc__regenerate_media_thumbnails' ) ) {
			$actions[ self::BULK_ACTION ] = __( 'Regenerate thumbnails', 'smcstylus-media-manager' );
		}
		return $actions;
	}

	/** @param int[] $post_ids */
	public function handle_bulk_action( string $redirect, string $action, array $post_ids ): string {
		return self::BULK_ACTION === $action && current_user_can( 'smc__regenerate_media_thumbnails' )
			? $this->tool_url( array_values( array_filter( array_map( 'absint', $post_ids ) ) ) )
			: $redirect;
	}

	/** @param array<string,array<string,mixed>> $fields */
	public function modal_action( array $fields, \WP_Post $post ): array {
		if ( current_user_can( 'smc__regenerate_media_thumbnails' ) && $this->regenerator->can_regenerate( $post->ID ) ) {
			$fields['smc__regenerate_thumbnails'] = [
				'label' => __( 'Thumbnails', 'smcstylus-media-manager' ),
				'input' => 'html',
				'html'  => '<a class="button" href="' . esc_url( $this->tool_url( [ $post->ID ] ) ) . '">' . esc_html__( 'Regenerate thumbnails', 'smcstylus-media-manager' ) . '</a>',
			];
		}
		return $fields;
	}

	/** @param int[] $ids */
	private function tool_url( array $ids = [] ): string {
		$url = admin_url( 'upload.php?page=' . self::SLUG );
		return [] === $ids ? $url : add_query_arg( 'attachment_ids', implode( ',', $ids ), $url );
	}

	/** @return int[] */
	private function request_ids(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page preselection.
		$value = isset( $_GET['attachment_ids'] ) && is_scalar( $_GET['attachment_ids'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['attachment_ids'] ) ) : '';
		return array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $value ) ) ) ) );
	}
}
