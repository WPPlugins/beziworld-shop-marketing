<?php
/**
 * Contract of a trigger whose flows start with a pause.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A trigger that reports an event at once but lets the first step run later,
 * for example "an order is still unpaid 30 minutes after it was placed". The
 * run is created immediately, so a later event can cancel it.
 */
interface DelayedTrigger extends Trigger
{
    /**
     * Seconds between the event and the first step of a flow.
     *
     * @param array<string, mixed> $config Sanitised trigger settings of the flow.
     */
    public function start_delay( array $config ): int;
}
