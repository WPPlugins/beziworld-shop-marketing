<?php
/**
 * Deactivation hook handler.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing;

use Beziworld\ShopMarketing\Engine\Maintenance;
use Beziworld\ShopMarketing\Engine\Scheduler;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Runs once on plugin deactivation.
 *
 * Clears scheduled events only. Flows, runs, statistics and the unsubscribe
 * list are kept, so deactivating and reactivating the plugin never loses data;
 * removal happens on uninstall, and only when the site owner opted in.
 */
final class Deactivator
{
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook( Scheduler::HOOK );
        wp_clear_scheduled_hook( Maintenance::HOOK );
    }
}
