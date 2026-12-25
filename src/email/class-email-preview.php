<?php
/**
 * Email preview and test sends for the flow editor.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Email;

use Beziworld\ShopMarketing\Data\TokenEngine;
use Beziworld\ShopMarketing\Engine\ActionRegistry;
use Beziworld\ShopMarketing\Engine\TriggerRegistry;
use Beziworld\ShopMarketing\Integrations\Woocommerce\CartAbandonedTrigger;
use Beziworld\ShopMarketing\Integrations\Woocommerce\OrderData;
use Beziworld\ShopMarketing\Integrations\Woocommerce\OrderStatusChangedTrigger;
use Beziworld\ShopMarketing\Integrations\Woocommerce\OrderUnpaidTrigger;
use Beziworld\ShopMarketing\Integrations\Woocommerce\WoocommerceIntegration;
use Beziworld\ShopMarketing\Repositories\CartRepository;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Renders a "Send email" step with sample data and sends it as a test.
 *
 * Sample data comes from the most recent order for the order triggers, from
 * the most recent saved cart for the abandoned cart trigger, and from built-in
 * placeholders otherwise (or when the shop has no orders or carts yet). Steps
 * before the email are filled with placeholder outputs, so tokens such as a
 * coupon code show a sample value.
 *
 * Test sends are limited to TEST_LIMIT per TEST_WINDOW seconds per user.
 * Test emails always use invented sample data, never data of real
 * customers, because they leave the shop; only the preview shown to the
 * shop staff in the editor reads the most recent order or cart.
 */
final class EmailPreview
{
    public const TEST_LIMIT = 10;

    public const TEST_WINDOW = 600;

    /**
     * Prefix of the option rows holding "<window start>:<count>" per user.
     */
    public const QUOTA_OPTION_PREFIX = 'bwsm_test_quota_';

    private TriggerRegistry $triggers;

    private ActionRegistry $actions;

    private TokenEngine $tokens;

    private Mailer $mailer;

    private CartRepository $carts;

    public function __construct( TriggerRegistry $triggers, ActionRegistry $actions, TokenEngine $tokens, Mailer $mailer, CartRepository $carts )
    {
        $this->triggers = $triggers;
        $this->actions  = $actions;
        $this->tokens   = $tokens;
        $this->mailer   = $mailer;
        $this->carts    = $carts;
    }

    /**
     * Render an email step with sample data.
     *
     * @param string                $trigger_key Trigger of the flow.
     * @param array<string, mixed>  $config      Step settings: subject, heading, body, marketing.
     * @param array<string, string> $steps       Earlier steps: step id => action key.
     * @param string                $recipient   Address used for the sample "email" field.
     * @param bool                  $synthetic   Use only invented sample data, never a real order or cart.
     * @return array{subject: string, heading: string, body: string, marketing: bool, html: string, source: string}
     */
    public function build( string $trigger_key, array $config, array $steps, string $recipient, bool $synthetic = false ): array
    {
        [ $trigger, $source ] = $synthetic
            ? [ $this->placeholders( $trigger_key, $recipient ), __( 'Built-in sample data.', 'beziworld-shop-marketing' ) ]
            : $this->sample_trigger( $trigger_key, $recipient );

        $context = [
            'trigger' => $trigger,
            'steps'   => $this->sample_steps( $steps, $trigger ),
        ];

        $subject   = sanitize_text_field( (string) $this->tokens->resolve( (string) ( $config['subject'] ?? '' ), $context ) );
        $heading   = sanitize_text_field( (string) $this->tokens->resolve( (string) ( $config['heading'] ?? '' ), $context ) );
        $body      = wp_kses_post( (string) $this->tokens->resolve( (string) ( $config['body'] ?? '' ), $context, true ) );
        $marketing = ! array_key_exists( 'marketing', $config ) || ! empty( $config['marketing'] );

        return [
            'subject'   => $subject,
            'heading'   => $heading,
            'body'      => $body,
            'marketing' => $marketing,
            'html'      => $this->mailer->render( $subject, $heading, $body, $marketing ),
            'source'    => $source,
        ];
    }

    /**
     * Render an email step with invented sample data and send it as a test.
     *
     * @param array<string, mixed>  $config See build().
     * @param array<string, string> $steps  See build().
     * @return array<string, mixed> Mailer result.
     */
    public function send_test( string $to, string $trigger_key, array $config, array $steps ): array
    {
        $email = $this->build( $trigger_key, $config, $steps, $to, true );

        return $this->mailer->send_test( $to, $email['subject'], $email['heading'], $email['body'], $email['marketing'] );
    }

    /**
     * Count a test send of a user, unless the user reached the limit.
     *
     * The counter lives in one options row, "<window start>:<count>", and is
     * incremented by a single INSERT ... ON DUPLICATE KEY UPDATE statement that
     * also starts a new window once the old one has passed. The database
     * applies it atomically, so concurrent requests cannot together exceed the
     * limit; under contention a request may be refused slightly early, never
     * late.
     *
     * @return bool False when the limit is reached.
     */
    public function consume_test_quota( int $user_id ): bool
    {
        global $wpdb;

        $name  = self::QUOTA_OPTION_PREFIX . $user_id;
        $now   = time();
        $fresh = $now . ':1';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic counter; the options API has no atomic increment.
        $updated = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )
                ON DUPLICATE KEY UPDATE option_value = IF(
                    CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) <= %d,
                    %s,
                    CONCAT( SUBSTRING_INDEX( option_value, ':', 1 ), ':', CAST( SUBSTRING_INDEX( option_value, ':', -1 ) AS UNSIGNED ) + 1 )
                )",
                $wpdb->options,
                $name,
                $fresh,
                $now - self::TEST_WINDOW,
                $fresh
            )
        );

        if ( false === $updated ) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the counter written above, bypassing the options cache.
        $value = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
        $parts = explode( ':', $value );

        return 2 === count( $parts ) && (int) $parts[1] <= self::TEST_LIMIT;
    }

    /**
     * Trigger fields for the preview and a description of where they came from.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function sample_trigger( string $trigger_key, string $recipient ): array
    {
        if ( WoocommerceIntegration::available() ) {
            if ( in_array( $trigger_key, [ WoocommerceIntegration::ORDER_PLACED, WoocommerceIntegration::ORDER_PAID, WoocommerceIntegration::ORDER_COMPLETED, OrderStatusChangedTrigger::KEY, OrderUnpaidTrigger::KEY ], true ) ) {
                $orders = wc_get_orders(
                    [
                        'limit'   => 1,
                        'type'    => 'shop_order',
                        'orderby' => 'ID',
                        'order'   => 'DESC',
                    ]
                );
                $order  = is_array( $orders ) ? reset( $orders ) : null;

                if ( $order instanceof WC_Order ) {
                    $context                = OrderData::order_context( $order );
                    $context['status_from'] = 'processing';
                    $context['status_to']   = (string) $order->get_status();
                    $context['payment_url'] = (string) wc_get_checkout_url();

                    return [
                        $context,
                        /* translators: %s: order number. */
                        sprintf( __( 'Sample data from order #%s.', 'beziworld-shop-marketing' ), $order->get_order_number() ),
                    ];
                }
            }

            if ( CartAbandonedTrigger::KEY === $trigger_key ) {
                $cart = $this->carts->latest();

                if ( null !== $cart ) {
                    return [
                        OrderData::cart_context( $cart, (string) wc_get_cart_url() ),
                        __( 'Sample data from the most recent saved cart.', 'beziworld-shop-marketing' ),
                    ];
                }
            }
        }

        return [ $this->placeholders( $trigger_key, $recipient ), __( 'Built-in sample data.', 'beziworld-shop-marketing' ) ];
    }

    /**
     * Invented sample values for every field of a trigger.
     *
     * Nothing here is read from orders, carts or user accounts: names, the
     * order number, totals and item lines are made up, links point to the
     * shop's home page and the email address is the test recipient's.
     *
     * @return array<string, mixed>
     */
    private function placeholders( string $trigger_key, string $recipient ): array
    {
        $trigger  = $this->triggers->get( $trigger_key );
        $name     = _x( 'Alex', 'sample first name in test emails', 'beziworld-shop-marketing' );
        $product  = _x( 'Sample product', 'sample product name in test emails', 'beziworld-shop-marketing' );
        $currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
        $total    = OrderData::money( 49.98, $currency );

        $invented = [
            'email'             => $recipient,
            'first_name'        => $name,
            'last_name'         => _x( 'Sample', 'sample last name in test emails', 'beziworld-shop-marketing' ),
            'display_name'      => $name,
            'greeting'          => OrderData::greeting( $name ),
            'order_number'      => '1001',
            'order_id'          => 1001,
            'total'             => $total,
            'total_raw'         => 49.98,
            'cart_total'        => $total,
            'cart_total_raw'    => 49.98,
            'currency'          => $currency,
            'item_count'        => 2,
            'product_names'     => $product,
            'items_html'        => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="padding:6px 0;">' . esc_html( $product ) . ' &times; 2</td><td style="padding:6px 0;text-align:right;">' . esc_html( $total ) . '</td></tr></table>',
            'review_links_html' => '<ul style="padding-left:18px;"><li style="margin:6px 0;"><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( $product ) . '</a></li></ul>',
            'marketing_consent' => 'yes',
            'is_first_order'    => 'yes',
            'status'            => 'completed',
            'status_from'       => 'processing',
            'status_to'         => 'completed',
        ];

        $values = [];
        foreach ( null === $trigger ? [] : $trigger->fields() as $field => $label ) {
            $values[ $field ] = $invented[ $field ] ?? $this->placeholder( (string) $field, (string) $label );
        }

        return array_merge( $values, array_intersect_key( $invented, array_flip( [ 'email', 'first_name', 'greeting' ] ) ) );
    }

    /**
     * Sample outputs of the steps before the email.
     *
     * @param array<string, string> $steps   Step id => action key.
     * @param array<string, mixed>  $trigger Sample trigger fields.
     * @return array<string, array<string, mixed>>
     */
    private function sample_steps( array $steps, array $trigger ): array
    {
        $outputs = [];

        foreach ( $steps as $step_id => $action_key ) {
            $action = $this->actions->get( (string) $action_key );
            if ( null === $action ) {
                continue;
            }

            $output = [];
            foreach ( $action->fields() as $field => $label ) {
                switch ( (string) $field ) {
                    case 'coupon_code':
                        $output[ $field ] = 'SAMPLE-' . strtoupper( substr( md5( (string) $step_id ), 0, 6 ) );
                        break;
                    case 'amount':
                        $output[ $field ] = '10%';
                        break;
                    case 'expires':
                        $output[ $field ] = date_i18n( (string) get_option( 'date_format' ), time() + WEEK_IN_SECONDS );
                        break;
                    case 'restore_url':
                        $output[ $field ] = (string) ( $trigger['restore_url'] ?? home_url( '/' ) );
                        break;
                    default:
                        $output[ $field ] = $this->placeholder( (string) $field, (string) $label );
                }
            }

            $outputs[ (string) $step_id ] = $output;
        }

        return $outputs;
    }

    /**
     * A readable placeholder for a field: links point to the shop, markup
     * fields show their label in a paragraph, other fields their label.
     */
    private function placeholder( string $field, string $label ): string
    {
        if ( '_url' === substr( $field, -4 ) || 'url' === $field ) {
            return home_url( '/' );
        }

        if ( '_html' === substr( $field, -5 ) ) {
            return '<p>[' . esc_html( $label ) . ']</p>';
        }

        return '[' . $label . ']';
    }
}
