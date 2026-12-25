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
 *
 * `dedupe_key` identifies a flow and subject pair and is unique, so the
 * database itself refuses a second run when two requests report the same event
 * at the same moment. It is NULL for runs without a subject.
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
dedupe_key char(32) NULL DEFAULT NULL,
email varchar(191) NOT NULL DEFAULT '',
context longtext NULL,
graph longtext NULL,
next_run_at datetime NULL DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY dedupe_key (dedupe_key),
KEY flow_id (flow_id),
KEY status_next (status,next_run_at),
KEY subject (subject),
KEY email (email)";
    }

    /**
     * Create a run, due immediately unless a later time is given.
     *
     * A run about a subject carries the unique dedupe key. When the insert is
     * refused because the flow already has a run about the subject, 0 is
     * returned. When it fails for another reason (for example because the
     * column could not be added to the table), the run is stored without the
     * key, so the event is not lost.
     *
     * @param int                  $flow_id      Flow the run belongs to.
     * @param int                  $flow_version Version of the flow the snapshot was taken from.
     * @param string               $current_node First step to execute.
     * @param array<string, mixed> $context      Initial trigger payload.
     * @param string               $subject      Subject the run is about, e.g. "cart:<token>".
     * @param string               $email        Recipient address.
     * @param string               $graph        JSON snapshot of the step graph the run executes.
     * @param int                  $delay        Seconds until the first step becomes due.
     * @return int Run id, or 0 when no run was created.
     */
    public function start( int $flow_id, int $flow_version, string $current_node, array $context, string $subject = '', string $email = '', string $graph = '', int $delay = 0 ): int
    {
        global $wpdb;

        $now     = $this->now();
        $subject = substr( $subject, 0, 191 );
        $row     = [
            'flow_id'      => $flow_id,
            'flow_version' => $flow_version,
            'status'       => $delay > 0 ? self::STATUS_WAITING : self::STATUS_RUNNING,
            'current_node' => $current_node,
            'subject'      => $subject,
            'email'        => substr( strtolower( $email ), 0, 191 ),
            'context'      => (string) wp_json_encode( $context ),
            'graph'        => $graph,
            'next_run_at'  => $delay > 0 ? gmdate( 'Y-m-d H:i:s', time() + $delay ) : $now,
            'created_at'   => $now,
            'updated_at'   => $now,
        ];
        $formats = [ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ];

        if ( '' !== $subject ) {
            $suppress = $wpdb->suppress_errors( true );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert guarded by the unique dedupe_key index.
            $inserted = $wpdb->insert( $this->table(), $row + [ 'dedupe_key' => md5( $flow_id . ':' . $subject ) ], array_merge( $formats, [ '%s' ] ) );
            $run_id   = (int) $wpdb->insert_id;
            $wpdb->suppress_errors( $suppress );

            if ( false !== $inserted ) {
                return $run_id;
            }

            if ( $this->exists_for_subject( $flow_id, $subject ) ) {
                return 0;
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table insert.
        $inserted = $wpdb->insert( $this->table(), $row, $formats );

        return false === $inserted ? 0 : (int) $wpdb->insert_id;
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
     * Persist progress of a claimed run and release the claim: the next step,
     * the status and when it becomes due.
     *
     * Only a run that is still claimed is written. A run cancelled while its
     * step was executing (for example because the shopper placed the order at
     * that moment) stays cancelled.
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
        $wpdb->update(
            $this->table(),
            $data,
            [
                'id'     => $run_id,
                'status' => self::STATUS_PROCESSING,
            ],
            $formats,
            [ '%d', '%s' ]
        );
    }

    /**
     * Whether a run is still claimed, that is, was not cancelled or deleted
     * while its current step was executing.
     */
    public function is_claimed( int $run_id ): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must see changes made by other requests.
        return self::STATUS_PROCESSING === $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $this->table(), $run_id ) );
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
     * Cancel every unfinished run about a subject, optionally within one flow.
     *
     * A run whose step is executing at this moment is cancelled as well: the
     * step finishes, and the runner stops before the next one.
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
                    'UPDATE %i SET status = %s, next_run_at = NULL, updated_at = %s WHERE subject = %s AND status IN ( %s, %s, %s ) AND flow_id = %d',
                    $this->table(),
                    self::STATUS_CANCELLED,
                    $this->now(),
                    $subject,
                    self::STATUS_RUNNING,
                    self::STATUS_WAITING,
                    self::STATUS_PROCESSING,
                    $flow_id
                )
            );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the subject index.
        return (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, next_run_at = NULL, updated_at = %s WHERE subject = %s AND status IN ( %s, %s, %s )',
                $this->table(),
                self::STATUS_CANCELLED,
                $this->now(),
                $subject,
                self::STATUS_RUNNING,
                self::STATUS_WAITING,
                self::STATUS_PROCESSING
            )
        );
    }

    /**
     * Cancel every unfinished run whose subject starts with a prefix, for
     * example "order:12:" for the runs of one order's status changes.
     *
     * @param string $prefix Beginning of the subject.
     * @param string $except Subject whose runs are kept, or empty.
     * @return int Number of runs cancelled.
     */
    public function cancel_by_subject_prefix( string $prefix, string $except = '' ): int
    {
        if ( '' === $prefix ) {
            return 0;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the subject index.
        return (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, next_run_at = NULL, updated_at = %s WHERE subject LIKE %s AND subject <> %s AND status IN ( %s, %s, %s )',
                $this->table(),
                self::STATUS_CANCELLED,
                $this->now(),
                $wpdb->esc_like( $prefix ) . '%',
                $except,
                self::STATUS_RUNNING,
                self::STATUS_WAITING,
                self::STATUS_PROCESSING
            )
        );
    }

    /**
     * Cancel every unfinished run addressed to an email (after an unsubscribe).
     */
    public function cancel_for_email( string $email ): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the email index.
        return (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, next_run_at = NULL, updated_at = %s WHERE email = %s AND status IN ( %s, %s, %s )',
                $this->table(),
                self::STATUS_CANCELLED,
                $this->now(),
                strtolower( $email ),
                self::STATUS_RUNNING,
                self::STATUS_WAITING,
                self::STATUS_PROCESSING
            )
        );
    }

    /**
     * Cancel surplus unfinished runs where a flow has several runs about one
     * subject. The oldest run of each flow and subject is left untouched.
     *
     * @return int Number of runs cancelled.
     */
    public function cancel_duplicates(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Data repair during a schema upgrade.
        $groups = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT flow_id, subject, MIN(id) AS keep_id FROM %i WHERE subject <> '' GROUP BY flow_id, subject HAVING COUNT(*) > 1 AND SUM( CASE WHEN status IN ( %s, %s, %s ) THEN 1 ELSE 0 END ) > 0",
                $this->table(),
                self::STATUS_RUNNING,
                self::STATUS_WAITING,
                self::STATUS_PROCESSING
            )
        );

        $cancelled = 0;
        foreach ( $groups as $group ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update served by the subject index.
            $cancelled += (int) $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET status = %s, next_run_at = NULL, updated_at = %s WHERE subject = %s AND flow_id = %d AND id > %d AND status IN ( %s, %s, %s )',
                    $this->table(),
                    self::STATUS_CANCELLED,
                    $this->now(),
                    (string) $group->subject,
                    (int) $group->flow_id,
                    (int) $group->keep_id,
                    self::STATUS_RUNNING,
                    self::STATUS_WAITING,
                    self::STATUS_PROCESSING
                )
            );
        }

        return $cancelled;
    }

    /**
     * Put a failed run back in the queue at the step that failed, with a fresh
     * number of retries.
     *
     * @return bool Whether the run was failed and is queued now.
     */
    public function requeue_failed( int $run_id ): bool
    {
        global $wpdb;

        $run = $this->find( $run_id );
        if ( null === $run || self::STATUS_FAILED !== $run->status ) {
            return false;
        }

        $context = json_decode( (string) $run->context, true );
        $context = is_array( $context ) ? $context : [];
        unset( $context['_attempts'] );

        $now = $this->now();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-set on the plugin's own table.
        $affected = $wpdb->update(
            $this->table(),
            [
                'status'      => self::STATUS_RUNNING,
                'context'     => (string) wp_json_encode( $context ),
                'next_run_at' => $now,
                'updated_at'  => $now,
            ],
            [
                'id'     => $run_id,
                'status' => self::STATUS_FAILED,
            ],
            [ '%s', '%s', '%s', '%s' ],
            [ '%d', '%s' ]
        );

        return 1 === (int) $affected;
    }

    /**
     * Give up on a failed run: it is kept in the history as cancelled.
     *
     * @return bool Whether the run was failed and is cancelled now.
     */
    public function dismiss_failed( int $run_id ): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-set on the plugin's own table.
        $affected = $wpdb->update(
            $this->table(),
            [
                'status'     => self::STATUS_CANCELLED,
                'updated_at' => $this->now(),
            ],
            [
                'id'     => $run_id,
                'status' => self::STATUS_FAILED,
            ],
            [ '%s', '%s' ],
            [ '%d', '%s' ]
        );

        return 1 === (int) $affected;
    }

    /**
     * State of the queue.
     *
     * @param int $overdue_seconds Age after which a due run counts as overdue.
     * @return array{pending: int, overdue: int, processing: int, next_run_at: string} Number of runs, and the time (UTC) the next one is due.
     */
    public function queue_state( int $overdue_seconds ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live figures for the queue screen, served by the status_next index.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS pending, SUM( CASE WHEN next_run_at < %s THEN 1 ELSE 0 END ) AS overdue, MIN(next_run_at) AS next_run_at FROM %i WHERE status IN ( %s, %s )',
                gmdate( 'Y-m-d H:i:s', time() - $overdue_seconds ),
                $this->table(),
                self::STATUS_RUNNING,
                self::STATUS_WAITING
            )
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
        $processing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $this->table(), self::STATUS_PROCESSING ) );

        return [
            'pending'     => (int) ( $row->pending ?? 0 ),
            'overdue'     => (int) ( $row->overdue ?? 0 ),
            'processing'  => $processing,
            'next_run_at' => (string) ( $row->next_run_at ?? '' ),
        ];
    }

    /**
     * Number of runs that failed since a moment.
     *
     * @param string $since UTC time in MySQL format, or empty for all.
     */
    public function count_failed( string $since = '' ): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live figure served by the status_next index.
        return (int) $wpdb->get_var(
            $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND updated_at >= %s', $this->table(), self::STATUS_FAILED, '' === $since ? '1970-01-01 00:00:00' : $since )
        );
    }

    /**
     * Failed runs, latest first.
     *
     * @param string $since UTC time in MySQL format, or empty for all.
     * @return array<int, object> id, flow_id, email, current_node, updated_at.
     */
    public function failed( int $limit, string $since = '' ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live list served by the status_next index.
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, flow_id, email, current_node, updated_at FROM %i WHERE status = %s AND updated_at >= %s ORDER BY updated_at DESC, id DESC LIMIT %d',
                $this->table(),
                self::STATUS_FAILED,
                '' === $since ? '1970-01-01 00:00:00' : $since,
                $limit
            )
        );
    }

    /**
     * Runs waiting for their next step, the soonest first.
     *
     * @return array<int, object> id, flow_id, email, current_node, next_run_at.
     */
    public function upcoming( int $limit ): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live list served by the status_next index.
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, flow_id, email, current_node, next_run_at FROM %i WHERE status IN ( %s, %s ) ORDER BY next_run_at ASC, id ASC LIMIT %d',
                $this->table(),
                self::STATUS_RUNNING,
                self::STATUS_WAITING,
                $limit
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
