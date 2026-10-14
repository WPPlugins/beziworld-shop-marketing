<?php
/**
 * Action contract.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * An action is the work performed by an action step of a flow.
 *
 * The runner resolves {{tokens}} in the step configuration before calling
 * run(), so implementations receive concrete values. The returned array is
 * stored as the step's output and is available to later steps as
 * {{steps.<step id>.<field>}}.
 */
interface Action
{
    /**
     * Unique, stable machine key, e.g. "send_email".
     */
    public function key(): string;

    /**
     * Human-readable name shown in the flow editor.
     */
    public function label(): string;

    /**
     * One sentence describing what the action does.
     */
    public function description(): string;

    /**
     * Group the action is listed under, e.g. "Email" or "WooCommerce".
     */
    public function group(): string;

    /**
     * Configuration fields rendered by the flow editor.
     *
     * Each field: key, label, type (text, textarea, html, email, number,
     * select, checkbox), and optionally options (value => label), default,
     * help and required. Values of "html" fields are resolved with escaping:
     * token values are HTML-escaped unless the token name ends with "_html".
     *
     * @return array<int, array<string, mixed>>
     */
    public function config_fields(): array;

    /**
     * Execute the action.
     *
     * Two output fields control the runner: a truthy "_halt" ends the run
     * after this step, a truthy "_retry" repeats the step later with a
     * growing pause (up to FlowRunner::MAX_RETRIES times).
     *
     * @param array<string, mixed> $config  Resolved step configuration.
     * @param array<string, mixed> $context Run context: trigger data and prior step outputs.
     * @param array<string, int|string> $meta Identifiers of the step: flow_id, run_id, node_id,
     *                                        plus trigger_key (trigger that started the run) and
     *                                        consent (marketing consent recorded by the trigger).
     * @return array<string, mixed> Output fields of this step.
     */
    public function run( array $config, array $context, array $meta ): array;

    /**
     * Output fields: field key => human label.
     *
     * @return array<string, string>
     */
    public function fields(): array;
}
