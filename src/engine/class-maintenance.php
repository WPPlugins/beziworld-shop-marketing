<?php
/**
 * Daily retention clean-up.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine;

use Beziworld\ShopMarketing\Integrations\Woocommerce\CreateCouponAction;
use Beziworld\ShopMarketing\Integrations\Woocommerce\WoocommerceIntegration;
use Beziworld\ShopMarketing\Repositories\CartRepository;
use Beziworld\ShopMarketing\Repositories\DatastoreRepository;
use Beziworld\ShopMarketing\Repositories\EventRepository;
use Beziworld\ShopMarketing\Repositories\FlowLogRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use Beziworld\ShopMarketing\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Removes data past its retention period once a day.
 *
 * Runs, logs and carts hold customers' email addresses, so they are kept only
 * as long as the settings allow: logs and finished runs (with their events)
 * for a configurable number of days, carts for the reminder window. Expired
 * datastore values are purged as well, and so are single-use coupons created
 * by flows that expired without being used.
 */
final class Maintenance
{
    public const HOOK = 'bwsm_daily_maintenance';

    private FlowRunRepository $runs;

    private FlowLogRepository $logs;

    private EventRepository $events;

    private CartRepository $carts;

    private DatastoreRepository $datastore;

    public function __construct( FlowRunRepository $runs, FlowLogRepository $logs, EventRepository $events, CartRepository $carts, DatastoreRepository $datastore )
    {
        $this->runs      = $runs;
        $this->logs      = $logs;
        $this->events    = $events;
        $this->carts     = $carts;
        $this->datastore = $datastore;
    }

    public function register(): void
    {
        add_action( self::HOOK, [ $this, 'run' ] );
        add_action( 'init', [ $this, 'ensure_scheduled' ] );
    }

    public function ensure_scheduled(): void
    {
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
        }
    }

    /**
     * @return array<string, int> Rows removed per data set.
     */
    public function run(): array
    {
        $settings = Settings::all();

        return [
            'logs'      => $this->logs->prune( (int) $settings['log_retention_days'] ),
            'runs'      => $this->runs->prune( (int) $settings['run_retention_days'] ),
            'events'    => $this->events->prune( (int) $settings['run_retention_days'] ),
            'carts'     => $this->carts->prune( (int) $settings['cart_retention_days'] ),
            'datastore' => $this->datastore->purge_expired(),
            'coupons'   => WoocommerceIntegration::available() ? CreateCouponAction::purge_expired() : 0,
        ];
    }
}
