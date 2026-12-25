<?php
/**
 * Shared screen frame of the plugin admin pages.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Admin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Renders the Beziworld Admin UI frame around every plugin screen.
 *
 * The frame is the kit root (.bw-ui with the .bw-ui--wp modifier for markup
 * produced by WordPress), the header with the logo, version and theme toggle,
 * the tabs leading to the other plugin screens and the footer. The screen
 * content between open() and close() keeps its own markup; the kit restyles
 * forms, list tables and notices without changing field names or nonces.
 * WordPress places admin notices after the .wp-header-end marker, so they
 * appear below the tabs.
 */
final class AdminShell
{
    private const PLUGIN_NAME = 'Beziworld - Shop Marketing';
    private const THEME_KEY   = 'bwsm-theme';
    private const HANDLE      = 'bwsm-admin-ui';
    private const PRODUCT_URL = 'https://beziworld.eu/projekty/shop-marketing';
    private const SUPPORT_URL = 'https://beziworld.eu/#kontakt';
    private const SITE_URL    = 'https://beziworld.eu/';
    private const MENU_PARENT = AdminMenu::PAGE_SLUG;
    private const MAIN_SCREEN = AdminMenu::PAGE_SLUG;

    /**
     * Keep a single sidebar entry for the plugin.
     *
     * Every screen stays registered, so its URL, capability check and hook
     * suffix are unchanged; only the extra sidebar links are removed (after
     * WordPress has checked access to the current screen), because
     * the tabs of the frame already lead to each screen. The sidebar keeps the
     * plugin entry highlighted on all of its screens.
     */
    public static function register(): void
    {
        // admin_head runs after the access check of admin.php and before the sidebar is printed.
        add_action( 'admin_head', [ self::class, 'collapse_sidebar' ] );
        add_filter( 'parent_file', [ self::class, 'parent_file' ] );
        add_filter( 'submenu_file', [ self::class, 'submenu_file' ] );
    }

    public static function collapse_sidebar(): void
    {
        foreach ( array_keys( self::screens() ) as $slug ) {
            // A top-level plugin menu keeps no submenu; under a shared parent the main screen stays.
            if ( $slug !== self::MAIN_SCREEN || self::MENU_PARENT === self::MAIN_SCREEN ) {
                remove_submenu_page( self::MENU_PARENT, $slug );
            }
        }
    }

    /**
     * @param string $parent_file Parent menu file WordPress resolved for the screen.
     */
    public static function parent_file( $parent_file )
    {
        return self::is_own_screen() ? self::MENU_PARENT : $parent_file;
    }

    /**
     * @param string|null $submenu_file Submenu file WordPress resolved for the screen.
     */
    public static function submenu_file( $submenu_file )
    {
        return self::is_own_screen() ? self::MAIN_SCREEN : $submenu_file;
    }

    private static function is_own_screen(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Screen detection only.
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

        return $page !== '' && array_key_exists( $page, self::screens() );
    }

    /**
     * Enqueue the kit stylesheet and the theme script.
     *
     * The kit loads before the plugin stylesheet, which therefore only adds
     * layout specific to its own screens on top of the kit tokens.
     */
    public static function enqueue(): void
    {
        wp_enqueue_style( self::HANDLE, BWSM_PLUGIN_URL . 'assets/admin/beziworld-admin-ui.css', [], BWSM_VERSION );
        wp_enqueue_script( self::HANDLE, BWSM_PLUGIN_URL . 'assets/admin/beziworld-admin-ui.js', [], BWSM_VERSION, true );
    }

    /**
     * Print the frame up to the start of the screen content.
     *
     * @param string $current Menu slug of the screen being rendered.
     * @param string $title   Screen title, announced as the page heading.
     * @param string $classes Extra classes of the content element, kept for screen specific styles.
     */
    public static function open( string $current, string $title, string $classes = '' ): void
    {
        printf(
            '<div class="bw-ui bw-ui--wp" data-bw-theme="dark" data-bw-theme-key="%s">',
            esc_attr( self::THEME_KEY )
        );

        // Applies the remembered theme before the first paint, so the screen does not flash.
        wp_print_inline_script_tag(
            sprintf(
                '(function(r){try{var t=window.localStorage.getItem(%s);if(t==="dark"||t==="light"||t==="auto"){r.setAttribute("data-bw-theme",t);}}catch(e){}}(document.currentScript.parentNode));',
                wp_json_encode( self::THEME_KEY )
            )
        );

        echo '<header class="bw-header">';
        echo '<div class="bw-header__brand">';
        echo self::logo(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup built in this class.
        echo '<div>';
        echo '<p class="bw-header__title">' . esc_html__( 'Shop Marketing', 'beziworld-shop-marketing' ) . '</p>';
        echo '<div class="bw-header__meta"><span class="bw-badge bw-badge--info">v' . esc_html( BWSM_VERSION ) . '</span></div>';
        echo '</div>';
        echo '</div>';
        echo '<div class="bw-header__actions">';
        self::theme_toggle();
        echo '</div>';
        echo '</header>';

        self::tabs( $current );

        echo '<h1 class="bw-sr-only">' . esc_html( $title ) . '</h1>';
        echo '<hr class="wp-header-end">';
        echo '<div class="bw-body' . ( $classes !== '' ? ' ' . esc_attr( $classes ) : '' ) . '">';
    }

    /**
     * Print the end of the screen content, the footer and the end of the frame.
     */
    public static function close(): void
    {
        echo '</div>';
        echo '<footer class="bw-footer">';
        echo '<span>' . esc_html( self::PLUGIN_NAME ) . '</span>';
        echo '<a href="' . esc_url( self::PRODUCT_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'beziworld-shop-marketing' ) . '</a>';
        echo '<a href="' . esc_url( self::SUPPORT_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support', 'beziworld-shop-marketing' ) . '</a>';
        echo '<a href="' . esc_url( self::SITE_URL ) . '" target="_blank" rel="noopener noreferrer">beziworld.eu</a>';
        echo '</footer>';
        echo '</div>';
    }

    /**
     * Screens reachable from the tabs, in menu order.
     *
     * @return array<string, string> Menu slug => tab label.
     */
    private static function screens(): array
    {
        $screens = [
            AdminMenu::PAGE_SLUG    => __( 'Flows', 'beziworld-shop-marketing' ),
            QueuePage::PAGE_SLUG    => __( 'Queue', 'beziworld-shop-marketing' ),
            SettingsPage::PAGE_SLUG => __( 'Settings', 'beziworld-shop-marketing' ),
            AboutPage::PAGE_SLUG    => __( 'About the author', 'beziworld-shop-marketing' ),
        ];

        return $screens;
    }

    private static function tabs( string $current ): void
    {
        echo '<nav class="bw-tabs" aria-label="' . esc_attr__( 'Shop Marketing sections', 'beziworld-shop-marketing' ) . '">';
        foreach ( self::screens() as $slug => $label ) {
            printf(
                '<a class="bw-tab" href="%s"%s>%s</a>',
                esc_url( admin_url( 'admin.php?page=' . $slug ) ),
                $slug === $current ? ' aria-current="page"' : '',
                esc_html( $label )
            );
        }
        echo '</nav>';
    }

    private static function theme_toggle(): void
    {
        printf(
            '<button type="button" class="bw-btn bw-btn--sm bw-btn--tool bw-theme-toggle" data-label="%1$s" data-label-dark="%2$s" data-label-light="%3$s" data-label-auto="%4$s" aria-label="%5$s" title="%5$s">%6$s<span class="bw-btn__label">%5$s</span></button>',
            /* translators: %s: theme name (Dark, Light or Auto). */
            esc_attr__( 'Theme: %s', 'beziworld-shop-marketing' ),
            esc_attr__( 'Dark', 'beziworld-shop-marketing' ),
            esc_attr__( 'Light', 'beziworld-shop-marketing' ),
            esc_attr__( 'Auto', 'beziworld-shop-marketing' ),
            /* translators: %s: theme name (Dark, Light or Auto). */
            esc_attr( sprintf( __( 'Theme: %s', 'beziworld-shop-marketing' ), __( 'Dark', 'beziworld-shop-marketing' ) ) ),
            '<svg class="bw-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18z" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M12 3v18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>'
        );
    }

    /**
     * The Beziworld logo as inline SVG; the word mark follows the text colour.
     */
    private static function logo(): string
    {
        $p = 'bwsmLogo';

        return '<svg class="bw-header__logo" viewBox="0 0 164 40" width="148" height="36" role="img" aria-label="Beziworld" focusable="false">'
            . '<defs>'
            . '<linearGradient id="' . $p . 'A" gradientUnits="userSpaceOnUse" x1="15.49" y1="15.31" x2="25.69" y2="25.51"><stop offset="0" stop-color="#27CC7D"/><stop offset="1" stop-color="#14824D"/></linearGradient>'
            . '<linearGradient id="' . $p . 'B" gradientUnits="userSpaceOnUse" x1="25.69" y1="24.49" x2="15.49" y2="34.69"><stop offset="0" stop-color="#14824D"/><stop offset="1" stop-color="#29D4CB"/></linearGradient>'
            . '<linearGradient id="' . $p . 'C" gradientUnits="userSpaceOnUse" x1="16.51" y1="34.69" x2="6.31" y2="24.49"><stop offset="0" stop-color="#29D4CB"/><stop offset="0.34" stop-color="#32CAED"/><stop offset="0.7" stop-color="#0AACC6"/><stop offset="1" stop-color="#14CEA1"/></linearGradient>'
            . '<linearGradient id="' . $p . 'D" gradientUnits="userSpaceOnUse" x1="6.31" y1="25.51" x2="16.51" y2="15.31"><stop offset="0" stop-color="#14CEA1"/><stop offset="0.5" stop-color="#29EEBA"/><stop offset="1" stop-color="#27CC7D"/></linearGradient>'
            . '</defs>'
            . '<path d="M15.49 15.31A9.7 9.7 0 0 1 25.69 25.51" fill="none" stroke="url(#' . $p . 'A)" stroke-width="6.5"/>'
            . '<path d="M25.69 24.49A9.7 9.7 0 0 1 15.49 34.69" fill="none" stroke="url(#' . $p . 'B)" stroke-width="6.5"/>'
            . '<path d="M16.51 34.69A9.7 9.7 0 0 1 6.31 24.49" fill="none" stroke="url(#' . $p . 'C)" stroke-width="6.5"/>'
            . '<path d="M6.31 25.51A9.7 9.7 0 0 1 16.51 15.31" fill="none" stroke="url(#' . $p . 'D)" stroke-width="6.5"/>'
            . '<circle cx="2.7" cy="22.5" r="1.4" fill="#0BAB80"/><circle cx="2.7" cy="19.2" r="1.1" fill="#14B98C"/>'
            . '<circle cx="3.8" cy="15.7" r="2.5" fill="#2AC396"/><circle cx="2.0" cy="11.4" r="0.75" fill="#1FA97A"/>'
            . '<circle cx="4.2" cy="7.8" r="2.15" fill="#1FA97A"/><circle cx="3.1" cy="4.6" r="1.8" fill="#55B997"/>'
            . '<circle cx="5.6" cy="2.4" r="0.7" fill="#69E4BB"/>'
            . '<text x="45" y="30" fill="currentColor" font-size="23" font-weight="700" textLength="112" lengthAdjust="spacingAndGlyphs" font-family="-apple-system, BlinkMacSystemFont, &quot;Segoe UI&quot;, Roboto, Arial, sans-serif">Beziworld</text>'
            . '</svg>';
    }
}
