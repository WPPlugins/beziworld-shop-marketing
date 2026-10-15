<?php
/**
 * Flow run (runtime instance) repository.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Persists and queries flow runs.
 *
 * A run is one execution of a flow for one trigger event. It stores the merged
 * step data (JSON), the step to execute next and when that step becomes due.
 *
 * Statuses:
 * - running:    ready to execute as soon as next_run_at has passed;
 * - waiting:    paused by a delay step until next_run_at;
 * - processing: claimed by a worker; see claim();
 * - completed, failed, cancelled: final.
 *
 * `subject` ties a run to the thing it is about (for example "cart:<token>" or
 * "order:<id>"), so an event elsewhere can stop it: a purchase cancels the
 * remaining cart reminders. `email` is the recipient, kept in its own column for
 * the personal data exporter and eraser. `graph` is a snapshot of the flow's
 * step graph taken when the run started: the run always executes the version it
 * started with, so editing an active flow never disturbs runs already waiting.
 */
final class FlowRunRepository extends Repository
{
    public const STATUS_RUNNING    = 'running';
    public const STATUS_WAITING    = 'waiting';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED  = 'completed';
    public const STATUS_FAILED     = 'failed';
    public const STATUS_CANCELLED  = 'cancelled';

    /**
     * Minutes after which a claim is considered abandoned (a worker crashed).
     */
    public const STALE_CLAIM_MINUTES = 15;

    protected const TABLE = 'bwsm_flow_runs';

    protected function schema(): string
    {
        return "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
flow_id bigint(20) unsigned NOT NULL,
flow_version int(10) unsigned NOT NULL DEFAULT 1,
status varchar(20) NOT NULL DEFAULT 'running',
current_node varchar(64) NOT NULL DEFAULT '',
subject varchar(191) NOT NULL DEFAULT '',
email varchar(191) NOT NULL DEFAULT '',
context longtext NULL,
graph longtext NULL,
next_run_at datetime NULL DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY flow_id (flow_id),
KEY status_next (status,next_run_at),
KEY subject (subject),
KEY email (email)";
    }

    /**
     * Create a run that is due immediately.
     *
     * @param int                  $flow_id      Flow the run belongs to.
     * @param int                  $flow_version Version of the flow the snapshot was taken from.
     * @param string               $current_node First step to execute.
     * @param array<string, mixed> $context      Initial trigger payload.
     * @param string               $subject      Subject the run is about, e.g. "cart:<token>".
     * @param string               $email        Recipient address.
     * @param string               $graph        JSON snapshot of the step graph the run executes.
     * @return int Run id, or 0 when the insert failed.
     */
    public function start( int $flow_id, int $flow_version, string $current_node, array $context, string $subject = '', string $email = '', string $graph = '' ): int
    {
        global $wpdb;

        $now = $this->now();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
        $wpdb->insert(
            $this->table(),
            [
                'flow_id'      => $flow_id,
                'flow_version' => $flow_version,
                'status'       => self::STATUS_RUNNING,
                'current_node' => $current_node,
                'subject'      => substr( $subject, 0, 191 ),
                'email'        => substr( strtolower( $email ), 0, 191 ),
                'context'      => (string) wp_json_encode( $context ),
                'graph'        => $graph,
                'next_run_at'  => $now,
                'created_at'   => $now,
                'updated_at'   => $now,
            ],
            [ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * Atomically claim a due run for execution.
     *
     * Two cron requests can overlap; the conditional UPDATE lets exactly one
     * of them move the run to "processing", so no step is executed twice.
     */
    public function claim( int $run_id ): bool
    {
        global $wpdb;

        $now = $this->now();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-set on the plugin's own table.
        $affected = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status IN ( %s, %s ) AND ( next_run_at IS NULL OR next_run_at <= %s )',
                $this->table(),
                self::STATUS_PROCESSING,
                $now,
                $run_id,
                self::STATUS_RUNNING,
                self::STATUS_WAITING,
                $now
            )
        );

        return 1 === (int) $affected;
    }

    /**
     * Persist progress: the next step, the status and when it becomes due.
     *
     * @param array<string, mixed>|null $context Replacement context, or null to keep it.
     */
    public function advance( int $run_id, string $current_node, string $status, ?string $next_run_at, ?array $context = null ): void
    {
        global $wpdb;

        $data    = [
            'current_node' => $current_node,
            'status'       => $status,
            'next_run_at'  => $next_run_at,
            'updated_at'   => $this->now(),
        ];
        $formats = [ '%s', '%s', '%s', '%s' ];

        if ( null !== $context ) {
            $data['context'] = (string) wp_json_encode( $context );
            $formats[]       = '%s';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
        $wpdb->update( $this->table(), $data, [ 'id' => $run_id ], $formats, [ '%d' ] );
    }

    /**
     * Persist progress of a claimed run without releasing the claim.
     *
     * Called after every executed action, so a worker that crashes later in
     * the same invocation resumes from the next step instead of repeating
     * steps that already took effect. Refreshing updated_at also keeps the
     * claim from being treated as stale while a long run is in progress.
     *
     * @param array<string, mixed> $context Current run context.
     */
    public function checkpoint( int $run_id, string $current_node, array $context ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
        $wpdb->update(
            $this->table(),
            [
                'current_node' => $current_node,
                'context'      => (string) wp_json_encode( $context ),
                'updated_at'   => $this->now(),
            ],
            [
                'id'     => $run_id,
                'status' => self::STATUS_PROCESSING,
            ],
            [ '%s', '%s', '%s' ],
            [ '%d', '%s' ]
        );
    }

    public function find( int $id ): ?object
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ) );

        return $row instanceof \stdClass ? $row : null;
    }

    /**
     * Ids of runs whose next step is due, oldest first.
     *
     * @return array<int, int>
     */
    public function due_ids( int $limit = 50 ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the status_next index.
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE status IN ( %s, %s ) AND next_run_at IS NOT NULL AND next_run_at <= %s ORDER BY next_run_at ASC LIMIT %d',
                $this->table(),
                self::STATUS_RUNNING,
                self::STATUS_WAITING,
                $this->now(),
                $limit
            )
        );

        return array_map( 'intval', (array) $ids );
    }

    /**
     * Return abandoned claims to the queue so a crashed worker does not strand a run.
     */
    public function release_stale_claims(): int
    {
        global $wpdb;

        $cutoff = gmdate( 'Y-m-d H:i:s', time() - self::STALE_CLAIM_MINUTES * MINUTE_IN_SECONDS );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table maintenance.
        return (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s WHERE status = %s AND updated_at < %s',
                $this->table(),
                self::STATUS_RUNNING,
                self::STATUS_PROCESSING,
                $cutoff
            )
        );
    }

    /**
     * Cancel every pending run about a subject, optionally within one flow.
     *
     * @return int Number of runs cancelled.
     */
    public function cancel_by_subject( string $subject, int $flow_id = 0 ): int
    {
        if ( '' === $subject ) {
            return 0;
        }

        global $wpdb;

        if ( $flow_id > 0 ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the subject index.
            return (int) $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET status = %s, next_run_at = NULL, updated_at = %s WHERE subject = %s AND status IN ( %s, %s ) AND flow_id = %d',
                    $this->table(),
                    self::STATUS_CANCELLED,
                    $this->now(),
                    $subject,
                    self::STATUS_RUNNING,
                    self::STATUS_WAITING,
                    $flow_id
                )
            );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the subject index.
        return (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, next_run_at = NULL, updated_at = %s WHERE subject = %s AND status IN ( %s, %s )',
                $this->table(),
                self::STATUS_CANCELLED,
                $this->now(),
                $subject,
                self::STATUS_RUNNING,
                self::STATUS_WAITING
            )
        );
    }

    /**
     * Cancel every pending run whose subject starts with a prefix, for
     * example "order:12:" for the runs of one order's status changes.
     *
     * @return int Number of runs cancelled.
     */
    public function cancel_by_subject_prefix( string $prefix ): int
    {
        if ( '' === $prefix ) {
            return 0;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the subject index.
        return (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, next_run_at = NULL, updated_at = %s WHERE subject LIKE %s AND status IN ( %s, %s )',
                $this->table(),
                self::STATUS_CANCELLED,
                $this->now(),
                $wpdb->esc_like( $prefix ) . '%',
                self::STATUS_RUNNING,
                self::STATUS_WAITING
            )
        );
    }

    /**
     * Cancel every pending run addressed to an email (after an unsubscribe).
     */
    public function cancel_for_email( string $email ): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the email index.
        return (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, next_run_at = NULL, updated_at = %s WHERE email = %s AND status IN ( %s, %s )',
                $this->table(),
                self::STATUS_CANCELLED,
                $this->now(),
                strtolower( $email ),
                self::STATUS_RUNNING,
                self::STATUS_WAITING
            )
        );
    }

    /**
     * Whether a flow already has a run (pending or finished) for a subject.
     *
     * Used to start a flow at most once per cart or order.
     */
    public function exists_for_subject( int $flow_id, string $subject ): bool
    {
        if ( '' === $subject ) {
            return false;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the subject index.
        return (bool) $wpdb->get_var(
            $wpdb->prepare( 'SELECT 1 FROM %i WHERE flow_id = %d AND subject = %s LIMIT 1', $this->table(), $flow_id, $subject )
        );
    }

    /**
     * Runs about a subject, newest first.
     *
     * @return array<int, object>
     */
    public function for_subject( string $subject ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the subject index.
        return (array) $wpdb->get_results(
            $wpdb->prepare( 'SELECT id, flow_id, status FROM %i WHERE subject = %s ORDER BY id DESC', $this->table(), $subject )
        );
    }

    public function count_active(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table count.
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE status IN ( %s, %s, %s )',
                $this->table(),
                self::STATUS_RUNNING,
                self::STATUS_WAITING,
                self::STATUS_PROCESSING
            )
        );
    }

    /**
     * Number of runs per status for every flow.
     *
     * @return array<int, array<string, int>> flow_id => status => count.
     */
    public function status_counts(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate for the flow list.
        $rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT flow_id, status, COUNT(*) AS total FROM %i GROUP BY flow_id, status', $this->table() ) );

        $counts = [];
        foreach ( $rows as $row ) {
            $counts[ (int) $row->flow_id ][ (string) $row->status ] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * The latest runs of a flow, for the run history panel.
     *
     * @return array<int, object>
     */
    public function latest_for_flow( int $flow_id, int $limit = 20 ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, status, current_node, email, next_run_at, created_at, updated_at FROM %i WHERE flow_id = %d ORDER BY id DESC LIMIT %d',
                $this->table(),
                $flow_id,
                $limit
            )
        );
    }

    /**
     * Runs addressed to an email, for the personal data exporter and eraser.
     *
     * @return array<int, object>
     */
    public function for_email( string $email, int $limit, int $offset ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read served by the email index.
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE email = %s ORDER BY id ASC LIMIT %d OFFSET %d',
                $this->table(),
                strtolower( $email ),
                $limit,
                $offset
            )
        );
    }

    /**
     * Delete every run addressed to an email.
     */
    public function delete_for_email( string $email ): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Personal data erasure.
        return (int) $wpdb->delete( $this->table(), [ 'email' => strtolower( $email ) ], [ '%s' ] );
    }

    public function delete_for_flow( int $flow_id ): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
        $wpdb->delete( $this->table(), [ 'flow_id' => $flow_id ], [ '%d' ] );
    }

    /**
     * Delete finished runs older than a number of days. 0 keeps them.
     */
    public function prune( int $days ): int
    {
        if ( $days < 1 ) {
            return 0;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention clean-up.
        return (int) $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE status IN ( %s, %s, %s ) AND updated_at < %s',
                $this->table(),
                self::STATUS_COMPLETED,
                self::STATUS_FAILED,
                self::STATUS_CANCELLED,
                gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
            )
        );
    }
}
