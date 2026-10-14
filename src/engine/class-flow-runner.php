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
 * step twice. Step types: action, condition (yes/no branch), delay.
 */
final class FlowRunner
{
    /**
     * Upper bound of steps in one invocation, a guard against malformed graphs.
     */
    private const MAX_STEPS = 100;

    private FlowRepository $flows;

    private FlowRunRepository $runs;

    private FlowLogRepository $logs;

    private ActionRegistry $actions;

    private TokenEngine $tokens;

    private ConditionEvaluator $conditions;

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
     * Start a run of a flow and process it until it finishes or first waits.
     *
     * A flow runs at most once per subject: a second event about the same cart
     * or order does not start a duplicate sequence of emails.
     *
     * @param object               $flow            Row from the flows table.
     * @param array<string, mixed> $trigger_context Output fields of the trigger.
     * @return int Run id, or 0 when no run was started.
     */
    public function start( object $flow, array $trigger_context, string $subject = '' ): int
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

        $run_id = $this->runs->start(
            (int) $flow->id,
            (int) ( $flow->version ?? 1 ),
            $start,
            [
                'trigger' => $trigger_context,
                'steps'   => [],
            ],
            $subject,
            $email
        );

        if ( $run_id > 0 ) {
            $this->advance_run( $run_id );
        }

        return $run_id;
    }

    /**
     * Continue a stored run from its current step, if it can be claimed.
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
        $nodes   = self::normalize_nodes( $this->decode( (string) ( $flow->graph ?? '' ) ) );
        $context = $this->decode( (string) ( $run->context ?? '' ) ) + [ 'trigger' => [], 'steps' => [] ];
        $current = (string) $run->current_node;
        $steps   = 0;

        try {
            while ( '' !== $current && isset( $nodes[ $current ] ) ) {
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

                $output = $this->execute_action( $run_id, $flow_id, $current, $node, $context );

                $context['steps'][ $current ] = $output;

                if ( ! empty( $output['_halt'] ) ) {
                    $this->logs->record( $run_id, $flow_id, $current, FlowLogRepository::LEVEL_INFO, 'The step ended the run.' );
                    $current = '';
                    break;
                }

                $current = (string) ( $node['next'] ?? '' );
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
     * @param array<string, mixed> $node
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function execute_action( int $run_id, int $flow_id, string $node_id, array $node, array $context ): array
    {
        $key    = (string) ( $node['action'] ?? '' );
        $action = $this->actions->get( $key );

        if ( null === $action ) {
            $this->logs->record( $run_id, $flow_id, $node_id, FlowLogRepository::LEVEL_ERROR, sprintf( 'Unknown action "%s"; is its plugin active?', $key ) );
            return [];
        }

        $raw    = isset( $node['config'] ) && is_array( $node['config'] ) ? $node['config'] : [];
        $html   = [];
        foreach ( $action->config_fields() as $field ) {
            if ( 'html' === ( $field['type'] ?? '' ) ) {
                $html[ (string) $field['key'] ] = true;
            }
        }

        $config = [];
        foreach ( $raw as $field_key => $value ) {
            $config[ $field_key ] = $this->tokens->resolve( $value, $context, isset( $html[ $field_key ] ) );
        }

        $output = $action->run(
            $config,
            $context,
            [
                'flow_id' => $flow_id,
                'run_id'  => $run_id,
                'node_id' => $node_id,
            ]
        );

        $this->logs->record( $run_id, $flow_id, $node_id, FlowLogRepository::LEVEL_INFO, sprintf( 'Executed action "%s".', $key ), $output );

        return $output;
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
