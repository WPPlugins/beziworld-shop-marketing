<?php
/**
 * Database schema installer and upgrader.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

use Beziworld\ShopMarketing\Settings;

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
    public const DB_VERSION = '4';

    public const OPTION = 'bwsm_db_version';

    /**
     * Timestamp of the upgrade that taught the "order paid" trigger to follow
     * order statuses; see {@see \Beziworld\ShopMarketing\Integrations\Woocommerce\OrderTrigger}.
     */
    public const PAID_SINCE_OPTION = 'bwsm_order_paid_since';

    /**
     * Seconds a request waits for another one that is upgrading the tables.
     */
    private const LOCK_TIMEOUT = 20;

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
        $previous = (string) get_option( self::OPTION, '' );
        $fresh    = '' === $previous && false === get_option( Settings::OPTION ) && ! self::table_exists( ( new FlowRepository() )->table() )
            && ! self::table_exists( $GLOBALS['wpdb']->prefix . 'bzf_flows' );

        foreach ( self::repositories() as $repository ) {
            $repository->install();
        }

        self::migrate_legacy_tables();

        if ( $fresh ) {
            self::seed_settings();
        } elseif ( version_compare( $previous, '4', '<' ) ) {
            self::upgrade_to_4();
        }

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

        // Simultaneous requests after an update: one upgrades, the others wait for it.
        $locked = self::lock();

        try {
            wp_cache_delete( self::OPTION, 'options' );
            wp_cache_delete( 'notoptions', 'options' );

            if ( get_option( self::OPTION ) !== self::DB_VERSION ) {
                self::install();
            }
        } finally {
            if ( $locked ) {
                self::unlock();
            }
        }
    }

    /**
     * Settings of a new site that differ from the defaults. The defaults keep
     * the behaviour of sites that used the plugin before a setting existed.
     */
    private static function seed_settings(): void
    {
        add_option( Settings::OPTION, array_merge( Settings::defaults(), [ 'registration_consent_required' => true ] ) );
    }

    /**
     * Prepare the data of an existing site for schema version 4.
     *
     * Runs in progress are kept. Where a flow has more than one unfinished run
     * about the same cart or order, only the oldest one continues, so nobody
     * receives a message twice. Runs created earlier need no dedupe key: the
     * check for an existing run about the subject finds them.
     *
     * The time of the upgrade is stored once. Orders placed before it start
     * the "order paid" flows only through the payment event they always used,
     * so completing a backlog of old orders does not send belated messages.
     */
    private static function upgrade_to_4(): void
    {
        ( new FlowRunRepository() )->cancel_duplicates();

        add_option( self::PAID_SINCE_OPTION, time(), '', false );
    }

    /**
     * Take the upgrade lock of this site.
     *
     * Databases without named locks (the SQLite integration) return no result
     * and the upgrade runs without the lock; every step of it can be repeated.
     */
    private static function lock(): bool
    {
        global $wpdb;

        $suppress = $wpdb->suppress_errors( true );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named database lock.
        $locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::lock_name(), self::LOCK_TIMEOUT ) );
        $wpdb->suppress_errors( $suppress );

        return $locked;
    }

    private static function unlock(): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named database lock.
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
    }

    /**
     * Name of the lock: unique per database and site, within the 64 characters MySQL allows.
     */
    private static function lock_name(): string
    {
        global $wpdb;

        return 'bwsm_' . md5( DB_NAME . '|' . $wpdb->prefix );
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
