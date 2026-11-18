<?php
/**
 * SMCStylus Media Manager – Static-analysis bootstrap with the plugin constants.
 *
 * @author    Mihai Calin Simion <simion.mihai.calin@gmail.com> | https://smcstylus.com
 * @copyright Copyright (c) 2026 Mihai Calin Simion
 * @license   GPL-2.0-or-later, see the LICENSE file
 * @link      https://github.com/smcstylus/wp-plugin-media-manager
 */

declare( strict_types=1 );

defined( 'SMC_MEDIA_MANAGER_TESTING' ) || define( 'SMC_MEDIA_MANAGER_TESTING', true );
defined( 'SMC__MEDIA_MANAGER_VERSION' ) || define( 'SMC__MEDIA_MANAGER_VERSION', '1.3.3' );
defined( 'SMC__MEDIA_MANAGER_PATH' ) || define( 'SMC__MEDIA_MANAGER_PATH', __DIR__ . '/' );
defined( 'SMC__MEDIA_MANAGER_URL' ) || define( 'SMC__MEDIA_MANAGER_URL', 'https://example.test/wp-content/plugins/smcstylus-media-manager/' );
defined( 'SMC__MEDIA_MANAGER_BASENAME' ) || define( 'SMC__MEDIA_MANAGER_BASENAME', 'smcstylus-media-manager/smcstylus-media-manager.php' );
