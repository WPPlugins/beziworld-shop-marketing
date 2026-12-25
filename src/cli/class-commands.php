<?php
/**
 * WP-CLI commands.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Cli;

use Beziworld\ShopMarketing\Email\SendQuota;
use Beziworld\ShopMarketing\Engine\Maintenance;
use Beziworld\ShopMarketing\Engine\QueueMonitor;
use Beziworld\ShopMarketing\Engine\Scheduler;
use Beziworld\ShopMarketing\Integrations\Woocommerce\CartTracker;
use Beziworld\ShopMarketing\Repositories\CartRepository;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use Beziworld\ShopMarketing\Repositories\SuppressionRepository;
use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The `wp shop-marketing` command namespace: inspect flows and run the
 * scheduler or maintenance by hand, e.g. from a system cron job.
 */
final class Commands
{
    private FlowRepository $flows;

    private FlowRunRepository $runs;

    private CartRepository $carts;

    private SuppressionRepository $suppressions;

    private Scheduler $scheduler;

    private Maintenance $maintenance;

    private ?CartTracker $tracker;

    private QueueMonitor $monitor;

    public function __construct( FlowRepository $flows, FlowRunRepository $runs, CartRepository $carts, SuppressionRepository $suppressions, Scheduler $scheduler, Maintenance $maintenance, ?CartTracker $tracker, QueueMonitor $monitor )
    {
        $this->flows        = $flows;
        $this->runs         = $runs;
        $this->carts        = $carts;
        $this->suppressions = $suppressions;
        $this->scheduler    = $scheduler;
        $this->maintenance  = $maintenance;
        $this->tracker      = $tracker;
        $this->monitor      = $monitor;
    }

    public function register(): void
    {
        WP_CLI::add_command( 'shop-marketing flows', [ $this, 'list_flows' ] );
        WP_CLI::add_command( 'shop-marketing status', [ $this, 'status' ] );
        WP_CLI::add_command( 'shop-marketing run', [ $this, 'run' ] );
        WP_CLI::add_command( 'shop-marketing maintenance', [ $this, 'maintenance' ] );
    }

    /**
     * List all flows.
     *
     * ## EXAMPLES
     *
     *     wp shop-marketing flows
     *
     * @when after_wp_load
     */
    public function list_flows(): void
    {
        $rows = [];
        foreach ( $this->flows->all() as $flow ) {
            $rows[] = [
                'id'      => (int) $flow->id,
                'name'    => (string) $flow->name,
                'status'  => (string) $flow->status,
                'trigger' => (string) $flow->trigger_key,
                'updated' => (string) $flow->updated_at,
            ];
        }

        if ( empty( $rows ) ) {
            WP_CLI::log( 'No flows found.' );
            return;
        }

        WP_CLI\Utils\format_items( 'table', $rows, [ 'id', 'name', 'status', 'trigger', 'updated' ] );
    }

    /**
     * Show flows, the state of the queue, saved carts and unsubscribed addresses.
     *
     * ## EXAMPLES
     *
     *     wp shop-marketing status
     *
     * @when after_wp_load
     */
    public function status(): void
    {
        WP_CLI::log( sprintf( 'Flows: %d', $this->flows->count_all() ) );
        WP_CLI::log( sprintf( 'Pending runs: %d', $this->runs->count_active() ) );

        $state = $this->monitor->state();
        WP_CLI::log( sprintf( 'Overdue runs: %d', $state['overdue'] ) );
        WP_CLI::log( sprintf( 'Failed runs: %d', $state['failed'] ) );
        WP_CLI::log( sprintf( 'Last scheduler run: %s', $state['last_run'] > 0 ? gmdate( 'Y-m-d H:i:s', $state['last_run'] ) . ' UTC' : 'never' ) );
        WP_CLI::log( SendQuota::limit() > 0 ? sprintf( 'Hourly limit: %1$d of %2$d used', SendQuota::used(), SendQuota::limit() ) : 'Hourly limit: none' );

        foreach ( $this->carts->status_counts() as $status => $count ) {
            WP_CLI::log( sprintf( 'Carts %s: %d', $status, $count ) );
        }

        WP_CLI::log( sprintf( 'Unsubscribed addresses: %d', $this->suppressions->count_all() ) );
    }

    /**
     * Run one scheduler tick now: detect abandoned carts and continue due runs.
     *
     * ## EXAMPLES
     *
     *     wp shop-marketing run
     *
     * @when after_wp_load
     */
    public function run(): void
    {
        $abandoned = null === $this->tracker ? 0 : $this->tracker->sweep();
        $processed = $this->scheduler->run_due();

        WP_CLI::success( sprintf( 'Abandoned carts detected: %d. Runs processed: %d.', $abandoned, $processed ) );
    }

    /**
     * Apply the data retention settings now.
     *
     * ## EXAMPLES
     *
     *     wp shop-marketing maintenance
     *
     * @when after_wp_load
     */
    public function maintenance(): void
    {
        foreach ( $this->maintenance->run() as $set => $removed ) {
            WP_CLI::log( sprintf( '%s: %d removed', $set, $removed ) );
        }

        WP_CLI::success( 'Done.' );
    }
}
