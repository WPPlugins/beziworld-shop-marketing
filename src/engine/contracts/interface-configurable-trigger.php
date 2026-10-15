<?php
/**
 * Contract of a trigger with per-flow settings.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A trigger whose firing can be narrowed per flow, for example "only when an
 * order changes to Completed".
 *
 * The settings are stored with the flow's graph under "trigger_config". The
 * editor renders config_fields() like action settings (select fields), the
 * REST API keeps only declared keys and allowed option values, and the
 * dispatcher starts a run only when matches() accepts the event.
 */
interface ConfigurableTrigger extends Trigger
{
    /**
     * Settings fields: key, label, type ("select"), options (value => label),
     * default and optionally help.
     *
     * @return array<int, array<string, mixed>>
     */
    public function config_fields(): array;

    /**
     * Whether an event with the given context should start a run of a flow
     * with the given settings.
     *
     * @param array<string, mixed> $config  Sanitised settings of the flow.
     * @param array<string, mixed> $context Trigger context of the event.
     */
    public function matches( array $config, array $context ): bool;
}
