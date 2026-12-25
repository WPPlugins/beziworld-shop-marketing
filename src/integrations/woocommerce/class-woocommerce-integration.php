<?php
/**
 * WooCommerce integration provider.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Engine\ActionRegistry;
use Beziworld\ShopMarketing\Engine\FlowRunner;
use Beziworld\ShopMarketing\Engine\TriggerRegistry;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Registers the WooCommerce triggers and actions, stops order follow-ups when
 * an order is refunded, cancelled or fails, and stops payment reminders when
 * the order no longer waits for the customer's payment. Loaded only when WooCommerce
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
        return [ CartAbandonedTrigger::KEY, self::ORDER_PLACED, self::ORDER_PAID, self::ORDER_COMPLETED, OrderStatusChangedTrigger::KEY, OrderUnpaidTrigger::KEY ];
    }

    public function provide( TriggerRegistry $triggers, ActionRegistry $actions ): void
    {
        $triggers->add( new CartAbandonedTrigger() );
        $triggers->add( new OrderTrigger( self::ORDER_PLACED, [ 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed' ] ) );
        $triggers->add( new OrderTrigger( self::ORDER_PAID, [ 'woocommerce_payment_complete' ] ) );
        $triggers->add( new OrderTrigger( self::ORDER_COMPLETED, [ 'woocommerce_order_status_completed' ] ) );
        $triggers->add( new OrderStatusChangedTrigger() );
        $triggers->add( new OrderUnpaidTrigger() );

        $actions->add( new CreateCouponAction() );
    }

    public function register(): void
    {
        foreach ( [ 'refunded', 'cancelled', 'failed' ] as $status ) {
            add_action( 'woocommerce_order_status_' . $status, [ $this, 'stop_order_flows' ], 20, 1 );
        }

        foreach ( [ 'on-hold', 'processing', 'completed' ] as $status ) {
            add_action( 'woocommerce_order_status_' . $status, [ $this, 'stop_payment_reminders' ], 20, 1 );
        }

        add_filter( FlowRunner::RELEVANT_FILTER, [ $this, 'is_run_relevant' ], 10, 3 );
    }

    /**
     * Cancel pending steps of flows started by an order that is no longer valid,
     * so a refunded customer is not asked for a review.
     *
     * Payment reminders continue when a payment fails: that is the case they
     * are for.
     *
     * @param int $order_id
     */
    public function stop_order_flows( $order_id ): void
    {
        $this->runs->cancel_by_subject( 'order:' . (int) $order_id );
        $this->runs->cancel_by_subject_prefix(
            'order:' . (int) $order_id . ':',
            doing_action( 'woocommerce_order_status_failed' ) ? OrderUnpaidTrigger::subject( (int) $order_id ) : ''
        );
    }

    /**
     * The order was paid or accepted: cancel its payment reminders.
     *
     * @param int $order_id
     */
    public function stop_payment_reminders( $order_id ): void
    {
        $this->runs->cancel_by_subject( OrderUnpaidTrigger::subject( (int) $order_id ) );
    }

    /**
     * Whether the order a run is about still justifies its next step.
     *
     * A last check before a message leaves, for changes that fired no status
     * event and for failed runs tried again later: a payment reminder needs an
     * order that waits for payment, a follow-up needs an order that was not
     * refunded, cancelled or failed.
     *
     * @param mixed  $relevant
     * @param object $run         Row from the runs table.
     * @param string $trigger_key Trigger that started the run.
     */
    public function is_run_relevant( $relevant, $run, $trigger_key ): bool
    {
        if ( ! $relevant ) {
            return false;
        }

        $order_triggers = [ self::ORDER_PLACED, self::ORDER_PAID, self::ORDER_COMPLETED, OrderUnpaidTrigger::KEY ];

        if ( ! in_array( $trigger_key, $order_triggers, true ) || 1 !== preg_match( '/^order:(\d+)(:unpaid)?$/', (string) $run->subject, $match ) ) {
            return true;
        }

        $order = wc_get_order( (int) $match[1] );

        if ( OrderUnpaidTrigger::KEY === $trigger_key ) {
            return $order instanceof WC_Order && $order->needs_payment();
        }

        return ! $order instanceof WC_Order || ! $order->has_status( [ 'refunded', 'cancelled', 'failed' ] );
    }
}
