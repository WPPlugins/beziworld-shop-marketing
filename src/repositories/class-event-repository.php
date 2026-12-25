<?php
/**
 * Email and conversion event repository (flow statistics).
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Records what happened to the messages a flow sent: sent, opened (when open
 * tracking is enabled), clicked, unsubscribed, and conversions such as a
 * recovered cart turning into an order. The flow list reads its statistics
 * from here.
 */
final class EventRepository extends Repository
{
    public const TYPE_SENT        = 'sent';
    public const TYPE_OPEN        = 'open';
    public const TYPE_CLICK       = 'click';
    public const TYPE_UNSUBSCRIBE = 'unsubscribe';
    public const TYPE_CONVERSION  = 'conversion';

    /**
     * Marker recorded right before an email is handed to wp_mail(); not a
     * statistic. See the mailer's at-most-once sending.
     */
    public const TYPE_SENDING = 'sending';

    protected const TABLE = 'bwsm_events';

    protected function schema(): string
    {
        return "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
flow_id bigint(20) unsigned NOT NULL DEFAULT 0,
run_id bigint(20) unsigned NOT NULL DEFAULT 0,
node_id varchar(64) NOT NULL DEFAULT '',
type varchar(20) NOT NULL DEFAULT '',
url text NULL,
amount decimal(18,4) NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY flow_type (flow_id,type),
KEY run_id (run_id),
KEY created_at (created_at)";
    }

    public function record( int $flow_id, int $run_id, string $node_id, string $type, string $url = '', float $amount = 0.0 ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
        $wpdb->insert(
            $this->table(),
            [
                'flow_id'    => $flow_id,
                'run_id'     => $run_id,
                'node_id'    => substr( $node_id, 0, 64 ),
                'type'       => $type,
                'url'        => '' === $url ? null : $url,
                'amount'     => $amount,
                'created_at' => $this->now(),
            ],
            [ '%d', '%d', '%s', '%s', '%s', '%f', '%s' ]
        );
    }

    /**
     * Whether an event of a type was already recorded for a run step.
     */
    public function exists( int $run_id, string $node_id, string $type ): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the run_id index.
        return (bool) $wpdb->get_var(
            $wpdb->prepare( 'SELECT 1 FROM %i WHERE run_id = %d AND node_id = %s AND type = %s LIMIT 1', $this->table(), $run_id, $node_id, $type )
        );
    }

    /**
     * Delete the events of a type recorded for a run step.
     */
    public function delete_for_step( int $run_id, string $node_id, string $type ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
        $wpdb->delete(
            $this->table(),
            [
                'run_id'  => $run_id,
                'node_id' => substr( $node_id, 0, 64 ),
                'type'    => $type,
            ],
            [ '%d', '%s', '%s' ]
        );
    }

    /**
     * Whether an event of a type was recorded for any step of a run.
     */
    public function exists_for_run( int $run_id, string $type ): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the run_id index.
        return (bool) $wpdb->get_var(
            $wpdb->prepare( 'SELECT 1 FROM %i WHERE run_id = %d AND type = %s LIMIT 1', $this->table(), $run_id, $type )
        );
    }

    /**
     * Number of events of a type recorded since a moment.
     *
     * @param string $since UTC time in MySQL format.
     */
    public function count_since( string $type, string $since ): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live figure for the queue screen.
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created_at >= %s AND type = %s', $this->table(), $since, $type ) );
    }

    /**
     * Change the amount of the events of a type recorded for a run.
     */
    public function update_amount( int $run_id, string $type, float $amount ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the run_id index.
        $wpdb->update(
            $this->table(),
            [ 'amount' => $amount ],
            [
                'run_id' => $run_id,
                'type'   => $type,
            ],
            [ '%f' ],
            [ '%d', '%s' ]
        );
    }

    /**
     * Statistics of every flow.
     *
     * Opens and clicks are counted once per message (run and step), so a
     * customer opening the same email five times counts as one open.
     *
     * @return array<int, array<string, float|int>> flow_id => metric => value.
     */
    public function stats_by_flow(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate for the flow list, served by the flow_type index.
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare( 'SELECT flow_id, type, COUNT(*) AS total, SUM(amount) AS amount FROM %i GROUP BY flow_id, type', $this->table() )
        );

        // Distinct messages opened or clicked; a derived table keeps this portable across MySQL and SQLite.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate for the flow list.
        $unique_rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT flow_id, type, COUNT(*) AS uniq FROM ( SELECT DISTINCT flow_id, type, run_id, node_id FROM %i WHERE type IN ( %s, %s ) ) AS messages GROUP BY flow_id, type',
                $this->table(),
                self::TYPE_OPEN,
                self::TYPE_CLICK
            )
        );

        $unique = [];
        foreach ( $unique_rows as $row ) {
            $unique[ (int) $row->flow_id ][ (string) $row->type ] = (int) $row->uniq;
        }

        $stats = [];
        foreach ( $rows as $row ) {
            $flow_id = (int) $row->flow_id;
            $stats[ $flow_id ] = ( $stats[ $flow_id ] ?? [] ) + [
                'sent'         => 0,
                'opened'       => 0,
                'clicked'      => 0,
                'unsubscribed' => 0,
                'conversions'  => 0,
                'revenue'      => 0.0,
            ];

            switch ( (string) $row->type ) {
                case self::TYPE_SENT:
                    $stats[ $flow_id ]['sent'] = (int) $row->total;
                    break;
                case self::TYPE_OPEN:
                    $stats[ $flow_id ]['opened'] = $unique[ $flow_id ][ self::TYPE_OPEN ] ?? 0;
                    break;
                case self::TYPE_CLICK:
                    $stats[ $flow_id ]['clicked'] = $unique[ $flow_id ][ self::TYPE_CLICK ] ?? 0;
                    break;
                case self::TYPE_UNSUBSCRIBE:
                    $stats[ $flow_id ]['unsubscribed'] = (int) $row->total;
                    break;
                case self::TYPE_CONVERSION:
                    $stats[ $flow_id ]['conversions'] = (int) $row->total;
                    $stats[ $flow_id ]['revenue']     = round( (float) $row->amount, 2 );
                    break;
            }
        }

        return $stats;
    }

    public function delete_for_flow( int $flow_id ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
        $wpdb->delete( $this->table(), [ 'flow_id' => $flow_id ], [ '%d' ] );
    }

    /**
     * Delete events older than a number of days. 0 keeps them.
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
