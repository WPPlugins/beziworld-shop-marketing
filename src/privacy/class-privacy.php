<?php
/**
 * Personal data export, erasure and privacy policy text.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Privacy;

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
 * Covered: stored carts, flow runs addressed to the person with their step
 * logs, and the unsubscribe entry. On erasure the unsubscribe entry is kept unless the request asks to
 * forget it as well, because removing it would let marketing emails resume;
 * this mirrors how WooCommerce keeps data it needs for legal reasons.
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
                    ],
                ];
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
            'done' => count( $runs ) < self::PER_PAGE,
        ];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
     */
    public function erase( string $email, int $page = 1 ): array
    {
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
        $kept    = $this->suppressions->contains( $email );

        return [
            'items_removed'  => $removed > 0,
            'items_retained' => $kept,
            'messages'       => $kept
                ? [ __( 'The unsubscribe entry was kept so that no marketing emails are sent to this address again.', 'beziworld-shop-marketing' ) ]
                : [],
            'done'           => true,
        ];
    }

    public function add_policy_text(): void
    {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }

        $content = '<p>' . esc_html__( 'If you agree at checkout, we store your email address, first name and the contents of your cart so that we can remind you about a cart you left and send follow-up emails about your order, such as a request to review the products you bought. Every such email contains a link to unsubscribe.', 'beziworld-shop-marketing' ) . '</p>'
            . '<p>' . esc_html__( 'Saved carts are deleted automatically after the retention period set by the shop. When you unsubscribe, we keep your email address on a suppression list so that we do not email you again.', 'beziworld-shop-marketing' ) . '</p>'
            . '<p>' . esc_html__( 'If enabled by the shop, our emails record when a link in them is clicked or when the email is opened, to measure which messages are useful.', 'beziworld-shop-marketing' ) . '</p>';

        wp_add_privacy_policy_content( __( 'Beziworld - Shop Marketing', 'beziworld-shop-marketing' ), wp_kses_post( $content ) );
    }
}
