<?php
/**
 * Abandoned cart tracking.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Email\LinkSigner;
use Beziworld\ShopMarketing\Repositories\CartRepository;
use Beziworld\ShopMarketing\Repositories\EventRepository;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use Beziworld\ShopMarketing\Settings;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Captures carts at checkout and turns idle ones into the abandoned cart trigger.
 *
 * Capture is opt-in on two levels: it happens only while an active flow uses
 * the abandoned cart trigger, and only after the shopper ticks the consent
 * checkbox shown under the email field (classic and block checkout). Unticking
 * it deletes the stored cart.
 *
 * Lifecycle:
 * 1. The shopper enters an email and consents: the cart snapshot is stored
 *    under a random token kept in the WooCommerce session.
 * 2. Cart changes refresh the snapshot.
 * 3. A scheduler tick finds carts idle longer than the configured time, marks
 *    them abandoned (once) and fires the trigger with subject "cart:<token>".
 * 4. The restore link in the email rebuilds the cart and opens checkout.
 * 5. Placing an order marks the cart converted, cancels its pending reminders
 *    and, when reminders were already sent, records a conversion with the order
 *    total for each flow involved.
 */
final class CartTracker
{
    public const SESSION_KEY = 'bwsm_cart_token';

    /**
     * Session counter of placed orders; part of the token, so the next cart of
     * the same session gets a new token after an order.
     */
    private const GENERATION_KEY = 'bwsm_cart_generation';

    private const RESTORE_QUERY = 'bwsm_restore';

    private const CLASSIC_FIELD = 'bwsm_consent';

    private const AJAX_ACTION = 'bwsm_capture_cart';

    private CartRepository $carts;

    private FlowRunRepository $runs;

    private EventRepository $events;

    public function __construct( CartRepository $carts, FlowRunRepository $runs, EventRepository $events )
    {
        $this->carts  = $carts;
        $this->runs   = $runs;
        $this->events = $events;
    }

    public function register(): void
    {
        // Restore links and conversions keep working even after the flow is switched off.
        add_action( 'wp_loaded', [ $this, 'maybe_restore' ], 20 );
        add_action( 'woocommerce_checkout_order_processed', [ $this, 'convert_classic' ], 20, 3 );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'convert_order' ], 20, 1 );
        add_action( 'bwsm_tick', [ $this, 'sweep' ] );

        if ( ! self::consent_needed() ) {
            return;
        }

        // The consent checkbox: block checkout (contact step) and classic checkout (under the email).
        add_action( 'woocommerce_init', [ $this, 'register_block_field' ] );
        add_filter( 'woocommerce_checkout_fields', [ $this, 'add_classic_field' ] );

        if ( ! self::enabled() ) {
            return;
        }

        // Cart capture on every checkout update.
        add_action( 'woocommerce_store_api_cart_update_customer_from_request', [ $this, 'capture_from_store_api' ], 20, 2 );
        add_action( 'woocommerce_store_api_checkout_update_draft', [ $this, 'capture_from_draft' ], 20, 1 );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'capture_from_draft_order' ], 20, 2 );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_classic_script' ] );
        add_action( 'wc_ajax_' . self::AJAX_ACTION, [ $this, 'capture_from_ajax' ] );
        add_action( 'woocommerce_cart_updated', [ $this, 'refresh_snapshot' ] );
    }

    /**
     * Whether any active flow listens to abandoned carts.
     */
    public static function enabled(): bool
    {
        return FlowRepository::is_trigger_active( CartAbandonedTrigger::KEY );
    }

    /**
     * Whether the consent checkbox is needed: some active flow sends emails
     * after a WooCommerce event (an abandoned cart or an order).
     */
    public static function consent_needed(): bool
    {
        foreach ( WoocommerceIntegration::trigger_keys() as $key ) {
            if ( FlowRepository::is_trigger_active( $key ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Signed link that restores a cart and opens the checkout.
     */
    public static function restore_url( string $token ): string
    {
        return add_query_arg( self::RESTORE_QUERY, LinkSigner::sign( [ 'c' => $token ] ), home_url( '/' ) );
    }

    /*
     * ---------------------------------------------------------------------
     * Consent fields
     * ---------------------------------------------------------------------
     */

    public function register_block_field(): void
    {
        if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
            return;
        }

        woocommerce_register_additional_checkout_field(
            [
                'id'       => OrderData::CONSENT_FIELD,
                'label'    => Settings::consent_label(),
                'location' => 'contact',
                'type'     => 'checkbox',
            ]
        );
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $fields
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function add_classic_field( array $fields ): array
    {
        $fields['billing'][ self::CLASSIC_FIELD ] = [
            'type'     => 'checkbox',
            'label'    => Settings::consent_label(),
            'required' => false,
            'class'    => [ 'form-row-wide' ],
            'priority' => 115,
        ];

        return $fields;
    }

    public function enqueue_classic_script(): void
    {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
            return;
        }

        $page_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'checkout' ) : 0;
        if ( $page_id > 0 && has_block( 'woocommerce/checkout', $page_id ) ) {
            return;
        }

        wp_enqueue_script( 'bwsm-classic-checkout', BWSM_PLUGIN_URL . 'assets/js/classic-checkout.js', [ 'jquery' ], BWSM_VERSION, true );
        wp_localize_script(
            'bwsm-classic-checkout',
            'bwsmCheckout',
            [
                'url'   => \WC_AJAX::get_endpoint( self::AJAX_ACTION ),
                'nonce' => wp_create_nonce( self::AJAX_ACTION ),
                'field' => self::CLASSIC_FIELD,
            ]
        );
    }

    /*
     * ---------------------------------------------------------------------
     * Capture
     * ---------------------------------------------------------------------
     */

    public function capture_from_ajax(): void
    {
        check_ajax_referer( self::AJAX_ACTION, 'nonce' );

        $email      = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
        $first_name = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
        $consent    = isset( $_POST['consent'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['consent'] ) );

        $this->capture( $email, $first_name, $consent );

        wp_send_json_success();
    }

    /**
     * Block checkout: the cart's customer data was updated.
     *
     * @param \WC_Customer     $customer
     * @param \WP_REST_Request $request
     */
    public function capture_from_store_api( $customer, $request ): void
    {
        if ( $customer instanceof \WC_Customer ) {
            $this->capture( (string) $customer->get_billing_email(), (string) $customer->get_billing_first_name(), $this->block_consent( $request ) );
        }
    }

    /**
     * Block checkout: a field changed and no draft order exists yet (WooCommerce 10.8+).
     *
     * @param \WP_REST_Request $request
     */
    public function capture_from_draft( $request ): void
    {
        $customer = WC()->customer;
        if ( $customer instanceof \WC_Customer ) {
            $this->capture( (string) $customer->get_billing_email(), (string) $customer->get_billing_first_name(), $this->block_consent( $request ) );
        }
    }

    /**
     * Block checkout: a field changed while a draft order exists.
     *
     * @param WC_Order         $order
     * @param \WP_REST_Request $request
     */
    public function capture_from_draft_order( $order, $request ): void
    {
        if ( $order instanceof WC_Order && 'checkout-draft' === $order->get_status() ) {
            $this->capture( (string) $order->get_billing_email(), (string) $order->get_billing_first_name(), $this->block_consent( $request ) );
        }
    }

    /**
     * Store or forget the current cart depending on the shopper's consent.
     *
     * @param bool|null $consent True or false when the shopper's choice is part
     *                           of the request; null when it is not, in which
     *                           case an existing cart is refreshed and nothing
     *                           new is stored.
     */
    public function capture( string $email, string $first_name, ?bool $consent ): void
    {
        if ( ! function_exists( 'WC' ) || null === WC()->session || null === WC()->cart ) {
            return;
        }

        $token = (string) WC()->session->get( self::SESSION_KEY, '' );

        if ( false === $consent ) {
            if ( '' !== $token ) {
                // Consent withdrawn: forget the cart and any reminders already scheduled.
                $this->carts->delete_by_token( $token );
                $this->runs->cancel_by_subject( 'cart:' . $token );
                WC()->session->set( self::SESSION_KEY, null );
            }
            return;
        }

        if ( null === $consent && ( '' === $token || null === $this->carts->find_by_token( $token ) ) ) {
            return;
        }

        if ( ! is_email( $email ) ) {
            return;
        }

        if ( WC()->cart->is_empty() ) {
            return;
        }

        if ( '' === $token ) {
            WC()->session->set_customer_session_cookie( true );
            $token = self::session_token();
            WC()->session->set( self::SESSION_KEY, $token );
        }

        $this->carts->save( $token, $this->snapshot( $email, $first_name ) );
    }

    /**
     * Keep the stored snapshot in step with the cart.
     */
    public function refresh_snapshot(): void
    {
        if ( ! function_exists( 'WC' ) || null === WC()->session || null === WC()->cart ) {
            return;
        }

        $token = (string) WC()->session->get( self::SESSION_KEY, '' );
        if ( '' === $token ) {
            return;
        }

        $cart = $this->carts->find_by_token( $token );
        if ( null === $cart || CartRepository::STATUS_CONVERTED === $cart->status ) {
            return;
        }

        if ( WC()->cart->is_empty() ) {
            $this->carts->delete_by_token( $token );
            $this->runs->cancel_by_subject( 'cart:' . $token );
            return;
        }

        $snapshot = $this->snapshot( (string) $cart->email, (string) $cart->first_name );

        if ( md5( (string) wp_json_encode( $snapshot['contents'] ) ) !== (string) $cart->contents_hash ) {
            $this->carts->save( $token, $snapshot );
        }
    }

    /**
     * The cart token of the current session.
     *
     * Derived from the WooCommerce customer session rather than random, so two
     * checkout requests sent at the same moment (the block checkout does that)
     * arrive at the same token and update one cart instead of creating two.
     */
    private static function session_token(): string
    {
        $generation = (int) WC()->session->get( self::GENERATION_KEY, 0 );

        return substr( hash_hmac( 'sha256', WC()->session->get_customer_id() . '|' . $generation, wp_salt( 'auth' ) . 'bwsm-cart' ), 0, 32 );
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot( string $email, string $first_name ): array
    {
        $items = [];
        foreach ( WC()->cart->get_cart() as $item ) {
            $items[] = [
                'product_id'   => (int) ( $item['product_id'] ?? 0 ),
                'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
                'quantity'     => (int) ( $item['quantity'] ?? 1 ),
                'variation'    => isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : [],
            ];
        }

        $total = (float) WC()->cart->get_total( 'edit' );
        if ( $total <= 0 ) {
            $total = (float) WC()->cart->get_subtotal() + (float) WC()->cart->get_subtotal_tax();
        }

        return [
            'email'      => $email,
            'user_id'    => get_current_user_id(),
            'first_name' => $first_name,
            'contents'   => $items,
            'total'      => $total,
            'currency'   => get_woocommerce_currency(),
            'locale'     => determine_locale(),
            'consent'    => true,
        ];
    }

    /**
     * The shopper's choice sent by the block checkout.
     *
     * Requests that change the consent checkbox carry it in additional_fields;
     * other requests (for example an address update) do not, and then the
     * value WooCommerce stored for the customer is used. Null means the choice
     * is not known, which is different from an explicit "no".
     *
     * @param mixed $request
     */
    private function block_consent( $request ): ?bool
    {
        if ( $request instanceof \WP_REST_Request ) {
            $fields = $request->get_param( 'additional_fields' );
            if ( is_array( $fields ) && array_key_exists( OrderData::CONSENT_FIELD, $fields ) ) {
                return (bool) $fields[ OrderData::CONSENT_FIELD ];
            }
        }

        return true === $this->customer_consent() ? true : null;
    }

    /**
     * The consent value WooCommerce stored for the current customer, or null.
     */
    private function customer_consent(): ?bool
    {
        $controller = self::checkout_fields();
        if ( null === $controller || ! WC()->customer instanceof \WC_Customer ) {
            return null;
        }

        $value = $controller->get_field_from_object( OrderData::CONSENT_FIELD, WC()->customer, 'other' );

        return '' === $value || null === $value ? null : (bool) $value;
    }

    /**
     * The block checkout's additional fields service, when available.
     *
     * @return \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields|null
     */
    private static function checkout_fields()
    {
        if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Package' ) ) {
            return null;
        }

        try {
            return \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
        } catch ( \Throwable $e ) {
            return null;
        }
    }

    /*
     * ---------------------------------------------------------------------
     * Abandonment
     * ---------------------------------------------------------------------
     */

    /**
     * Mark idle carts abandoned and fire the trigger for each of them.
     *
     * @return int Number of carts marked abandoned.
     */
    public function sweep(): int
    {
        if ( ! self::enabled() || ! function_exists( 'wc_get_product' ) ) {
            return 0;
        }

        $cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) Settings::get( 'abandon_after_minutes' ) * MINUTE_IN_SECONDS );
        $count  = 0;

        foreach ( $this->carts->idle_since( $cutoff, 50 ) as $cart ) {
            if ( ! $this->carts->mark_abandoned( (string) $cart->token ) ) {
                continue;
            }

            ++$count;

            /**
             * Fires once for every cart that became abandoned. Same name as
             * CartAbandonedTrigger::EVENT, written out for static analysis.
             *
             * @param array<string, mixed> $context Trigger fields.
             * @param string               $subject "cart:<token>".
             */
            do_action(
                'bwsm_cart_abandoned',
                OrderData::cart_context( $cart, self::restore_url( (string) $cart->token ) ),
                'cart:' . $cart->token
            );
        }

        return $count;
    }

    /*
     * ---------------------------------------------------------------------
     * Restore
     * ---------------------------------------------------------------------
     */

    public function maybe_restore(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Link from an email; authenticity comes from the HMAC-signed token.
        if ( ! isset( $_GET[ self::RESTORE_QUERY ] ) || ! function_exists( 'WC' ) || is_admin() ) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
        $payload = LinkSigner::verify( sanitize_text_field( wp_unslash( $_GET[ self::RESTORE_QUERY ] ) ) );
        $cart    = null === $payload ? null : $this->carts->find_by_token( (string) ( $payload['c'] ?? '' ) );

        if ( null === $cart || CartRepository::STATUS_CONVERTED === $cart->status || null === WC()->cart || null === WC()->session ) {
            wp_safe_redirect( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ) );
            exit;
        }

        $items = json_decode( (string) $cart->contents, true );

        WC()->session->set_customer_session_cookie( true );
        WC()->cart->empty_cart();

        foreach ( is_array( $items ) ? $items : [] as $item ) {
            WC()->cart->add_to_cart(
                (int) ( $item['product_id'] ?? 0 ),
                max( 1, (int) ( $item['quantity'] ?? 1 ) ),
                (int) ( $item['variation_id'] ?? 0 ),
                isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : []
            );
        }

        WC()->session->set( self::SESSION_KEY, (string) $cart->token );

        if ( WC()->customer instanceof \WC_Customer ) {
            WC()->customer->set_billing_email( (string) $cart->email );
            if ( '' !== (string) $cart->first_name ) {
                WC()->customer->set_billing_first_name( (string) $cart->first_name );
            }

            // The shopper agreed when the cart was saved; keep the box ticked on this device too.
            $controller = self::checkout_fields();
            if ( null !== $controller ) {
                $controller->persist_field_for_customer( OrderData::CONSENT_FIELD, true, WC()->customer, 'other' );
            }

            WC()->customer->save();
        }

        $this->carts->mark_recovered( (string) $cart->token );

        wp_safe_redirect( wc_get_checkout_url() );
        exit;
    }

    /*
     * ---------------------------------------------------------------------
     * Conversion
     * ---------------------------------------------------------------------
     */

    /**
     * Classic checkout placed an order.
     *
     * @param int                  $order_id
     * @param array<string, mixed> $posted_data
     * @param WC_Order             $order
     */
    public function convert_classic( $order_id, $posted_data, $order ): void
    {
        if ( ! $order instanceof WC_Order ) {
            $order = wc_get_order( (int) $order_id );
        }

        if ( $order instanceof WC_Order ) {
            // The checkout request was verified by WooCommerce before this hook fires.
            $consent = is_array( $posted_data ) && ! empty( $posted_data[ self::CLASSIC_FIELD ] );
            $order->update_meta_data( OrderData::CONSENT_META, $consent ? 'yes' : 'no' );
            $order->save();

            $this->convert_order( $order );
        }
    }

    /**
     * An order was placed: record consent, close the cart and attribute revenue.
     *
     * @param WC_Order $order
     */
    public function convert_order( $order ): void
    {
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        if ( '' === (string) $order->get_meta( OrderData::CONSENT_META ) ) {
            $order->update_meta_data( OrderData::CONSENT_META, $this->order_block_consent( $order ) ? 'yes' : 'no' );
            $order->save();
        }

        $tokens = [];

        if ( function_exists( 'WC' ) && null !== WC()->session ) {
            $session_token = (string) WC()->session->get( self::SESSION_KEY, '' );
            if ( '' !== $session_token ) {
                $tokens[] = $session_token;
            }
            WC()->session->set( self::SESSION_KEY, null );
            WC()->session->set( self::GENERATION_KEY, (int) WC()->session->get( self::GENERATION_KEY, 0 ) + 1 );
        }

        // Carts left by the same shopper on another device are closed as well.
        foreach ( $this->carts->pending_for_email( (string) $order->get_billing_email() ) as $pending ) {
            $tokens[] = (string) $pending->token;
        }

        foreach ( array_unique( $tokens ) as $token ) {
            $cart = $this->carts->find_by_token( $token );
            if ( null === $cart || CartRepository::STATUS_CONVERTED === $cart->status ) {
                continue;
            }

            $subject = 'cart:' . $token;

            if ( CartRepository::STATUS_ABANDONED === $cart->status ) {
                $credited = [];
                foreach ( $this->runs->for_subject( $subject ) as $run ) {
                    if ( isset( $credited[ (int) $run->flow_id ] ) ) {
                        continue;
                    }
                    $credited[ (int) $run->flow_id ] = true;
                    $this->events->record( (int) $run->flow_id, (int) $run->id, '', EventRepository::TYPE_CONVERSION, '', (float) $order->get_total() );
                }
            }

            $this->runs->cancel_by_subject( $subject );
            $this->carts->mark_converted( $token, $order->get_id() );
        }
    }

    private function order_block_consent( WC_Order $order ): bool
    {
        $controller = self::checkout_fields();

        return null !== $controller && (bool) $controller->get_field_from_object( OrderData::CONSENT_FIELD, $order, 'other' );
    }
}
