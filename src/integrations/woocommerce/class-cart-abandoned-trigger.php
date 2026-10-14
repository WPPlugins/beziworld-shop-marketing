<?php
/**
 * Trigger: a cart is abandoned.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Engine\Contracts\Trigger;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Fires when a cart with a known email address has had no activity for the
 * time set in the settings. Fired by {@see CartTracker}; the subject is
 * "cart:<token>", so placing an order cancels the remaining reminders.
 */
final class CartAbandonedTrigger implements Trigger
{
    public const KEY = 'wc_cart_abandoned';

    /**
     * Internal action the cart tracker fires with ( $context, $subject ).
     */
    public const EVENT = 'bwsm_cart_abandoned';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __( 'Cart is abandoned', 'beziworld-shop-marketing' );
    }

    public function description(): string
    {
        return __( 'A shopper entered an email at checkout and left without ordering. Placing an order stops the flow.', 'beziworld-shop-marketing' );
    }

    public function group(): string
    {
        return __( 'WooCommerce', 'beziworld-shop-marketing' );
    }

    public function register( callable $dispatch ): void
    {
        add_action(
            self::EVENT,
            static function ( array $context, string $subject ) use ( $dispatch ): void {
                $dispatch( $context, $subject );
            },
            10,
            2
        );
    }

    public function fields(): array
    {
        return [
            'email'          => __( 'Email', 'beziworld-shop-marketing' ),
            'first_name'     => __( 'First name', 'beziworld-shop-marketing' ),
            'greeting'       => __( 'Greeting, e.g. "Hi Anna,"', 'beziworld-shop-marketing' ),
            'customer_id'    => __( 'Customer ID (0 for guests)', 'beziworld-shop-marketing' ),
            'cart_total'     => __( 'Cart total', 'beziworld-shop-marketing' ),
            'cart_total_raw' => __( 'Cart total (number)', 'beziworld-shop-marketing' ),
            'currency'       => __( 'Currency', 'beziworld-shop-marketing' ),
            'item_count'     => __( 'Number of items', 'beziworld-shop-marketing' ),
            'product_names'  => __( 'Product names', 'beziworld-shop-marketing' ),
            'items_html'     => __( 'Item table (HTML)', 'beziworld-shop-marketing' ),
            'restore_url'    => __( 'Link that restores the cart', 'beziworld-shop-marketing' ),
        ];
    }
}
