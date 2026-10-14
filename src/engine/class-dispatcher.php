<?php
/**
 * Trigger dispatcher.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine;

use Beziworld\ShopMarketing\Repositories\FlowRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Connects registered triggers to the active flows bound to them: when a
 * trigger fires, every active flow with that trigger key starts a run.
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

        foreach ( $this->flows->active_for_trigger( $trigger_key ) as $flow ) {
            if ( $this->runner->start( $flow, $context, $subject ) > 0 ) {
                ++$started;
            }
        }

        return $started;
    }
}
