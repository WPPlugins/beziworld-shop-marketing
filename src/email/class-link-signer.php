<?php
/**
 * Signed link payloads.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Email;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Encodes small payloads into URL-safe tokens signed with HMAC-SHA256.
 *
 * Tracking, unsubscribe and cart restore links carry their data in such a
 * token. The signature, keyed with the site's secret salts, makes the links
 * impossible to forge: nobody can unsubscribe someone else, inflate the
 * statistics or turn the click redirect into an open redirect to an arbitrary
 * address.
 */
final class LinkSigner
{
    /**
     * @param array<string, mixed> $payload
     */
    public static function sign( array $payload ): string
    {
        $data = self::encode( (string) wp_json_encode( $payload ) );

        return $data . '.' . self::encode( self::mac( $data ) );
    }

    /**
     * Decode a token, or return null when it is malformed or tampered with.
     *
     * @return array<string, mixed>|null
     */
    public static function verify( string $token ): ?array
    {
        $parts = explode( '.', $token );
        if ( 2 !== count( $parts ) ) {
            return null;
        }

        [ $data, $signature ] = $parts;

        if ( ! hash_equals( self::encode( self::mac( $data ) ), $signature ) ) {
            return null;
        }

        $payload = json_decode( (string) self::decode( $data ), true );

        return is_array( $payload ) ? $payload : null;
    }

    private static function mac( string $data ): string
    {
        return hash_hmac( 'sha256', $data, wp_salt( 'auth' ) . 'bwsm-links', true );
    }

    private static function encode( string $raw ): string
    {
        return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of a signed link payload, not obfuscation.
    }

    /**
     * @return string|false
     */
    private static function decode( string $encoded )
    {
        return base64_decode( strtr( $encoded, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes a signed link payload created by sign().
    }
}
