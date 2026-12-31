<?php
/**
 * Plugin Name:       مدیریت درخواست هوشمند
 * Plugin URI:        https://github.com/AmiiirCom/wp-smart-request-manager
 * Update URI:        https://github.com/AmiiirCom/wp-smart-request-manager
 * Description:       پایش، ردیابی دقیق منشأ و کنترل هوشمند درخواست‌های خروجی خارجی وردپرس با حداقل سربار و به‌روزرسانی امن.
 * Version:           0.3.4
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * Author:            Amir Esmaeili
 * Author URI:        https://itamir7.ir
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       smart-request-manager
 * Domain Path:       /languages
 *
 * @package           SmartRequestManager
 * @author            Amir Esmaeili
 * @copyright         2026-2027 Amir Esmaeili
 * @license           GPL-2.0-or-later
 * @link              https://github.com/AmiiirCom/wp-smart-request-manager
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SRM_VERSION', '0.3.4' );
define( 'SRM_DB_VERSION', '1.2.0' );
define( 'SRM_FILE', __FILE__ );
define( 'SRM_DIR', plugin_dir_path( __FILE__ ) );
define( 'SRM_URL', plugin_dir_url( __FILE__ ) );
define( 'SRM_BASENAME', plugin_basename( __FILE__ ) );
define( 'SRM_TEXT_DOMAIN', 'smart-request-manager' );
define( 'SRM_PAGE_SLUG', 'srm-manager' );

define( 'SRM_OPTION_SETTINGS', 'srm_settings' );
define( 'SRM_OPTION_RULE_INDEX', 'srm_rule_index' );
define( 'SRM_OPTION_DB_VERSION', 'srm_db_version' );
define( 'SRM_TABLE_SUFFIX', 'srm_requests' );

/**
 * Lightweight PSR-4 style autoloader for plugin classes.
 */
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'SmartRequestManager\\';
		if ( ! str_starts_with( $class, $prefix ) ) {
			return;
		}

		$relative = substr( $class, strlen( $prefix ) );
		$path     = SRM_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

/**
 * Returns the main plugin singleton instance.
 */
function srm_plugin(): \SmartRequestManager\Plugin {
	return \SmartRequestManager\Plugin::instance();
}

register_activation_hook( SRM_FILE, array( \SmartRequestManager\Plugin::class, 'activate' ) );
register_deactivation_hook( SRM_FILE, array( \SmartRequestManager\Plugin::class, 'deactivate' ) );

srm_plugin()->boot();