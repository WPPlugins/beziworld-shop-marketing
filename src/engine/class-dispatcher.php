<?php
/**
 * Trigger dispatcher.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine;

use Beziworld\ShopMarketing\Engine\Contracts\ConfigurableTrigger;
use Beziworld\ShopMarketing\Engine\Contracts\DelayedTrigger;
use Beziworld\ShopMarketing\Repositories\FlowRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Connects registered triggers to the active flows bound to them: when a
 * trigger fires, every active flow with that trigger key starts a run. For a
 * configurable trigger, a flow starts only when the event matches the
 * settings stored in its graph under "trigger_config". A delayed trigger
 * decides from the same settings how long the first step waits.
 */
final class Dispatcher
{
    private TriggerRegistry $triggers;

    private FlowRepository $flows;

    private FlowRunner $runner;

    public function __construct( TriggerRegistry $triggers, FlowRepository $flows, FlowRunner $runner )
    {
        $this->triggers = $triggers;
        $this->flows    = $flows;
        $this->runner   = $runner;
    }

    public function register(): void
    {
        foreach ( $this->triggers->all() as $trigger ) {
            $key = $trigger->key();
            $trigger->register(
                function ( array $context, string $subject = '' ) use ( $key ): void {
                    $this->dispatch( $key, $context, $subject );
                }
            );
        }
    }

    /**
     * Start every active flow bound to a trigger key.
     *
     * @param array<string, mixed> $context
     * @return int Number of runs started.
     */
    public function dispatch( string $trigger_key, array $context, string $subject = '' ): int
    {
        $started = 0;
        $trigger = $this->triggers->get( $trigger_key );

        foreach ( $this->flows->active_for_trigger( $trigger_key ) as $flow ) {
            if ( $trigger instanceof ConfigurableTrigger && ! $trigger->matches( self::trigger_config( $flow ), $context ) ) {
                continue;
            }

            $delay = $trigger instanceof DelayedTrigger ? max( 0, $trigger->start_delay( self::trigger_config( $flow ) ) ) : 0;

            if ( $this->runner->start( $flow, $context, $subject, $delay ) > 0 ) {
                ++$started;
            }
        }

        return $started;
    }

    /**
     * Trigger settings stored with a flow's graph.
     *
     * @param object $flow Row from the flows table.
     * @return array<string, mixed>
     */
    public static function trigger_config( object $flow ): array
    {
        $graph = json_decode( (string) ( $flow->graph ?? '' ), true );

        return is_array( $graph ) && isset( $graph['trigger_config'] ) && is_array( $graph['trigger_config'] ) ? $graph['trigger_config'] : [];
    }
}
