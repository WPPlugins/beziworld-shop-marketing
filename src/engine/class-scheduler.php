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
 * A one-minute recurring WP-Cron event picks up runs whose delay has elapsed
 * and continues them in batches, within a time budget so a large backlog never
 * exceeds the PHP time limit; the rest waits for the next tick. Each tick also
 * fires `bwsm_tick`, which the cart tracker uses to detect abandoned carts.
 *
 * On sites with low traffic WP-Cron runs only when someone visits; for timely
 * emails the site owner should trigger wp-cron.php from a system cron job.
 */
final class Scheduler
{
    public const HOOK     = 'bwsm_run_due_flows';
    public const INTERVAL = 'bwsm_every_minute';

    private const BATCH = 25;

    /**
     * Seconds of work per tick before the remaining runs wait for the next one.
     */
    private const TIME_BUDGET = 20;

    private FlowRunRepository $runs;

    private FlowRunner $runner;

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
        /**
         * Fires once per scheduler tick, before due runs are processed.
         */
        do_action( 'bwsm_tick' );

        $this->run_due();
    }

    /**
     * Continue every due run, within the time budget.
     *
     * @return int Number of runs processed.
     */
    public function run_due(): int
    {
        $this->runs->release_stale_claims();

        $deadline  = microtime( true ) + self::TIME_BUDGET;
        $processed = 0;

        do {
            $ids = $this->runs->due_ids( self::BATCH );

            foreach ( $ids as $run_id ) {
                $this->runner->advance_run( $run_id );
                ++$processed;

                if ( microtime( true ) >= $deadline ) {
                    return $processed;
                }
            }
        } while ( count( $ids ) === self::BATCH );

        return $processed;
    }
}
