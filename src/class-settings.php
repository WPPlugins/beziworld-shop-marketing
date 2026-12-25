<?php
/**
 * Plugin settings store.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Reads and sanitises the single `bwsm_settings` option.
 *
 * Every value has a default, so code can ask for a setting before the site
 * owner has ever opened the settings screen. Sanitisation lives here as well,
 * so the settings screen and any programmatic update share one set of rules.
 */
final class Settings
{
    public const OPTION = 'bwsm_settings';

    /**
     * Default value of every setting.
     *
     * The defaults describe a site that used the plugin before a setting
     * existed; settings a new site starts with are written by the installer.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'abandon_after_minutes'         => 60,
            'consent_label'                 => '',
            'consent_required'              => true,
            'sender_name'                   => '',
            'sender_email'                  => '',
            'reply_to'                      => '',
            'registration_consent_required' => false,
            'registration_consent_label'    => '',
            'hourly_limit'                  => 0,
            'alert_email'                   => '',
            'track_opens'                   => false,
            'track_clicks'                  => true,
            'log_retention_days'            => 90,
            'run_retention_days'            => 180,
            'cart_retention_days'           => 30,
            'delete_data_on_uninstall'      => false,
        ];
    }

    /**
     * All settings, merged over the defaults.
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $stored = get_option( self::OPTION, [] );

        return array_merge( self::defaults(), is_array( $stored ) ? $stored : [] );
    }

    /**
     * One setting by key.
     *
     * @return mixed
     */
    public static function get( string $key )
    {
        $all = self::all();

        return $all[ $key ] ?? null;
    }

    /**
     * Sanitise raw input (e.g. a submitted form) into a complete settings array.
     *
     * @param mixed $input Raw value as received.
     * @return array<string, mixed>
     */
    public static function sanitize( $input ): array
    {
        $input    = is_array( $input ) ? $input : [];
        $defaults = self::defaults();

        $int = static function ( string $key, int $min, int $max ) use ( $input, $defaults ): int {
            $value = isset( $input[ $key ] ) ? (int) $input[ $key ] : (int) $defaults[ $key ];
            return max( $min, min( $max, $value ) );
        };

        $email = static function ( string $key ) use ( $input ): string {
            $value = isset( $input[ $key ] ) ? sanitize_email( (string) $input[ $key ] ) : '';
            return is_email( $value ) ? $value : '';
        };

        return [
            'abandon_after_minutes'         => $int( 'abandon_after_minutes', 15, 1440 ),
            'consent_label'                 => isset( $input['consent_label'] ) ? sanitize_text_field( (string) $input['consent_label'] ) : '',
            'consent_required'              => ! empty( $input['consent_required'] ),
            'sender_name'                   => isset( $input['sender_name'] ) ? sanitize_text_field( (string) $input['sender_name'] ) : '',
            'sender_email'                  => $email( 'sender_email' ),
            'reply_to'                      => $email( 'reply_to' ),
            'registration_consent_required' => ! empty( $input['registration_consent_required'] ),
            'registration_consent_label'    => isset( $input['registration_consent_label'] ) ? sanitize_text_field( (string) $input['registration_consent_label'] ) : '',
            'hourly_limit'                  => $int( 'hourly_limit', 0, 100000 ),
            'alert_email'                   => $email( 'alert_email' ),
            'track_opens'                   => ! empty( $input['track_opens'] ),
            'track_clicks'                  => ! empty( $input['track_clicks'] ),
            'log_retention_days'            => $int( 'log_retention_days', 0, 3650 ),
            'run_retention_days'            => $int( 'run_retention_days', 0, 3650 ),
            'cart_retention_days'           => $int( 'cart_retention_days', 1, 365 ),
            'delete_data_on_uninstall'      => ! empty( $input['delete_data_on_uninstall'] ),
        ];
    }

    /**
     * The consent label shown on the registration form, falling back to the translated default.
     */
    public static function registration_consent_label(): string
    {
        $label = (string) self::get( 'registration_consent_label' );

        return '' !== $label
            ? $label
            : __( 'Email me news and offers from this shop. I can unsubscribe at any time.', 'beziworld-shop-marketing' );
    }

    /**
     * The consent label shown at checkout, falling back to the translated default.
     */
    public static function consent_label(): string
    {
        $label = (string) self::get( 'consent_label' );

        return '' !== $label
            ? $label
            : __( 'Email me a reminder if I leave my cart, and follow-ups about my order. I can unsubscribe at any time.', 'beziworld-shop-marketing' );
    }
}
