<?php
/**
 * Hourly limit of flow emails.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Email;

use Beziworld\ShopMarketing\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Keeps flow emails within the number per hour set by the shop owner, because
 * many hosts reject messages above their own limit.
 *
 * The counter lives in one options row, "<window start>:<count>". It is
 * incremented by a single INSERT ... ON DUPLICATE KEY UPDATE statement that
 * also starts a new one-hour window once the old one has passed, so
 * overlapping scheduler runs cannot exceed the limit together. Without a limit
 * (the default) nothing is counted.
 */
final class SendQuota
{
    public const OPTION = 'bwsm_send_quota';

    /**
     * The configured number of emails per hour; 0 means no limit.
     */
    public static function limit(): int
    {
        return max( 0, (int) Settings::get( 'hourly_limit' ) );
    }

    /**
     * Reserve one email.
     *
     * @return int 0 when the email may be sent now, otherwise the seconds to wait.
     */
    public static function reserve(): int
    {
        $limit = self::limit();

        if ( $limit < 1 ) {
            return 0;
        }

        global $wpdb;

        $now   = time();
        $fresh = $now . ':1';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic counter; the options API has no atomic increment.
        $updated = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )
                ON DUPLICATE KEY UPDATE option_value = IF(
                    CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) <= %d,
                    %s,
                    CONCAT( SUBSTRING_INDEX( option_value, ':', 1 ), ':', CAST( SUBSTRING_INDEX( option_value, ':', -1 ) AS UNSIGNED ) + 1 )
                )",
                $wpdb->options,
                self::OPTION,
                $fresh,
                $now - HOUR_IN_SECONDS,
                $fresh
            )
        );

        [ $start, $count ] = self::read();

        // A database error must not stop the shop's emails.
        if ( false === $updated || $start < 1 || $count <= $limit ) {
            return 0;
        }

        return max( MINUTE_IN_SECONDS, $start + HOUR_IN_SECONDS - $now + 1 );
    }

    /**
     * Emails counted in the current window.
     */
    public static function used(): int
    {
        [ $start, $count ] = self::read();

        return $start > time() - HOUR_IN_SECONDS ? min( $count, self::limit() ) : 0;
    }

    /**
     * @return array{0: int, 1: int} Start of the window and the count.
     */
    private static function read(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the counter written by reserve(), bypassing the options cache.
        $parts = explode( ':', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ) ) );

        return [ (int) $parts[0], (int) ( $parts[1] ?? 0 ) ];
    }
}
