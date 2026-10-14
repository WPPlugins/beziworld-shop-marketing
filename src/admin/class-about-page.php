<?php
/**
 * "About the author" admin page.
 *
 * A plain informational screen with the author's company details, links to
 * the plugin page and an optional, voluntary way to support development by
 * bank transfer. It makes no external requests, unlocks nothing and is never
 * pushed on the user: it is reachable from the plugin's menu and from a link in the
 * plugin's row on the Plugins screen.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Admin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class AboutPage
{
    public const PAGE_SLUG = 'beziworld-shop-marketing-about';

    private const PLUGIN_NAME   = 'Beziworld - Shop Marketing';
    private const PORTFOLIO_URL = 'https://beziworld.eu/projekty/shop-marketing';
    private const SITE_URL      = 'https://beziworld.eu/';
    private const EMAIL         = 'biuro@beziworld.eu';
    private const ACCOUNT       = '81 1020 1433 0000 1902 0168 0610';
    private const IBAN          = 'PL81 1020 1433 0000 1902 0168 0610';
    private const SWIFT         = 'BPKOPLPW';
    private const RECIPIENT     = 'Beziworld Kamil Ćwiertnia';

    public function register(): void
    {
        add_action( 'admin_menu', [ $this, 'add_menu' ], 20 );
        add_filter( 'plugin_row_meta', [ $this, 'row_meta' ], 10, 2 );
    }

    public function add_menu(): void
    {
        add_submenu_page(
            AdminMenu::PAGE_SLUG,
            __( 'About the author', 'beziworld-shop-marketing' ),
            __( 'About the author', 'beziworld-shop-marketing' ),
            AdminMenu::capability(),
            self::PAGE_SLUG,
            [ $this, 'render' ]
        );
    }

    /**
     * Adds an "About the author" link to the plugin's row on the Plugins screen.
     *
     * @param string[] $meta
     * @return string[]
     */
    public function row_meta( array $meta, string $file ): array
    {
        if ( $file !== BWSM_PLUGIN_BASENAME || ! current_user_can( AdminMenu::capability() ) ) {
            return $meta;
        }

        $meta[] = sprintf(
            '<a href="%s">%s</a>',
            esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ),
            esc_html__( 'About the author', 'beziworld-shop-marketing' )
        );

        return $meta;
    }

    public function render(): void
    {
        if ( ! current_user_can( AdminMenu::capability() ) ) {
            wp_die( esc_html__( 'You do not have permission to view this page.', 'beziworld-shop-marketing' ) );
        }

        $this->enqueue_assets();

        /* translators: %s: plugin name. */
        $transfer_title = sprintf( __( 'Support for %s', 'beziworld-shop-marketing' ), self::PLUGIN_NAME );

        echo '<div class="wrap bwsm-about">';
        echo '<h1>' . esc_html__( 'About the author', 'beziworld-shop-marketing' ) . '</h1>';
        echo '<p class="bwsm-about-lead">' . esc_html(
            sprintf(
                /* translators: %s: plugin name. */
                __( '%s is designed, built and maintained by Beziworld, a software studio from Poland.', 'beziworld-shop-marketing' ),
                self::PLUGIN_NAME
            )
        ) . '</p>';

        echo '<div class="bwsm-about-grid">';

        echo '<section class="bwsm-about-card">';
        echo '<h2>' . esc_html__( 'Author', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<address>';
        echo '<strong>' . esc_html( self::RECIPIENT ) . '</strong><br>';
        echo esc_html( 'Mucharz 243, 34-106 Mucharz' ) . '<br>';
        echo esc_html( 'NIP: 9452194786 · Regon: 364457565' ) . '<br>';
        echo '<a href="' . esc_url( 'mailto:' . self::EMAIL ) . '">' . esc_html( self::EMAIL ) . '</a>';
        echo '</address>';
        echo '<p class="bwsm-about-links">';
        echo '<a class="button" href="' . esc_url( self::SITE_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Visit beziworld.eu', 'beziworld-shop-marketing' ) . '</a> ';
        echo '<a class="button" href="' . esc_url( self::PORTFOLIO_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Plugin page', 'beziworld-shop-marketing' ) . '</a>';
        echo '</p>';
        echo '</section>';

        echo '<section class="bwsm-about-card">';
        echo '<h2>' . esc_html__( 'Support the development', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<p>' . esc_html__( 'The plugin is free and stays free. If it saves you time, you can support its further development with a voluntary bank transfer. It is entirely optional and does not unlock any features.', 'beziworld-shop-marketing' ) . '</p>';
        echo '<dl class="bwsm-about-bank">';
        echo '<dt>' . esc_html__( 'Recipient', 'beziworld-shop-marketing' ) . '</dt><dd>' . esc_html( self::RECIPIENT ) . '</dd>';
        echo '<dt>' . esc_html__( 'Account number', 'beziworld-shop-marketing' ) . '</dt>';
        echo '<dd><code class="bwsm-about-account">' . esc_html( self::ACCOUNT ) . '</code> ';
        echo '<button type="button" class="button button-small bwsm-about-copy" hidden data-copy="' . esc_attr( str_replace( ' ', '', self::ACCOUNT ) ) . '" data-done="' . esc_attr__( 'Copied', 'beziworld-shop-marketing' ) . '">' . esc_html__( 'Copy', 'beziworld-shop-marketing' ) . '</button></dd>';
        echo '<dt>' . esc_html__( 'IBAN / SWIFT (transfers from abroad)', 'beziworld-shop-marketing' ) . '</dt><dd><code>' . esc_html( self::IBAN ) . '</code> · <code>' . esc_html( self::SWIFT ) . '</code></dd>';
        echo '<dt>' . esc_html__( 'Transfer title', 'beziworld-shop-marketing' ) . '</dt><dd>' . esc_html( $transfer_title ) . '</dd>';
        echo '</dl>';
        echo '<p class="description">' . esc_html__( 'Thank you. Every contribution goes into maintenance, compatibility updates and new features.', 'beziworld-shop-marketing' ) . '</p>';
        echo '</section>';

        echo '</div>';
        echo '</div>';
    }

    /**
     * Scoped styles and the progressive copy button. Both are attached to
     * handles without a source, so nothing is loaded from outside the site.
     */
    private function enqueue_assets(): void
    {
        wp_register_style( 'bwsm-about', false, [], BWSM_VERSION );
        wp_enqueue_style( 'bwsm-about' );
        wp_add_inline_style(
            'bwsm-about',
            '.bwsm-about-lead{font-size:14px;max-width:760px}'
            . '.bwsm-about-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;max-width:1100px;margin-top:16px}'
            . '.bwsm-about-card{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:16px 20px;box-shadow:0 1px 1px rgba(0,0,0,.04)}'
            . '.bwsm-about-card h2{margin-top:0;font-size:16px}'
            . '.bwsm-about-card address{font-style:normal;line-height:1.8}'
            . '.bwsm-about-links .button{margin:4px 4px 0 0}'
            . '.bwsm-about-bank{display:grid;grid-template-columns:max-content 1fr;gap:8px 16px;margin:12px 0}'
            . '.bwsm-about-bank dt{font-weight:600}'
            . '.bwsm-about-bank dd{margin:0}'
            . '.bwsm-about-account{font-size:14px;letter-spacing:.03em}'
        );

        wp_register_script( 'bwsm-about', false, [], BWSM_VERSION, true );
        wp_enqueue_script( 'bwsm-about' );
        wp_add_inline_script(
            'bwsm-about',
            '(function(){if(!navigator.clipboard){return;}document.querySelectorAll(".bwsm-about-copy").forEach(function(b){b.hidden=false;var label=b.textContent;b.addEventListener("click",function(){navigator.clipboard.writeText(b.getAttribute("data-copy")).then(function(){b.textContent=b.getAttribute("data-done");setTimeout(function(){b.textContent=label;},2000);});});});})();'
        );
    }
}
