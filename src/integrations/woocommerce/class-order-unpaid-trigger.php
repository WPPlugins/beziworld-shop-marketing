<?php
/**
 * Trigger: an order placed at checkout is still unpaid.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Engine\Contracts\ConfigurableTrigger;
use Beziworld\ShopMarketing\Engine\Contracts\DelayedTrigger;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Starts when a customer places an order at checkout and the payment is not
 * completed, or when it fails. The first step runs after the time chosen in
 * the flow, and only if the order still needs payment.
 *
 * The subject is "order:<id>:unpaid", so an order starts a flow once, however
 * many payment attempts fail. The run is cancelled as soon as the order is
 * paid, put on hold, cancelled or refunded; see WoocommerceIntegration.
 *
 * The trigger reacts to events only. Orders that were unpaid before a flow was
 * activated do not start it, unless a new payment attempt fails.
 */
final class OrderUnpaidTrigger implements ConfigurableTrigger, DelayedTrigger
{
    public const KEY = 'wc_order_unpaid';

    private const DEFAULT_MINUTES = 30;

    /**
     * Payment methods settled outside the checkout. Their orders wait for the
     * shop, not for the customer's payment attempt.
     */
    private const OFFLINE_METHODS = [ 'bacs', 'cheque', 'cod' ];

    /**
     * Subject of the runs about an unpaid order.
     */
    public static function subject( int $order_id ): string
    {
        return 'order:' . $order_id . ':unpaid';
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __( 'Order is not paid', 'beziworld-shop-marketing' );
    }

    public function description(): string
    {
        return __( 'A customer places an order at checkout but does not complete the payment, or the payment fails.', 'beziworld-shop-marketing' );
    }

    public function group(): string
    {
        return __( 'WooCommerce', 'beziworld-shop-marketing' );
    }

    public function register( callable $dispatch ): void
    {
        $handler = static function ( $order_or_id ) use ( $dispatch ): void {
            // The order context costs queries; it is built only while a flow listens.
            if ( ! FlowRepository::is_trigger_active( self::KEY ) ) {
                return;
            }

            $order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( (int) $order_or_id );

            if ( ! $order instanceof WC_Order || ! self::applies_to( $order ) ) {
                return;
            }

            $dispatch( self::context( $order ), self::subject( $order->get_id() ) );
        };

        // Priority 30: after the cart tracker stored the shopper's consent on the order.
        add_action( 'woocommerce_checkout_order_processed', $handler, 30, 1 );
        add_action( 'woocommerce_store_api_checkout_order_processed', $handler, 30, 1 );
        add_action( 'woocommerce_order_status_failed', $handler, 30, 1 );
    }

    /**
     * Whether an order can start the trigger: placed by a customer at
     * checkout, still to be paid, with an online payment method. Renewals and
     * orders created by the shop are left to the plugins that manage them.
     */
    private static function applies_to( WC_Order $order ): bool
    {
        $result = $order->needs_payment()
            && in_array( $order->get_created_via(), [ 'checkout', 'store-api' ], true )
            && ! in_array( $order->get_payment_method(), self::OFFLINE_METHODS, true );

        /**
         * Filters whether an unpaid order starts the "order is not paid" flows.
         *
         * @param bool     $result Whether the order qualifies.
         * @param WC_Order $order  The order.
         */
        return (bool) apply_filters( 'bwsm_unpaid_order_applies', $result, $order );
    }

    /**
     * Fields of the trigger.
     *
     * @return array<string, mixed>
     */
    public static function context( WC_Order $order ): array
    {
        return OrderData::order_context( $order ) + [ 'payment_url' => (string) $order->get_checkout_payment_url() ];
    }

    public function config_fields(): array
    {
        return [
            [
                'key'     => 'after',
                'label'   => __( 'Start after', 'beziworld-shop-marketing' ),
                'type'    => 'select',
                'options' => self::delays(),
                'default' => (string) self::DEFAULT_MINUTES,
                'help'    => __( 'Time the customer has to finish the payment. WooCommerce may cancel unpaid orders after the "Hold stock" time (WooCommerce > Settings > Products > Inventory); a cancelled order gets no reminder, so choose a shorter time here.', 'beziworld-shop-marketing' ),
            ],
        ];
    }

    /**
     * Every event is accepted; the setting only changes when the flow starts.
     */
    public function matches( array $config, array $context ): bool
    {
        return true;
    }

    public function start_delay( array $config ): int
    {
        $minutes = (int) ( $config['after'] ?? self::DEFAULT_MINUTES );

        return MINUTE_IN_SECONDS * ( isset( self::delays()[ $minutes ] ) ? $minutes : self::DEFAULT_MINUTES );
    }

    public function fields(): array
    {
        return OrderTrigger::order_fields() + [
            'payment_url' => __( 'Payment link', 'beziworld-shop-marketing' ),
        ];
    }

    /**
     * Offered times, in minutes.
     *
     * @return array<int, string>
     */
    private static function delays(): array
    {
        $delays = [];

        foreach ( [ 15, 30, 45 ] as $minutes ) {
            /* translators: %d: number of minutes. */
            $delays[ $minutes ] = sprintf( _n( '%d minute', '%d minutes', $minutes, 'beziworld-shop-marketing' ), $minutes );
        }

        foreach ( [ 1, 2, 3, 6, 12, 24 ] as $hours ) {
            /* translators: %d: number of hours. */
            $delays[ $hours * 60 ] = sprintf( _n( '%d hour', '%d hours', $hours, 'beziworld-shop-marketing' ), $hours );
        }

        return $delays;
    }
}
