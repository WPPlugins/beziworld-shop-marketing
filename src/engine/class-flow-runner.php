<?php
/**
 * Flow runner: executes a flow graph.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine;

use Beziworld\ShopMarketing\Data\TokenEngine;
use Beziworld\ShopMarketing\Repositories\FlowLogRepository;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Walks a flow's step graph and executes each step.
 *
 * Execution is resumable. A run advances step by step until it finishes or
 * reaches a delay, at which point progress is stored with a next_run_at time
 * and control returns; the scheduler resumes it later. Before any step runs,
 * the run is claimed atomically, so overlapping cron requests never execute a
 * step twice, and progress is checkpointed after every action. Step types:
 * action, condition (yes/no branch), delay.
 *
 * An action may ask for a retry by returning a truthy "_retry" field (the
 * email action does so when delivery fails). The step is then repeated up to
 * MAX_RETRIES times with a growing pause; after that the run fails. An action
 * may also postpone itself by returning a number of seconds in "_defer" (the
 * email action does so when the hourly sending limit is reached); this does not
 * count as a failure.
 *
 * A run cancelled while one of its steps is executing stops after that step.
 */
final class FlowRunner
{
    /**
     * Upper bound of steps in one invocation, a guard against malformed graphs.
     */
    private const MAX_STEPS = 100;

    /**
     * Number of times a step that asked for a retry is repeated.
     */
    public const MAX_RETRIES = 5;

    /**
     * Filter deciding whether a run still makes sense when its next step is due.
     */
    public const RELEVANT_FILTER = 'bwsm_run_is_relevant';

    /**
     * Key of the graph snapshot holding the trigger key the run started from.
     */
    private const SNAPSHOT_TRIGGER = '_trigger';

    /**
     * Context key counting retries per step id.
     */
    private const ATTEMPTS_KEY = '_attempts';

    private FlowRepository $flows;

    private FlowRunRepository $runs;

    private FlowLogRepository $logs;

    private ActionRegistry $actions;

    private TokenEngine $tokens;

    private ConditionEvaluator $conditions;

    /**
     * Microtime after which a run stops between actions, or null for no limit.
     */
    private ?float $deadline = null;

    public function __construct(
        FlowRepository $flows,
        FlowRunRepository $runs,
        FlowLogRepository $logs,
        ActionRegistry $actions,
        TokenEngine $tokens,
        ConditionEvaluator $conditions
    ) {
        $this->flows      = $flows;
        $this->runs       = $runs;
        $this->logs       = $logs;
        $this->actions    = $actions;
        $this->tokens     = $tokens;
        $this->conditions = $conditions;
    }

    /**
     * Queue a run of a flow.
     *
     * A flow runs at most once per subject: a second event about the same cart
     * or order does not start a duplicate sequence of emails. The check here is
     * a shortcut; the unique key of the runs table settles simultaneous events.
     *
     * The step graph is copied into the run, so later edits of the flow do not
     * affect it. The run is created due immediately but is not executed here:
     * the scheduler executes its first step on the next tick. The request that
     * fired the trigger, for example a checkout, therefore never waits for
     * email delivery or other step work.
     *
     * @param object               $flow            Row from the flows table.
     * @param array<string, mixed> $trigger_context Output fields of the trigger.
     * @param string               $subject         Subject the run is about, e.g. "order:<id>".
     * @param int                  $delay           Seconds until the first step becomes due.
     * @return int Run id, or 0 when no run was started.
     */
    public function start( object $flow, array $trigger_context, string $subject = '', int $delay = 0 ): int
    {
        $graph = $this->decode( (string) ( $flow->graph ?? '' ) );
        $nodes = self::normalize_nodes( $graph );

        if ( empty( $nodes ) ) {
            return 0;
        }

        if ( '' !== $subject && $this->runs->exists_for_subject( (int) $flow->id, $subject ) ) {
            return 0;
        }

        $start = isset( $graph['start'], $nodes[ (string) $graph['start'] ] ) ? (string) $graph['start'] : (string) array_key_first( $nodes );
        $email = isset( $trigger_context['email'] ) && is_string( $trigger_context['email'] ) ? sanitize_email( $trigger_context['email'] ) : '';

        $snapshot                           = $graph;
        $snapshot[ self::SNAPSHOT_TRIGGER ] = (string) ( $flow->trigger_key ?? '' );

        return $this->runs->start(
            (int) $flow->id,
            (int) ( $flow->version ?? 1 ),
            $start,
            [
                'trigger' => $trigger_context,
                'steps'   => [],
            ],
            $subject,
            $email,
            (string) wp_json_encode( $snapshot ),
            $delay
        );
    }

    /**
     * Set the moment after which runs stop between actions.
     *
     * The scheduler sets its tick deadline here, so a run with many actions
     * cannot overrun the time budget: once the deadline has passed, the run
     * is stored at its next step, due immediately, and continues on the next
     * tick. Null removes the limit.
     */
    public function set_deadline( ?float $deadline ): void
    {
        $this->deadline = $deadline;
    }

    /**
     * Continue a stored run from its current step, if it can be claimed.
     *
     * The run executes the graph snapshot stored when it started. Runs created
     * before snapshots existed fall back to the flow's current graph. A step
     * that cannot be found in the graph fails the run with a log entry instead
     * of silently completing it.
     */
    public function advance_run( int $run_id ): void
    {
        if ( ! $this->runs->claim( $run_id ) ) {
            return;
        }

        $run  = $this->runs->find( $run_id );
        $flow = null === $run ? null : $this->flows->find( (int) $run->flow_id );

        if ( null === $run ) {
            return;
        }

        if ( null === $flow ) {
            $this->runs->advance( $run_id, (string) $run->current_node, FlowRunRepository::STATUS_FAILED, null );
            return;
        }

        $flow_id = (int) $flow->id;
        $graph   = $this->run_graph( $run, $flow );
        $nodes   = self::normalize_nodes( $graph );
        $trigger = (string) ( $graph[ self::SNAPSHOT_TRIGGER ] ?? $flow->trigger_key ?? '' );
        $context = $this->decode( (string) ( $run->context ?? '' ) ) + [ 'trigger' => [], 'steps' => [] ];
        $current = (string) $run->current_node;
        $steps   = 0;

        /**
         * Filters whether a run should continue now that its next step is due.
         *
         * Returning false cancels the run, for example because the order it
         * asks to pay for has been paid.
         *
         * @param bool   $relevant    Whether to continue.
         * @param object $run         Row from the runs table.
         * @param string $trigger_key Trigger that started the run.
         */
        if ( ! apply_filters( self::RELEVANT_FILTER, true, $run, $trigger ) ) {
            $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_INFO, 'The run is no longer needed and was cancelled.' );
            $this->runs->advance( $run_id, $current, FlowRunRepository::STATUS_CANCELLED, null );
            return;
        }

        try {
            while ( '' !== $current ) {
                if ( ! isset( $nodes[ $current ] ) ) {
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_ERROR, sprintf( 'Step "%s" does not exist in the flow version this run executes; the run was stopped.', $current ) );
                    $this->runs->advance( $run_id, $current, FlowRunRepository::STATUS_FAILED, null, $context );
                    return;
                }

                if ( ++$steps > self::MAX_STEPS ) {
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_ERROR, 'Step limit exceeded; the flow probably loops.' );
                    $this->runs->advance( $run_id, $current, FlowRunRepository::STATUS_FAILED, null, $context );
                    return;
                }

                $node   = $nodes[ $current ];
                $type   = (string) ( $node['type'] ?? 'action' );
                $config = isset( $node['config'] ) && is_array( $node['config'] ) ? $node['config'] : [];

                if ( 'delay' === $type ) {
                    $resume_at = gmdate( 'Y-m-d H:i:s', time() + self::delay_seconds( $config ) );
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_INFO, sprintf( 'Waiting until %s UTC.', $resume_at ) );
                    $this->runs->advance( $run_id, (string) ( $node['next'] ?? '' ), FlowRunRepository::STATUS_WAITING, $resume_at, $context );
                    return;
                }

                if ( 'condition' === $type ) {
                    $branch = $this->conditions->passes( $config, $context ) ? 'yes' : 'no';
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_INFO, sprintf( 'Condition evaluated to "%s".', $branch ) );
                    $current = (string) ( $node[ $branch ] ?? '' );
                    continue;
                }

                $output = $this->execute_action( $run_id, $flow_id, $current, $node, $context, $trigger );

                if ( ! $this->runs->is_claimed( $run_id ) ) {
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_INFO, 'The run was cancelled while this step was executing; no further step runs.' );
                    return;
                }

                if ( isset( $output['_defer'] ) && (int) $output['_defer'] > 0 ) {
                    $resume_at = gmdate( 'Y-m-d H:i:s', time() + (int) $output['_defer'] );
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_INFO, sprintf( 'Postponed (%1$s) until %2$s UTC.', (string) ( $output['reason'] ?? 'unknown' ), $resume_at ) );
                    $this->runs->advance( $run_id, $current, FlowRunRepository::STATUS_WAITING, $resume_at, $context );
                    return;
                }

                if ( ! empty( $output['_retry'] ) ) {
                    unset( $output['_retry'] );

                    $attempt = (int) ( $context[ self::ATTEMPTS_KEY ][ $current ] ?? 0 ) + 1;
                    $reason  = (string) ( $output['reason'] ?? 'unknown' );

                    if ( $attempt <= self::MAX_RETRIES ) {
                        $context[ self::ATTEMPTS_KEY ][ $current ] = $attempt;

                        $resume_at = gmdate( 'Y-m-d H:i:s', time() + self::retry_delay( $attempt ) );
                        $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_ERROR, sprintf( 'The step failed (%1$s); retry %2$d of %3$d at %4$s UTC.', $reason, $attempt, self::MAX_RETRIES, $resume_at ), $output );
                        $this->runs->advance( $run_id, $current, FlowRunRepository::STATUS_WAITING, $resume_at, $context );
                        return;
                    }

                    $context['steps'][ $current ] = $output;
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_ERROR, sprintf( 'The step failed (%1$s) after %2$d retries; the run was stopped.', $reason, self::MAX_RETRIES ), $output );
                    $this->runs->advance( $run_id, $current, FlowRunRepository::STATUS_FAILED, null, $context );
                    return;
                }

                unset( $context[ self::ATTEMPTS_KEY ][ $current ] );
                if ( empty( $context[ self::ATTEMPTS_KEY ] ) ) {
                    unset( $context[ self::ATTEMPTS_KEY ] );
                }

                $context['steps'][ $current ] = $output;

                if ( ! empty( $output['_halt'] ) ) {
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_INFO, 'The step ended the run.' );
                    $current = '';
                    break;
                }

                $current = (string) ( $node['next'] ?? '' );

                $this->runs->checkpoint( $run_id, $current, $context );

                if ( '' !== $current && null !== $this->deadline && microtime( true ) >= $this->deadline ) {
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_INFO, 'Time budget of this tick exhausted; the run continues on the next tick.' );
                    $this->runs->advance( $run_id, $current, FlowRunRepository::STATUS_RUNNING, gmdate( 'Y-m-d H:i:s' ), $context );
                    return;
                }
            }

            $this->runs->advance( $run_id, $current, FlowRunRepository::STATUS_COMPLETED, null, $context );
        } catch ( Throwable $e ) {
            $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_ERROR, $e->getMessage() );
            $this->runs->advance( $run_id, $current, FlowRunRepository::STATUS_FAILED, null, $context );
        }
    }

    /**
     * Execute one action step and return its output.
     *
     * Token resolution and the action itself run in the recipient's locale
     * when the trigger provided one (a saved cart records the shopper's
     * language), so translated texts such as the email footer match it.
     *
     * The action receives, besides the step identifiers, the key of the
     * trigger that started the run and the consent recorded by that trigger,
     * which the mailer uses to enforce the marketing consent setting.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function execute_action( int $run_id, int $flow_id, string $node_id, array $node, array $context, string $trigger_key ): array
    {
        $key    = (string) ( $node['action'] ?? '' );
        $action = $this->actions->get( $key );

        if ( null === $action ) {
            $this->logs->record( $run_id, $flow_id, $node_id, FlowLogRepository::LEVEL_ERROR, sprintf( 'Unknown action "%s"; is its plugin active?', $key ) );
            return [];
        }

        $locale   = isset( $context['trigger']['locale'] ) && is_string( $context['trigger']['locale'] ) ? $context['trigger']['locale'] : '';
        $switched = '' !== $locale && function_exists( 'switch_to_locale' ) && switch_to_locale( $locale );

        try {
            $raw  = isset( $node['config'] ) && is_array( $node['config'] ) ? $node['config'] : [];
            $html = [];
            foreach ( $action->config_fields() as $field ) {
                if ( 'html' === ( $field['type'] ?? '' ) ) {
                    $html[ (string) $field['key'] ] = true;
                }
            }

            $config = [];
            foreach ( $raw as $field_key => $value ) {
                $config[ $field_key ] = $this->tokens->resolve( $value, $context, isset( $html[ $field_key ] ) );
            }

            // An empty value means the trigger recorded no consent at all; the mailer decides what that means.
            $consent = $context['trigger']['marketing_consent'] ?? '';

            $output = $action->run(
                $config,
                $context,
                [
                    'flow_id'     => $flow_id,
                    'run_id'      => $run_id,
                    'node_id'     => $node_id,
                    'trigger_key' => $trigger_key,
                    'consent'     => is_string( $consent ) ? $consent : '',
                ]
            );
        } finally {
            if ( $switched ) {
                restore_previous_locale();
            }
        }

        if ( ! empty( $output['_defer'] ) ) {
            return $output;
        }

        if ( isset( $output['sent'] ) && false === $output['sent'] && empty( $output['_retry'] ) ) {
            $reason  = (string) ( $output['reason'] ?? 'unknown' );
            $labels  = [
                'no_consent'         => 'no consent',
                'possible_duplicate' => 'possible duplicate',
            ];
            $message = sprintf( 'Skipped: %s.', $labels[ $reason ] ?? $reason );
        } else {
            $message = sprintf( 'Executed action "%s".', $key );
        }

        $this->logs->record( $run_id, $flow_id, $node_id, FlowLogRepository::LEVEL_INFO, $message, $output );

        return $output;
    }

    /**
     * The step graph a run executes: its snapshot, or for runs created before
     * snapshots were stored, the flow's current graph.
     *
     * @return array<string, mixed>
     */
    private function run_graph( object $run, object $flow ): array
    {
        $snapshot = $this->decode( (string) ( $run->graph ?? '' ) );

        if ( isset( $snapshot['nodes'] ) && is_array( $snapshot['nodes'] ) ) {
            return $snapshot;
        }

        return $this->decode( (string) ( $flow->graph ?? '' ) );
    }

    /**
     * Seconds to wait before a failed step is retried: 5, 15 and 45 minutes,
     * then 2 hours 15 minutes and 6 hours 45 minutes.
     */
    public static function retry_delay( int $attempt ): int
    {
        return 5 * MINUTE_IN_SECONDS * (int) ( 3 ** max( 0, $attempt - 1 ) );
    }

    /**
     * Duration of a delay step, in seconds.
     *
     * @param array<string, mixed> $config
     */
    public static function delay_seconds( array $config ): int
    {
        $amount = isset( $config['amount'] ) ? max( 0, (int) $config['amount'] ) : 0;

        $multipliers = [
            'minutes' => MINUTE_IN_SECONDS,
            'hours'   => HOUR_IN_SECONDS,
            'days'    => DAY_IN_SECONDS,
            'weeks'   => WEEK_IN_SECONDS,
        ];

        return $amount * ( $multipliers[ (string) ( $config['unit'] ?? 'hours' ) ] ?? HOUR_IN_SECONDS );
    }

    /**
     * Normalize the graph's step collection to a map keyed by step id.
     *
     * Accepts a map (id => step) or a list of steps with an "id" field.
     *
     * @param array<string, mixed> $graph
     * @return array<string, array<string, mixed>>
     */
    public static function normalize_nodes( array $graph ): array
    {
        $nodes = isset( $graph['nodes'] ) && is_array( $graph['nodes'] ) ? $graph['nodes'] : [];
        $map   = [];

        foreach ( $nodes as $key => $node ) {
            if ( ! is_array( $node ) ) {
                continue;
            }
            $id = isset( $node['id'] ) ? (string) $node['id'] : (string) $key;
            if ( '' !== $id ) {
                $node['id'] = $id;
                $map[ $id ] = $node;
            }
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode( string $json ): array
    {
        $decoded = json_decode( $json, true );

        return is_array( $decoded ) ? $decoded : [];
    }
}
