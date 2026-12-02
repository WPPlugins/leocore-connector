<?php
/**
 * Plugin Name:       LeoCore Connector for WooCommerce
 * Plugin URI:        https://leocore.app/sync/
 * Description:       Secure connector between your WooCommerce store and LeoCore Sync (and LeoCore ERP). Applies only signed, approved stock and price changes, keeps a full history, and can undo any run.
 * Version:           1.0.19
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Souq E Kamil Trading and Solutions WLL
 * Author URI:        https://leocore.app/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       leocore-connector
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package LeoCore\Connector
 */

defined( 'ABSPATH' ) || exit;

define( 'LEOCORE_CONNECTOR_VERSION', '1.0.19' );
// Where to get the LeoCore Sync app. leocore.app/sync/ until the Microsoft Store listing exists.
define( 'LEOCORE_CONNECTOR_APP_URL', 'https://leocore.app/sync/' );
define( 'LEOCORE_CONNECTOR_SUPPORT_URL', 'https://leocore.app/sync/support/' );
define( 'LEOCORE_CONNECTOR_FILE', __FILE__ );
define( 'LEOCORE_CONNECTOR_DIR', plugin_dir_path( __FILE__ ) );
define( 'LEOCORE_CONNECTOR_DB_VERSION', 4 );

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'LeoCore\\Connector\\';
		if ( strpos( $class, $prefix ) !== 0 ) {
			return;
		}
		$name = substr( $class, strlen( $prefix ) );
		$file = LEOCORE_CONNECTOR_DIR . 'includes/class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// Declare compatibility with HPOS (custom order tables) and cart/checkout blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'LeoCore\\Connector\\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'LeoCore\\Connector\\Install', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'LeoCore Connector needs WooCommerce to be installed and active.', 'leocore-connector' ) . '</p></div>';
				}
			);
			return;
		}
		\LeoCore\Connector\Plugin::instance()->boot();
	}
);
