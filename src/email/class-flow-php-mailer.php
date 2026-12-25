<?php
/**
 * PHPMailer variant that keeps link headers readable.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Email;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The mailer object WordPress uses while a flow email is being sent.
 *
 * With the default mail() transport PHPMailer encodes every header value
 * longer than about 50 characters as RFC 2047 words. A List-Unsubscribe value
 * is an RFC 2369 list of URLs in angle brackets, a structured field in which
 * encoded words are not allowed, so mail providers would ignore the encoded
 * header and show no unsubscribe button. Such values are pure ASCII and are
 * passed on unchanged; every other header is handled by PHPMailer as usual.
 *
 * Load this class only after the PHPMailer files of WordPress.
 */
class FlowPhpMailer extends \PHPMailer\PHPMailer\PHPMailer
{
    /**
     * Longest header line RFC 5322 allows, without the line break.
     */
    private const MAX_LINE = 998;

    /**
     * Encode a header value, leaving a URL in angle brackets as it is.
     *
     * @param string $str      Value to encode.
     * @param string $position Context: text, phrase or comment.
     * @return string
     */
    public function encodeHeader( $str, $position = 'text' )
    {
        $value = trim( (string) $str );

        if ( 'text' === strtolower( (string) $position ) && self::is_link_value( $value ) ) {
            return $value;
        }

        return parent::encodeHeader( $str, $position );
    }

    /**
     * Whether a value is one http(s) URL in angle brackets that fits in a
     * header line together with the longest header name used here.
     */
    private static function is_link_value( string $value ): bool
    {
        return strlen( $value ) <= self::MAX_LINE - strlen( 'List-Unsubscribe: ' )
            && 1 === preg_match( '/^<https?:\/\/[\x21-\x3B\x3D\x3F-\x7E]+>$/', $value );
    }
}
