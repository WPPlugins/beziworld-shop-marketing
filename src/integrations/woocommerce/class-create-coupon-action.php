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
 *
 * In an abandoned cart flow the step also outputs a cart restore link that
 * applies the coupon automatically ({{steps.<step id>.restore_url}}).
 *
 * Coupons are marked as created by the plugin, so the daily maintenance can
 * delete those that expired unused. They also record the run step that
 * created them: when the step is executed again for the same run (after a
 * crashed worker's claim was released), the existing coupon is reused instead
 * of creating a second one.
 */
final class CreateCouponAction implements Action
{
    /**
     * Coupon meta holding the id of the flow that created the coupon.
     */
    public const FLOW_META = '_bwsm_flow_id';

    /**
     * Coupon meta holding "<run id>:<step id>" of the step that created it.
     */
    public const STEP_META = '_bwsm_run_step';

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

        // Without a coupon the restore link output falls back to the plain cart link.
        $cart_url = isset( $context['trigger']['restore_url'] ) && is_string( $context['trigger']['restore_url'] ) ? $context['trigger']['restore_url'] : '';

        if ( $amount <= 0 ) {
            return [
                'created'     => false,
                'reason'      => 'invalid_amount',
                'restore_url' => $cart_url,
            ];
        }

        $run_id  = (int) ( $meta['run_id'] ?? 0 );
        $step    = $run_id > 0 ? $run_id . ':' . (string) ( $meta['node_id'] ?? '' ) : '';
        $created = '' !== $step ? self::find_for_step( $step ) : null;

        if ( null !== $created ) {
            return self::output( $created, $cart_url ) + [ 'reused' => true ];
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
        $coupon->update_meta_data( self::FLOW_META, (int) ( $meta['flow_id'] ?? 0 ) );
        if ( '' !== $step ) {
            $coupon->update_meta_data( self::STEP_META, $step );
        }

        if ( $days > 0 ) {
            $coupon->set_date_expires( time() + $days * DAY_IN_SECONDS );
        }
        if ( '' !== $email && is_email( $email ) ) {
            $coupon->set_email_restrictions( [ $email ] );
        }

        $coupon->save();

        return self::output( $coupon, $cart_url );
    }

    /**
     * The coupon created earlier by a run step, if any.
     *
     * @param string $step "<run id>:<step id>".
     */
    private static function find_for_step( string $step ): ?WC_Coupon
    {
        $ids = get_posts(
            [
                'post_type'        => 'shop_coupon',
                'post_status'      => 'any',
                'fields'           => 'ids',
                'posts_per_page'   => 1,
                'no_found_rows'    => true,
                'suppress_filters' => true,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Looked up once per coupon step.
                'meta_key'         => self::STEP_META,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
                'meta_value'       => $step,
            ]
        );

        if ( empty( $ids ) ) {
            return null;
        }

        $coupon = new WC_Coupon( (int) $ids[0] );

        return $coupon->get_id() > 0 ? $coupon : null;
    }

    /**
     * Output fields of the step for a coupon.
     *
     * @return array<string, mixed>
     */
    private static function output( WC_Coupon $coupon, string $cart_url ): array
    {
        $code        = (string) $coupon->get_code();
        $restore_url = '' !== $cart_url && $coupon->get_id() > 0 ? CartTracker::restore_url_with_coupon( $cart_url, $code ) : '';
        $expires     = $coupon->get_date_expires();

        return [
            'created'     => $coupon->get_id() > 0,
            'coupon_code' => strtoupper( $code ),
            'restore_url' => '' !== $restore_url ? $restore_url : $cart_url,
            'amount'      => 'percent' === $coupon->get_discount_type() ? $coupon->get_amount() . '%' : OrderData::money( (float) $coupon->get_amount(), (string) get_woocommerce_currency() ),
            'expires'     => null !== $expires ? date_i18n( (string) get_option( 'date_format' ), $expires->getTimestamp() ) : '',
        ];
    }

    public function fields(): array
    {
        return [
            'coupon_code' => __( 'Coupon code', 'beziworld-shop-marketing' ),
            'amount'      => __( 'Discount', 'beziworld-shop-marketing' ),
            'expires'     => __( 'Expiry date', 'beziworld-shop-marketing' ),
            'restore_url' => __( 'Link that restores the cart and applies the coupon', 'beziworld-shop-marketing' ),
        ];
    }

    /**
     * Delete expired, unused coupons created by flows.
     *
     * Used coupons are kept, because orders and sales reports refer to them.
     *
     * @param int $limit Maximum number of coupons deleted in one call.
     * @return int Number of coupons deleted.
     */
    public static function purge_expired( int $limit = 200 ): int
    {
        if ( ! class_exists( '\WC_Coupon' ) ) {
            return 0;
        }

        $ids = get_posts(
            [
                'post_type'        => 'shop_coupon',
                'post_status'      => 'any',
                'fields'           => 'ids',
                'posts_per_page'   => $limit,
                'no_found_rows'    => true,
                'suppress_filters' => true,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Daily clean-up limited to coupons created by the plugin.
                'meta_query'       => [
                    'relation' => 'AND',
                    [
                        'key'     => self::FLOW_META,
                        'compare' => 'EXISTS',
                    ],
                    [
                        'key'     => 'date_expires',
                        'value'   => [ 1, time() ],
                        'compare' => 'BETWEEN',
                        'type'    => 'NUMERIC',
                    ],
                    [
                        'key'     => 'usage_count',
                        'value'   => 0,
                        'compare' => '=',
                        'type'    => 'NUMERIC',
                    ],
                ],
            ]
        );

        $deleted = 0;
        foreach ( $ids as $id ) {
            $coupon = new WC_Coupon( (int) $id );
            if ( $coupon->get_id() > 0 && 0 === (int) $coupon->get_usage_count() ) {
                $coupon->delete( true );
                ++$deleted;
            }
        }

        return $deleted;
    }
}
