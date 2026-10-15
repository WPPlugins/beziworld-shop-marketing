<?php
/**
 * Plugin Name:          Beziworld - Shop Marketing
 * Plugin URI:           https://beziworld.eu/projekty/shop-marketing
 * Description:          Marketing automation for WooCommerce and WordPress: a visual flow editor, abandoned cart recovery, review requests and branded emails with unsubscribe links and per-flow statistics. Free and self-hosted.
 * Version:              0.5.0
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Author:               Beziworld
 * Author URI:           https://beziworld.eu/
 * License:              GPL v2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          beziworld-shop-marketing
 * Domain Path:          /languages
 * WC requires at least: 8.6
 * WC tested up to:      11.2
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( defined( 'BWSM_VERSION' ) ) {
    return;
}

define( 'BWSM_VERSION', '0.5.0' );
define( 'BWSM_PLUGIN_FILE', __FILE__ );
define( 'BWSM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BWSM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BWSM_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'BWSM_MIN_PHP_VERSION', '7.4' );

require_once BWSM_PLUGIN_DIR . 'src/class-autoloader.php';
\Beziworld\ShopMarketing\Autoloader::register();

register_activation_hook( __FILE__, [ \Beziworld\ShopMarketing\Activator::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \Beziworld\ShopMarketing\Deactivator::class, 'deactivate' ] );

/*
 * Boot once every plugin is loaded, so the WooCommerce integration can tell
 * whether WooCommerce is present. The plugin itself never requires it.
 */
add_action(
    'plugins_loaded',
    static function (): void {
        \Beziworld\ShopMarketing\Plugin::instance()->boot();
    },
    20
);

/*
 * Declare compatibility with WooCommerce features. Only runs when WooCommerce
 * is installed and fires its init hook.
 */
add_action(
    'before_woocommerce_init',
    static function (): void {
        if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BWSM_PLUGIN_FILE, true );
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', BWSM_PLUGIN_FILE, true );
        }
    }
);
