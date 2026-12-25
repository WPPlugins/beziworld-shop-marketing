<?php
/**
 * Personal data export, erasure and privacy policy text.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Privacy;

use Beziworld\ShopMarketing\Integrations\Woocommerce\OrderData;
use Beziworld\ShopMarketing\Integrations\Woocommerce\RegistrationConsent;
use Beziworld\ShopMarketing\Repositories\CartRepository;
use Beziworld\ShopMarketing\Repositories\FlowLogRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use Beziworld\ShopMarketing\Repositories\SuppressionRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Connects the plugin's data to the WordPress privacy tools (Tools > Export
 * Personal Data and Tools > Erase Personal Data) and suggests a paragraph for
 * the site's privacy policy.
 *
 * Covered: stored carts with the proof of consent, the marketing consent
 * recorded on the person's orders and account, flow runs addressed to the person with
 * their step logs, and the unsubscribe entry. On erasure the unsubscribe entry is kept unless the request asks to
 * forget it as well, because removing it would let marketing emails resume;
 * this mirrors how WooCommerce keeps data it needs for legal reasons. The
 * consent records stored on orders are removed both by this eraser and when
 * WooCommerce removes the personal data of an order.
 */
final class Privacy
{
    private const PER_PAGE = 50;

    private CartRepository $carts;

    private FlowRunRepository $runs;

    private SuppressionRepository $suppressions;

    private FlowLogRepository $logs;

    public function __construct( CartRepository $carts, FlowRunRepository $runs, SuppressionRepository $suppressions, FlowLogRepository $logs )
    {
        $this->carts        = $carts;
        $this->runs         = $runs;
        $this->suppressions = $suppressions;
        $this->logs         = $logs;
    }

    public function register(): void
    {
        add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'add_exporter' ] );
        add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'add_eraser' ] );
        add_action( 'woocommerce_privacy_remove_order_personal_data', [ $this, 'remove_order_consent' ] );
        add_action( 'admin_init', [ $this, 'add_policy_text' ] );
    }

    /**
     * @param array<string, array<string, mixed>> $exporters
     * @return array<string, array<string, mixed>>
     */
    public function add_exporter( array $exporters ): array
    {
        $exporters['beziworld-shop-marketing'] = [
            'exporter_friendly_name' => __( 'Shop Marketing', 'beziworld-shop-marketing' ),
            'callback'               => [ $this, 'export' ],
        ];

        return $exporters;
    }

    /**
     * @param array<string, array<string, mixed>> $erasers
     * @return array<string, array<string, mixed>>
     */
    public function add_eraser( array $erasers ): array
    {
        $erasers['beziworld-shop-marketing'] = [
            'eraser_friendly_name' => __( 'Shop Marketing', 'beziworld-shop-marketing' ),
            'callback'             => [ $this, 'erase' ],
        ];

        return $erasers;
    }

    /**
     * @return array{data: array<int, array<string, mixed>>, done: bool}
     */
    public function export( string $email, int $page = 1 ): array
    {
        $data = [];

        if ( 1 === $page ) {
            foreach ( $this->carts->for_email( $email ) as $cart ) {
                $data[] = [
                    'group_id'    => 'bwsm-carts',
                    'group_label' => __( 'Saved carts', 'beziworld-shop-marketing' ),
                    'item_id'     => 'bwsm-cart-' . (int) $cart->id,
                    'data'        => [
                        [
                            'name'  => __( 'Email', 'beziworld-shop-marketing' ),
                            'value' => (string) $cart->email,
                        ],
                        [
                            'name'  => __( 'First name', 'beziworld-shop-marketing' ),
                            'value' => (string) $cart->first_name,
                        ],
                        [
                            'name'  => __( 'Cart contents', 'beziworld-shop-marketing' ),
                            'value' => (string) $cart->contents,
                        ],
                        [
                            'name'  => __( 'Status', 'beziworld-shop-marketing' ),
                            'value' => (string) $cart->status,
                        ],
                        [
                            'name'  => __( 'Last activity (UTC)', 'beziworld-shop-marketing' ),
                            'value' => (string) $cart->last_activity_at,
                        ],
                        [
                            'name'  => __( 'Marketing consent', 'beziworld-shop-marketing' ),
                            'value' => empty( $cart->consent ) ? __( 'No', 'beziworld-shop-marketing' ) : __( 'Yes', 'beziworld-shop-marketing' ),
                        ],
                        [
                            'name'  => __( 'Consent given on (UTC)', 'beziworld-shop-marketing' ),
                            'value' => (string) ( $cart->consent_at ?? '' ),
                        ],
                        [
                            'name'  => __( 'Consent text shown', 'beziworld-shop-marketing' ),
                            'value' => (string) ( $cart->consent_label ?? '' ),
                        ],
                        [
                            'name'  => __( 'Consent source', 'beziworld-shop-marketing' ),
                            'value' => (string) ( $cart->consent_source ?? '' ),
                        ],
                    ],
                ];
            }

            $account = $this->account_consent( $email );
            if ( null !== $account ) {
                $data[] = $account;
            }

            $suppression = $this->suppressions->find( $email );
            if ( null !== $suppression ) {
                $data[] = [
                    'group_id'    => 'bwsm-unsubscribe',
                    'group_label' => __( 'Marketing email preferences', 'beziworld-shop-marketing' ),
                    'item_id'     => 'bwsm-unsubscribe',
                    'data'        => [
                        [
                            'name'  => __( 'Unsubscribed on (UTC)', 'beziworld-shop-marketing' ),
                            'value' => (string) $suppression->created_at,
                        ],
                    ],
                ];
            }
        }

        // Order consents are paged together with the runs; the export is done when both are exhausted.
        [ $consents, $orders_fetched ] = $this->order_consents( $email, $page );
        foreach ( $consents as $item ) {
            $data[] = $item;
        }

        $runs = $this->runs->for_email( $email, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
        foreach ( $runs as $run ) {
            $data[] = [
                'group_id'    => 'bwsm-runs',
                'group_label' => __( 'Marketing automation runs', 'beziworld-shop-marketing' ),
                'item_id'     => 'bwsm-run-' . (int) $run->id,
                'data'        => [
                    [
                        'name'  => __( 'Flow ID', 'beziworld-shop-marketing' ),
                        'value' => (string) $run->flow_id,
                    ],
                    [
                        'name'  => __( 'Status', 'beziworld-shop-marketing' ),
                        'value' => (string) $run->status,
                    ],
                    [
                        'name'  => __( 'Started (UTC)', 'beziworld-shop-marketing' ),
                        'value' => (string) $run->created_at,
                    ],
                    [
                        'name'  => __( 'Data', 'beziworld-shop-marketing' ),
                        'value' => (string) $run->context,
                    ],
                ],
            ];
        }

        return [
            'data' => $data,
            'done' => count( $runs ) < self::PER_PAGE && $orders_fetched < self::PER_PAGE,
        ];
    }

    /**
     * Export item for the marketing consent given while creating an account.
     *
     * @return array<string, mixed>|null
     */
    private function account_consent( string $email ): ?array
    {
        $user = get_user_by( 'email', $email );
        if ( ! $user instanceof \WP_User || '' === (string) get_user_meta( $user->ID, RegistrationConsent::META, true ) ) {
            return null;
        }

        return [
            'group_id'    => 'bwsm-account-consent',
            'group_label' => __( 'Marketing consent at registration', 'beziworld-shop-marketing' ),
            'item_id'     => 'bwsm-account-consent-' . $user->ID,
            'data'        => [
                [
                    'name'  => __( 'Marketing consent', 'beziworld-shop-marketing' ),
                    'value' => 'yes' === RegistrationConsent::of_user( $user->ID ) ? __( 'Yes', 'beziworld-shop-marketing' ) : __( 'No', 'beziworld-shop-marketing' ),
                ],
                [
                    'name'  => __( 'Recorded on (UTC)', 'beziworld-shop-marketing' ),
                    'value' => (string) get_user_meta( $user->ID, RegistrationConsent::AT_META, true ),
                ],
                [
                    'name'  => __( 'Consent text shown', 'beziworld-shop-marketing' ),
                    'value' => (string) get_user_meta( $user->ID, RegistrationConsent::LABEL_META, true ),
                ],
                [
                    'name'  => __( 'Consent source', 'beziworld-shop-marketing' ),
                    'value' => (string) get_user_meta( $user->ID, RegistrationConsent::SOURCE_META, true ),
                ],
            ],
        ];
    }

    /**
     * Export items for the marketing consent recorded on one page of the
     * person's orders.
     *
     * @param int $page Export page, 1-based; PER_PAGE orders are read per page.
     * @return array{0: array<int, array<string, mixed>>, 1: int} Items, and the number of orders read.
     */
    private function order_consents( string $email, int $page ): array
    {
        [ $orders ] = $this->orders_page( $email, $page );

        $items = [];
        foreach ( $orders as $order ) {
            if ( ! $order instanceof \WC_Order || '' === (string) $order->get_meta( OrderData::CONSENT_META ) ) {
                continue;
            }

            $items[] = [
                'group_id'    => 'bwsm-consent',
                'group_label' => __( 'Marketing consent at checkout', 'beziworld-shop-marketing' ),
                'item_id'     => 'bwsm-consent-' . $order->get_id(),
                'data'        => [
                    [
                        'name'  => __( 'Order', 'beziworld-shop-marketing' ),
                        'value' => (string) $order->get_order_number(),
                    ],
                    [
                        'name'  => __( 'Marketing consent', 'beziworld-shop-marketing' ),
                        'value' => 'yes' === $order->get_meta( OrderData::CONSENT_META ) ? __( 'Yes', 'beziworld-shop-marketing' ) : __( 'No', 'beziworld-shop-marketing' ),
                    ],
                    [
                        'name'  => __( 'Recorded on (UTC)', 'beziworld-shop-marketing' ),
                        'value' => (string) $order->get_meta( OrderData::CONSENT_AT_META ),
                    ],
                    [
                        'name'  => __( 'Consent text shown', 'beziworld-shop-marketing' ),
                        'value' => (string) $order->get_meta( OrderData::CONSENT_LABEL_META ),
                    ],
                    [
                        'name'  => __( 'Consent source', 'beziworld-shop-marketing' ),
                        'value' => (string) $order->get_meta( OrderData::CONSENT_SOURCE_META ),
                    ],
                ],
            ];
        }

        return [ $items, count( $orders ) ];
    }

    /**
     * One page of the person's orders.
     *
     * The page is passed as "page": the query argument WooCommerce reads on
     * both order storages (HPOS and posts). "paged" would be overwritten by
     * the default page 1 on the posts storage.
     *
     * @param int $page 1-based page of PER_PAGE orders.
     * @return array{0: array<int, \WC_Order>, 1: int} Orders, and the number of orders read.
     */
    private function orders_page( string $email, int $page ): array
    {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return [ [], 0 ];
        }

        $orders = wc_get_orders(
            [
                'billing_email' => $email,
                'limit'         => self::PER_PAGE,
                'page'          => max( 1, $page ),
                'paginate'      => false,
                'type'          => 'shop_order',
                'orderby'       => 'ID',
                'order'         => 'ASC',
            ]
        );
        $orders = is_array( $orders ) ? array_values( array_filter( $orders, static fn( $order ): bool => $order instanceof \WC_Order ) ) : [];

        return [ $orders, count( $orders ) ];
    }

    /**
     * Erase the person's data: runs with their logs and carts on the first
     * page, and on every page the consent records of one page of orders.
     *
     * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
     */
    public function erase( string $email, int $page = 1 ): array
    {
        $removed  = 0;
        $messages = [];

        if ( 1 === $page ) {
            // Step logs record the recipient, so they go together with the runs.
            $offset = 0;
            do {
                $runs = $this->runs->for_email( $email, self::PER_PAGE, $offset );
                foreach ( $runs as $run ) {
                    $this->logs->delete_for_run( (int) $run->id );
                }
                $offset += self::PER_PAGE;
            } while ( count( $runs ) === self::PER_PAGE );

            $removed = $this->runs->delete_for_email( $email ) + $this->carts->delete_for_email( $email );

            $user = get_user_by( 'email', $email );
            if ( $user instanceof \WP_User ) {
                foreach ( [ RegistrationConsent::META, RegistrationConsent::AT_META, RegistrationConsent::LABEL_META, RegistrationConsent::SOURCE_META ] as $key ) {
                    $removed += delete_user_meta( $user->ID, $key ) ? 1 : 0;
                }
            }
        }

        [ $orders, $fetched ] = $this->orders_page( $email, $page );

        $consents = 0;
        foreach ( $orders as $order ) {
            if ( $this->remove_consent_meta( $order ) ) {
                ++$consents;
            }
        }

        if ( $consents > 0 ) {
            $messages[] = sprintf(
                /* translators: %d: number of orders. */
                _n( 'Marketing consent records were removed from %d order.', 'Marketing consent records were removed from %d orders.', $consents, 'beziworld-shop-marketing' ),
                $consents
            );
        }

        $kept = $this->suppressions->contains( $email );
        if ( $kept && 1 === $page ) {
            $messages[] = __( 'The unsubscribe entry was kept so that no marketing emails are sent to this address again.', 'beziworld-shop-marketing' );
        }

        return [
            'items_removed'  => $removed + $consents > 0,
            'items_retained' => $kept,
            'messages'       => $messages,
            'done'           => $fetched < self::PER_PAGE,
        ];
    }

    /**
     * WooCommerce removed the personal data of an order: remove the consent
     * record stored on it as well.
     *
     * @param mixed $order The order being anonymised.
     */
    public function remove_order_consent( $order ): void
    {
        if ( $order instanceof \WC_Order ) {
            $this->remove_consent_meta( $order );
        }
    }

    /**
     * Delete the consent meta of an order.
     *
     * @return bool Whether the order had a consent record.
     */
    private function remove_consent_meta( \WC_Order $order ): bool
    {
        $found = false;

        foreach ( [ OrderData::CONSENT_META, OrderData::CONSENT_AT_META, OrderData::CONSENT_LABEL_META, OrderData::CONSENT_SOURCE_META ] as $key ) {
            if ( '' !== (string) $order->get_meta( $key ) ) {
                $order->delete_meta_data( $key );
                $found = true;
            }
        }

        if ( $found ) {
            $order->save();
        }

        return $found;
    }

    public function add_policy_text(): void
    {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }

        $content = '<p>' . esc_html__( 'If you agree at checkout, we store your email address, first name and the contents of your cart so that we can remind you about a cart you left and send follow-up emails about your order, such as a request to review the products you bought. Every such email contains a link to unsubscribe.', 'beziworld-shop-marketing' ) . '</p>'
            . '<p>' . esc_html__( 'As proof of your choice, we record when you agreed, the exact wording of the checkbox you ticked and the checkout it was shown on, together with your order, saved cart or account.', 'beziworld-shop-marketing' ) . '</p>'
            . '<p>' . esc_html__( 'Saved carts are deleted automatically after the retention period set by the shop. When you unsubscribe, we keep your email address on a suppression list so that we do not email you again.', 'beziworld-shop-marketing' ) . '</p>'
            . '<p>' . esc_html__( 'If you place an order and the payment is not completed, we may send you a message with a link to pay for it.', 'beziworld-shop-marketing' ) . '</p>'
            . '<p>' . esc_html__( 'If enabled by the shop, our emails record when a link in them is clicked or when the email is opened, to measure which messages are useful.', 'beziworld-shop-marketing' ) . '</p>';

        wp_add_privacy_policy_content( __( 'Beziworld - Shop Marketing', 'beziworld-shop-marketing' ), wp_kses_post( $content ) );
    }
}
