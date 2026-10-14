<?php
/**
 * Database schema installer and upgrader.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Installs and version-tracks every custom table of the plugin.
 *
 * Each repository owns its CREATE TABLE definition; the installer orchestrates
 * them, records the schema version and carries data over from the tables of
 * releases 0.1 and 0.2, which used the shorter `bzf_` prefix.
 */
final class Installer
{
    /**
     * Bump whenever any repository schema changes.
     */
    public const DB_VERSION = '2';

    public const OPTION = 'bwsm_db_version';

    /**
     * Tables of releases 0.1 and 0.2 (prefix `bzf_`) and the columns they share
     * with the current tables.
     */
    private const LEGACY_TABLES = [
        'flows'     => 'id, name, status, trigger_key, graph, version, created_at, updated_at',
        'flow_runs' => 'id, flow_id, flow_version, status, current_node, context, next_run_at, created_at, updated_at',
        'flow_logs' => 'id, run_id, flow_id, node_id, level, message, data, created_at',
        'datastore' => 'id, scope, store_key, store_value, expires_at, created_at, updated_at',
    ];

    public static function install(): void
    {
        foreach ( self::repositories() as $repository ) {
            $repository->install();
        }

        self::migrate_legacy_tables();

        ( new FlowRepository() )->refresh_active_triggers();

        update_option( self::OPTION, self::DB_VERSION, false );
    }

    /**
     * Run the installer only when the stored schema is out of date.
     *
     * Called on every boot, because an update that replaces the plugin files
     * does not fire the activation hook.
     */
    public static function maybe_upgrade(): void
    {
        if ( get_option( self::OPTION ) === self::DB_VERSION ) {
            return;
        }

        self::install();
    }

    /**
     * Every table repository the plugin owns.
     *
     * @return array<int, Repository>
     */
    public static function repositories(): array
    {
        return [
            new FlowRepository(),
            new FlowRunRepository(),
            new FlowLogRepository(),
            new DatastoreRepository(),
            new EventRepository(),
            new SuppressionRepository(),
            new CartRepository(),
        ];
    }

    /**
     * Whether a table exists.
     *
     * The LIKE pattern is not escaped on purpose: the names are compared
     * exactly afterwards, and an escaped pattern is not portable to the SQLite
     * database integration.
     */
    private static function table_exists( string $table ): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema inspection during installation.
        return in_array( $table, (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), true );
    }

    /**
     * Carry the data of releases 0.1 and 0.2 over to the current tables.
     *
     * Rows are copied with INSERT ... SELECT instead of renaming the tables,
     * because renaming is not supported by every database WordPress runs on
     * (the SQLite integration ignores it). A legacy table is copied only into an
     * empty current table and dropped only after the copy succeeded, so the
     * step can be repeated safely and never loses data.
     */
    private static function migrate_legacy_tables(): void
    {
        global $wpdb;

        foreach ( self::LEGACY_TABLES as $suffix => $columns ) {
            $legacy  = $wpdb->prefix . 'bzf_' . $suffix;
            $current = $wpdb->prefix . 'bwsm_' . $suffix;

            if ( ! self::table_exists( $legacy ) ) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration check on the plugin's own table.
            $copied = 0 < (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $current ) );

            if ( ! $copied ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The column list is a constant of this class; table names are bound with %i.
                $copied = false !== $wpdb->query( $wpdb->prepare( "INSERT INTO %i ( {$columns} ) SELECT {$columns} FROM %i", $current, $legacy ) );
            }

            if ( $copied ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removes the plugin's own legacy table after its rows were copied.
                $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $legacy ) );
            }
        }

        delete_option( 'bzf_db_version' );
        delete_option( 'bzf_settings' );
        delete_transient( 'bzf_activated' );
        wp_clear_scheduled_hook( 'bzf_run_due_flows' );
    }
}
