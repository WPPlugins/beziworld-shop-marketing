<?php
/**
 * Trigger registry.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine;

use Beziworld\ShopMarketing\Engine\Contracts\Trigger;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The available triggers, keyed by machine key. Populated during boot by the
 * built-in integrations and by third-party code through the
 * `bwsm_register_triggers` action.
 */
final class TriggerRegistry
{
    /** @var array<string, Trigger> */
    private array $triggers = [];

    public function add( Trigger $trigger ): void
    {
        $this->triggers[ $trigger->key() ] = $trigger;
    }

    public function get( string $key ): ?Trigger
    {
        return $this->triggers[ $key ] ?? null;
    }

    /**
     * @return array<string, Trigger>
     */
    public function all(): array
    {
        return $this->triggers;
    }
}
