<?php
/**
 * Public endpoints for opens, clicks and unsubscribes.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Email;

use Beziworld\ShopMarketing\Repositories\EventRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use Beziworld\ShopMarketing\Repositories\SuppressionRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Handles the links placed in flow emails.
 *
 * Requests carry a token signed by {@see LinkSigner}; an invalid token gets a
 * 404 and nothing is recorded. Nonces cannot be used here: the visitor is not
 * logged in and the link may be opened days later. The signature takes their
 * place.
 *
 * - open:  records an open and returns a transparent 1x1 GIF;
 * - click: records a click and redirects to the signed destination;
 * - unsub: GET shows a confirmation button, POST (the button or a mail
 *          provider's RFC 8058 one-click request) unsubscribes the address
 *          and cancels its pending runs.
 *
 * Opens and clicks are not recorded for HEAD requests and for user agents of
 * crawlers and of the link scanners mail security gateways run on every
 * incoming message; those requests still get the pixel or the redirect.
 */
final class TrackingEndpoint
{
    public const OPEN        = 'open';
    public const CLICK       = 'click';
    public const UNSUBSCRIBE = 'unsub';

    private const QUERY_ACTION = 'bwsm';
    private const QUERY_TOKEN  = 'bwsm_d';

    /**
     * Case-insensitive user agent fragments of automated clients.
     *
     * Mail proxies that fetch images on behalf of a reader (for example
     * GoogleImageProxy) are deliberately absent: their requests are real opens.
     */
    private const BOT_AGENTS = [
        'bot',
        'crawler',
        'spider',
        'slurp',
        'scanner',
        'preview',
        'headless',
        'phantomjs',
        'python-requests',
        'python-urllib',
        'go-http-client',
        'curl/',
        'wget/',
        'libwww-perl',
        'java/',
        'okhttp',
        'axios/',
        'barracuda',
        'proofpoint',
        'mimecast',
        'messagelabs',
        'symantec',
        'trendmicro',
        'forcepoint',
        'sophos',
        'fortinet',
        'safelinks',
        'urldefense',
        'appriver',
        'facebookexternalhit',
        'linkexpanding',
        'skypeuripreview',
    ];

    private EventRepository $events;

    private SuppressionRepository $suppressions;

    private FlowRunRepository $runs;

    public function __construct( EventRepository $events, SuppressionRepository $suppressions, FlowRunRepository $runs )
    {
        $this->events       = $events;
        $this->suppressions = $suppressions;
        $this->runs         = $runs;
    }

    public function register(): void
    {
        add_action( 'init', [ $this, 'handle' ], 5 );
    }

    /**
     * Build a signed endpoint URL.
     *
     * @param array<string, mixed> $payload
     */
    public static function url( string $action, array $payload ): string
    {
        return add_query_arg(
            [
                self::QUERY_ACTION => $action,
                self::QUERY_TOKEN  => LinkSigner::sign( $payload ),
            ],
            home_url( '/' )
        );
    }

    public function handle(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Public links from emails; authenticity comes from the HMAC-signed token instead of a nonce.
        if ( ! isset( $_GET[ self::QUERY_ACTION ], $_GET[ self::QUERY_TOKEN ] ) ) {
            return;
        }

        $action  = sanitize_key( wp_unslash( $_GET[ self::QUERY_ACTION ] ) );
        $payload = LinkSigner::verify( sanitize_text_field( wp_unslash( $_GET[ self::QUERY_TOKEN ] ) ) );
        // phpcs:enable

        if ( ! in_array( $action, [ self::OPEN, self::CLICK, self::UNSUBSCRIBE ], true ) ) {
            return;
        }

        if ( null === $payload ) {
            status_header( 404 );
            nocache_headers();
            exit;
        }

        $flow_id = (int) ( $payload['f'] ?? 0 );
        $run_id  = (int) ( $payload['r'] ?? 0 );
        $node_id = (string) ( $payload['n'] ?? '' );

        switch ( $action ) {
            case self::OPEN:
                $this->open( $flow_id, $run_id, $node_id );
                break;
            case self::CLICK:
                $this->click( $flow_id, $run_id, $node_id, (string) ( $payload['u'] ?? '' ) );
                break;
            case self::UNSUBSCRIBE:
                $this->unsubscribe( $flow_id, $run_id, $node_id, (string) ( $payload['e'] ?? '' ) );
                break;
        }
    }

    /**
     * Whether the current request comes from an automated client.
     *
     * HEAD requests never come from a person opening an email or following a
     * link; they are typical of link scanners checking a URL. An empty user
     * agent or one matching BOT_AGENTS is treated as automated as well.
     */
    public static function is_automated_request(): bool
    {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
        $agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';

        $automated = 'HEAD' === $method || '' === $agent;

        if ( ! $automated ) {
            foreach ( self::BOT_AGENTS as $fragment ) {
                if ( false !== strpos( $agent, $fragment ) ) {
                    $automated = true;
                    break;
                }
            }
        }

        /**
         * Filters whether an open or click request is ignored as automated.
         *
         * @param bool   $automated Whether the request is treated as automated.
         * @param string $agent     Lower-cased user agent.
         * @param string $method    HTTP method.
         */
        return (bool) apply_filters( 'bwsm_is_automated_request', $automated, $agent, $method );
    }

    private function open( int $flow_id, int $run_id, string $node_id ): void
    {
        if ( ! self::is_automated_request() && ! $this->events->exists( $run_id, $node_id, EventRepository::TYPE_OPEN ) ) {
            $this->events->record( $flow_id, $run_id, $node_id, EventRepository::TYPE_OPEN );
        }

        nocache_headers();
        header( 'Content-Type: image/gif' );
        // A transparent 1x1 GIF.
        echo base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode, WordPress.Security.EscapeOutput.OutputNotEscaped -- Static binary image, not obfuscation.
        exit;
    }

    private function click( int $flow_id, int $run_id, string $node_id, string $url ): void
    {
        $url = esc_url_raw( $url, [ 'http', 'https' ] );

        if ( '' === $url ) {
            status_header( 404 );
            exit;
        }

        if ( ! self::is_automated_request() ) {
            $this->events->record( $flow_id, $run_id, $node_id, EventRepository::TYPE_CLICK, $url );
        }

        // The destination is covered by the signature, so it cannot be swapped for another host.
        wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Signed destination chosen by the shop owner in the email.
        exit;
    }

    private function unsubscribe( int $flow_id, int $run_id, string $node_id, string $email ): void
    {
        $email = sanitize_email( $email );

        if ( '' === $email ) {
            status_header( 404 );
            exit;
        }

        $title = __( 'Unsubscribe', 'beziworld-shop-marketing' );
        $site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

        if ( 'POST' === $method ) {
            if ( ! $this->suppressions->contains( $email ) ) {
                $this->suppressions->add( $email, $flow_id );
                $this->events->record( $flow_id, $run_id, $node_id, EventRepository::TYPE_UNSUBSCRIBE );
            }
            $this->runs->cancel_for_email( $email );

            /**
             * Fires after an address unsubscribed from the shop's marketing emails.
             *
             * @param string $email   The address.
             * @param int    $flow_id The flow whose email carried the link.
             */
            do_action( 'bwsm_unsubscribed', $email, $flow_id );

            wp_die(
                '<h1>' . esc_html__( 'You have been unsubscribed', 'beziworld-shop-marketing' ) . '</h1>'
                . '<p>' . esc_html(
                    sprintf(
                        /* translators: 1: email address, 2: shop name. */
                        __( '%1$s will no longer receive marketing emails from %2$s. Emails about your orders are not affected.', 'beziworld-shop-marketing' ),
                        $email,
                        $site
                    )
                ) . '</p>',
                esc_html( $title ),
                [ 'response' => 200 ]
            );
        }

        wp_die(
            '<h1>' . esc_html( $title ) . '</h1>'
            . '<p>' . esc_html(
                sprintf(
                    /* translators: 1: email address, 2: shop name. */
                    __( 'Stop marketing emails from %2$s to %1$s?', 'beziworld-shop-marketing' ),
                    $email,
                    $site
                )
            ) . '</p>'
            . '<form method="post"><p><button type="submit" class="button">' . esc_html__( 'Unsubscribe', 'beziworld-shop-marketing' ) . '</button></p></form>',
            esc_html( $title ),
            [ 'response' => 200 ]
        );
    }
}
