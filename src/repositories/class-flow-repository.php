<?php
/**
 * Flow definition repository.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Persists and queries flow definitions.
 *
 * A flow is the design-time automation: a trigger key plus a graph of steps
 * stored as JSON. Runtime instances live in {@see FlowRunRepository}.
 *
 * Graph shape:
 *   {
 *     "start": "n1",
 *     "nodes": {
 *       "n1": { "type": "action", "action": "send_email", "config": {...}, "next": "n2" },
 *       "n2": { "type": "delay", "config": { "amount": 1, "unit": "days" }, "next": "n3" },
 *       "n3": { "type": "condition", "config": { "logic": "and", "rules": [...] }, "yes": "n4", "no": "" }
 *     }
 *   }
 */
final class FlowRepository extends Repository
{
    public const STATUS_DRAFT    = 'draft';
    public const STATUS_ACTIVE   = 'active';
    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [ self::STATUS_DRAFT, self::STATUS_ACTIVE, self::STATUS_INACTIVE ];

    /**
     * Autoloaded option listing the trigger keys of active flows. Lets hot paths
     * (every checkout request) ask whether a trigger is in use without a query.
     */
    public const ACTIVE_TRIGGERS_OPTION = 'bwsm_active_triggers';

    protected const TABLE = 'bwsm_flows';

    protected function schema(): string
    {
        return "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
name varchar(191) NOT NULL DEFAULT '',
status varchar(20) NOT NULL DEFAULT 'draft',
trigger_key varchar(100) NOT NULL DEFAULT '',
recipe varchar(64) NOT NULL DEFAULT '',
graph longtext NULL,
version int(10) unsigned NOT NULL DEFAULT 1,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY status (status),
KEY trigger_key (trigger_key)";
    }

    /**
     * Insert a new flow and return its id.
     *
     * @param array<string, mixed> $graph Step graph, JSON-encoded on save.
     */
    public function create( string $name, string $trigger_key, array $graph = [], string $status = self::STATUS_DRAFT, string $recipe = '' ): int
    {
        global $wpdb;

        $now = $this->now();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
        $wpdb->insert(
            $this->table(),
            [
                'name'        => $name,
                'status'      => in_array( $status, self::STATUSES, true ) ? $status : self::STATUS_DRAFT,
                'trigger_key' => $trigger_key,
                'recipe'      => $recipe,
                'graph'       => (string) wp_json_encode( $graph ),
                'version'     => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ]
        );

        $id = (int) $wpdb->insert_id;
        $this->refresh_active_triggers();

        return $id;
    }

    /**
     * Update mutable fields of a flow. A changed graph bumps the version.
     *
     * @param array<string, mixed> $fields Allowed keys: name, status, trigger_key, graph.
     */
    public function update( int $id, array $fields ): void
    {
        global $wpdb;

        $data    = [ 'updated_at' => $this->now() ];
        $formats = [ '%s' ];

        foreach ( [ 'name', 'trigger_key' ] as $key ) {
            if ( isset( $fields[ $key ] ) ) {
                $data[ $key ] = (string) $fields[ $key ];
                $formats[]    = '%s';
            }
        }

        if ( isset( $fields['status'] ) && in_array( $fields['status'], self::STATUSES, true ) ) {
            $data['status'] = (string) $fields['status'];
            $formats[]      = '%s';
        }

        if ( isset( $fields['graph'] ) && is_array( $fields['graph'] ) ) {
            $current = $this->find( $id );

            $data['graph'] = (string) wp_json_encode( $fields['graph'] );
            $formats[]     = '%s';

            if ( null !== $current && (string) $current->graph !== $data['graph'] ) {
                $data['version'] = (int) $current->version + 1;
                $formats[]       = '%d';
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
        $wpdb->update( $this->table(), $data, [ 'id' => $id ], $formats, [ '%d' ] );

        $this->refresh_active_triggers();
    }

    public function delete( int $id ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
        $wpdb->delete( $this->table(), [ 'id' => $id ], [ '%d' ] );

        $this->refresh_active_triggers();
    }

    public function find( int $id ): ?object
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ) );

        return $row instanceof \stdClass ? $row : null;
    }

    /**
     * @return array<int, object>
     */
    public function all( int $limit = 200, int $offset = 0 ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
        return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $this->table(), $limit, $offset ) );
    }

    /**
     * Active flows bound to a trigger key, used by the dispatcher.
     *
     * @return array<int, object>
     */
    public function active_for_trigger( string $trigger_key ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read on a hot path, served by the trigger_key index.
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE status = %s AND trigger_key = %s',
                $this->table(),
                self::STATUS_ACTIVE,
                $trigger_key
            )
        );
    }

    /**
     * Whether any active flow listens to a trigger key.
     */
    public function has_active_for_trigger( string $trigger_key ): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the trigger_key index.
        return (bool) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT 1 FROM %i WHERE status = %s AND trigger_key = %s LIMIT 1',
                $this->table(),
                self::STATUS_ACTIVE,
                $trigger_key
            )
        );
    }

    /**
     * Whether any active flow uses a trigger, read from the autoloaded option.
     */
    public static function is_trigger_active( string $trigger_key ): bool
    {
        $keys = get_option( self::ACTIVE_TRIGGERS_OPTION, [] );

        return is_array( $keys ) && in_array( $trigger_key, $keys, true );
    }

    /**
     * Rebuild the list of trigger keys used by active flows.
     */
    public function refresh_active_triggers(): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rebuilt only when flows change.
        $keys = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT trigger_key FROM %i WHERE status = %s', $this->table(), self::STATUS_ACTIVE ) );

        update_option( self::ACTIVE_TRIGGERS_OPTION, array_values( array_map( 'strval', (array) $keys ) ), true );
    }

    public function count_all(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table count.
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->table() ) );
    }
}
