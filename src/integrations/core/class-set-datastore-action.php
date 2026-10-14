<?php
/**
 * Action: store a value in the flow datastore.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Core;

use Beziworld\ShopMarketing\Engine\Contracts\Action;
use Beziworld\ShopMarketing\Repositories\DatastoreRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Persists a value in the scoped key-value datastore, for flags and small
 * pieces of state shared between runs. Values can expire.
 */
final class SetDatastoreAction implements Action
{
    private DatastoreRepository $store;

    public function __construct( DatastoreRepository $store )
    {
        $this->store = $store;
    }

    public function key(): string
    {
        return 'set_datastore';
    }

    public function label(): string
    {
        return __( 'Store a value', 'beziworld-shop-marketing' );
    }

    public function description(): string
    {
        return __( 'Saves a value under a key, for example a flag that a customer already received an offer.', 'beziworld-shop-marketing' );
    }

    public function group(): string
    {
        return __( 'Data', 'beziworld-shop-marketing' );
    }

    public function config_fields(): array
    {
        return [
            [
                'key'     => 'scope',
                'label'   => __( 'Scope', 'beziworld-shop-marketing' ),
                'type'    => 'text',
                'default' => 'global',
            ],
            [
                'key'      => 'key',
                'label'    => __( 'Key', 'beziworld-shop-marketing' ),
                'type'     => 'text',
                'required' => true,
            ],
            [
                'key'   => 'value',
                'label' => __( 'Value', 'beziworld-shop-marketing' ),
                'type'  => 'text',
            ],
            [
                'key'   => 'ttl',
                'label' => __( 'Expires after (seconds, empty for never)', 'beziworld-shop-marketing' ),
                'type'  => 'number',
            ],
        ];
    }

    public function run( array $config, array $context, array $meta ): array
    {
        $key = (string) ( $config['key'] ?? '' );

        if ( '' === $key ) {
            return [
                'stored' => false,
                'reason' => 'missing_key',
            ];
        }

        $ttl = isset( $config['ttl'] ) && '' !== $config['ttl'] ? (int) $config['ttl'] : 0;

        $this->store->set( '' !== (string) ( $config['scope'] ?? '' ) ? (string) $config['scope'] : 'global', $key, $config['value'] ?? null, $ttl > 0 ? $ttl : null );

        return [
            'stored' => true,
            'key'    => $key,
        ];
    }

    public function fields(): array
    {
        return [
            'stored' => __( 'Stored', 'beziworld-shop-marketing' ),
            'key'    => __( 'Key', 'beziworld-shop-marketing' ),
        ];
    }
}
