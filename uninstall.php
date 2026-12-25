<?php
/**
 * Uninstall handler.
 *
 * Runs only when the plugin is deleted from the Plugins screen. Scheduled
 * events are always removed. Flows, statistics, saved carts and the unsubscribe
 * list are removed only when the site owner ticked "Delete all ... when the
 * plugin is deleted" in the settings; by default they are kept, so reinstalling
 * the plugin restores the shop's automations. On multisite every site is
 * handled with its own setting.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

/**
 * Clean up the current site according to its own setting.
 *
 * @return bool Whether the owner asked for the data to be deleted.
 */
function bwsm_uninstall_site(): bool
{
    wp_clear_scheduled_hook( 'bwsm_run_due_flows' );
    wp_clear_scheduled_hook( 'bwsm_daily_maintenance' );

    global $wpdb;

    // Test send counters are runtime state, removed regardless of the data setting.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removes the plugin's own counter rows.
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'bwsm_test_quota_' ) . '%' ) );

    foreach ( [ 'bwsm_send_quota', 'bwsm_last_tick', 'bwsm_alert_since', 'bwsm_alert_since_sent' ] as $bwsm_option ) {
        delete_option( $bwsm_option );
    }

    $bwsm_settings = get_option( 'bwsm_settings', [] );

    if ( ! is_array( $bwsm_settings ) || empty( $bwsm_settings['delete_data_on_uninstall'] ) ) {
        return false;
    }

    foreach ( [ 'flows', 'flow_runs', 'flow_logs', 'datastore', 'events', 'suppressions', 'carts' ] as $bwsm_suffix ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removes the plugin's own tables on uninstall, as opted in by the site owner.
        $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'bwsm_' . $bwsm_suffix ) );
    }

    delete_option( 'bwsm_settings' );
    delete_option( 'bwsm_db_version' );
    delete_option( 'bwsm_active_triggers' );
    delete_option( 'bwsm_order_paid_since' );

    return true;
}

$bwsm_delete_users = false;

if ( is_multisite() ) {
    foreach ( get_sites(
        [
            'fields' => 'ids',
            'number' => 0,
        ]
    ) as $bwsm_site_id ) {
        switch_to_blog( (int) $bwsm_site_id );
        $bwsm_delete_users = bwsm_uninstall_site() || $bwsm_delete_users;
        restore_current_blog();
    }
} else {
    $bwsm_delete_users = bwsm_uninstall_site();
}

// User meta is shared by all sites of a network, so it goes when at least one of them asked for the deletion.
if ( $bwsm_delete_users ) {
    foreach ( [ '', '_at', '_label', '_source' ] as $bwsm_suffix ) {
        delete_metadata( 'user', 0, '_bwsm_marketing_consent' . $bwsm_suffix, '', true );
    }
}
