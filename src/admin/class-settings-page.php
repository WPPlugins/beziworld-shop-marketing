<?php
/**
 * Settings screen.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Admin;

use Beziworld\ShopMarketing\Repositories\SuppressionRepository;
use Beziworld\ShopMarketing\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Settings API screen for the single `bwsm_settings` option: abandoned cart
 * timing and consent wording, the sender and sending limit, alerts, tracking, data retention and what
 * happens on uninstall.
 */
final class SettingsPage
{
    public const PAGE_SLUG = 'beziworld-shop-marketing-settings';

    private const GROUP = 'bwsm_settings_group';

    private SuppressionRepository $suppressions;

    public function __construct( SuppressionRepository $suppressions )
    {
        $this->suppressions = $suppressions;
    }

    public function register(): void
    {
        add_action( 'admin_menu', [ $this, 'add_menu' ], 15 );
        add_action( 'admin_init', [ $this, 'register_setting' ] );
    }

    public function add_menu(): void
    {
        add_submenu_page(
            AdminMenu::PAGE_SLUG,
            __( 'Settings', 'beziworld-shop-marketing' ),
            __( 'Settings', 'beziworld-shop-marketing' ),
            AdminMenu::capability(),
            self::PAGE_SLUG,
            [ $this, 'render' ]
        );
    }

    public function register_setting(): void
    {
        register_setting(
            self::GROUP,
            Settings::OPTION,
            [
                'type'              => 'array',
                'sanitize_callback' => [ Settings::class, 'sanitize' ],
                'default'           => Settings::defaults(),
            ]
        );

        // Shop managers may save the plugin's settings; options.php checks this capability.
        add_filter( 'option_page_capability_' . self::GROUP, [ AdminMenu::class, 'capability' ] );
    }

    public function render(): void
    {
        if ( ! current_user_can( AdminMenu::capability() ) ) {
            wp_die( esc_html__( 'You do not have permission to view this page.', 'beziworld-shop-marketing' ) );
        }

        $s    = Settings::all();
        $name = Settings::OPTION;

        AdminShell::open( self::PAGE_SLUG, __( 'Shop Marketing settings', 'beziworld-shop-marketing' ), 'bwsm-settings' );

        if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
            echo '<div class="notice notice-info inline"><p>' . esc_html__( 'WP-Cron is disabled on this site. Make sure a system cron job calls wp-cron.php every minute, otherwise delays and reminders will not run on time.', 'beziworld-shop-marketing' ) . '</p></div>';
        }

        echo '<form method="post" action="options.php" class="bwsm-settings-form">';
        settings_fields( self::GROUP );

        echo '<section class="bw-card">';
        echo '<h2 class="bw-card__title">' . esc_html__( 'Abandoned carts', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->row(
            __( 'Treat a cart as abandoned after', 'beziworld-shop-marketing' ),
            '<input type="number" min="15" max="1440" class="small-text" name="' . esc_attr( $name ) . '[abandon_after_minutes]" value="' . esc_attr( (string) $s['abandon_after_minutes'] ) . '"> ' . esc_html__( 'minutes without activity', 'beziworld-shop-marketing' ),
            __( 'The first reminder of an abandoned cart flow starts at this moment.', 'beziworld-shop-marketing' )
        );
        $this->row(
            __( 'Consent checkbox label', 'beziworld-shop-marketing' ),
            '<input type="text" class="large-text" name="' . esc_attr( $name ) . '[consent_label]" value="' . esc_attr( (string) $s['consent_label'] ) . '" placeholder="' . esc_attr( Settings::consent_label() ) . '">',
            __( 'Shown at checkout under the email field while a flow uses a WooCommerce trigger. Carts are saved and follow-ups sent only to shoppers who tick it. Leave empty for the default text.', 'beziworld-shop-marketing' )
        );
        $this->row(
            __( 'Marketing consent', 'beziworld-shop-marketing' ),
            $this->checkbox( 'consent_required', (bool) $s['consent_required'], __( 'Send marketing emails only to customers who gave consent', 'beziworld-shop-marketing' ) ),
            __( 'Applies to flows started by an abandoned cart or an order: their marketing emails are skipped unless the customer ticked the consent checkbox at checkout. Emails with "Marketing email" unticked, such as notifications to the shop, are not affected.', 'beziworld-shop-marketing' )
        );
        echo '</table>';
        echo '</section>';

        echo '<section class="bw-card">';
        echo '<h2 class="bw-card__title">' . esc_html__( 'New accounts', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->row(
            __( 'Marketing consent', 'beziworld-shop-marketing' ),
            $this->checkbox( 'registration_consent_required', (bool) $s['registration_consent_required'], __( 'Ask for consent on the registration form and send marketing emails after registration only to those who agree', 'beziworld-shop-marketing' ) ),
            __( 'Applies to flows started by a user registration, such as the welcome email. The checkbox appears on the My Account and WordPress registration forms while such a flow is active; at checkout the consent given there is used. Messages about the account itself do not need consent: untick "Marketing email" in that step.', 'beziworld-shop-marketing' )
        );
        $this->row(
            __( 'Consent checkbox label', 'beziworld-shop-marketing' ),
            '<input type="text" class="large-text" name="' . esc_attr( $name ) . '[registration_consent_label]" value="' . esc_attr( (string) $s['registration_consent_label'] ) . '" placeholder="' . esc_attr( Settings::registration_consent_label() ) . '">',
            __( 'Leave empty for the default text.', 'beziworld-shop-marketing' )
        );
        echo '</table>';
        echo '</section>';

        echo '<section class="bw-card">';
        echo '<h2 class="bw-card__title">' . esc_html__( 'Sender', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->row(
            __( 'From name', 'beziworld-shop-marketing' ),
            '<input type="text" class="regular-text" name="' . esc_attr( $name ) . '[sender_name]" value="' . esc_attr( (string) $s['sender_name'] ) . '">',
            __( 'Empty: the WooCommerce sender name, or the site title.', 'beziworld-shop-marketing' )
        );
        $this->row(
            __( 'From address', 'beziworld-shop-marketing' ),
            '<input type="email" class="regular-text" name="' . esc_attr( $name ) . '[sender_email]" value="' . esc_attr( (string) $s['sender_email'] ) . '">',
            __( 'Empty: the WooCommerce sender address, or the site default.', 'beziworld-shop-marketing' )
        );
        $this->row(
            __( 'Reply-to address', 'beziworld-shop-marketing' ),
            '<input type="email" class="regular-text" name="' . esc_attr( $name ) . '[reply_to]" value="' . esc_attr( (string) $s['reply_to'] ) . '">',
            __( 'Where answers to flow emails go. Empty: the From address.', 'beziworld-shop-marketing' )
        );
        echo '</table>';
        echo '</section>';

        echo '<section class="bw-card">';
        echo '<h2 class="bw-card__title">' . esc_html__( 'Sending', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->row(
            __( 'Hourly limit', 'beziworld-shop-marketing' ),
            '<input type="number" min="0" max="100000" class="small-text" name="' . esc_attr( $name ) . '[hourly_limit]" value="' . esc_attr( (string) $s['hourly_limit'] ) . '"> ' . esc_html__( 'flow emails per hour', 'beziworld-shop-marketing' ),
            __( '0 means no limit. Set it below the limit of your hosting or mail provider, leaving room for order emails. Messages over the limit wait for the next hour and are not lost.', 'beziworld-shop-marketing' )
        );
        $this->row(
            __( 'Failure alert', 'beziworld-shop-marketing' ),
            '<input type="email" class="regular-text" name="' . esc_attr( $name ) . '[alert_email]" value="' . esc_attr( (string) $s['alert_email'] ) . '">',
            __( 'Address informed when flow emails cannot be sent, at most once a day. Empty: no alert. The Queue screen always shows failed runs.', 'beziworld-shop-marketing' )
        );
        echo '</table>';
        echo '</section>';

        echo '<section class="bw-card">';
        echo '<h2 class="bw-card__title">' . esc_html__( 'Tracking', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->row(
            __( 'Clicks', 'beziworld-shop-marketing' ),
            $this->checkbox( 'track_clicks', (bool) $s['track_clicks'], __( 'Count clicks on links in flow emails', 'beziworld-shop-marketing' ) ),
            __( 'Links pass through a signed redirect on your own site.', 'beziworld-shop-marketing' )
        );
        $this->row(
            __( 'Opens', 'beziworld-shop-marketing' ),
            $this->checkbox( 'track_opens', (bool) $s['track_opens'], __( 'Count opens with a tracking pixel', 'beziworld-shop-marketing' ) ),
            __( 'Off by default: open tracking is a privacy-sensitive technique and is unreliable because many mail apps block or preload images. Mention it in your privacy policy if you enable it.', 'beziworld-shop-marketing' )
        );
        echo '</table>';
        echo '</section>';

        echo '<section class="bw-card">';
        echo '<h2 class="bw-card__title">' . esc_html__( 'Data retention', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->row( __( 'Saved carts', 'beziworld-shop-marketing' ), $this->days( 'cart_retention_days', (int) $s['cart_retention_days'] ), __( 'Carts hold the shopper\'s email and are deleted after this many days.', 'beziworld-shop-marketing' ) );
        $this->row( __( 'Finished runs and statistics', 'beziworld-shop-marketing' ), $this->days( 'run_retention_days', (int) $s['run_retention_days'] ), __( '0 keeps them indefinitely.', 'beziworld-shop-marketing' ) );
        $this->row( __( 'Step logs', 'beziworld-shop-marketing' ), $this->days( 'log_retention_days', (int) $s['log_retention_days'] ), __( '0 keeps them indefinitely.', 'beziworld-shop-marketing' ) );
        echo '</table>';
        echo '</section>';

        echo '<section class="bw-card">';
        echo '<h2 class="bw-card__title">' . esc_html__( 'Uninstall', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<table class="form-table" role="presentation">';
        $this->row(
            __( 'Plugin data', 'beziworld-shop-marketing' ),
            $this->checkbox( 'delete_data_on_uninstall', (bool) $s['delete_data_on_uninstall'], __( 'Delete all flows, statistics, saved carts and the unsubscribe list when the plugin is deleted', 'beziworld-shop-marketing' ) ),
            __( 'Off by default, so deleting and reinstalling the plugin keeps your flows. Deactivating never deletes data.', 'beziworld-shop-marketing' )
        );
        echo '</table>';
        echo '</section>';

        echo '<div class="bw-savebar">';
        echo '<p class="description bw-savebar__status">' . esc_html(
            sprintf(
                /* translators: %d: number of unsubscribed addresses. */
                _n( '%d address is on the unsubscribe list.', '%d addresses are on the unsubscribe list.', $this->suppressions->count_all(), 'beziworld-shop-marketing' ),
                $this->suppressions->count_all()
            )
        ) . '</p>';
        submit_button( null, 'primary', 'submit', false );
        echo '</div>';
        echo '</form>';
        AdminShell::close();
    }

    private function row( string $label, string $control, string $help = '' ): void
    {
        echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
        echo $control; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Controls are built from escaped parts by this class.
        if ( '' !== $help ) {
            echo '<p class="description">' . esc_html( $help ) . '</p>';
        }
        echo '</td></tr>';
    }

    private function checkbox( string $key, bool $checked, string $label ): string
    {
        return '<label><input type="checkbox" name="' . esc_attr( Settings::OPTION ) . '[' . esc_attr( $key ) . ']" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
    }

    private function days( string $key, int $value ): string
    {
        return '<input type="number" min="0" max="3650" class="small-text" name="' . esc_attr( Settings::OPTION ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $value ) . '"> ' . esc_html__( 'days', 'beziworld-shop-marketing' );
    }
}
