<?php
/**
 * Trigger contract.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A trigger is the event that starts a flow.
 *
 * Implementations hook into a WordPress event and call the dispatch callback
 * with the trigger context (an array of output fields later steps can use as
 * {{trigger.<field>}}) and an optional subject. The subject names what the
 * event is about, for example "order:123": a flow runs at most once per subject,
 * and pending runs can be cancelled by subject.
 */
interface Trigger
{
    /**
     * Unique, stable machine key, e.g. "wc_order_completed".
     */
    public function key(): string;

    /**
     * Human-readable name shown in the flow editor.
     */
    public function label(): string;

    /**
     * One sentence describing when the trigger fires.
     */
    public function description(): string;

    /**
     * Group the trigger is listed under, e.g. "WordPress" or "WooCommerce".
     */
    public function group(): string;

    /**
     * Wire the underlying event.
     *
     * @param callable $dispatch Receives ( array $context, string $subject = '' ).
     */
    public function register( callable $dispatch ): void;

    /**
     * Output fields: field key => human label.
     *
     * @return array<string, string>
     */
    public function fields(): array;
}
