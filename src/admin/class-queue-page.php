<?php
/**
 * Queue screen.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Admin;

use Beziworld\ShopMarketing\Email\SendQuota;
use Beziworld\ShopMarketing\Engine\QueueMonitor;
use Beziworld\ShopMarketing\Repositories\EventRepository;
use Beziworld\ShopMarketing\Repositories\FlowLogRepository;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Shows whether the scheduler works, which runs failed and why, and what is
 * due next. Failed runs can be tried again or dismissed. A notice on the other
 * plugin screens points here while something needs attention.
 */
final class QueuePage
{
    public const PAGE_SLUG = 'beziworld-shop-marketing-queue';

    private const ACTION = 'bwsm_queue';

    private const RESULT_QUERY = 'bwsm_queue_done';

    /**
     * Failed runs older than this are not part of "retry all" and the notice.
     */
    private const RECENT_DAYS = 7;

    private const LIST_LIMIT = 50;

    private const RETRY_LIMIT = 500;

    private QueueMonitor $monitor;

    private FlowRunRepository $runs;

    private FlowLogRepository $logs;

    private FlowRepository $flows;

    private EventRepository $events;

    public function __construct( QueueMonitor $monitor, FlowRunRepository $runs, FlowLogRepository $logs, FlowRepository $flows, EventRepository $events )
    {
        $this->monitor = $monitor;
        $this->runs    = $runs;
        $this->logs    = $logs;
        $this->flows   = $flows;
        $this->events  = $events;
    }

    public function register(): void
    {
        add_action( 'admin_menu', [ $this, 'add_menu' ], 12 );
        add_action( 'admin_post_' . self::ACTION, [ $this, 'handle' ] );
        add_action( 'admin_notices', [ $this, 'notice' ] );
    }

    public function add_menu(): void
    {
        add_submenu_page(
            AdminMenu::PAGE_SLUG,
            __( 'Queue', 'beziworld-shop-marketing' ),
            __( 'Queue', 'beziworld-shop-marketing' ),
            AdminMenu::capability(),
            self::PAGE_SLUG,
            [ $this, 'render' ]
        );
    }

    /**
     * Retry or dismiss failed runs.
     */
    public function handle(): void
    {
        if ( ! current_user_can( AdminMenu::capability() ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'beziworld-shop-marketing' ), '', [ 'response' => 403 ] );
        }

        check_admin_referer( self::ACTION );

        $task   = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
        $run_id = isset( $_POST['run'] ) ? absint( wp_unslash( $_POST['run'] ) ) : 0;
        $done   = 0;

        switch ( $task ) {
            case 'retry':
                $done = $this->runs->requeue_failed( $run_id ) ? 1 : 0;
                break;
            case 'dismiss':
                $done = $this->runs->dismiss_failed( $run_id ) ? 1 : 0;
                break;
            case 'retry_all':
                foreach ( $this->runs->failed( self::RETRY_LIMIT, self::recent() ) as $run ) {
                    $done += $this->runs->requeue_failed( (int) $run->id ) ? 1 : 0;
                }
                break;
        }

        wp_safe_redirect(
            add_query_arg(
                [
                    'page'             => self::PAGE_SLUG,
                    self::RESULT_QUERY => $done,
                    'task'             => 'dismiss' === $task ? 'dismiss' : 'retry',
                ],
                admin_url( 'admin.php' )
            )
        );
        exit;
    }

    /**
     * Point to this screen from the other plugin screens while the queue needs attention.
     */
    public function notice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Screen detection only.
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

        if ( ! AdminMenu::is_plugin_screen() || self::PAGE_SLUG === $page || ! current_user_can( AdminMenu::capability() ) ) {
            return;
        }

        $failed  = $this->runs->count_failed( self::recent() );
        $stalled = (bool) $this->monitor->state()['stalled'];

        if ( ! $stalled && $failed < 1 ) {
            return;
        }

        $text = $stalled
            ? __( 'Due emails are waiting, because the scheduler has not run for over an hour.', 'beziworld-shop-marketing' )
            : sprintf(
                /* translators: %d: number of runs. */
                _n( '%d run failed in the last 7 days.', '%d runs failed in the last 7 days.', $failed, 'beziworld-shop-marketing' ),
                $failed
            );

        printf(
            '<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
            esc_html( $text ),
            esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ),
            esc_html__( 'Open the queue', 'beziworld-shop-marketing' )
        );
    }

    public function render(): void
    {
        if ( ! current_user_can( AdminMenu::capability() ) ) {
            wp_die( esc_html__( 'You do not have permission to view this page.', 'beziworld-shop-marketing' ) );
        }

        $state = $this->monitor->state();
        $names = [];
        foreach ( $this->flows->all() as $flow ) {
            $names[ (int) $flow->id ] = (string) $flow->name;
        }

        AdminShell::open( self::PAGE_SLUG, __( 'Shop Marketing queue', 'beziworld-shop-marketing' ), 'bwsm-queue' );

        $this->render_result();

        if ( $state['stalled'] ) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Due emails are waiting, because the scheduler has not run for over an hour. WP-Cron runs when somebody visits the site; if it is disabled, a system cron job must call wp-cron.php every minute.', 'beziworld-shop-marketing' ) . '</p></div>';
        }

        $this->render_state( $state );
        $this->render_failed( $names );
        $this->render_upcoming( $names );

        AdminShell::close();
    }

    /**
     * Confirmation after a retry or dismissal.
     */
    private function render_result(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Displays the outcome of an action that was verified before the redirect.
        if ( ! isset( $_GET[ self::RESULT_QUERY ] ) ) {
            return;
        }

        $done    = absint( wp_unslash( $_GET[ self::RESULT_QUERY ] ) );
        $dismiss = isset( $_GET['task'] ) && 'dismiss' === sanitize_key( wp_unslash( $_GET['task'] ) );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ( $done < 1 ) {
            $text = __( 'Nothing was changed: the run is no longer marked as failed.', 'beziworld-shop-marketing' );
        } elseif ( $dismiss ) {
            /* translators: %d: number of runs. */
            $text = sprintf( _n( '%d run dismissed.', '%d runs dismissed.', $done, 'beziworld-shop-marketing' ), $done );
        } else {
            /* translators: %d: number of runs. */
            $text = sprintf( _n( '%d run will be tried again within a minute.', '%d runs will be tried again, starting within a minute.', $done, 'beziworld-shop-marketing' ), $done );
        }

        echo '<div class="notice notice-' . ( $done > 0 ? 'success' : 'info' ) . ' inline"><p>' . esc_html( $text ) . '</p></div>';
    }

    /**
     * @param array<string, mixed> $state
     */
    private function render_state( array $state ): void
    {
        $limit = SendQuota::limit();
        $rows  = [
            [ __( 'Last scheduler run', 'beziworld-shop-marketing' ), $state['last_run'] > 0 ? $this->ago( (int) $state['last_run'] ) : __( 'not yet', 'beziworld-shop-marketing' ), $state['stalled'] ],
            [ __( 'Runs waiting for their next step', 'beziworld-shop-marketing' ), number_format_i18n( $state['pending'] ), false ],
            [ __( 'Overdue by more than 15 minutes', 'beziworld-shop-marketing' ), number_format_i18n( $state['overdue'] ), $state['overdue'] > 0 ],
            [ __( 'Being processed now', 'beziworld-shop-marketing' ), number_format_i18n( $state['processing'] ), false ],
            [ __( 'Failed', 'beziworld-shop-marketing' ), number_format_i18n( $state['failed'] ), $state['failed'] > 0 ],
            [ __( 'Flow emails sent in the last hour', 'beziworld-shop-marketing' ), number_format_i18n( $this->events->count_since( EventRepository::TYPE_SENT, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) ), false ],
            [ __( 'Flow emails sent in the last 24 hours', 'beziworld-shop-marketing' ), number_format_i18n( $this->events->count_since( EventRepository::TYPE_SENT, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ), false ],
            [
                __( 'Hourly limit', 'beziworld-shop-marketing' ),
                $limit < 1
                    ? __( 'not set', 'beziworld-shop-marketing' )
                    : sprintf(
                        /* translators: 1: emails sent in the current hour, 2: the limit. */
                        __( '%1$s of %2$s used', 'beziworld-shop-marketing' ),
                        number_format_i18n( SendQuota::used() ),
                        number_format_i18n( $limit )
                    ),
                $limit > 0 && SendQuota::used() >= $limit,
            ],
        ];

        echo '<section class="bw-card">';
        echo '<h2 class="bw-card__title">' . esc_html__( 'State of the queue', 'beziworld-shop-marketing' ) . '</h2>';
        echo '<div class="bw-table-wrap"><table class="bw-table"><tbody>';
        foreach ( $rows as [ $label, $value, $warn ] ) {
            echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
            echo $warn ? '<span class="bw-badge bw-badge--warn">' . esc_html( (string) $value ) . '</span>' : esc_html( (string) $value );
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '</section>';
    }

    /**
     * @param array<int, string> $names Flow names by id.
     */
    private function render_failed( array $names ): void
    {
        $failed = $this->runs->failed( self::LIST_LIMIT );
        $errors = $this->logs->last_errors( array_map( static fn( $run ): int => (int) $run->id, $failed ) );

        echo '<section class="bw-card">';
        echo '<div class="bw-card__head"><h2 class="bw-card__title">' . esc_html__( 'Failed runs', 'beziworld-shop-marketing' ) . '</h2>';
        if ( $this->runs->count_failed( self::recent() ) > 1 ) {
            $this->button( 'retry_all', 0, __( 'Retry all from the last 7 days', 'beziworld-shop-marketing' ), '' );
        }
        echo '</div>';

        if ( empty( $failed ) ) {
            echo '<p>' . esc_html__( 'No failed runs.', 'beziworld-shop-marketing' ) . '</p></section>';
            return;
        }

        echo '<p class="bw-card__lead">' . esc_html__( 'A failed email is tried again five times within about ten hours. Runs listed here gave up. A retry continues with the step that failed; messages already sent are not repeated.', 'beziworld-shop-marketing' ) . '</p>';
        echo '<div class="bw-table-wrap"><table class="bw-table"><thead><tr>';
        foreach ( [ __( 'Run', 'beziworld-shop-marketing' ), __( 'Flow', 'beziworld-shop-marketing' ), __( 'Email', 'beziworld-shop-marketing' ), __( 'Failed', 'beziworld-shop-marketing' ), __( 'Reason', 'beziworld-shop-marketing' ), __( 'Actions', 'beziworld-shop-marketing' ) ] as $heading ) {
            echo '<th scope="col">' . esc_html( $heading ) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ( $failed as $run ) {
            $id     = (int) $run->id;
            $error  = $errors[ $id ] ?? [
                'message' => '',
                'error'   => '',
            ];
            $reason = '' !== $error['error'] ? $error['message'] . ' ' . $error['error'] : $error['message'];

            echo '<tr><td>#' . esc_html( (string) $id ) . '</td>';
            echo '<td>' . esc_html( $this->flow_name( $names, (int) $run->flow_id ) ) . '</td>';
            echo '<td>' . esc_html( (string) $run->email ) . '</td>';
            echo '<td>' . esc_html( $this->ago( (int) strtotime( $run->updated_at . ' UTC' ) ) ) . '</td>';
            echo '<td>' . esc_html( '' !== $reason ? $reason : __( 'The step log is no longer available.', 'beziworld-shop-marketing' ) ) . '</td><td>';
            /* translators: %d: run number. */
            $retry = sprintf( __( 'Retry run #%d', 'beziworld-shop-marketing' ), $id );
            $this->button( 'retry', $id, __( 'Retry', 'beziworld-shop-marketing' ), $retry );
            /* translators: %d: run number. */
            $dismiss = sprintf( __( 'Dismiss run #%d', 'beziworld-shop-marketing' ), $id );
            $this->button( 'dismiss', $id, __( 'Dismiss', 'beziworld-shop-marketing' ), $dismiss );
            echo '</td></tr>';
        }

        echo '</tbody></table></div></section>';
    }

    /**
     * @param array<int, string> $names Flow names by id.
     */
    private function render_upcoming( array $names ): void
    {
        $upcoming = $this->runs->upcoming( 20 );

        echo '<section class="bw-card">';
        echo '<h2 class="bw-card__title">' . esc_html__( 'Next runs', 'beziworld-shop-marketing' ) . '</h2>';

        if ( empty( $upcoming ) ) {
            echo '<p>' . esc_html__( 'No runs are waiting.', 'beziworld-shop-marketing' ) . '</p></section>';
            return;
        }

        echo '<div class="bw-table-wrap"><table class="bw-table"><thead><tr>';
        foreach ( [ __( 'Run', 'beziworld-shop-marketing' ), __( 'Flow', 'beziworld-shop-marketing' ), __( 'Email', 'beziworld-shop-marketing' ), __( 'Due', 'beziworld-shop-marketing' ) ] as $heading ) {
            echo '<th scope="col">' . esc_html( $heading ) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ( $upcoming as $run ) {
            echo '<tr><td>#' . esc_html( (string) (int) $run->id ) . '</td>';
            echo '<td>' . esc_html( $this->flow_name( $names, (int) $run->flow_id ) ) . '</td>';
            echo '<td>' . esc_html( (string) $run->email ) . '</td>';
            echo '<td>' . esc_html( (string) get_date_from_gmt( (string) $run->next_run_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</td></tr>';
        }

        echo '</tbody></table></div></section>';
    }

    /**
     * A small form with one button.
     */
    private function button( string $task, int $run_id, string $label, string $description ): void
    {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 6px 4px 0;">';
        echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
        echo '<input type="hidden" name="task" value="' . esc_attr( $task ) . '">';
        echo '<input type="hidden" name="run" value="' . esc_attr( (string) $run_id ) . '">';
        wp_nonce_field( self::ACTION, '_wpnonce', true );
        echo '<button type="submit" class="button"' . ( '' !== $description ? ' aria-label="' . esc_attr( $description ) . '"' : '' ) . '>' . esc_html( $label ) . '</button>';
        echo '</form>';
    }

    /**
     * @param array<int, string> $names Flow names by id.
     */
    private function flow_name( array $names, int $flow_id ): string
    {
        return $names[ $flow_id ] ?? '#' . $flow_id;
    }

    private function ago( int $timestamp ): string
    {
        /* translators: %s: period of time, for example "5 minutes". */
        return sprintf( __( '%s ago', 'beziworld-shop-marketing' ), human_time_diff( $timestamp ) );
    }

    /**
     * Start of the recent period, UTC in MySQL format.
     */
    private static function recent(): string
    {
        return gmdate( 'Y-m-d H:i:s', time() - self::RECENT_DAYS * DAY_IN_SECONDS );
    }
}
