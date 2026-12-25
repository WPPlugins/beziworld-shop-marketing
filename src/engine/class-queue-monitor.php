<?php
/**
 * Health of the queue and the failure alert.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine;

use Beziworld\ShopMarketing\Admin\QueuePage;
use Beziworld\ShopMarketing\Repositories\FlowLogRepository;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use Beziworld\ShopMarketing\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Tells whether the queue moves and warns the shop owner when it does not.
 *
 * The alert is sent only when an address is entered in the settings, at most
 * once a day, and lists runs that failed after the address was saved or after
 * the previous alert. It names flows and run numbers but no customer data.
 */
final class QueueMonitor
{
    /**
     * Option holding the time (UTC, MySQL format) up to which failures were reported.
     */
    public const ALERT_OPTION = 'bwsm_alert_since';

    /**
     * Seconds after which a run that is due counts as overdue.
     */
    public const OVERDUE_AFTER = 15 * MINUTE_IN_SECONDS;

    /**
     * Seconds without a scheduler run after which the scheduler counts as stopped.
     */
    public const STALLED_AFTER = HOUR_IN_SECONDS;

    private const LISTED = 10;

    private FlowRunRepository $runs;

    private FlowLogRepository $logs;

    private FlowRepository $flows;

    public function __construct( FlowRunRepository $runs, FlowLogRepository $logs, FlowRepository $flows )
    {
        $this->runs  = $runs;
        $this->logs  = $logs;
        $this->flows = $flows;
    }

    public function register(): void
    {
        add_action( 'bwsm_tick_finished', [ $this, 'maybe_alert' ] );
    }

    /**
     * Figures for the queue screen, the notice and WP-CLI.
     *
     * @return array<string, mixed> pending, overdue, processing, next_run_at, failed, last_run (timestamp or 0), stalled (bool).
     */
    public function state(): array
    {
        $state    = $this->runs->queue_state( self::OVERDUE_AFTER );
        $last_run = (int) get_option( Scheduler::LAST_RUN_OPTION, 0 );

        return $state + [
            'failed'   => $this->runs->count_failed(),
            'last_run' => $last_run,
            'stalled'  => $state['overdue'] > 0 && $last_run < time() - self::STALLED_AFTER,
        ];
    }

    /**
     * Send the failure alert when it is due.
     *
     * @return bool Whether an alert was sent.
     */
    public function maybe_alert(): bool
    {
        $to    = (string) Settings::get( 'alert_email' );
        $since = (string) get_option( self::ALERT_OPTION, '' );

        if ( '' === $to || ! is_email( $to ) ) {
            if ( '' !== $since ) {
                delete_option( self::ALERT_OPTION );
            }
            return false;
        }

        $now = gmdate( 'Y-m-d H:i:s' );

        if ( '' === $since ) {
            // Failures from before the alert was switched on are not reported.
            update_option( self::ALERT_OPTION, $now, false );
            return false;
        }

        $sent_at = (int) get_option( self::ALERT_OPTION . '_sent', 0 );
        if ( $sent_at > time() - DAY_IN_SECONDS ) {
            return false;
        }

        $count = $this->runs->count_failed( $since );
        if ( $count < 1 ) {
            return false;
        }

        // Stored first, so overlapping ticks and a failing mail server do not cause a series of alerts.
        update_option( self::ALERT_OPTION . '_sent', time(), false );
        update_option( self::ALERT_OPTION, $now, false );

        return (bool) wp_mail( $to, $this->subject( $count ), $this->message( $count, $this->runs->failed( self::LISTED, $since ) ) );
    }

    private function subject( int $count ): string
    {
        return sprintf(
            /* translators: 1: site name, 2: number of runs. */
            _n( '[%1$s] %2$d automated email run failed', '[%1$s] %2$d automated email runs failed', $count, 'beziworld-shop-marketing' ),
            wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
            $count
        );
    }

    /**
     * @param array<int, object> $failed
     */
    private function message( int $count, array $failed ): string
    {
        $names = [];
        foreach ( $this->flows->all() as $flow ) {
            $names[ (int) $flow->id ] = (string) $flow->name;
        }

        $errors = $this->logs->last_errors( array_map( static fn( $run ): int => (int) $run->id, $failed ) );
        $lines  = [ __( 'Shop Marketing could not finish these runs, also after several retries:', 'beziworld-shop-marketing' ), '' ];

        foreach ( $failed as $run ) {
            $lines[] = sprintf( '- #%1$d %2$s: %3$s', (int) $run->id, $names[ (int) $run->flow_id ] ?? '#' . (int) $run->flow_id, $errors[ (int) $run->id ]['message'] ?? '' );
        }

        if ( $count > count( $failed ) ) {
            $lines[] = sprintf(
                /* translators: %d: number of runs not listed. */
                _n( '... and %d more.', '... and %d more.', $count - count( $failed ), 'beziworld-shop-marketing' ),
                $count - count( $failed )
            );
        }

        $lines[] = '';
        $lines[] = __( 'Check the reason and try them again on the queue screen:', 'beziworld-shop-marketing' );
        $lines[] = admin_url( 'admin.php?page=' . QueuePage::PAGE_SLUG );
        $lines[] = '';
        $lines[] = __( 'You receive this message at most once a day. Change the address in Shop Marketing > Settings.', 'beziworld-shop-marketing' );

        return implode( "\n", $lines );
    }
}
