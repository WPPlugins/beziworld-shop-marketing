<?php
/**
 * Templated email delivery with unsubscribe and tracking.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Email;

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
 * unsubscribe list and carry an unsubscribe link plus the List-Unsubscribe
 * headers mail providers use for their one-click button. Links are rewritten
 * through a signed click-tracking redirect when click tracking is on; an open
 * pixel is added only when open tracking is explicitly enabled.
 */
final class Mailer
{
    private SuppressionRepository $suppressions;

    private EventRepository $events;

    public function __construct( SuppressionRepository $suppressions, EventRepository $events )
    {
        $this->suppressions = $suppressions;
        $this->events       = $events;
    }

    /**
     * @param array<string, int|string> $meta flow_id, run_id, node_id of the sending step.
     * @return array<string, mixed> sent (bool), to, and reason when not sent.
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

        $flow_id = (int) ( $meta['flow_id'] ?? 0 );
        $run_id  = (int) ( $meta['run_id'] ?? 0 );
        $node_id = (string) ( $meta['node_id'] ?? '' );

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
        $headers = [ 'Content-Type: text/html; charset=UTF-8' ];

        $from = $this->from_header();
        if ( '' !== $from ) {
            $headers[] = $from;
        }

        if ( '' !== $unsubscribe_url ) {
            $headers[] = 'List-Unsubscribe: <' . esc_url_raw( $unsubscribe_url ) . '>';
            $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }

        $sent = (bool) wp_mail( $to, wp_specialchars_decode( $subject, ENT_QUOTES ), $html, $headers );

        if ( $sent ) {
            $this->events->record( $flow_id, $run_id, $node_id, EventRepository::TYPE_SENT );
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
            ];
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
