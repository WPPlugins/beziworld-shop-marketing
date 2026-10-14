<?php
/**
 * Data-mapping token engine.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Data;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Resolves {{dot.path}} tokens against the run context.
 *
 * Tokens let the output of the trigger or of any earlier step feed the
 * configuration of a later step. A value consisting of exactly one token yields
 * the raw value with its type; tokens inside a longer string are interpolated
 * as text. Arrays are resolved recursively.
 *
 * In HTML mode (used for email bodies) interpolated values are HTML-escaped,
 * because trigger data such as a customer name comes from visitors. Tokens
 * whose last segment ends with "_html" carry markup built by the plugin itself
 * (for example the list of cart items) and are inserted after wp_kses_post().
 */
final class TokenEngine
{
    private const PATTERN = '/\{\{\s*([a-zA-Z0-9_.\-]+)\s*\}\}/';

    /**
     * Resolve tokens in an arbitrary configuration value.
     *
     * @param mixed                $value   Scalar, array, or string with tokens.
     * @param array<string, mixed> $context Run context to resolve against.
     * @param bool                 $html    Escape interpolated values for HTML output.
     * @return mixed
     */
    public function resolve( $value, array $context, bool $html = false )
    {
        if ( is_array( $value ) ) {
            $resolved = [];
            foreach ( $value as $key => $item ) {
                $resolved[ $key ] = $this->resolve( $item, $context, $html );
            }
            return $resolved;
        }

        if ( ! is_string( $value ) ) {
            return $value;
        }

        if ( ! $html && preg_match( '/^\{\{\s*([a-zA-Z0-9_.\-]+)\s*\}\}$/', $value, $single ) ) {
            $found = $this->lookup( $single[1], $context );
            return null === $found ? '' : $found;
        }

        return (string) preg_replace_callback(
            self::PATTERN,
            function ( array $match ) use ( $context, $html ): string {
                $found = $this->lookup( $match[1], $context );
                if ( null === $found ) {
                    return '';
                }

                $text = is_scalar( $found ) ? (string) $found : (string) wp_json_encode( $found );

                if ( ! $html ) {
                    return $text;
                }

                return '_html' === substr( $match[1], -5 ) ? wp_kses_post( $text ) : esc_html( $text );
            },
            $value
        );
    }

    /**
     * Look up a dot-path within the context array.
     *
     * @param array<string, mixed> $context
     * @return mixed Null when the path does not resolve.
     */
    public function lookup( string $path, array $context )
    {
        $current = $context;

        foreach ( explode( '.', $path ) as $segment ) {
            if ( is_array( $current ) && array_key_exists( $segment, $current ) ) {
                $current = $current[ $segment ];
                continue;
            }
            return null;
        }

        return $current;
    }
}
