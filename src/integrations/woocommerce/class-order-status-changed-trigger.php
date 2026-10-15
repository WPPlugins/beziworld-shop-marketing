<?php
/**
 * Trigger: an order changes status.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Engine\Contracts\ConfigurableTrigger;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Fires when an order moves from one status to another. Each flow chooses
 * the target status ("to") and optionally the previous one ("from"); "any"
 * accepts every status.
 *
 * The subject is "order:<id>:<new status>", so a flow runs once per order and
 * target status, and a refund, cancellation or failure of the order stops its
 * pending steps like those of the other order triggers.
 */
final class OrderStatusChangedTrigger implements ConfigurableTrigger
{
    public const KEY = 'wc_order_status_changed';

    /**
     * Setting value that accepts every status.
     */
    public const ANY = 'any';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __( 'Order status changed', 'beziworld-shop-marketing' );
    }

    public function description(): string
    {
        return __( 'An order moves to the chosen status, optionally only from a chosen previous status.', 'beziworld-shop-marketing' );
    }

    public function group(): string
    {
        return __( 'WooCommerce', 'beziworld-shop-marketing' );
    }

    public function register( callable $dispatch ): void
    {
        add_action(
            'woocommerce_order_status_changed',
            static function ( $order_id, $from = '', $to = '', $order = null ) use ( $dispatch ): void {
                // The order context costs queries; it is built only while a flow listens.
                if ( ! FlowRepository::is_trigger_active( self::KEY ) ) {
                    return;
                }

                $order = $order instanceof WC_Order ? $order : wc_get_order( (int) $order_id );
                if ( ! $order instanceof WC_Order || $order instanceof \WC_Order_Refund ) {
                    return;
                }

                $context                = OrderData::order_context( $order );
                $context['status_from'] = self::normalize( (string) $from );
                $context['status_to']   = self::normalize( (string) $to );

                $dispatch( $context, 'order:' . $order->get_id() . ':' . $context['status_to'] );
            },
            30,
            4
        );
    }

    public function config_fields(): array
    {
        $statuses = self::statuses();

        return [
            [
                'key'     => 'to',
                'label'   => __( 'To status', 'beziworld-shop-marketing' ),
                'type'    => 'select',
                'options' => [ self::ANY => __( 'Any status', 'beziworld-shop-marketing' ) ] + $statuses,
                'default' => self::ANY,
            ],
            [
                'key'     => 'from',
                'label'   => __( 'From status', 'beziworld-shop-marketing' ),
                'type'    => 'select',
                'options' => [ self::ANY => __( 'Any status', 'beziworld-shop-marketing' ) ] + $statuses,
                'default' => self::ANY,
                'help'    => __( 'Optional: start the flow only when the order leaves this status.', 'beziworld-shop-marketing' ),
            ],
        ];
    }

    /**
     * An unknown status in the settings (for example of a plugin that was
     * removed) never matches, so the flow does not fire for every change.
     */
    public function matches( array $config, array $context ): bool
    {
        $statuses = self::statuses();

        foreach ( [ 'to' => 'status_to', 'from' => 'status_from' ] as $setting => $field ) {
            $wanted = self::normalize( (string) ( $config[ $setting ] ?? self::ANY ) );

            if ( '' === $wanted || self::ANY === $wanted ) {
                continue;
            }

            if ( ! isset( $statuses[ $wanted ] ) || self::normalize( (string) ( $context[ $field ] ?? '' ) ) !== $wanted ) {
                return false;
            }
        }

        return true;
    }

    public function fields(): array
    {
        return OrderTrigger::order_fields() + [
            'status_from' => __( 'Previous status', 'beziworld-shop-marketing' ),
            'status_to'   => __( 'New status', 'beziworld-shop-marketing' ),
        ];
    }

    /**
     * Order statuses keyed without the "wc-" prefix, as the status hooks pass them.
     *
     * @return array<string, string>
     */
    private static function statuses(): array
    {
        $statuses = [];
        foreach ( function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : [] as $key => $label ) {
            $statuses[ self::normalize( (string) $key ) ] = (string) $label;
        }

        return $statuses;
    }

    private static function normalize( string $status ): string
    {
        return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
    }
}
