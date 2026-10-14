<?php
/**
 * Activation hook handler.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing;

use Beziworld\ShopMarketing\Repositories\Installer;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Runs once on plugin activation: guards the PHP version and installs or
 * upgrades the custom database schema.
 */
final class Activator
{
    public static function activate(): void
    {
        if ( version_compare( PHP_VERSION, BWSM_MIN_PHP_VERSION, '<' ) ) {
            deactivate_plugins( BWSM_PLUGIN_BASENAME );
            wp_die(
                esc_html(
                    sprintf(
                        /* translators: 1: required PHP version, 2: current PHP version. */
                        __( 'Beziworld - Shop Marketing requires PHP %1$s or higher. You are running PHP %2$s.', 'beziworld-shop-marketing' ),
                        BWSM_MIN_PHP_VERSION,
                        PHP_VERSION
                    )
                )
            );
        }

        Installer::install();
    }
}
