<?php
/**
 * Abandoned cart repository.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Carts whose owner left an email address at checkout.
 *
 * A row exists only when an email is known and the shopper agreed to cart
 * reminders (or the shop chose notice-based reminders). Lifecycle:
 * active -> abandoned (no activity for the configured time) -> converted (an
 * order was paid or accepted for payment on delivery or by bank transfer).
 * `order_id` links the cart to the latest order placed from it, which may
 * still be unpaid. `recovered_at` marks a click on the restore link.
 *
 * `consent_at`, `consent_source` and `consent_label` are the proof of the
 * shopper's consent: when it was first given (UTC), on which checkout and the
 * exact checkbox label shown at that moment.
 */
final class CartRepository extends Repository
{
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_ABANDONED = 'abandoned';
    public const STATUS_CONVERTED = 'converted';

    protected const TABLE = 'bwsm_carts';

    protected function schema(): string
    {
        return "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
token char(32) NOT NULL,
email varchar(191) NOT NULL DEFAULT '',
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
first_name varchar(100) NOT NULL DEFAULT '',
contents longtext NULL,
contents_hash char(32) NOT NULL DEFAULT '',
total decimal(18,4) NOT NULL DEFAULT 0,
currency varchar(10) NOT NULL DEFAULT '',
locale varchar(20) NOT NULL DEFAULT '',
consent tinyint(1) unsigned NOT NULL DEFAULT 0,
consent_at datetime NULL DEFAULT NULL,
consent_source varchar(20) NOT NULL DEFAULT '',
consent_label text NULL,
status varchar(20) NOT NULL DEFAULT 'active',
order_id bigint(20) unsigned NOT NULL DEFAULT 0,
last_activity_at datetime NOT NULL,
abandoned_at datetime NULL DEFAULT NULL,
recovered_at datetime NULL DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY token (token),
KEY status_activity (status,last_activity_at),
KEY email (email)";
    }

    public function find_by_token( string $token ): ?object
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the unique token index.
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', $this->table(), $token ) );

        return $row instanceof \stdClass ? $row : null;
    }

    /**
     * Create or refresh the cart identified by a token.
     *
     * The consent proof (consent_source and consent_label in $data) is written
     * only together with consent and only once: the first recorded consent is
     * kept when the snapshot is refreshed later. The write-once rule is part
     * of the UPDATE condition, so concurrent requests cannot overwrite it.
     *
     * @param array<string, mixed> $data Columns to write: email, user_id, first_name, contents, total, currency, locale, consent,
     *                                   consent_source, consent_label.
     */
    public function save( string $token, array $data ): void
    {
        global $wpdb;

        $now      = $this->now();
        $contents = isset( $data['contents'] ) && is_array( $data['contents'] ) ? $data['contents'] : [];
        $encoded  = (string) wp_json_encode( $contents );
        $existing = $this->find_by_token( $token );

        $row = [
            'email'            => substr( strtolower( (string) ( $data['email'] ?? '' ) ), 0, 191 ),
            'user_id'          => (int) ( $data['user_id'] ?? 0 ),
            'first_name'       => substr( (string) ( $data['first_name'] ?? '' ), 0, 100 ),
            'contents'         => $encoded,
            'contents_hash'    => md5( $encoded ),
            'total'            => (float) ( $data['total'] ?? 0 ),
            'currency'         => substr( (string) ( $data['currency'] ?? '' ), 0, 10 ),
            'locale'           => substr( (string) ( $data['locale'] ?? '' ), 0, 20 ),
            'consent'          => empty( $data['consent'] ) ? 0 : 1,
            'last_activity_at' => $now,
            'updated_at'       => $now,
        ];
        $formats = [ '%s', '%d', '%s', '%s', '%s', '%f', '%s', '%s', '%d', '%s', '%s' ];

        $proof = [];
        if ( ! empty( $data['consent'] ) && ! empty( $data['consent_source'] ) ) {
            $proof = [
                'consent_at'     => $now,
                'consent_source' => substr( (string) $data['consent_source'], 0, 20 ),
                'consent_label'  => (string) ( $data['consent_label'] ?? '' ),
            ];
        }

        if ( null === $existing ) {
            $insert               = $row + $proof;
            $insert['token']      = $token;
            $insert['status']     = self::STATUS_ACTIVE;
            $insert['created_at'] = $now;

            // Two simultaneous requests may both try to insert the same token; the
            // unique index lets one win and the other falls through to an update.
            $suppress = $wpdb->suppress_errors( true );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
            $inserted = $wpdb->insert( $this->table(), $insert, array_merge( $formats, array_fill( 0, count( $proof ), '%s' ), [ '%s', '%s', '%s' ] ) );
            $wpdb->suppress_errors( $suppress );

            if ( false !== $inserted ) {
                return;
            }

            $existing = $this->find_by_token( $token );
            if ( null === $existing ) {
                return;
            }
        }

        // A converted cart is final; an abandoned one stays abandoned when the
        // shopper comes back, so the order is attributed to the reminders
        // already sent and the sequence is not started a second time.
        if ( self::STATUS_CONVERTED === $existing->status ) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
        $wpdb->update( $this->table(), $row, [ 'token' => $token ], $formats, [ '%s' ] );

        if ( ! empty( $proof ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write-once update of the consent proof.
            $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET consent_at = %s, consent_source = %s, consent_label = %s WHERE token = %s AND consent_at IS NULL',
                    $this->table(),
                    $proof['consent_at'],
                    $proof['consent_source'],
                    $proof['consent_label'],
                    $token
                )
            );
        }
    }

    /**
     * Active carts idle since before a cutoff, with an email and contents.
     *
     * @return array<int, object>
     */
    public function idle_since( string $cutoff, int $limit = 50 ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the status_activity index.
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE status = %s AND last_activity_at < %s AND email <> '' AND total > 0 ORDER BY last_activity_at ASC LIMIT %d",
                $this->table(),
                self::STATUS_ACTIVE,
                $cutoff,
                $limit
            )
        );
    }

    /**
     * Atomically move a cart from active to abandoned. Returns false when
     * another request did it first, so the trigger fires once per cart.
     */
    public function mark_abandoned( string $token ): bool
    {
        global $wpdb;

        $now = $this->now();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-set.
        $affected = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, abandoned_at = %s, updated_at = %s WHERE token = %s AND status = %s',
                $this->table(),
                self::STATUS_ABANDONED,
                $now,
                $now,
                $token,
                self::STATUS_ACTIVE
            )
        );

        return 1 === (int) $affected;
    }

    public function mark_recovered( string $token ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET recovered_at = %s, updated_at = %s WHERE token = %s AND recovered_at IS NULL',
                $this->table(),
                $this->now(),
                $this->now(),
                $token
            )
        );
    }

    /**
     * Link an open cart to the order placed from it.
     */
    public function link_order( string $token, int $order_id ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the unique token index.
        $wpdb->query(
            $wpdb->prepare( 'UPDATE %i SET order_id = %d WHERE token = %s AND status <> %s', $this->table(), $order_id, $token, self::STATUS_CONVERTED )
        );
    }

    public function mark_converted( string $token, int $order_id ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
        $wpdb->update(
            $this->table(),
            [
                'status'     => self::STATUS_CONVERTED,
                'order_id'   => $order_id,
                'updated_at' => $this->now(),
            ],
            [ 'token' => $token ],
            [ '%s', '%d', '%s' ],
            [ '%s' ]
        );
    }

    /**
     * Pending (active or abandoned) carts of an email, newest first.
     *
     * @return array<int, object>
     */
    public function pending_for_email( string $email ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the email index.
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE email = %s AND status IN ( %s, %s ) ORDER BY id DESC',
                $this->table(),
                strtolower( $email ),
                self::STATUS_ACTIVE,
                self::STATUS_ABANDONED
            )
        );
    }

    /**
     * The most recently saved cart, for the editor's email preview.
     */
    public function latest(): ?object
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 1', $this->table() ) );

        return $row instanceof \stdClass ? $row : null;
    }

    /**
     * Carts of an email, for the personal data exporter.
     *
     * @return array<int, object>
     */
    public function for_email( string $email ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the email index.
        return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id ASC', $this->table(), strtolower( $email ) ) );
    }

    public function delete_by_token( string $token ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
        $wpdb->delete( $this->table(), [ 'token' => $token ], [ '%s' ] );
    }

    public function delete_for_email( string $email ): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Personal data erasure.
        return (int) $wpdb->delete( $this->table(), [ 'email' => strtolower( $email ) ], [ '%s' ] );
    }

    /**
     * Number of carts per status.
     *
     * @return array<string, int>
     */
    public function status_counts(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate for the dashboard.
        $rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', $this->table() ) );

        $counts = [];
        foreach ( $rows as $row ) {
            $counts[ (string) $row->status ] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * Delete carts not updated for a number of days. They hold personal data
     * and have no use once the reminder window is over.
     */
    public function prune( int $days ): int
    {
        if ( $days < 1 ) {
            return 0;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention clean-up.
        return (int) $wpdb->query(
            $wpdb->prepare( 'DELETE FROM %i WHERE updated_at < %s', $this->table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) )
        );
    }
}
