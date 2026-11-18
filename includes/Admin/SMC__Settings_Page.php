<?php
/**
 * SMCStylus Media Manager – Media > Media Manager Settings.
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

use SMC__Media_Manager\Settings\SMC__Settings;
use SMC__Media_Manager\Security\SMC__Capabilities;

/**
 * Media > Media Manager Settings.
 */
final class SMC__Settings_Page {

	private const SLUG  = 'smc__media-manager-settings';
	private const GROUP = 'smc__media_manager';

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_init', [ $this, 'register_setting' ] );
		// options.php checks `manage_options` for a settings group unless told otherwise:
		// without this, a user who only holds the plugin's own capability could open the page but not save it.
		add_filter( 'option_page_capability_' . self::GROUP, static fn (): string => 'smc__manage_media_manager_settings' );
	}

	public function register_menu(): void {
		add_submenu_page(
			'upload.php',
			__( 'Media Manager Settings', 'smcstylus-media-manager' ),
			__( 'Media Manager Settings', 'smcstylus-media-manager' ),
			'smc__manage_media_manager_settings',
			self::SLUG,
			[ $this, 'render' ]
		);
	}

	public function register_setting(): void {
		register_setting(
			self::GROUP,
			SMC__Settings::OPTION,
			[
				'type'              => 'array',
				'sanitize_callback' => [ SMC__Settings::class, 'sanitize' ],
				'default'           => SMC__Settings::defaults(),
			]
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'smc__manage_media_manager_settings' ) ) {
			return;
		}
		$settings = SMC__Settings::all();
		$name     = SMC__Settings::OPTION;
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Media Manager Settings', 'smcstylus-media-manager' ); ?></h1>
			<form action="options.php" method="post">
				<?php settings_fields( self::GROUP ); ?>

				<h2><?php echo esc_html__( 'Operations', 'smcstylus-media-manager' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$this->select_row( $name, 'verification_level', __( 'File verification', 'smcstylus-media-manager' ), $settings, [
						'size'     => __( 'Size only (fastest)', 'smcstylus-media-manager' ),
						'balanced' => __( 'Balanced hashes (recommended)', 'smcstylus-media-manager' ),
						'full'     => __( 'Full hash verification', 'smcstylus-media-manager' ),
					] );
					$this->number_row( $name, 'batch_size', __( 'Background batch size', 'smcstylus-media-manager' ), $settings, 1, 500, __( 'Maximum items processed in one operation request.', 'smcstylus-media-manager' ) );
					$this->number_row( $name, 'redirect_retention_days', __( 'Redirect retention (days)', 'smcstylus-media-manager' ), $settings, 0, 3650, __( 'Use 0 to keep redirects indefinitely.', 'smcstylus-media-manager' ) );
					$this->number_row( $name, 'operation_retention_days', __( 'Operation history retention (days)', 'smcstylus-media-manager' ), $settings, 0, 3650, __( 'Finished operations and their journal rows older than this are deleted every night. Use 0 to keep them indefinitely. Redirects are never deleted by this setting.', 'smcstylus-media-manager' ) );
					$this->checkbox_row( $name, 'modal_ui_enabled', __( 'Media Modal folder filter', 'smcstylus-media-manager' ), $settings, __( 'Show folder controls inside the media picker used by posts, pages, and products.', 'smcstylus-media-manager' ) );
					$this->checkbox_row( $name, 'wpml_move_translations_default', __( 'Move WPML translations together by default', 'smcstylus-media-manager' ), $settings, __( 'When enabled, attachments linked as WPML translations follow the selected attachment.', 'smcstylus-media-manager' ) );
					?>
				</table>

				<h2><?php echo esc_html__( 'Image uploads', 'smcstylus-media-manager' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$this->select_row( $name, 'image_output_format', __( 'Output format', 'smcstylus-media-manager' ), $settings, [
						'original' => __( 'Keep uploaded format', 'smcstylus-media-manager' ),
						'webp'     => 'WebP',
						'avif'     => 'AVIF',
						'jpeg'     => 'JPEG',
						'png'      => 'PNG',
					] );
					$this->number_row( $name, 'image_quality', __( 'Image quality', 'smcstylus-media-manager' ), $settings, 1, 100, __( 'Used when WordPress processes raster uploads. Higher values preserve more detail and create larger files.', 'smcstylus-media-manager' ) );
					$this->checkbox_row( $name, 'image_keep_original', __( 'Keep the uploaded original as a recovery file', 'smcstylus-media-manager' ), $settings, __( 'Stores a uniquely named source copy and records it in attachment metadata.', 'smcstylus-media-manager' ) );
					$this->checkbox_row( $name, 'svg_enabled', __( 'Enable sanitized SVG uploads', 'smcstylus-media-manager' ), $settings, __( 'SVG files are accepted only after unsafe and unsupported markup is removed.', 'smcstylus-media-manager' ) );
					?>
				</table>

				<h2><?php echo esc_html__( 'Thumbnail regeneration', 'smcstylus-media-manager' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$this->checkbox_row( $name, 'regenerate_only_missing', __( 'Generate only missing or changed sizes by default', 'smcstylus-media-manager' ), $settings );
					$this->checkbox_row( $name, 'regenerate_delete_unregistered', __( 'Delete metadata-listed sizes that are no longer registered', 'smcstylus-media-manager' ), $settings );
					?>
				</table>

				<h2><?php echo esc_html__( 'Role permissions', 'smcstylus-media-manager' ); ?></h2>
				<p><?php echo esc_html__( 'Administrators always retain every plugin permission.', 'smcstylus-media-manager' ); ?></p>
				<?php $this->role_permissions_table( $name, $settings ); ?>

				<h2><?php echo esc_html__( 'Uninstall', 'smcstylus-media-manager' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					$this->select_row( $name, 'uninstall_mode', __( 'When the plugin is deleted', 'smcstylus-media-manager' ), $settings, [
						'keep'       => __( 'Keep plugin data (recommended)', 'smcstylus-media-manager' ),
						'remove_all' => __( 'Remove plugin tables and settings; media files are never deleted', 'smcstylus-media-manager' ),
					] );
					?>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/** @param array<string,mixed> $settings @param array<string,string> $choices */
	private function select_row( string $option, string $key, string $label, array $settings, array $choices ): void {
		echo '<tr><th scope="row"><label for="smc-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<select id="smc-' . esc_attr( $key ) . '" name="' . esc_attr( $option ) . '[' . esc_attr( $key ) . ']">';
		foreach ( $choices as $value => $text ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $settings[ $key ], $value, false ), esc_html( $text ) );
		}
		echo '</select></td></tr>';
	}

	/** @param array<string,mixed> $settings */
	private function number_row( string $option, string $key, string $label, array $settings, int $min, int $max, string $description = '' ): void {
		echo '<tr><th scope="row"><label for="smc-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		printf( '<input class="small-text" type="number" id="smc-%1$s" name="%2$s[%1$s]" value="%3$d" min="%4$s" max="%5$s">', esc_attr( $key ), esc_attr( $option ), (int) $settings[ $key ], esc_attr( (string) $min ), esc_attr( (string) $max ) );
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	/** @param array<string,mixed> $settings */
	private function checkbox_row( string $option, string $key, string $label, array $settings, string $description = '' ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label>';
		printf( '<input type="checkbox" name="%1$s[%2$s]" value="1"%3$s> %4$s', esc_attr( $option ), esc_attr( $key ), checked( ! empty( $settings[ $key ] ), true, false ), esc_html__( 'Enabled', 'smcstylus-media-manager' ) );
		echo '</label>';
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	/** @param array<string,mixed> $settings */
	private function role_permissions_table( string $option, array $settings ): void {
		$matrix = is_array( $settings['role_capabilities'] ?? null ) ? $settings['role_capabilities'] : [];
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Role', 'smcstylus-media-manager' ) . '</th>';
		foreach ( SMC__Capabilities::CAPS as $cap ) {
			echo '<th><code>' . esc_html( str_replace( [ 'smc__', '_media_', '_' ], [ '', ' ', ' ' ], $cap ) ) . '</code></th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( wp_roles()->roles as $slug => $details ) {
			if ( 'administrator' === $slug ) {
				continue;
			}
			echo '<tr><th scope="row">' . esc_html( translate_user_role( $details['name'] ) ) . '</th>';
			$enabled = is_array( $matrix[ $slug ] ?? null ) ? $matrix[ $slug ] : [];
			foreach ( SMC__Capabilities::CAPS as $cap ) {
				printf(
					'<td><input type="checkbox" name="%1$s[role_capabilities][%2$s][%3$s]" value="1"%4$s aria-label="%5$s"></td>',
					esc_attr( $option ),
					esc_attr( $slug ),
					esc_attr( $cap ),
					checked( in_array( $cap, $enabled, true ), true, false ),
					esc_attr( sprintf( '%s: %s', translate_user_role( $details['name'] ), $cap ) )
				);
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
}
