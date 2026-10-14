<?php
/**
 * Action: send an email.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Core;

use Beziworld\ShopMarketing\Email\Mailer;
use Beziworld\ShopMarketing\Engine\Contracts\Action;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Sends a templated email through {@see Mailer}.
 *
 * Marketing emails (the default) respect the unsubscribe list and the
 * marketing consent setting, and carry an unsubscribe link. Untick "Marketing
 * email" only for messages that are not marketing, such as a notification to
 * the shop owner.
 *
 * When delivery fails, the step asks the runner for a retry.
 */
final class SendEmailAction implements Action
{
    private Mailer $mailer;

    public function __construct( Mailer $mailer )
    {
        $this->mailer = $mailer;
    }

    public function key(): string
    {
        return 'send_email';
    }

    public function label(): string
    {
        return __( 'Send email', 'beziworld-shop-marketing' );
    }

    public function description(): string
    {
        return __( 'Sends an email in the style of your shop emails, with an unsubscribe link for marketing messages.', 'beziworld-shop-marketing' );
    }

    public function group(): string
    {
        return __( 'Email', 'beziworld-shop-marketing' );
    }

    public function config_fields(): array
    {
        return [
            [
                'key'      => 'to',
                'label'    => __( 'To', 'beziworld-shop-marketing' ),
                'type'     => 'text',
                'default'  => '{{trigger.email}}',
                'required' => true,
                'help'     => __( 'An email address or a token such as {{trigger.email}}.', 'beziworld-shop-marketing' ),
            ],
            [
                'key'      => 'subject',
                'label'    => __( 'Subject', 'beziworld-shop-marketing' ),
                'type'     => 'text',
                'required' => true,
            ],
            [
                'key'   => 'heading',
                'label' => __( 'Heading', 'beziworld-shop-marketing' ),
                'type'  => 'text',
                'help'  => __( 'Shown at the top of the email. Defaults to the subject.', 'beziworld-shop-marketing' ),
            ],
            [
                'key'      => 'body',
                'label'    => __( 'Message', 'beziworld-shop-marketing' ),
                'type'     => 'html',
                'required' => true,
                'help'     => __( 'Basic HTML is allowed. Values inserted with tokens are escaped, except tokens ending in _html.', 'beziworld-shop-marketing' ),
            ],
            [
                'key'     => 'marketing',
                'label'   => __( 'Marketing email (unsubscribe link, skipped for unsubscribed addresses)', 'beziworld-shop-marketing' ),
                'help'    => __( 'Untick only for messages that are not marketing, such as a notification to the shop. Such messages are also sent without marketing consent.', 'beziworld-shop-marketing' ),
                'type'    => 'checkbox',
                'default' => true,
            ],
        ];
    }

    public function run( array $config, array $context, array $meta ): array
    {
        $body = wp_kses_post( (string) ( $config['body'] ?? '' ) );

        $result = $this->mailer->send(
            (string) ( $config['to'] ?? '' ),
            sanitize_text_field( (string) ( $config['subject'] ?? '' ) ),
            sanitize_text_field( (string) ( $config['heading'] ?? '' ) ),
            $body,
            $meta,
            ! array_key_exists( 'marketing', $config ) || ! empty( $config['marketing'] )
        );

        if ( empty( $result['sent'] ) && 'mail_failed' === ( $result['reason'] ?? '' ) ) {
            $result['_retry'] = true;
        }

        return $result;
    }

    public function fields(): array
    {
        return [
            'sent'   => __( 'Sent', 'beziworld-shop-marketing' ),
            'to'     => __( 'Recipient', 'beziworld-shop-marketing' ),
            'reason' => __( 'Reason when not sent', 'beziworld-shop-marketing' ),
        ];
    }
}
