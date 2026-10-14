<?php
/**
 * Key-value datastore repository for flows.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Persistent scoped key-value store used by flows: counters, idempotency flags
 * and small pieces of state that must survive between steps or runs. Values
 * are JSON-encoded and may carry an expiry.
 */
final class DatastoreRepository extends Repository
{
    protected const TABLE = 'bwsm_datastore';

    protected function schema(): string
    {
        return "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
scope varchar(64) NOT NULL DEFAULT 'global',
store_key varchar(191) NOT NULL,
store_value longtext NULL,
expires_at datetime NULL DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY scope_key (scope,store_key),
KEY expires_at (expires_at)";
    }

    /**
     * Store (insert or replace) a value under a scope and key.
     *
     * @param mixed $value Any JSON-serialisable value.
     */
    public function set( string $scope, string $key, $value, ?int $ttl_seconds = null ): void
    {
        global $wpdb;

        $now = $this->now();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Upsert keyed by the unique (scope, store_key) index.
        $wpdb->replace(
            $this->table(),
            [
                'scope'       => $scope,
                'store_key'   => $key,
                'store_value' => (string) wp_json_encode( $value ),
                'expires_at'  => null === $ttl_seconds ? null : gmdate( 'Y-m-d H:i:s', time() + $ttl_seconds ),
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%s' ]
        );
    }

    /**
     * Read a value, honouring expiry.
     *
     * @param mixed $default_value Returned when the value is missing or expired.
     * @return mixed
     */
    public function get( string $scope, string $key, $default_value = null )
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
        $row = $wpdb->get_row(
            $wpdb->prepare( 'SELECT store_value, expires_at FROM %i WHERE scope = %s AND store_key = %s', $this->table(), $scope, $key )
        );

        if ( ! $row instanceof \stdClass ) {
            return $default_value;
        }

        if ( null !== $row->expires_at && $row->expires_at < $this->now() ) {
            return $default_value;
        }

        $decoded = json_decode( (string) $row->store_value, true );

        return null === $decoded ? $default_value : $decoded;
    }

    public function delete( string $scope, string $key ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
        $wpdb->delete( $this->table(), [ 'scope' => $scope, 'store_key' => $key ], [ '%s', '%s' ] );
    }

    /**
     * Remove expired rows.
     */
    public function purge_expired(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention clean-up.
        return (int) $wpdb->query(
            $wpdb->prepare( 'DELETE FROM %i WHERE expires_at IS NOT NULL AND expires_at < %s', $this->table(), $this->now() )
        );
    }
}
