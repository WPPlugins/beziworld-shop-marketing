<?php
/**
 * Scheduler: resumes due flow runs on a recurring cron event.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine;

use Beziworld\ShopMarketing\Repositories\FlowRunRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Drives time-based progression of flow runs.
 *
 * A one-minute recurring WP-Cron event picks up runs that triggers queued,
 * runs whose delay has elapsed and failed steps due for a retry, and continues
 * them in batches, within a time budget derived from the PHP time limit so a
 * large backlog never exceeds it; the rest waits for the next tick. Each tick also
 * fires `bwsm_tick`, which the cart tracker uses to detect abandoned carts.
 *
 * On sites with low traffic WP-Cron runs only when someone visits; for timely
 * emails the site owner should trigger wp-cron.php from a system cron job.
 */
final class Scheduler
{
    public const HOOK     = 'bwsm_run_due_flows';
    public const INTERVAL = 'bwsm_every_minute';

    /**
     * Option holding the timestamp of the latest scheduler run.
     */
    public const LAST_RUN_OPTION = 'bwsm_last_tick';

    private const BATCH = 25;

    /**
     * Upper bound of seconds of work per tick before the remaining runs wait
     * for the next one.
     */
    private const MAX_TIME_BUDGET = 20;

    private FlowRunRepository $runs;

    private FlowRunner $runner;

    /**
     * Microtime at which the current tick began; the fallback start of the
     * request when the server does not report REQUEST_TIME_FLOAT.
     */
    private ?float $tick_started = null;

    public function __construct( FlowRunRepository $runs, FlowRunner $runner )
    {
        $this->runs   = $runs;
        $this->runner = $runner;
    }

    public function register(): void
    {
        add_filter( 'cron_schedules', [ $this, 'add_interval' ] );
        add_action( self::HOOK, [ $this, 'tick' ] );
        add_action( 'init', [ $this, 'ensure_scheduled' ] );
    }

    /**
     * @param array<string, array<string, mixed>> $schedules
     * @return array<string, array<string, mixed>>
     */
    public function add_interval( array $schedules ): array
    {
        $schedules[ self::INTERVAL ] = [
            'interval' => MINUTE_IN_SECONDS,
            'display'  => __( 'Every minute (Shop Marketing)', 'beziworld-shop-marketing' ),
        ];

        return $schedules;
    }

    /**
     * Ensure the recurring event exists. Idempotent.
     */
    public function ensure_scheduled(): void
    {
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK );
        }
    }

    /**
     * One scheduler tick: detect abandoned carts, then continue due runs.
     */
    public function tick(): void
    {
        $this->tick_started = microtime( true );

        /**
         * Fires once per scheduler tick, before due runs are processed.
         */
        do_action( 'bwsm_tick' );

        $this->run_due();

        /**
         * Fires once per scheduler tick, after due runs were processed.
         */
        do_action( 'bwsm_tick_finished' );

        $this->tick_started = null;
    }

    /**
     * Continue every due run, within the time budget.
     *
     * @return int Number of runs processed.
     */
    public function run_due(): int
    {
        update_option( self::LAST_RUN_OPTION, time(), false );

        $this->runs->release_stale_claims();

        $deadline = microtime( true ) + self::time_budget( $this->tick_started ?? microtime( true ) );

        $this->runner->set_deadline( $deadline );
        try {
            $processed = $this->process_due( $deadline );
        } finally {
            $this->runner->set_deadline( null );
        }

        return $processed;
    }

    /**
     * Advance due runs in batches until none is left or the deadline passes.
     *
     * @return int Number of runs processed.
     */
    private function process_due( float $deadline ): int
    {
        $processed = 0;

        do {
            if ( microtime( true ) >= $deadline ) {
                return $processed;
            }

            $ids = $this->runs->due_ids( self::BATCH );

            foreach ( $ids as $run_id ) {
                if ( microtime( true ) >= $deadline ) {
                    return $processed;
                }

                $this->runner->advance_run( $run_id );
                ++$processed;
            }
        } while ( count( $ids ) === self::BATCH );

        return $processed;
    }

    /**
     * Seconds the current request may spend on due runs.
     *
     * Derived from the PHP time limit: the time already spent by the request
     * and a safety margin (a quarter of the limit, at least five seconds, for
     * the run in progress when the budget ends) are subtracted, and the result
     * is capped at MAX_TIME_BUDGET. When no time is left the budget is 0 and
     * the tick processes nothing. Without a time limit (WP-CLI, most system
     * cron set-ups) the maximum applies.
     *
     * The start of the request is REQUEST_TIME_FLOAT; when the server does not
     * provide it, the given fallback (the start of the scheduler tick) is used.
     *
     * @param float|null $fallback_start Microtime to count from without REQUEST_TIME_FLOAT.
     */
    public static function time_budget( ?float $fallback_start = null ): int
    {
        $limit = (int) ini_get( 'max_execution_time' );

        if ( $limit <= 0 ) {
            $budget = self::MAX_TIME_BUDGET;
        } else {
            $started = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && (float) $_SERVER['REQUEST_TIME_FLOAT'] > 0
                ? (float) $_SERVER['REQUEST_TIME_FLOAT']
                : ( $fallback_start ?? microtime( true ) );
            $elapsed = max( 0.0, microtime( true ) - $started );
            $margin  = max( 5.0, $limit / 4 );
            $budget  = (int) floor( $limit - $elapsed - $margin );
        }

        /**
         * Filters the seconds one scheduler tick may spend on due runs.
         *
         * @param int $budget Seconds, already limited to the allowed range.
         */
        $budget = (int) apply_filters( 'bwsm_tick_time_budget', max( 0, min( self::MAX_TIME_BUDGET, $budget ) ) );

        return max( 0, $budget );
    }
}
