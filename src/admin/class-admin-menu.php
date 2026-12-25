<?php
/**
 * Admin menu and the flow editor screen.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Admin;

use Beziworld\ShopMarketing\Integrations\Woocommerce\WoocommerceIntegration;
use Beziworld\ShopMarketing\Rest\RestController;
use Beziworld\ShopMarketing\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Registers the "Shop Marketing" menu and mounts the flow editor.
 *
 * The editor is a React application built on the components shipped with
 * WordPress (wp-element, wp-components, wp-api-fetch), written without a
 * build step so the distributed file is its own source.
 */
final class AdminMenu
{
    public const PAGE_SLUG = 'beziworld-shop-marketing';

    public function register(): void
    {
        add_action( 'admin_menu', [ $this, 'add_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
        AdminShell::register();
        add_filter( 'plugin_action_links_' . BWSM_PLUGIN_BASENAME, [ $this, 'action_links' ] );
    }

    /**
     * Capability required for every screen and REST route of the plugin.
     *
     * Shop managers can use it when WooCommerce is active; without WooCommerce
     * it falls back to administrators. Filterable with `bwsm_capability`.
     */
    public static function capability(): string
    {
        $default = WoocommerceIntegration::available() ? 'manage_woocommerce' : 'manage_options';

        return (string) apply_filters( 'bwsm_capability', $default );
    }

    public function add_menu(): void
    {
        add_menu_page(
            __( 'Shop Marketing', 'beziworld-shop-marketing' ),
            __( 'Shop Marketing', 'beziworld-shop-marketing' ),
            self::capability(),
            self::PAGE_SLUG,
            [ $this, 'render' ],
            'dashicons-email-alt2',
            56
        );

        add_submenu_page(
            self::PAGE_SLUG,
            __( 'Flows', 'beziworld-shop-marketing' ),
            __( 'Flows', 'beziworld-shop-marketing' ),
            self::capability(),
            self::PAGE_SLUG,
            [ $this, 'render' ]
        );
    }

    /**
     * @param array<int|string, string> $links
     * @return array<int|string, string>
     */
    public function action_links( array $links ): array
    {
        array_unshift(
            $links,
            sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ), esc_html__( 'Flows', 'beziworld-shop-marketing' ) )
        );

        return $links;
    }

    public function enqueue( string $hook ): void
    {
        if ( ! self::is_plugin_screen() ) {
            return;
        }

        AdminShell::enqueue();

        if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook ) {
            return;
        }

        wp_enqueue_style( 'wp-components' );
        wp_enqueue_style( 'bwsm-editor', BWSM_PLUGIN_URL . 'assets/css/flow-editor.css', [ 'wp-components', 'bwsm-admin-ui' ], BWSM_VERSION );

        wp_enqueue_script(
            'bwsm-editor',
            BWSM_PLUGIN_URL . 'assets/js/flow-editor.js',
            [ 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ],
            BWSM_VERSION,
            true
        );

        wp_set_script_translations( 'bwsm-editor', 'beziworld-shop-marketing', BWSM_PLUGIN_DIR . 'languages' );

        wp_localize_script(
            'bwsm-editor',
            'bwsmEditor',
            [
                'namespace'   => RestController::NAMESPACE,
                'settingsUrl' => admin_url( 'admin.php?page=' . SettingsPage::PAGE_SLUG ),
                'currency'    => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
                'cronWarning' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
                'trackOpens'  => (bool) Settings::get( 'track_opens' ),
                'testEmail'   => (string) wp_get_current_user()->user_email,
            ]
        );
    }

    public function render(): void
    {
        if ( ! current_user_can( self::capability() ) ) {
            wp_die( esc_html__( 'You do not have permission to view this page.', 'beziworld-shop-marketing' ) );
        }

        AdminShell::open( self::PAGE_SLUG, __( 'Shop Marketing', 'beziworld-shop-marketing' ), 'bwsm-wrap' );
        echo '<div id="bwsm-app" class="bwsm-app"><p class="bw-loading">' . esc_html__( 'Loading the flow editor...', 'beziworld-shop-marketing' ) . '</p></div>';
        echo '<noscript><div class="notice notice-error"><p>' . esc_html__( 'The flow editor needs JavaScript.', 'beziworld-shop-marketing' ) . '</p></div></noscript>';
        AdminShell::close();
    }

    /**
     * Whether the current request renders one of the plugin screens.
     *
     * The page parameter is compared instead of the hook suffix, because the
     * suffix of a submenu page is derived from the translated menu title.
     */
    public static function is_plugin_screen(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Screen detection only.
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

        return in_array( $page, [ self::PAGE_SLUG, QueuePage::PAGE_SLUG, SettingsPage::PAGE_SLUG, AboutPage::PAGE_SLUG ], true );
    }
}
