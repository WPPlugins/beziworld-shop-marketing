<?php
/**
 * Condition evaluator for branching steps.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Engine;

use Beziworld\ShopMarketing\Data\TokenEngine;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Evaluates comparison rules against the run context.
 *
 * Configuration shape:
 *   {
 *     "logic": "and" | "or",
 *     "rules": [ { "left": "{{trigger.order_total}}", "op": ">=", "right": "100" } ]
 *   }
 *
 * Both operands pass through the token engine first, so either side may use
 * data from the trigger or from earlier steps. Conditions are evaluated when
 * the step is reached, so a condition after a delay sees the data as it was
 * when the run started plus the outputs of later steps.
 */
final class ConditionEvaluator
{
    public const OPERATORS = [ '==', '!=', '>', '>=', '<', '<=', 'contains', 'not_contains', 'empty', 'not_empty' ];

    private TokenEngine $tokens;

    public function __construct( TokenEngine $tokens )
    {
        $this->tokens = $tokens;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $context
     */
    public function passes( array $config, array $context ): bool
    {
        $rules = isset( $config['rules'] ) && is_array( $config['rules'] ) ? array_filter( $config['rules'], 'is_array' ) : [];

        if ( empty( $rules ) ) {
            return true;
        }

        $any = isset( $config['logic'] ) && 'or' === strtolower( (string) $config['logic'] );

        foreach ( $rules as $rule ) {
            $passed = $this->evaluate_rule( $rule, $context );

            if ( $any && $passed ) {
                return true;
            }
            if ( ! $any && ! $passed ) {
                return false;
            }
        }

        return ! $any;
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $context
     */
    private function evaluate_rule( array $rule, array $context ): bool
    {
        $left  = $this->tokens->resolve( $rule['left'] ?? '', $context );
        $right = $this->tokens->resolve( $rule['right'] ?? '', $context );

        switch ( (string) ( $rule['op'] ?? '==' ) ) {
            case '==':
                return $this->text( $left ) === $this->text( $right );
            case '!=':
                return $this->text( $left ) !== $this->text( $right );
            case '>':
                return $this->number( $left ) > $this->number( $right );
            case '>=':
                return $this->number( $left ) >= $this->number( $right );
            case '<':
                return $this->number( $left ) < $this->number( $right );
            case '<=':
                return $this->number( $left ) <= $this->number( $right );
            case 'contains':
                return '' !== $this->text( $right ) && false !== stripos( $this->text( $left ), $this->text( $right ) );
            case 'not_contains':
                return '' === $this->text( $right ) || false === stripos( $this->text( $left ), $this->text( $right ) );
            case 'empty':
                return '' === trim( $this->text( $left ) );
            case 'not_empty':
                return '' !== trim( $this->text( $left ) );
            default:
                return false;
        }
    }

    /**
     * @param mixed $value
     */
    private function text( $value ): string
    {
        if ( is_bool( $value ) ) {
            return $value ? '1' : '';
        }
        if ( is_array( $value ) ) {
            return empty( $value ) ? '' : (string) wp_json_encode( $value );
        }

        return is_scalar( $value ) ? (string) $value : '';
    }

    /**
     * Numeric value of an operand; accepts a decimal comma.
     *
     * @param mixed $value
     */
    private function number( $value ): float
    {
        return (float) str_replace( [ ' ', ',' ], [ '', '.' ], $this->text( $value ) );
    }
}
