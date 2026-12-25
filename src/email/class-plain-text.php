<?php
/**
 * Plain text version of an email.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Email;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Converts the HTML of an email body to readable text: links keep their
 * address in parentheses, table cells and list items stay on their own lines
 * and entities become characters.
 */
final class PlainText
{
    public static function from_html( string $html ): string
    {
        $text = (string) preg_replace( '/<(style|script|head)\b[^>]*>.*?<\/\1>/is', '', $html );
        $text = (string) preg_replace( '/[ \t\r\n\f]+/', ' ', $text );

        $text = (string) preg_replace_callback(
            '/<a\b[^>]*\bhref=(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is',
            static function ( array $match ): string {
                $label = trim( wp_strip_all_tags( $match[3] ) );
                $url   = trim( $match[2] );

                if ( '' === $url || '#' === $url[0] ) {
                    return $label;
                }

                return '' === $label || html_entity_decode( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
                    ? $url
                    : $label . ' (' . $url . ')';
            },
            $text
        );

        $text = (string) preg_replace( '/<li\b[^>]*>/i', "\n- ", $text );
        $text = (string) preg_replace( '/<br\s*\/?>|<\/(tr|li|h[1-6])>/i', "\n", $text );
        $text = (string) preg_replace( '/<\/(p|div|table|ul|ol|blockquote)>/i', "\n\n", $text );
        $text = (string) preg_replace( '/<\/t[dh]>/i', '  ', $text );
        $text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

        $lines = array_map( 'trim', explode( "\n", str_replace( "\u{00A0}", ' ', $text ) ) );

        return trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
    }
}
