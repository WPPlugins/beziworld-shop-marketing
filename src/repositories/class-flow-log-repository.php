<?php
/**
 * Flow execution log repository.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Append-only execution log for flow runs: one row per processed step and per
 * error. Pruned daily according to the log retention setting.
 */
final class FlowLogRepository extends Repository
{
    public const LEVEL_INFO  = 'info';
    public const LEVEL_ERROR = 'error';

    protected const TABLE = 'bwsm_flow_logs';

    protected function schema(): string
    {
        return "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
run_id bigint(20) unsigned NOT NULL DEFAULT 0,
flow_id bigint(20) unsigned NOT NULL DEFAULT 0,
node_id varchar(64) NOT NULL DEFAULT '',
level varchar(10) NOT NULL DEFAULT 'info',
message text NULL,
data longtext NULL,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY run_id (run_id),
KEY flow_id (flow_id),
KEY created_at (created_at)";
    }

    /**
     * Append a log entry.
     *
     * @param array<string, mixed>|null $data Optional structured payload.
     */
    public function record( int $run_id, int $flow_id, string $node_id, string $level, string $message, ?array $data = null ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom log table insert.
        $wpdb->insert(
            $this->table(),
            [
                'run_id'     => $run_id,
                'flow_id'    => $flow_id,
                'node_id'    => $node_id,
                'level'      => $level,
                'message'    => $message,
                'data'       => null === $data ? null : (string) wp_json_encode( $data ),
                'created_at' => $this->now(),
            ],
            [ '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
        );
    }

    /**
     * @return array<int, object>
     */
    public function for_run( int $run_id, int $limit = 200 ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
        return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d ORDER BY id ASC LIMIT %d', $this->table(), $run_id, $limit ) );
    }

    /**
     * The latest error of each of the given runs: the log message and, for a
     * failed email, the error reported by the mail transport, which may
     * contain the recipient's address.
     *
     * @param array<int, int> $run_ids
     * @return array<int, array{message: string, error: string}> Keyed by run id.
     */
    public function last_errors( array $run_ids ): array
    {
        global $wpdb;

        $messages = [];
        foreach ( $run_ids as $run_id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the run_id index.
            $row  = $wpdb->get_row(
                $wpdb->prepare( 'SELECT message, data FROM %i WHERE run_id = %d AND level = %s ORDER BY id DESC LIMIT 1', $this->table(), (int) $run_id, self::LEVEL_ERROR )
            );
            $data = json_decode( (string) ( $row->data ?? '' ), true );

            $messages[ (int) $run_id ] = [
                'message' => (string) ( $row->message ?? '' ),
                'error'   => is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : '',
            ];
        }

        return $messages;
    }

    public function delete_for_run( int $run_id ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
        $wpdb->delete( $this->table(), [ 'run_id' => $run_id ], [ '%d' ] );
    }

    public function delete_for_flow( int $flow_id ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
        $wpdb->delete( $this->table(), [ 'flow_id' => $flow_id ], [ '%d' ] );
    }

    /**
     * Delete log rows older than a number of days. 0 keeps them.
     */
    public function prune( int $days ): int
    {
        if ( $days < 1 ) {
            return 0;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention clean-up.
        return (int) $wpdb->query(
            $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $this->table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) )
        );
    }
}
