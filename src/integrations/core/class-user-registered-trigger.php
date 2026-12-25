<?php
/**
 * Trigger: a new user is registered.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Core;

use Beziworld\ShopMarketing\Engine\Contracts\Trigger;
use Beziworld\ShopMarketing\Integrations\Woocommerce\RegistrationConsent;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Fires when a user account is created, including WooCommerce customer
 * accounts created at checkout or on the My Account page.
 */
final class UserRegisteredTrigger implements Trigger
{
    public const KEY = 'core_user_registered';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __( 'User registers', 'beziworld-shop-marketing' );
    }

    public function description(): string
    {
        return __( 'A new user or customer account is created.', 'beziworld-shop-marketing' );
    }

    public function group(): string
    {
        return __( 'WordPress', 'beziworld-shop-marketing' );
    }

    public function register( callable $dispatch ): void
    {
        add_action(
            'user_register',
            static function ( $user_id ) use ( $dispatch ): void {
                $user = get_userdata( (int) $user_id );
                if ( ! $user ) {
                    return;
                }

                $dispatch(
                    [
                        'user_id'           => (int) $user_id,
                        'email'             => (string) $user->user_email,
                        'login'             => (string) $user->user_login,
                        'display_name'      => (string) $user->display_name,
                        'first_name'        => (string) get_user_meta( (int) $user_id, 'first_name', true ),
                        'last_name'         => (string) get_user_meta( (int) $user_id, 'last_name', true ),
                        'account_url'       => function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : wp_login_url(),
                        'marketing_consent' => RegistrationConsent::of_user( (int) $user_id ),
                    ],
                    'user:' . (int) $user_id
                );
            },
            20,
            1
        );
    }

    public function fields(): array
    {
        return [
            'user_id'           => __( 'User ID', 'beziworld-shop-marketing' ),
            'email'             => __( 'Email', 'beziworld-shop-marketing' ),
            'login'             => __( 'Username', 'beziworld-shop-marketing' ),
            'display_name'      => __( 'Display name', 'beziworld-shop-marketing' ),
            'first_name'        => __( 'First name', 'beziworld-shop-marketing' ),
            'last_name'         => __( 'Last name', 'beziworld-shop-marketing' ),
            'account_url'       => __( 'Account page URL', 'beziworld-shop-marketing' ),
            'marketing_consent' => __( 'Marketing consent (yes or no)', 'beziworld-shop-marketing' ),
        ];
    }
}
