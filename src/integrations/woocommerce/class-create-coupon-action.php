<?php
/**
 * Action: create a single-use coupon.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Engine\Contracts\Action;
use WC_Coupon;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Creates a unique WooCommerce coupon for the recipient, usable once and
 * optionally restricted to their email address. A later email step can use
 * the code as {{steps.<step id>.coupon_code}}.
 */
final class CreateCouponAction implements Action
{
    public function key(): string
    {
        return 'wc_create_coupon';
    }

    public function label(): string
    {
        return __( 'Create a coupon', 'beziworld-shop-marketing' );
    }

    public function description(): string
    {
        return __( 'Creates a unique, single-use discount code, for example to win back an abandoned cart.', 'beziworld-shop-marketing' );
    }

    public function group(): string
    {
        return __( 'WooCommerce', 'beziworld-shop-marketing' );
    }

    public function config_fields(): array
    {
        return [
            [
                'key'     => 'discount_type',
                'label'   => __( 'Discount type', 'beziworld-shop-marketing' ),
                'type'    => 'select',
                'options' => [
                    'percent'    => __( 'Percentage discount', 'beziworld-shop-marketing' ),
                    'fixed_cart' => __( 'Fixed cart discount', 'beziworld-shop-marketing' ),
                ],
                'default' => 'percent',
            ],
            [
                'key'      => 'amount',
                'label'    => __( 'Amount', 'beziworld-shop-marketing' ),
                'type'     => 'number',
                'default'  => '10',
                'required' => true,
            ],
            [
                'key'     => 'expiry_days',
                'label'   => __( 'Valid for (days)', 'beziworld-shop-marketing' ),
                'type'    => 'number',
                'default' => '7',
            ],
            [
                'key'     => 'restrict_email',
                'label'   => __( 'Only for this email address', 'beziworld-shop-marketing' ),
                'type'    => 'text',
                'default' => '{{trigger.email}}',
                'help'    => __( 'Leave empty to let anyone use the code.', 'beziworld-shop-marketing' ),
            ],
            [
                'key'     => 'prefix',
                'label'   => __( 'Code prefix', 'beziworld-shop-marketing' ),
                'type'    => 'text',
                'default' => 'BACK',
            ],
        ];
    }

    public function run( array $config, array $context, array $meta ): array
    {
        $amount = (float) str_replace( ',', '.', (string) ( $config['amount'] ?? '0' ) );

        if ( $amount <= 0 ) {
            return [
                'created' => false,
                'reason'  => 'invalid_amount',
            ];
        }

        $prefix = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $config['prefix'] ?? '' ) ) ?? '' );
        $code   = ( '' !== $prefix ? $prefix . '-' : '' ) . strtoupper( wp_generate_password( 8, false, false ) );
        $days   = max( 0, (int) ( $config['expiry_days'] ?? 0 ) );
        $email  = sanitize_email( (string) ( $config['restrict_email'] ?? '' ) );
        $type   = 'fixed_cart' === ( $config['discount_type'] ?? '' ) ? 'fixed_cart' : 'percent';

        $coupon = new WC_Coupon();
        $coupon->set_code( $code );
        $coupon->set_discount_type( $type );
        $coupon->set_amount( 'percent' === $type ? min( 100.0, $amount ) : $amount );
        $coupon->set_usage_limit( 1 );
        $coupon->set_usage_limit_per_user( 1 );
        $coupon->set_individual_use( true );
        $coupon->set_description( __( 'Created by a Shop Marketing flow.', 'beziworld-shop-marketing' ) );

        if ( $days > 0 ) {
            $coupon->set_date_expires( time() + $days * DAY_IN_SECONDS );
        }
        if ( '' !== $email && is_email( $email ) ) {
            $coupon->set_email_restrictions( [ $email ] );
        }

        $coupon->save();

        return [
            'created'     => $coupon->get_id() > 0,
            'coupon_code' => $code,
            'amount'      => 'percent' === $type ? $coupon->get_amount() . '%' : OrderData::money( (float) $coupon->get_amount(), (string) get_woocommerce_currency() ),
            'expires'     => $days > 0 ? date_i18n( (string) get_option( 'date_format' ), time() + $days * DAY_IN_SECONDS ) : '',
        ];
    }

    public function fields(): array
    {
        return [
            'coupon_code' => __( 'Coupon code', 'beziworld-shop-marketing' ),
            'amount'      => __( 'Discount', 'beziworld-shop-marketing' ),
            'expires'     => __( 'Expiry date', 'beziworld-shop-marketing' ),
        ];
    }
}
