<?php
/**
 * WooCommerce integration provider.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Engine\ActionRegistry;
use Beziworld\ShopMarketing\Engine\TriggerRegistry;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Registers the WooCommerce triggers and actions, and stops order follow-ups
 * when an order is refunded, cancelled or fails. Loaded only when WooCommerce
 * is active. The marketing consent rules for these triggers live in the
 * mailer, so they apply even while WooCommerce is inactive.
 */
final class WoocommerceIntegration
{
    public const ORDER_PLACED    = 'wc_order_placed';
    public const ORDER_PAID      = 'wc_order_paid';
    public const ORDER_COMPLETED = 'wc_order_completed';

    private FlowRunRepository $runs;

    public function __construct( FlowRunRepository $runs )
    {
        $this->runs = $runs;
    }

    public static function available(): bool
    {
        return class_exists( 'WooCommerce' ) && function_exists( 'WC' );
    }

    /**
     * Keys of every WooCommerce trigger.
     *
     * @return array<int, string>
     */
    public static function trigger_keys(): array
    {
        return [ CartAbandonedTrigger::KEY, self::ORDER_PLACED, self::ORDER_PAID, self::ORDER_COMPLETED, OrderStatusChangedTrigger::KEY ];
    }

    public function provide( TriggerRegistry $triggers, ActionRegistry $actions ): void
    {
        $triggers->add( new CartAbandonedTrigger() );
        $triggers->add( new OrderTrigger( self::ORDER_PLACED, [ 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed' ] ) );
        $triggers->add( new OrderTrigger( self::ORDER_PAID, [ 'woocommerce_payment_complete' ] ) );
        $triggers->add( new OrderTrigger( self::ORDER_COMPLETED, [ 'woocommerce_order_status_completed' ] ) );
        $triggers->add( new OrderStatusChangedTrigger() );

        $actions->add( new CreateCouponAction() );
    }

    public function register(): void
    {
        foreach ( [ 'refunded', 'cancelled', 'failed' ] as $status ) {
            add_action( 'woocommerce_order_status_' . $status, [ $this, 'stop_order_flows' ], 20, 1 );
        }
    }

    /**
     * Cancel pending steps of flows started by an order that is no longer valid,
     * so a refunded customer is not asked for a review.
     *
     * @param int $order_id
     */
    public function stop_order_flows( $order_id ): void
    {
        $this->runs->cancel_by_subject( 'order:' . (int) $order_id );
        $this->runs->cancel_by_subject_prefix( 'order:' . (int) $order_id . ':' );
    }
}
