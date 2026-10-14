<?php
/**
 * Action registry.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine;

use Beziworld\ShopMarketing\Engine\Contracts\Action;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The available actions, keyed by machine key. Populated during boot by the
 * built-in integrations and by third-party code through the
 * `bwsm_register_actions` action.
 */
final class ActionRegistry
{
    /** @var array<string, Action> */
    private array $actions = [];

    public function add( Action $action ): void
    {
        $this->actions[ $action->key() ] = $action;
    }

    public function get( string $key ): ?Action
    {
        return $this->actions[ $key ] ?? null;
    }

    /**
     * @return array<string, Action>
     */
    public function all(): array
    {
        return $this->actions;
    }
}
