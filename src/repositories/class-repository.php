<?php
/**
 * Base class for custom-table repositories.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Shared behaviour for repositories backed by a dedicated custom table.
 *
 * Concrete repositories declare the unprefixed table name via TABLE and the
 * column definitions via schema(). Table names reach SQL only through the %i
 * identifier placeholder of $wpdb->prepare().
 */
abstract class Repository
{
    /**
     * Unprefixed table name, e.g. "bwsm_flows".
     */
    protected const TABLE = '';

    /**
     * The prefixed table name for the current site.
     */
    public function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . static::TABLE;
    }

    /**
     * Column and index definitions, without the wrapping CREATE TABLE.
     */
    abstract protected function schema(): string;

    /**
     * Create or upgrade the table. Safe to call repeatedly (dbDelta).
     */
    public function install(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta( "CREATE TABLE {$this->table()} (\n{$this->schema()}\n) {$wpdb->get_charset_collate()};" );
    }

    /**
     * Drop the table. Used by the uninstaller only.
     */
    public function drop(): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removes the plugin's own table on uninstall.
        $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table() ) );
    }

    /**
     * Current UTC time in MySQL format.
     */
    protected function now(): string
    {
        return gmdate( 'Y-m-d H:i:s' );
    }
}
