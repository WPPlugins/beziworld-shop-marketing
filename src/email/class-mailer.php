<?php
/**
 * Templated email delivery with unsubscribe and tracking.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Email;

use Beziworld\ShopMarketing\Integrations\Woocommerce\CartAbandonedTrigger;
use Beziworld\ShopMarketing\Integrations\Core\UserRegisteredTrigger;
use Beziworld\ShopMarketing\Integrations\Woocommerce\OrderStatusChangedTrigger;
use Beziworld\ShopMarketing\Integrations\Woocommerce\OrderUnpaidTrigger;
use Beziworld\ShopMarketing\Integrations\Woocommerce\WoocommerceIntegration;
use Beziworld\ShopMarketing\Repositories\EventRepository;
use Beziworld\ShopMarketing\Repositories\SuppressionRepository;
use Beziworld\ShopMarketing\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Sends flow emails.
 *
 * Every email is wrapped in the WooCommerce email template when WooCommerce is
 * active (so it matches the shop's order emails) or in a simple built-in
 * template otherwise. Marketing emails are skipped for addresses on the
 * unsubscribe list and, while the consent setting is on, for runs started by
 * a trigger that requires consent (abandoned carts and orders) without a
 * recorded "yes". They carry an unsubscribe link plus the List-Unsubscribe
 * headers mail providers use for their one-click button. Links are rewritten
 * through a signed click-tracking redirect when click tracking is on; an open
 * pixel is added only when open tracking is explicitly enabled. A plain text
 * version accompanies the HTML.
 *
 * Sending is at most once per run step. A "sending" marker is recorded before
 * wp_mail() is called and a "sent" event after it succeeded. A repeated
 * execution of the same step (for example after a crashed worker's claim was
 * released) reports a recorded send as sent, and skips the step when only the
 * marker exists, because the email may already have left. A send that failed
 * removes its marker, so a retry can send.
 */
final class Mailer
{
    /**
     * Filter extending the trigger keys whose runs need marketing consent.
     */
    public const CONSENT_TRIGGERS_FILTER = 'bwsm_consent_required_triggers';

    /**
     * Filter deciding whether a run whose trigger recorded no consent value
     * at all (runs started before the value existed) counts as consented.
     */
    public const MISSING_CONSENT_FILTER = 'bwsm_missing_consent_counts_as_given';

    /**
     * Trigger keys whose runs always need marketing consent: the abandoned
     * cart and order triggers. User registration joins them while the
     * "registration_consent_required" setting is on. The list is fixed here, so the gate stays
     * closed even while WooCommerce is inactive; the filter can only add keys.
     */
    private const CONSENT_TRIGGERS = [
        CartAbandonedTrigger::KEY,
        WoocommerceIntegration::ORDER_PLACED,
        WoocommerceIntegration::ORDER_PAID,
        WoocommerceIntegration::ORDER_COMPLETED,
        OrderStatusChangedTrigger::KEY,
        OrderUnpaidTrigger::KEY,
    ];

    private SuppressionRepository $suppressions;

    private EventRepository $events;

    public function __construct( SuppressionRepository $suppressions, EventRepository $events )
    {
        $this->suppressions = $suppressions;
        $this->events       = $events;
    }

    /**
     * @param array<string, int|string> $meta flow_id, run_id, node_id of the sending step, and
     *                                        optionally trigger_key and consent of the run.
     * @return array<string, mixed> sent (bool), to, and reason when not sent; "_defer" holds the
     *                              seconds to wait when the hourly limit is reached.
     */
    public function send( string $to, string $subject, string $heading, string $body, array $meta, bool $marketing = true ): array
    {
        $to = sanitize_email( $to );

        if ( '' === $to || ! is_email( $to ) ) {
            return [
                'sent'   => false,
                'reason' => 'invalid_recipient',
            ];
        }

        if ( $marketing && $this->suppressions->contains( $to ) ) {
            return [
                'sent'   => false,
                'to'     => $to,
                'reason' => 'unsubscribed',
            ];
        }

        if ( $marketing && ! self::consent_given( $meta ) ) {
            return [
                'sent'   => false,
                'to'     => $to,
                'reason' => 'no_consent',
            ];
        }

        $flow_id = (int) ( $meta['flow_id'] ?? 0 );
        $run_id  = (int) ( $meta['run_id'] ?? 0 );
        $node_id = (string) ( $meta['node_id'] ?? '' );

        $tracked = $run_id > 0 && '' !== $node_id;

        if ( $tracked && $this->events->exists( $run_id, $node_id, EventRepository::TYPE_SENT ) ) {
            return [
                'sent'      => true,
                'to'        => $to,
                'duplicate' => true,
            ];
        }

        if ( $tracked && $this->events->exists( $run_id, $node_id, EventRepository::TYPE_SENDING ) ) {
            return [
                'sent'   => false,
                'to'     => $to,
                'reason' => 'possible_duplicate',
            ];
        }

        $wait = SendQuota::reserve();
        if ( $wait > 0 ) {
            return [
                'sent'   => false,
                'to'     => $to,
                'reason' => 'hourly_limit',
                '_defer' => $wait,
            ];
        }

        $unsubscribe_url = $marketing ? TrackingEndpoint::url(
            TrackingEndpoint::UNSUBSCRIBE,
            [
                'f' => $flow_id,
                'r' => $run_id,
                'n' => $node_id,
                'e' => $to,
            ]
        ) : '';

        $body = wpautop( $body );
        $text = $this->text_version( '' !== $heading ? $heading : $subject, '' !== $unsubscribe_url ? $body . $this->footer( $unsubscribe_url ) : $body );

        if ( Settings::get( 'track_clicks' ) && $run_id > 0 ) {
            $body = $this->track_links( $body, $flow_id, $run_id, $node_id );
        }

        if ( '' !== $unsubscribe_url ) {
            $body .= $this->footer( $unsubscribe_url );
        }

        if ( Settings::get( 'track_opens' ) && $run_id > 0 ) {
            $pixel = TrackingEndpoint::url(
                TrackingEndpoint::OPEN,
                [
                    'f' => $flow_id,
                    'r' => $run_id,
                    'n' => $node_id,
                ]
            );
            $body .= '<img src="' . esc_url( $pixel ) . '" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px;" />';
        }

        $html    = $this->wrap( '' !== $heading ? $heading : $subject, $body );
        $headers = $this->base_headers();

        if ( '' !== $unsubscribe_url ) {
            $headers[] = 'List-Unsubscribe: <' . esc_url_raw( $unsubscribe_url ) . '>';
            $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }

        if ( $tracked ) {
            $this->events->record( $flow_id, $run_id, $node_id, EventRepository::TYPE_SENDING );
        }

        [ $sent, $error ] = $this->deliver( $to, $subject, $html, $headers, $text );

        if ( $sent ) {
            $this->events->record( $flow_id, $run_id, $node_id, EventRepository::TYPE_SENT );
        } elseif ( $tracked ) {
            // Delivery definitely failed; a retry of this step may send again.
            $this->events->delete_for_step( $run_id, $node_id, EventRepository::TYPE_SENDING );
        }

        return $sent
            ? [
                'sent' => true,
                'to'   => $to,
            ]
            : [
                'sent'   => false,
                'to'     => $to,
                'reason' => 'mail_failed',
                'error'  => $error,
            ];
    }

    /**
     * The complete HTML of an email as recipients see it, for the editor's preview.
     *
     * Links are not rewritten for tracking and no open pixel is added; a
     * marketing email shows its footer with an inert unsubscribe link.
     */
    public function render( string $subject, string $heading, string $body, bool $marketing = true ): string
    {
        $body = wpautop( $body );

        if ( $marketing ) {
            $body .= $this->footer( '#' );
        }

        return $this->wrap( '' !== $heading ? $heading : $subject, $body );
    }

    /**
     * Send a test of an email to the shop's staff.
     *
     * Test sends skip the unsubscribe list and the consent rules, are not
     * recorded in the statistics and carry "[Test]" in the subject.
     *
     * @return array<string, mixed> sent (bool), to, and reason when not sent.
     */
    public function send_test( string $to, string $subject, string $heading, string $body, bool $marketing = true ): array
    {
        $to = sanitize_email( $to );

        if ( '' === $to || ! is_email( $to ) ) {
            return [
                'sent'   => false,
                'reason' => 'invalid_recipient',
            ];
        }

        /* translators: %s: the email subject. */
        $test_subject = sprintf( __( '[Test] %s', 'beziworld-shop-marketing' ), $subject );

        $text = $this->text_version( '' !== $heading ? $heading : $subject, wpautop( $body ) . ( $marketing ? $this->footer( '#' ) : '' ) );

        [ $sent, $error ] = $this->deliver( $to, $test_subject, $this->render( $subject, $heading, $body, $marketing ), $this->base_headers(), $text );

        return $sent
            ? [
                'sent' => true,
                'to'   => $to,
            ]
            : [
                'sent'   => false,
                'to'     => $to,
                'reason' => 'mail_failed',
                'error'  => $error,
            ];
    }

    /**
     * Hand a message to wp_mail() and capture the error it reports.
     *
     * While the message is being sent, the PHPMailer object of WordPress is
     * replaced by {@see FlowPhpMailer}, which leaves the unsubscribe header
     * readable. An object of another class, set by a mail plugin, is kept.
     *
     * @param array<int, string> $headers
     * @param string             $text    Plain text version of the message.
     * @return array{0: bool, 1: string} Whether it was accepted, and the error message.
     */
    private function deliver( string $to, string $subject, string $html, array $headers, string $text ): array
    {
        $previous = $GLOBALS['phpmailer'] ?? null;
        $replaced = self::use_flow_mailer( $previous );
        $add_text = static function ( $phpmailer ) use ( $text ): void {
            if ( '' !== $text && $phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer && '' === (string) $phpmailer->AltBody ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
                $phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
            }
        };

        $error    = '';
        $listener = static function ( $wp_error ) use ( &$error ): void {
            if ( $wp_error instanceof \WP_Error ) {
                $error = $wp_error->get_error_message();
            }
        };

        add_action( 'wp_mail_failed', $listener );
        add_action( 'phpmailer_init', $add_text );
        try {
            $sent = (bool) wp_mail( $to, wp_specialchars_decode( $subject, ENT_QUOTES ), $html, $headers );
        } finally {
            remove_action( 'phpmailer_init', $add_text );
            remove_action( 'wp_mail_failed', $listener );

            if ( $replaced ) {
                $GLOBALS['phpmailer'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the object replaced above.
            }
        }

        return [ $sent, $error ];
    }

    /**
     * Make wp_mail() use {@see FlowPhpMailer}, unless a mail plugin has set
     * its own object.
     *
     * @param mixed $current The PHPMailer object in use, or null.
     * @return bool Whether the object was replaced.
     */
    private static function use_flow_mailer( $current ): bool
    {
        if ( is_object( $current ) && ! in_array( get_class( $current ), [ 'PHPMailer\PHPMailer\PHPMailer', 'WP_PHPMailer' ], true ) ) {
            return false;
        }

        if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer', false ) ) {
            require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
            require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        }

        $mailer = new FlowPhpMailer( true );

        FlowPhpMailer::$validator = static function ( $email ): bool {
            return (bool) is_email( $email );
        };

        $GLOBALS['phpmailer'] = $mailer; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_mail() takes the object to use from this global.

        return true;
    }

    /**
     * Plain text version of a message: the heading, the body and the footer.
     */
    private function text_version( string $heading, string $body ): string
    {
        return $heading . "\n\n" . PlainText::from_html( $body );
    }

    /**
     * Content type and, when configured, the From and Reply-To headers.
     *
     * @return array<int, string>
     */
    private function base_headers(): array
    {
        $headers = [ 'Content-Type: text/html; charset=UTF-8' ];

        $from = $this->from_header();
        if ( '' !== $from ) {
            $headers[] = $from;
        }

        $reply_to = (string) Settings::get( 'reply_to' );
        if ( '' !== $reply_to && is_email( $reply_to ) ) {
            $headers[] = 'Reply-To: ' . $reply_to;
        }

        return $headers;
    }

    /**
     * Whether a marketing email of a run may be sent under the consent setting.
     *
     * Consent is required only while the "consent_required" setting is on and
     * only for runs started by a trigger in CONSENT_TRIGGERS or added by the
     * {@see self::CONSENT_TRIGGERS_FILTER} filter. Such a run may send
     * marketing email only when its trigger recorded the consent value "yes".
     *
     * When the trigger recorded no value at all (runs started before the value
     * existed), abandoned cart runs count as consented, because a cart was only
     * ever saved after the shopper ticked the consent checkbox; any other run
     * has no consent. The {@see self::MISSING_CONSENT_FILTER} filter can change
     * that decision.
     *
     * @param array<string, int|string> $meta trigger_key and consent of the run.
     */
    public static function consent_given( array $meta ): bool
    {
        if ( ! Settings::get( 'consent_required' ) ) {
            return true;
        }

        $trigger_key = (string) ( $meta['trigger_key'] ?? '' );

        /**
         * Filters the trigger keys whose runs send marketing email only with consent.
         *
         * @param array<int, string> $keys Trigger keys.
         */
        $gated = array_merge( self::CONSENT_TRIGGERS, (array) apply_filters( self::CONSENT_TRIGGERS_FILTER, [] ) );

        if ( Settings::get( 'registration_consent_required' ) ) {
            $gated[] = UserRegisteredTrigger::KEY;
        }

        if ( '' === $trigger_key || ! in_array( $trigger_key, $gated, true ) ) {
            return true;
        }

        $consent = (string) ( $meta['consent'] ?? '' );

        if ( '' === $consent ) {
            /**
             * Filters whether a run without a recorded consent value counts as consented.
             *
             * @param bool   $given       True for the abandoned cart trigger, false otherwise.
             * @param string $trigger_key Trigger that started the run.
             */
            return (bool) apply_filters( self::MISSING_CONSENT_FILTER, CartAbandonedTrigger::KEY === $trigger_key, $trigger_key );
        }

        return 'yes' === $consent;
    }

    /**
     * Rewrite http(s) links through the signed click-tracking redirect.
     */
    private function track_links( string $body, int $flow_id, int $run_id, string $node_id ): string
    {
        return (string) preg_replace_callback(
            '/href=(["\'])(https?:\/\/[^"\']+)\1/i',
            static function ( array $match ) use ( $flow_id, $run_id, $node_id ): string {
                $url = TrackingEndpoint::url(
                    TrackingEndpoint::CLICK,
                    [
                        'f' => $flow_id,
                        'r' => $run_id,
                        'n' => $node_id,
                        'u' => html_entity_decode( $match[2], ENT_QUOTES ),
                    ]
                );

                return 'href=' . $match[1] . esc_url( $url ) . $match[1];
            },
            $body
        );
    }

    private function footer( string $unsubscribe_url ): string
    {
        $text = sprintf(
            /* translators: %s: the shop name. */
            __( 'You are receiving this email from %s.', 'beziworld-shop-marketing' ),
            wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES )
        );

        return '<p style="margin-top:32px;font-size:12px;line-height:1.5;color:#8a8a8a;">'
            . esc_html( $text ) . ' '
            . '<a href="' . esc_url( $unsubscribe_url ) . '" style="color:#8a8a8a;">' . esc_html__( 'Unsubscribe', 'beziworld-shop-marketing' ) . '</a>'
            . '</p>';
    }

    /**
     * Wrap the message in the WooCommerce email template, or the built-in one.
     */
    private function wrap( string $heading, string $body ): string
    {
        if ( function_exists( 'WC' ) && class_exists( '\WC_Email' ) ) {
            $wrapped = WC()->mailer()->wrap_message( $heading, $body );
            $email   = new \WC_Email();

            return (string) $email->style_inline( $wrapped );
        }

        $site = esc_html( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );

        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head>'
            . '<body style="margin:0;padding:0;background:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;color:#1f2933;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:32px 12px;"><tr><td align="center">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:8px;overflow:hidden;">'
            . '<tr><td style="background:#1f2933;color:#ffffff;padding:24px 32px;font-size:20px;font-weight:600;">' . esc_html( $heading ) . '</td></tr>'
            . '<tr><td style="padding:32px;font-size:15px;line-height:1.6;">' . $body . '</td></tr>'
            . '</table>'
            . '<p style="font-size:12px;color:#8a8a8a;margin:16px 0 0;">' . $site . '</p>'
            . '</td></tr></table></body></html>';
    }

    /**
     * The From header built from the sender settings, or an empty string to
     * keep the site's (or WooCommerce's) default sender.
     */
    private function from_header(): string
    {
        $email = (string) Settings::get( 'sender_email' );
        $name  = (string) Settings::get( 'sender_name' );

        if ( '' === $email && function_exists( 'WC' ) ) {
            $email = (string) get_option( 'woocommerce_email_from_address', '' );
            $name  = '' !== $name ? $name : (string) get_option( 'woocommerce_email_from_name', '' );
        }

        if ( '' === $email || ! is_email( $email ) ) {
            return '';
        }

        $name = str_replace( [ "\r", "\n", '"' ], '', '' !== $name ? $name : (string) get_bloginfo( 'name' ) );

        return sprintf( 'From: "%s" <%s>', $name, $email );
    }
}
