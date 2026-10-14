<?php
/**
 * Unsubscribe (suppression) list repository.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Addresses that asked not to receive marketing emails from the shop.
 *
 * Every marketing email is checked against this list before it is sent, and
 * every one carries a link that adds its recipient here. The list is kept
 * on deactivation and is exported and erased with the rest of the personal
 * data on request.
 */
final class SuppressionRepository extends Repository
{
    protected const TABLE = 'bwsm_suppressions';

    protected function schema(): string
    {
        return "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
email varchar(191) NOT NULL,
flow_id bigint(20) unsigned NOT NULL DEFAULT 0,
reason varchar(32) NOT NULL DEFAULT 'unsubscribe',
created_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY email (email)";
    }

    public function add( string $email, int $flow_id = 0, string $reason = 'unsubscribe' ): void
    {
        $email = strtolower( trim( $email ) );
        if ( '' === $email || $this->contains( $email ) ) {
            return;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
        $wpdb->insert(
            $this->table(),
            [
                'email'      => substr( $email, 0, 191 ),
                'flow_id'    => $flow_id,
                'reason'     => $reason,
                'created_at' => $this->now(),
            ],
            [ '%s', '%d', '%s', '%s' ]
        );
    }

    public function contains( string $email ): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checked once per outgoing email, served by the unique index.
        return (bool) $wpdb->get_var(
            $wpdb->prepare( 'SELECT 1 FROM %i WHERE email = %s LIMIT 1', $this->table(), strtolower( trim( $email ) ) )
        );
    }

    public function find( string $email ): ?object
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', $this->table(), strtolower( trim( $email ) ) ) );

        return $row instanceof \stdClass ? $row : null;
    }

    public function remove( string $email ): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
        return (int) $wpdb->delete( $this->table(), [ 'email' => strtolower( trim( $email ) ) ], [ '%s' ] );
    }

    public function count_all(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table count.
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->table() ) );
    }
}
