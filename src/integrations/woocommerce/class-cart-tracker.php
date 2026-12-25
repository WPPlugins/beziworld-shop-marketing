<?php
/**
 * Abandoned cart tracking.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Email\LinkSigner;
use Beziworld\ShopMarketing\Engine\FlowRunner;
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
 *    under a random token kept in the WooCommerce session, together with the
 *    proof of consent (time, checkbox label and checkout type).
 * 2. Cart changes refresh the snapshot.
 * 3. A scheduler tick finds carts idle longer than the configured time, marks
 *    them abandoned (once) and fires the trigger with subject "cart:<token>".
 * 4. The restore link in the email, valid for the cart retention period,
 *    merges the saved items into the shopper's current cart, applies the flow
 *    coupon when the link carries one and opens checkout.
 * 5. Placing an order links the cart to it. Once the order is paid, or
 *    accepted for payment by bank transfer or on delivery, the cart is
 *    converted and its reminders are cancelled. While an online payment is
 *    missing, the cart stays open. A conversion with the order total is
 *    recorded for each flow whose run actually sent at least one email for the
 *    cart; it is reduced by refunds and removed when the order is cancelled.
 */
final class CartTracker
{
    public const SESSION_KEY = 'bwsm_cart_token';

    /**
     * Session counter of finished carts; part of the token, so the next cart
     * of the same session gets a new token.
     */
    private const GENERATION_KEY = 'bwsm_cart_generation';

    /**
     * Number of consecutive counter values tried before a time-based one.
     */
    private const MAX_GENERATIONS = 25;

    /**
     * Order meta: tokens of the carts the order came from.
     */
    public const ORDER_CARTS_META = '_bwsm_carts';

    /**
     * Order meta: runs credited with the order, run_id => flow_id.
     */
    public const ORDER_CONVERSIONS_META = '_bwsm_conversions';

    private const RESTORE_QUERY = 'bwsm_restore';

    public const CLASSIC_FIELD = 'bwsm_consent';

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
        add_action( 'woocommerce_order_status_changed', [ $this, 'follow_order_status' ], 20, 4 );
        add_action( 'woocommerce_order_refunded', [ $this, 'update_revenue' ], 20, 1 );
        add_filter( FlowRunner::RELEVANT_FILTER, [ $this, 'is_run_relevant' ], 10, 2 );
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
     *
     * The link expires after the cart retention period, the time after which
     * the saved cart itself is deleted.
     *
     * @param string $token  Cart token.
     * @param string $coupon Coupon code to apply on restore, or empty.
     */
    public static function restore_url( string $token, string $coupon = '' ): string
    {
        return self::signed_restore_url(
            [
                'c' => $token,
                'x' => time() + self::link_lifetime(),
            ],
            $coupon
        );
    }

    /**
     * A restore link that also applies a coupon, derived from an existing one.
     *
     * The expiry of the original link is kept. Returns an empty string when
     * the given URL is not a valid restore link.
     */
    public static function restore_url_with_coupon( string $restore_url, string $coupon ): string
    {
        parse_str( (string) wp_parse_url( $restore_url, PHP_URL_QUERY ), $args );

        $payload = isset( $args[ self::RESTORE_QUERY ] ) && is_string( $args[ self::RESTORE_QUERY ] ) ? LinkSigner::verify( $args[ self::RESTORE_QUERY ] ) : null;

        if ( null === $payload || '' === (string) ( $payload['c'] ?? '' ) ) {
            return '';
        }

        return self::signed_restore_url( $payload, $coupon );
    }

    /**
     * @param array<string, mixed> $payload Link payload: c (cart token), x (expiry timestamp).
     */
    private static function signed_restore_url( array $payload, string $coupon ): string
    {
        $coupon = function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( $coupon ) : trim( $coupon );

        if ( '' !== $coupon ) {
            $payload['k'] = $coupon;
        } else {
            unset( $payload['k'] );
        }

        return add_query_arg( self::RESTORE_QUERY, LinkSigner::sign( $payload ), home_url( '/' ) );
    }

    /**
     * Lifetime of a restore link in seconds: the cart retention period.
     */
    private static function link_lifetime(): int
    {
        return max( 1, (int) Settings::get( 'cart_retention_days' ) ) * DAY_IN_SECONDS;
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

        $this->capture( $email, $first_name, $consent, OrderData::SOURCE_CLASSIC );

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
            $this->capture( (string) $customer->get_billing_email(), (string) $customer->get_billing_first_name(), $this->block_consent( $request ), OrderData::SOURCE_BLOCK );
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
            $this->capture( (string) $customer->get_billing_email(), (string) $customer->get_billing_first_name(), $this->block_consent( $request ), OrderData::SOURCE_BLOCK );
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
            $this->capture( (string) $order->get_billing_email(), (string) $order->get_billing_first_name(), $this->block_consent( $request ), OrderData::SOURCE_BLOCK );
        }
    }

    /**
     * Store or forget the current cart depending on the shopper's consent.
     *
     * @param bool|null $consent True or false when the shopper's choice is part
     *                           of the request; null when it is not, in which
     *                           case an existing cart is refreshed and nothing
     *                           new is stored.
     * @param string    $source  Checkout the request came from (OrderData::SOURCE_*),
     *                           recorded as part of the consent proof.
     */
    public function capture( string $email, string $first_name, ?bool $consent, string $source = '' ): void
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
                self::release_session();
            }
            return;
        }

        $cart = '' === $token ? null : $this->carts->find_by_token( $token );

        if ( null !== $cart && CartRepository::STATUS_CONVERTED === $cart->status ) {
            // The previous cart was bought; this is the next one.
            $cart  = null;
            $token = '';
        } elseif ( null === $cart && '' !== $token && [] !== $this->runs->for_subject( 'cart:' . $token ) ) {
            // The saved cart is gone but had a sequence; a new cart needs its own.
            $token = '';
        }

        if ( null === $consent && null === $cart ) {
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
            $token = $this->session_token();
            WC()->session->set( self::SESSION_KEY, $token );
        }

        $this->carts->save( $token, $this->snapshot( $email, $first_name, true === $consent ? $source : '' ) );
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
            // The cart is emptied on the way to the payment page too; a cart linked to an order waits for its result.
            if ( (int) $cart->order_id < 1 ) {
                $this->carts->delete_by_token( $token );
                $this->runs->cancel_by_subject( 'cart:' . $token );
            }
            self::release_session();
            return;
        }

        $snapshot = $this->snapshot( (string) $cart->email, (string) $cart->first_name );

        if ( md5( (string) wp_json_encode( $snapshot['contents'] ) ) !== (string) $cart->contents_hash ) {
            $this->carts->save( $token, $snapshot );
        }
    }

    /**
     * A token for a new cart of the current session.
     *
     * Derived from the WooCommerce customer session rather than random, so two
     * checkout requests sent at the same moment (the block checkout does that)
     * arrive at the same token and update one cart instead of creating two.
     *
     * The session of a logged-in customer always has the same ID, but its
     * counter is lost when the session expires. The counter is therefore moved
     * past every token that belongs to a finished cart or already had a
     * reminder sequence.
     */
    private function session_token(): string
    {
        $generation = (int) WC()->session->get( self::GENERATION_KEY, 0 );
        $token      = self::token_for( $generation );

        for ( $tries = 1; ! $this->is_token_free( $token ); $tries++ ) {
            $generation = self::MAX_GENERATIONS === $tries ? time() : $generation + 1;
            $token      = self::token_for( $generation );
        }

        WC()->session->set( self::GENERATION_KEY, $generation );

        return $token;
    }

    /**
     * Whether a token is unused or belongs to an open cart that was not
     * ordered and had no reminders.
     */
    private function is_token_free( string $token ): bool
    {
        $cart = $this->carts->find_by_token( $token );

        return ( null === $cart || ( CartRepository::STATUS_ACTIVE === $cart->status && (int) $cart->order_id < 1 ) )
            && [] === $this->runs->for_subject( 'cart:' . $token );
    }

    private static function token_for( int $generation ): string
    {
        return substr( hash_hmac( 'sha256', WC()->session->get_customer_id() . '|' . $generation, wp_salt( 'auth' ) . 'bwsm-cart' ), 0, 32 );
    }

    /**
     * The current cart as data for the carts table.
     *
     * @param string $consent_source Checkout on which consent was just given, or
     *                               empty when the request carries no new consent.
     * @return array<string, mixed>
     */
    private function snapshot( string $email, string $first_name, string $consent_source = '' ): array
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

        $snapshot = [
            'email'      => $email,
            'user_id'    => get_current_user_id(),
            'first_name' => $first_name,
            'contents'   => $items,
            'total'      => $total,
            'currency'   => get_woocommerce_currency(),
            'locale'     => determine_locale(),
            'consent'    => true,
        ];

        if ( '' !== $consent_source ) {
            $snapshot['consent_source'] = $consent_source;
            $snapshot['consent_label']  = Settings::consent_label();
        }

        return $snapshot;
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
     * A cart whose order was paid is closed instead, and a cart whose order
     * already has a payment reminder fires no trigger, so the shopper does not
     * get two messages about the same purchase. When the same shopper left an
     * older cart, its remaining reminders are cancelled: one sequence at a time.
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
            $order = (int) $cart->order_id > 0 ? wc_get_order( (int) $cart->order_id ) : null;

            if ( $order instanceof WC_Order && $order->has_status( self::closing_statuses( $order ) ) ) {
                $this->carts->mark_converted( (string) $cart->token, $order->get_id() );
                continue;
            }

            if ( ! $this->carts->mark_abandoned( (string) $cart->token ) ) {
                continue;
            }

            ++$count;

            if ( $order instanceof WC_Order && $this->has_payment_reminder( $order ) ) {
                continue;
            }

            foreach ( $this->carts->pending_for_email( (string) $cart->email ) as $other ) {
                if ( (int) $other->id < (int) $cart->id ) {
                    $this->runs->cancel_by_subject( 'cart:' . $other->token );
                }
            }

            // Translated trigger fields such as the greeting use the shopper's language.
            $locale   = (string) $cart->locale;
            $switched = '' !== $locale && switch_to_locale( $locale );
            $context  = OrderData::cart_context( $cart, self::restore_url( (string) $cart->token ) );
            if ( $switched ) {
                restore_previous_locale();
            }

            /**
             * Fires once for every cart that became abandoned. Same name as
             * CartAbandonedTrigger::EVENT, written out for static analysis.
             *
             * @param array<string, mixed> $context Trigger fields.
             * @param string               $subject "cart:<token>".
             */
            do_action( 'bwsm_cart_abandoned', $context, 'cart:' . $cart->token );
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

        if ( $this->link_expired( $payload, $cart ) ) {
            wc_add_notice( __( 'This link to your saved cart has expired.', 'beziworld-shop-marketing' ), 'notice' );
            wp_safe_redirect( wc_get_cart_url() );
            exit;
        }

        WC()->session->set_customer_session_cookie( true );
        WC()->session->set( self::SESSION_KEY, (string) $cart->token );

        // The customer's email is set first: coupons restricted to an address are validated against it.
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

        $items  = json_decode( (string) $cart->contents, true );
        $incomplete = $this->merge_items( is_array( $items ) ? $items : [] );

        if ( ! empty( $incomplete ) ) {
            wc_add_notice(
                sprintf(
                    /* translators: %s: comma-separated list of product names. */
                    __( 'Some products from your saved cart could not be added, or not in the saved quantity: %s.', 'beziworld-shop-marketing' ),
                    implode( ', ', $incomplete )
                ),
                'notice'
            );
        }

        $coupon = isset( $payload['k'] ) && is_string( $payload['k'] ) ? wc_format_coupon_code( $payload['k'] ) : '';
        if ( '' !== $coupon && wc_coupons_enabled() && ! WC()->cart->is_empty() && ! WC()->cart->has_discount( $coupon ) ) {
            WC()->cart->apply_coupon( $coupon );
        }

        $this->carts->mark_recovered( (string) $cart->token );

        wp_safe_redirect( wc_get_checkout_url() );
        exit;
    }

    /**
     * Whether a restore link is past its expiry.
     *
     * Links carry their expiry time. Links issued before expiry times were
     * signed fall back to the cart retention period counted from the moment
     * the cart was abandoned (or saved).
     *
     * @param array<string, mixed> $payload Verified link payload.
     * @param object               $cart    Row from the carts table.
     */
    private function link_expired( array $payload, object $cart ): bool
    {
        if ( isset( $payload['x'] ) ) {
            return time() > (int) $payload['x'];
        }

        $since = (string) ( $cart->abandoned_at ?? '' );
        $since = '' !== $since ? $since : (string) $cart->created_at;

        return time() > (int) strtotime( $since . ' UTC' ) + self::link_lifetime();
    }

    /**
     * Merge saved cart items into the current cart.
     *
     * Items already in the cart are kept; when the saved quantity is higher,
     * the quantity is raised to it instead of adding both up, so opening the
     * link twice does not double the cart. Every quantity is first limited to
     * what the shop allows (see allowed_quantity()). Products that cannot be
     * added at all (for example deleted or out of stock) and products limited
     * to a lower quantity are returned by name.
     *
     * @param array<int, mixed> $items Saved items: product_id, variation_id, quantity, variation.
     * @return array<int, string> Names of the products not restored in full.
     */
    private function merge_items( array $items ): array
    {
        $incomplete = [];

        foreach ( $items as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }

            $product_id   = (int) ( $item['product_id'] ?? 0 );
            $variation_id = (int) ( $item['variation_id'] ?? 0 );
            $quantity     = max( 1, (int) ( $item['quantity'] ?? 1 ) );
            $variation    = isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : [];
            $product      = wc_get_product( $variation_id > 0 ? $variation_id : $product_id );

            if ( ! $product instanceof \WC_Product ) {
                /* translators: %d: product ID. */
                $incomplete[] = sprintf( __( 'product #%d', 'beziworld-shop-marketing' ), $product_id );
                continue;
            }

            $name    = wp_strip_all_tags( $product->get_name() );
            $key     = WC()->cart->find_product_in_cart( WC()->cart->generate_cart_id( $product_id, $variation_id, $variation ) );
            $line    = '' !== $key ? (int) ( WC()->cart->get_cart_item( $key )['quantity'] ?? 0 ) : 0;
            $allowed = $this->allowed_quantity( $product, $quantity, $line );

            if ( $allowed < $quantity ) {
                $incomplete[] = $name;
            }

            if ( '' !== $key ) {
                if ( $line < $allowed ) {
                    WC()->cart->set_quantity( $key, $allowed );
                }
                continue;
            }

            if ( $allowed < 1 ) {
                continue;
            }

            try {
                $added = WC()->cart->add_to_cart( $product_id, $allowed, $variation_id, $variation );
            } catch ( \Exception $e ) {
                $added = false;
            }

            if ( false === $added && $allowed >= $quantity ) {
                $incomplete[] = $name;
            }
        }

        return array_values( array_unique( $incomplete ) );
    }

    /**
     * The highest quantity of a product the cart may hold, up to the wanted one.
     *
     * set_quantity() does not run the checks add_to_cart() does, so they are
     * applied here: a product sold individually is limited to one, the
     * quantity input maximum (woocommerce_quantity_input_max) is respected,
     * and without enough stock the quantity is lowered to the stock available.
     * Products that cannot be bought give 0.
     *
     * Stock is checked the way WooCommerce does it: quantities of every cart
     * line sharing the same stock (for example variations managed by their
     * parent) count together, keyed by get_stock_managed_by_id().
     *
     * @param int $line Quantity of the cart line this result replaces, 0 for a new line.
     */
    private function allowed_quantity( \WC_Product $product, int $wanted, int $line = 0 ): int
    {
        if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
            return 0;
        }

        $allowed = $product->is_sold_individually() ? min( 1, $wanted ) : $wanted;

        $max = (int) apply_filters( 'woocommerce_quantity_input_max', $product->get_max_purchase_quantity(), $product );
        if ( $max > 0 ) {
            $allowed = min( $allowed, $max );
        }

        $held   = WC()->cart->get_cart_item_quantities();
        $others = max( 0, (int) ( $held[ $product->get_stock_managed_by_id() ] ?? 0 ) - $line );

        if ( ! $product->has_enough_stock( $others + $allowed ) ) {
            $allowed = min( $allowed, max( 0, (int) $product->get_stock_quantity() - $others ) );
        }

        return max( 0, $allowed );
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
            OrderData::record_consent( $order, $consent, OrderData::SOURCE_CLASSIC );

            $this->convert_order( $order );
        }
    }

    /**
     * An order was placed: record the consent and link the shopper's carts to
     * the order. The carts are closed right away when the order is already
     * paid or accepted, otherwise by the later status change.
     *
     * @param WC_Order $order
     */
    public function convert_order( $order ): void
    {
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        if ( '' === (string) $order->get_meta( OrderData::CONSENT_META ) ) {
            OrderData::record_consent( $order, $this->order_block_consent( $order ), OrderData::SOURCE_BLOCK );
        }

        if ( '' === (string) $order->get_meta( OrderData::LOCALE_META ) ) {
            $order->update_meta_data( OrderData::LOCALE_META, determine_locale() );
        }

        $tokens = [];

        $session_token = self::current_token();
        if ( '' !== $session_token ) {
            $tokens[] = $session_token;
        }

        // Carts left by the same shopper on another device belong to the order as well.
        foreach ( $this->carts->pending_for_email( (string) $order->get_billing_email() ) as $pending ) {
            $tokens[] = (string) $pending->token;
        }

        $tokens = array_values( array_unique( $tokens ) );
        foreach ( $tokens as $token ) {
            $this->carts->link_order( $token, $order->get_id() );
        }

        $order->update_meta_data( self::ORDER_CARTS_META, $tokens );
        $order->save();

        if ( $order->has_status( self::closing_statuses( $order ) ) ) {
            $this->close_carts( $order );
        }
    }

    /**
     * Follow the order: close its carts once it is paid or accepted, and take
     * a conversion back when the order is refunded, cancelled or fails.
     *
     * @param int           $order_id
     * @param string        $from
     * @param string        $to
     * @param WC_Order|null $order
     */
    public function follow_order_status( $order_id, $from = '', $to = '', $order = null ): void
    {
        $order = $order instanceof WC_Order ? $order : wc_get_order( (int) $order_id );
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        if ( in_array( (string) $to, self::closing_statuses( $order ), true ) ) {
            $this->close_carts( $order );
        } elseif ( in_array( (string) $to, [ 'refunded', 'cancelled', 'failed' ], true ) ) {
            foreach ( array_keys( self::conversions( $order ) ) as $run_id ) {
                $this->events->delete_for_step( (int) $run_id, '', EventRepository::TYPE_CONVERSION );
            }
        }
    }

    /**
     * A refund was added: the credited revenue is what the shop keeps.
     *
     * @param int $order_id
     */
    public function update_revenue( $order_id ): void
    {
        $order = wc_get_order( (int) $order_id );
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        foreach ( array_keys( self::conversions( $order ) ) as $run_id ) {
            $this->events->update_amount( (int) $run_id, EventRepository::TYPE_CONVERSION, self::revenue( $order ) );
        }
    }

    /**
     * Whether a cart reminder is still needed when its next step is due.
     *
     * The status change of an order cancels the reminders itself; this is the
     * last check before a message leaves. While the "order is not paid" flow
     * looks after the order, the cart sequence gives way to it.
     *
     * @param mixed  $relevant
     * @param object $run Row from the runs table.
     */
    public function is_run_relevant( $relevant, $run ): bool
    {
        if ( ! $relevant ) {
            return false;
        }

        $subject = (string) $run->subject;
        if ( 0 !== strpos( $subject, 'cart:' ) ) {
            return true;
        }

        $cart = $this->carts->find_by_token( substr( $subject, 5 ) );
        if ( null === $cart ) {
            return true;
        }

        if ( CartRepository::STATUS_CONVERTED === $cart->status ) {
            return false;
        }

        $order = (int) $cart->order_id > 0 ? wc_get_order( (int) $cart->order_id ) : null;

        return ! $order instanceof WC_Order
            || ( ! $order->has_status( self::closing_statuses( $order ) ) && ! $this->has_payment_reminder( $order ) );
    }

    /**
     * Close the carts of an order, cancel their reminders and credit the
     * revenue once to each flow whose run emailed the shopper.
     */
    private function close_carts( WC_Order $order ): void
    {
        $tokens      = $order->get_meta( self::ORDER_CARTS_META );
        $tokens      = is_array( $tokens ) ? array_map( 'strval', $tokens ) : [];
        $conversions = self::conversions( $order );
        $before      = $conversions;

        foreach ( $tokens as $token ) {
            $cart = $this->carts->find_by_token( $token );
            if ( null === $cart || CartRepository::STATUS_CONVERTED === $cart->status ) {
                continue;
            }

            $subject = 'cart:' . $token;

            if ( CartRepository::STATUS_ABANDONED === $cart->status ) {
                $conversions = $this->credit( $conversions, $subject );
            }

            $this->runs->cancel_by_subject( $subject );
            $this->carts->mark_converted( $token, $order->get_id() );
        }

        $conversions = $this->credit( $conversions, OrderUnpaidTrigger::subject( $order->get_id() ) );

        foreach ( $conversions as $run_id => $flow_id ) {
            if ( ! $this->events->exists_for_run( (int) $run_id, EventRepository::TYPE_CONVERSION ) ) {
                $this->events->record( (int) $flow_id, (int) $run_id, '', EventRepository::TYPE_CONVERSION, '', self::revenue( $order ) );
            }
        }

        if ( $conversions !== $before ) {
            $order->update_meta_data( self::ORDER_CONVERSIONS_META, $conversions );
            $order->save_meta_data();
        }

        if ( in_array( self::current_token(), $tokens, true ) ) {
            self::release_session();
        }
    }

    /**
     * Add the runs about a subject that sent an email, one per flow.
     *
     * @param array<int, int> $conversions run_id => flow_id.
     * @return array<int, int>
     */
    private function credit( array $conversions, string $subject ): array
    {
        foreach ( $this->runs->for_subject( $subject ) as $run ) {
            if ( in_array( (int) $run->flow_id, $conversions, true ) || ! $this->events->exists_for_run( (int) $run->id, EventRepository::TYPE_SENT ) ) {
                continue;
            }
            $conversions[ (int) $run->id ] = (int) $run->flow_id;
        }

        return $conversions;
    }

    /**
     * Runs credited with an order.
     *
     * @return array<int, int> run_id => flow_id.
     */
    private static function conversions( WC_Order $order ): array
    {
        $stored = $order->get_meta( self::ORDER_CONVERSIONS_META );

        return is_array( $stored ) ? array_map( 'intval', $stored ) : [];
    }

    private static function revenue( WC_Order $order ): float
    {
        return max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() );
    }

    /**
     * Order statuses that end a cart sequence: the order is paid, or accepted
     * for a payment made outside the checkout. An order waiting for an online
     * payment is not a recovered cart yet.
     *
     * @return array<int, string> Statuses without the "wc-" prefix.
     */
    private static function closing_statuses( WC_Order $order ): array
    {
        /**
         * Filters the order statuses that close the shopper's saved carts.
         *
         * @param array<int, string> $statuses Statuses without the "wc-" prefix.
         * @param WC_Order           $order    The order.
         */
        return (array) apply_filters( 'bwsm_cart_closing_statuses', array_values( array_unique( array_merge( [ 'on-hold' ], wc_get_is_paid_statuses() ) ) ), $order );
    }

    private function has_payment_reminder( WC_Order $order ): bool
    {
        return [] !== $this->runs->for_subject( OrderUnpaidTrigger::subject( $order->get_id() ) );
    }

    /**
     * Cart token kept in the session, or an empty string.
     */
    private static function current_token(): string
    {
        return function_exists( 'WC' ) && null !== WC()->session ? (string) WC()->session->get( self::SESSION_KEY, '' ) : '';
    }

    /**
     * Detach the session from its cart, so the next one gets a new token.
     */
    private static function release_session(): void
    {
        WC()->session->set( self::SESSION_KEY, null );
        WC()->session->set( self::GENERATION_KEY, (int) WC()->session->get( self::GENERATION_KEY, 0 ) + 1 );
    }

    private function order_block_consent( WC_Order $order ): bool
    {
        $controller = self::checkout_fields();

        return null !== $controller && (bool) $controller->get_field_from_object( OrderData::CONSENT_FIELD, $order, 'other' );
    }
}
