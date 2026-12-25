<?php
/**
 * Ready-made flows.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Recipes;

use Beziworld\ShopMarketing\Integrations\Woocommerce\CartAbandonedTrigger;
use Beziworld\ShopMarketing\Integrations\Woocommerce\OrderUnpaidTrigger;
use Beziworld\ShopMarketing\Integrations\Woocommerce\WoocommerceIntegration;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Flows the shop owner can add with one click and adjust in the editor.
 *
 * Email copy is written in the site language through the plugin's
 * translations at the moment the recipe is added; after that it is ordinary
 * flow content the owner edits freely.
 */
final class Recipes
{
    /**
     * Summary of every recipe for the editor's gallery.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function catalog(): array
    {
        $catalog = [];

        foreach ( self::definitions() as $key => $recipe ) {
            $catalog[] = [
                'key'               => $key,
                'name'              => $recipe['name'],
                'description'       => $recipe['description'],
                'requires_woo'      => $recipe['requires_woo'],
                'available'         => ! $recipe['requires_woo'] || WoocommerceIntegration::available(),
            ];
        }

        return $catalog;
    }

    /**
     * One recipe: name, trigger key and graph.
     *
     * @return array<string, mixed>|null
     */
    public static function get( string $key ): ?array
    {
        $definitions = self::definitions();

        return $definitions[ $key ] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function definitions(): array
    {
        return [
            'abandoned_cart' => [
                'name'         => __( 'Abandoned cart recovery', 'beziworld-shop-marketing' ),
                'description'  => __( 'Two reminders after a shopper leaves the checkout: one after the configured idle time, a second a day later with a single-use 10% coupon. Stops as soon as the order is paid or accepted.', 'beziworld-shop-marketing' ),
                'requires_woo' => true,
                'trigger'      => CartAbandonedTrigger::KEY,
                'graph'        => [
                    'start' => 'reminder',
                    'nodes' => [
                        'reminder' => [
                            'type'   => 'action',
                            'action' => 'send_email',
                            'config' => [
                                'to'        => '{{trigger.email}}',
                                'subject'   => __( 'You left something in your cart', 'beziworld-shop-marketing' ),
                                'heading'   => __( 'Your cart is waiting', 'beziworld-shop-marketing' ),
                                'body'      => self::paragraphs(
                                    [
                                        '{{trigger.greeting}}',
                                        __( 'You left these products in your cart:', 'beziworld-shop-marketing' ),
                                    ]
                                ) . "{{trigger.items_html}}\n"
                                    . self::button( '{{trigger.restore_url}}', __( 'Return to your cart', 'beziworld-shop-marketing' ) ),
                                'marketing' => true,
                            ],
                            'next'   => 'wait',
                        ],
                        'wait'     => [
                            'type'   => 'delay',
                            'config' => [
                                'amount' => 1,
                                'unit'   => 'days',
                            ],
                            'next'   => 'coupon',
                        ],
                        'coupon'   => [
                            'type'   => 'action',
                            'action' => 'wc_create_coupon',
                            'config' => [
                                'discount_type'  => 'percent',
                                'amount'         => '10',
                                'expiry_days'    => '3',
                                'restrict_email' => '{{trigger.email}}',
                                'prefix'         => 'BACK',
                            ],
                            'next'   => 'last_call',
                        ],
                        'last_call' => [
                            'type'   => 'action',
                            'action' => 'send_email',
                            'config' => [
                                'to'        => '{{trigger.email}}',
                                'subject'   => __( 'A discount for the products in your cart', 'beziworld-shop-marketing' ),
                                'heading'   => __( 'Still thinking it over?', 'beziworld-shop-marketing' ),
                                'body'      => self::paragraphs(
                                    [
                                        /* translators: Keep the {{steps.coupon.coupon_code}} and {{steps.coupon.expires}} tokens unchanged. */
                                        __( 'Use the code {{steps.coupon.coupon_code}} to get 10% off your order. It is valid until {{steps.coupon.expires}} and can be used once.', 'beziworld-shop-marketing' ),
                                    ]
                                ) . "{{trigger.items_html}}\n"
                                    . self::button( '{{steps.coupon.restore_url}}', __( 'Complete your order', 'beziworld-shop-marketing' ) ),
                                'marketing' => true,
                            ],
                            'next'   => '',
                        ],
                    ],
                ],
            ],
            'unpaid_order'   => [
                'name'         => __( 'Unpaid order reminder', 'beziworld-shop-marketing' ),
                'description'  => __( 'When a customer places an order but the online payment is not completed or fails, sends one message with a link to pay. Stops as soon as the order is paid or cancelled.', 'beziworld-shop-marketing' ),
                'requires_woo' => true,
                'trigger'      => OrderUnpaidTrigger::KEY,
                'graph'        => [
                    'trigger_config' => [ 'after' => '30' ],
                    'start'          => 'pay',
                    'nodes'          => [
                        'pay' => [
                            'type'   => 'action',
                            'action' => 'send_email',
                            'config' => [
                                'to'        => '{{trigger.email}}',
                                /* translators: Keep the {{trigger.order_number}} token unchanged. */
                                'subject'   => __( 'Your order #{{trigger.order_number}} is waiting for payment', 'beziworld-shop-marketing' ),
                                'heading'   => __( 'Complete your payment', 'beziworld-shop-marketing' ),
                                'body'      => self::paragraphs(
                                    [
                                        '{{trigger.greeting}}',
                                        /* translators: Keep the {{trigger.order_number}} token unchanged. */
                                        __( 'We received your order #{{trigger.order_number}}, but the payment was not completed. Your products:', 'beziworld-shop-marketing' ),
                                    ]
                                ) . "{{trigger.items_html}}\n"
                                    . self::button( '{{trigger.payment_url}}', __( 'Pay for the order', 'beziworld-shop-marketing' ) )
                                    . "\n" . self::paragraphs( [ __( 'If you have already paid, please ignore this message.', 'beziworld-shop-marketing' ) ] ),
                                'marketing' => false,
                            ],
                            'next'   => '',
                        ],
                    ],
                ],
            ],
            'review_request' => [
                'name'         => __( 'Review request', 'beziworld-shop-marketing' ),
                'description'  => __( 'Seven days after an order is completed, asks customers who agreed to follow-ups to review what they bought. A refund or cancellation stops it.', 'beziworld-shop-marketing' ),
                'requires_woo' => true,
                'trigger'      => WoocommerceIntegration::ORDER_COMPLETED,
                'graph'        => [
                    'start' => 'wait',
                    'nodes' => [
                        'wait'    => [
                            'type'   => 'delay',
                            'config' => [
                                'amount' => 7,
                                'unit'   => 'days',
                            ],
                            'next'   => 'consent',
                        ],
                        'consent' => [
                            'type'   => 'condition',
                            'config' => [
                                'logic' => 'and',
                                'rules' => [
                                    [
                                        'left'  => '{{trigger.marketing_consent}}',
                                        'op'    => '==',
                                        'right' => 'yes',
                                    ],
                                ],
                            ],
                            'yes'    => 'ask',
                            'no'     => '',
                        ],
                        'ask'     => [
                            'type'   => 'action',
                            'action' => 'send_email',
                            'config' => [
                                'to'        => '{{trigger.email}}',
                                'subject'   => __( 'How do you like your order?', 'beziworld-shop-marketing' ),
                                'heading'   => __( 'Share your opinion', 'beziworld-shop-marketing' ),
                                'body'      => self::paragraphs(
                                    [
                                        '{{trigger.greeting}}',
                                        /* translators: Keep the {{trigger.order_number}} token unchanged. */
                                        __( 'Thank you for order #{{trigger.order_number}}.', 'beziworld-shop-marketing' ),
                                        __( 'A short review helps other customers choose and helps us improve. It takes a minute:', 'beziworld-shop-marketing' ),
                                    ]
                                ) . "{{trigger.review_links_html}}\n",
                                'marketing' => true,
                            ],
                            'next'   => '',
                        ],
                    ],
                ],
            ],
            'first_order'    => [
                'name'         => __( 'Thank you after the first order', 'beziworld-shop-marketing' ),
                'description'  => __( 'When a customer\'s first order is completed, sends a personal thank-you. Later orders of the same customer are skipped.', 'beziworld-shop-marketing' ),
                'requires_woo' => true,
                'trigger'      => WoocommerceIntegration::ORDER_COMPLETED,
                'graph'        => [
                    'start' => 'first',
                    'nodes' => [
                        'first'  => [
                            'type'   => 'condition',
                            'config' => [
                                'logic' => 'and',
                                'rules' => [
                                    [
                                        'left'  => '{{trigger.is_first_order}}',
                                        'op'    => '==',
                                        'right' => 'yes',
                                    ],
                                ],
                            ],
                            'yes'    => 'thanks',
                            'no'     => '',
                        ],
                        'thanks' => [
                            'type'   => 'action',
                            'action' => 'send_email',
                            'config' => [
                                'to'        => '{{trigger.email}}',
                                'subject'   => __( 'Thank you for your first order', 'beziworld-shop-marketing' ),
                                'heading'   => __( 'Thank you for choosing us', 'beziworld-shop-marketing' ),
                                'body'      => self::paragraphs(
                                    [
                                        '{{trigger.greeting}}',
                                        /* translators: Keep the {{trigger.order_number}} token unchanged. */
                                        __( 'Your first order #{{trigger.order_number}} is on its way to you. Thank you for your trust.', 'beziworld-shop-marketing' ),
                                        __( 'If anything is not right, just reply to this email and we will help.', 'beziworld-shop-marketing' ),
                                    ]
                                ) . "{{trigger.items_html}}\n",
                                'marketing' => true,
                            ],
                            'next'   => '',
                        ],
                    ],
                ],
            ],
            'welcome'        => [
                'name'         => __( 'Welcome email', 'beziworld-shop-marketing' ),
                'description'  => __( 'Greets every new customer account with a link to the account page.', 'beziworld-shop-marketing' ),
                'requires_woo' => false,
                'trigger'      => 'core_user_registered',
                'graph'        => [
                    'start' => 'welcome',
                    'nodes' => [
                        'welcome' => [
                            'type'   => 'action',
                            'action' => 'send_email',
                            'config' => [
                                'to'        => '{{trigger.email}}',
                                /* translators: %s: site name. */
                                'subject'   => sprintf( __( 'Welcome to %s', 'beziworld-shop-marketing' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ),
                                'heading'   => __( 'Welcome', 'beziworld-shop-marketing' ),
                                'body'      => self::paragraphs(
                                    [
                                        /* translators: Keep the {{trigger.display_name}} token unchanged. */
                                        __( 'Hi {{trigger.display_name}}, thank you for creating an account.', 'beziworld-shop-marketing' ),
                                        __( 'You can see your orders and update your details on your account page.', 'beziworld-shop-marketing' ),
                                    ]
                                ) . self::button( '{{trigger.account_url}}', __( 'Go to your account', 'beziworld-shop-marketing' ) ),
                                'marketing' => false,
                            ],
                            'next'   => '',
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<int, string> $lines
     */
    private static function paragraphs( array $lines ): string
    {
        return implode( "\n", array_map( static fn( string $line ): string => '<p>' . esc_html( $line ) . '</p>', $lines ) ) . "\n";
    }

    private static function button( string $url, string $label ): string
    {
        return "\n" . '<p style="margin:24px 0;"><a href="' . esc_attr( $url ) . '" style="display:inline-block;padding:12px 22px;border-radius:4px;background:#1f2933;color:#ffffff;text-decoration:none;font-weight:600;">' . esc_html( $label ) . '</a></p>';
    }
}
