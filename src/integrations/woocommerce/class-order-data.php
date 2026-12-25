<?php
/**
 * Trigger context built from WooCommerce orders and carts.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Settings;
use WC_Order;
use WC_Product;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Turns orders and cart snapshots into the fields flows can use as tokens.
 *
 * Fields ending in "_html" contain markup built here from escaped values; the
 * token engine inserts them into email bodies as HTML.
 *
 * The shopper's marketing consent is stored on the order together with proof:
 * when the choice was recorded (UTC), the checkbox label shown at that moment
 * and the checkout it came from.
 */
final class OrderData
{
    public const CONSENT_FIELD       = 'beziworld-shop-marketing/consent';
    public const CONSENT_META        = '_bwsm_marketing_consent';
    public const CONSENT_AT_META     = '_bwsm_marketing_consent_at';
    public const CONSENT_LABEL_META  = '_bwsm_marketing_consent_label';
    public const CONSENT_SOURCE_META = '_bwsm_marketing_consent_source';

    /**
     * Language the shopper used at checkout, for orders of guests.
     */
    public const LOCALE_META = '_bwsm_locale';

    /**
     * Consent sources: the block checkout and the classic (shortcode) checkout.
     */
    public const SOURCE_BLOCK   = 'checkout_block';
    public const SOURCE_CLASSIC = 'checkout_classic';

    /**
     * Fields of an order trigger.
     *
     * @return array<string, mixed>
     */
    public static function order_context( WC_Order $order ): array
    {
        $products = [];
        foreach ( $order->get_items() as $item ) {
            if ( ! $item instanceof \WC_Order_Item_Product ) {
                continue;
            }
            $product = $item->get_product();
            if ( $product instanceof WC_Product ) {
                $parent_id              = $product->get_parent_id() > 0 ? $product->get_parent_id() : $product->get_id();
                $products[ $parent_id ] = wc_get_product( $parent_id ) ?: $product;
            }
        }

        $first_product = reset( $products );

        return [
            'order_id'          => $order->get_id(),
            'order_number'      => (string) $order->get_order_number(),
            'email'             => (string) $order->get_billing_email(),
            'first_name'        => (string) $order->get_billing_first_name(),
            'last_name'         => (string) $order->get_billing_last_name(),
            'greeting'          => self::greeting( (string) $order->get_billing_first_name() ),
            'customer_id'       => (int) $order->get_customer_id(),
            'status'            => (string) $order->get_status(),
            'total'             => self::money( (float) $order->get_total(), (string) $order->get_currency() ),
            'total_raw'         => (float) $order->get_total(),
            'currency'          => (string) $order->get_currency(),
            'item_count'        => (int) $order->get_item_count(),
            'product_names'     => implode( ', ', array_map( static fn( WC_Product $p ): string => $p->get_name(), $products ) ),
            'items_html'        => self::order_items_html( $order ),
            'review_url'        => $first_product instanceof WC_Product ? self::review_url( $first_product ) : '',
            'review_links_html' => self::review_links_html( $products ),
            'order_url'         => (string) $order->get_view_order_url(),
            'billing_country'   => (string) $order->get_billing_country(),
            'marketing_consent' => self::order_consent( $order ),
            'locale'            => self::order_locale( $order ),
            'is_first_order'    => self::is_first_order( $order ) ? 'yes' : 'no',
        ];
    }

    /**
     * Whether an order is the customer's first paid order.
     *
     * The customer is identified by the account for registered customers and
     * by the billing email for guests. The order is the first one only while
     * the customer has no other paid order (a status from
     * wc_get_is_paid_statuses()), whatever its date or ID; the order's own
     * status does not matter.
     */
    public static function is_first_order( WC_Order $order ): bool
    {
        $customer_id = (int) $order->get_customer_id();
        $email       = (string) $order->get_billing_email();

        if ( $customer_id <= 0 && '' === $email ) {
            return true;
        }

        $query = [
            'limit'   => 1,
            'return'  => 'ids',
            'type'    => 'shop_order',
            'status'  => array_map( static fn( string $status ): string => 'wc-' . $status, wc_get_is_paid_statuses() ),
            'exclude' => [ $order->get_id() ],
        ];

        if ( $customer_id > 0 ) {
            $query['customer_id'] = $customer_id;
        } else {
            $query['billing_email'] = $email;
        }

        $other = wc_get_orders( $query );

        return ! is_array( $other ) || empty( $other );
    }

    /**
     * Fields of the abandoned cart trigger.
     *
     * @param object $cart Row from the carts table.
     * @return array<string, mixed>
     */
    public static function cart_context( object $cart, string $restore_url ): array
    {
        $items = json_decode( (string) $cart->contents, true );
        $items = is_array( $items ) ? $items : [];

        $names = [];
        $count = 0;
        foreach ( $items as $item ) {
            $product = wc_get_product( (int) ( $item['variation_id'] ?? 0 ) ?: (int) ( $item['product_id'] ?? 0 ) );
            if ( $product instanceof WC_Product ) {
                $names[] = $product->get_name();
            }
            $count += (int) ( $item['quantity'] ?? 0 );
        }

        return [
            'cart_id'           => (int) $cart->id,
            'email'             => (string) $cart->email,
            'first_name'        => (string) $cart->first_name,
            'greeting'          => self::greeting( (string) $cart->first_name ),
            'customer_id'       => (int) $cart->user_id,
            'cart_total'        => self::money( (float) $cart->total, (string) $cart->currency ),
            'cart_total_raw'    => (float) $cart->total,
            'currency'          => (string) $cart->currency,
            'item_count'        => $count,
            'product_names'     => implode( ', ', $names ),
            'items_html'        => self::cart_items_html( $items, (string) $cart->currency ),
            'restore_url'       => $restore_url,
            'marketing_consent' => empty( $cart->consent ) ? 'no' : 'yes',
            'locale'            => (string) ( $cart->locale ?? '' ),
        ];
    }

    /**
     * Store the shopper's consent choice on an order, with proof.
     *
     * The order is not saved here; the caller saves it.
     *
     * @param string $source One of the SOURCE_* constants.
     */
    public static function record_consent( WC_Order $order, bool $consent, string $source ): void
    {
        $order->update_meta_data( self::CONSENT_META, $consent ? 'yes' : 'no' );
        $order->update_meta_data( self::CONSENT_AT_META, gmdate( 'Y-m-d H:i:s' ) );
        $order->update_meta_data( self::CONSENT_LABEL_META, Settings::consent_label() );
        $order->update_meta_data( self::CONSENT_SOURCE_META, $source );
    }

    /**
     * The language a registered customer chose in their profile, or an empty
     * string for guests and customers who use the site language.
     */
    public static function customer_locale( int $user_id ): string
    {
        return $user_id > 0 ? (string) get_user_meta( $user_id, 'locale', true ) : '';
    }

    /**
     * The language to write to the customer of an order in: the one chosen in
     * the customer's profile, otherwise the one used at checkout.
     */
    public static function order_locale( WC_Order $order ): string
    {
        $locale = self::customer_locale( (int) $order->get_customer_id() );

        return '' !== $locale ? $locale : (string) $order->get_meta( self::LOCALE_META );
    }

    /**
     * The shopper's marketing consent recorded on an order: "yes" or "no".
     */
    public static function order_consent( WC_Order $order ): string
    {
        $stored = (string) $order->get_meta( self::CONSENT_META );

        return '' !== $stored ? $stored : 'no';
    }

    /**
     * Opening of an email that reads well with or without a first name.
     */
    public static function greeting( string $first_name ): string
    {
        $first_name = trim( $first_name );

        return '' !== $first_name
            /* translators: %s: customer's first name. */
            ? sprintf( __( 'Hi %s,', 'beziworld-shop-marketing' ), $first_name )
            : __( 'Hello,', 'beziworld-shop-marketing' );
    }

    /**
     * Plain-text price, e.g. "149.00 PLN", safe for subjects and text emails.
     */
    public static function money( float $amount, string $currency ): string
    {
        $decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;

        return trim( number_format_i18n( $amount, $decimals ) . ' ' . $currency );
    }

    public static function review_url( WC_Product $product ): string
    {
        $url = (string) get_permalink( $product->get_id() );

        return 'yes' === get_option( 'woocommerce_enable_reviews', 'yes' ) && $product->get_reviews_allowed() ? $url . '#reviews' : $url;
    }

    /**
     * Items with their line totals. Amounts include or exclude tax according to
     * the shop's setting for orders, like in the order emails of WooCommerce.
     */
    private static function order_items_html( WC_Order $order ): string
    {
        $rows = '';
        foreach ( $order->get_items() as $item ) {
            if ( ! $item instanceof \WC_Order_Item_Product ) {
                continue;
            }
            $rows .= '<tr><td style="padding:6px 0;">' . esc_html( $item->get_name() ) . ' &times; ' . (int) $item->get_quantity() . '</td>'
                . '<td style="padding:6px 0;text-align:right;">' . wp_kses_post( (string) $order->get_formatted_line_subtotal( $item ) ) . '</td></tr>';
        }

        return '' === $rows ? '' : '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table>';
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private static function cart_items_html( array $items, string $currency ): string
    {
        $rows = '';
        foreach ( $items as $item ) {
            $product = wc_get_product( (int) ( $item['variation_id'] ?? 0 ) ?: (int) ( $item['product_id'] ?? 0 ) );
            if ( ! $product instanceof WC_Product ) {
                continue;
            }
            $quantity = max( 1, (int) ( $item['quantity'] ?? 1 ) );
            $rows    .= '<tr><td style="padding:6px 0;">' . esc_html( $product->get_name() ) . ' &times; ' . $quantity . '</td>'
                . '<td style="padding:6px 0;text-align:right;">' . esc_html( self::money( (float) wc_get_price_to_display( $product ) * $quantity, $currency ) ) . '</td></tr>';
        }

        return '' === $rows ? '' : '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table>';
    }

    /**
     * @param array<int, WC_Product> $products
     */
    private static function review_links_html( array $products ): string
    {
        $links = '';
        foreach ( $products as $product ) {
            $links .= '<li style="margin:6px 0;"><a href="' . esc_url( self::review_url( $product ) ) . '">'
                . esc_html(
                    sprintf(
                        /* translators: %s: product name. */
                        __( 'Review %s', 'beziworld-shop-marketing' ),
                        $product->get_name()
                    )
                ) . '</a></li>';
        }

        return '' === $links ? '' : '<ul style="padding-left:18px;">' . $links . '</ul>';
    }
}
