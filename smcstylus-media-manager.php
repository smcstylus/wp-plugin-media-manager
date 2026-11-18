<?php
/**
 * Plugin Name:       SMCStylus Media Manager
 * Plugin URI:        https://github.com/smcstylus/wp-plugin-media-manager
 * Description:       Provides physical media folder management for the WordPress Media Library.
 * Version:           1.5.2
 * Requires at least: 6.5
 * Tested up to:      7.1
 * Requires PHP:      8.1
 * Author:            Mihai Calin Simion
 * Author URI:        https://smcstylus.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       smcstylus-media-manager
 * Domain Path:       /languages
 *
 * @package   SMCStylusMediaManager
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SMC__MEDIA_MANAGER_VERSION', '1.5.2' );
define( 'SMC__MEDIA_MANAGER_FILE', __FILE__ );
define( 'SMC__MEDIA_MANAGER_PATH', plugin_dir_path( __FILE__ ) );
define( 'SMC__MEDIA_MANAGER_URL', plugin_dir_url( __FILE__ ) );
define( 'SMC__MEDIA_MANAGER_BASENAME', plugin_basename( __FILE__ ) );
define( 'SMC__MEDIA_MANAGER_MINIMUM_PHP', '8.1' );
define( 'SMC__MEDIA_MANAGER_MINIMUM_WP', '6.5' );

// Version guard: bail (admin notice) instead of fataling on old PHP/WP.
if ( version_compare( PHP_VERSION, SMC__MEDIA_MANAGER_MINIMUM_PHP, '<' )
	|| version_compare( get_bloginfo( 'version' ), SMC__MEDIA_MANAGER_MINIMUM_WP, '<' ) ) {
	add_action( 'admin_notices', static function (): void {
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'SMCStylus Media Manager requires PHP 8.1+ and WordPress 6.5+.', 'smcstylus-media-manager' );
		echo '</p></div>';
	} );
	return;
}

// Autoloader guard: vendor/ is not in the repo, so a source checkout without
// `composer install` must degrade to an admin notice instead of a site-wide
// fatal. Runs AFTER the version guard so its ordering stays intact.
if ( ! file_exists( SMC__MEDIA_MANAGER_PATH . 'vendor/autoload.php' ) ) {
	add_action( 'admin_notices', static function (): void {
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'SMCStylus Media Manager cannot load: vendor/autoload.php is missing. Run "composer install" in the plugin directory, or install a release build.', 'smcstylus-media-manager' );
		echo '</p></div>';
	} );
	return;
}

require_once SMC__MEDIA_MANAGER_PATH . 'vendor/autoload.php';

/**
 * Plugin singleton accessor.
 */
function smc__media_manager_plugin(): SMC__Media_Manager\SMC__Plugin {
	static $plugin = null;
	if ( null === $plugin ) {
		$plugin = new SMC__Media_Manager\SMC__Plugin();
	}
	return $plugin;
}

register_activation_hook( __FILE__, [ SMC__Media_Manager\SMC__Activation::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ SMC__Media_Manager\SMC__Deactivation::class, 'deactivate' ] );

// Multisite: provision each newly created site when network-activated.
// Priority 100: after core's wp_initialize_site() (priority 10) has created
// the new site's tables and roles.
add_action( 'wp_initialize_site', static function ( $new_site ): void {
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( is_plugin_active_for_network( SMC__MEDIA_MANAGER_BASENAME ) ) {
		switch_to_blog( (int) $new_site->blog_id );
		SMC__Media_Manager\SMC__Activation::activate_single_site();
		restore_current_blog();
	}
}, 100 );

add_action( 'plugins_loaded', static function (): void {
	smc__media_manager_plugin()->boot();
} );

add_action( 'init', static function (): void {
	load_plugin_textdomain(
		'smcstylus-media-manager',
		false,
		dirname( plugin_basename( SMC__MEDIA_MANAGER_FILE ) ) . '/languages'
	);
} );
