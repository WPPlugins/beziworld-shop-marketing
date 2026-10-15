<?php
/**
 * Triggers fired by WooCommerce order events.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Engine\Contracts\Trigger;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * One trigger per order event (placed, paid, completed), configured through
 * the constructor. The subject is "order:<id>", so a flow runs once per order
 * and a refund or cancellation stops its pending steps.
 */
final class OrderTrigger implements Trigger
{
    private string $key;

    /** @var array<int, string> */
    private array $hooks;

    /**
     * @param string             $key   One of the WoocommerceIntegration::ORDER_* keys.
     * @param array<int, string> $hooks WordPress actions passing the order id (or order) as the first argument.
     */
    public function __construct( string $key, array $hooks )
    {
        $this->key   = $key;
        $this->hooks = $hooks;
    }

    public function key(): string
    {
        return $this->key;
    }

    /*
     * Labels are translated when read, not in the constructor: triggers are
     * registered on plugins_loaded, before translations may be loaded.
     */
    public function label(): string
    {
        switch ( $this->key ) {
            case WoocommerceIntegration::ORDER_PLACED:
                return __( 'Order is placed', 'beziworld-shop-marketing' );
            case WoocommerceIntegration::ORDER_PAID:
                return __( 'Order is paid', 'beziworld-shop-marketing' );
            default:
                return __( 'Order is completed', 'beziworld-shop-marketing' );
        }
    }

    public function description(): string
    {
        switch ( $this->key ) {
            case WoocommerceIntegration::ORDER_PLACED:
                return __( 'A customer places an order at checkout, before payment is confirmed.', 'beziworld-shop-marketing' );
            case WoocommerceIntegration::ORDER_PAID:
                return __( 'Payment for an order is confirmed.', 'beziworld-shop-marketing' );
            default:
                return __( 'An order is marked as completed, usually after it was shipped.', 'beziworld-shop-marketing' );
        }
    }

    public function group(): string
    {
        return __( 'WooCommerce', 'beziworld-shop-marketing' );
    }

    public function register( callable $dispatch ): void
    {
        $key     = $this->key;
        $handler = static function ( $order_or_id ) use ( $dispatch, $key ): void {
            // The order context costs queries; it is built only while a flow listens.
            if ( ! FlowRepository::is_trigger_active( $key ) ) {
                return;
            }

            $order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( (int) $order_or_id );

            if ( ! $order instanceof WC_Order || $order instanceof \WC_Order_Refund ) {
                return;
            }

            $dispatch( OrderData::order_context( $order ), 'order:' . $order->get_id() );
        };

        // Priority 30: after the cart tracker stored the shopper's consent on the order.
        foreach ( $this->hooks as $hook ) {
            add_action( $hook, $handler, 30, 1 );
        }
    }

    public function fields(): array
    {
        return self::order_fields();
    }

    /**
     * Fields of the order context, shared by every order trigger.
     *
     * @return array<string, string>
     */
    public static function order_fields(): array
    {
        return [
            'order_id'          => __( 'Order ID', 'beziworld-shop-marketing' ),
            'order_number'      => __( 'Order number', 'beziworld-shop-marketing' ),
            'email'             => __( 'Billing email', 'beziworld-shop-marketing' ),
            'first_name'        => __( 'First name', 'beziworld-shop-marketing' ),
            'last_name'         => __( 'Last name', 'beziworld-shop-marketing' ),
            'greeting'          => __( 'Greeting, e.g. "Hi Anna,"', 'beziworld-shop-marketing' ),
            'customer_id'       => __( 'Customer ID (0 for guests)', 'beziworld-shop-marketing' ),
            'status'            => __( 'Order status', 'beziworld-shop-marketing' ),
            'total'             => __( 'Order total', 'beziworld-shop-marketing' ),
            'total_raw'         => __( 'Order total (number)', 'beziworld-shop-marketing' ),
            'currency'          => __( 'Currency', 'beziworld-shop-marketing' ),
            'item_count'        => __( 'Number of items', 'beziworld-shop-marketing' ),
            'product_names'     => __( 'Product names', 'beziworld-shop-marketing' ),
            'items_html'        => __( 'Item table (HTML)', 'beziworld-shop-marketing' ),
            'review_url'        => __( 'Review link of the first product', 'beziworld-shop-marketing' ),
            'review_links_html' => __( 'Review links of all products (HTML)', 'beziworld-shop-marketing' ),
            'order_url'         => __( 'Order page URL', 'beziworld-shop-marketing' ),
            'billing_country'   => __( 'Billing country', 'beziworld-shop-marketing' ),
            'marketing_consent' => __( 'Marketing consent (yes or no)', 'beziworld-shop-marketing' ),
            'is_first_order'    => __( 'First order of the customer (yes or no)', 'beziworld-shop-marketing' ),
        ];
    }
}
