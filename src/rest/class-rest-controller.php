<?php
/**
 * REST API controller used by the flow editor.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Rest;

use Beziworld\ShopMarketing\Admin\AdminMenu;
use Beziworld\ShopMarketing\Engine\ActionRegistry;
use Beziworld\ShopMarketing\Engine\ConditionEvaluator;
use Beziworld\ShopMarketing\Engine\FlowRunner;
use Beziworld\ShopMarketing\Engine\TriggerRegistry;
use Beziworld\ShopMarketing\Integrations\Woocommerce\WoocommerceIntegration;
use Beziworld\ShopMarketing\Recipes\Recipes;
use Beziworld\ShopMarketing\Repositories\EventRepository;
use Beziworld\ShopMarketing\Repositories\FlowLogRepository;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Flow CRUD, the step catalogue and run history under
 * `beziworld-shop-marketing/v1`. Every route requires the plugin capability.
 *
 * Graphs are validated and sanitised on save: only known step types and
 * actions, links to existing steps, no cycles, at most MAX_NODES steps, and
 * every configuration value cleaned according to the field type its action
 * declares.
 */
final class RestController
{
    public const NAMESPACE = 'beziworld-shop-marketing/v1';

    private const MAX_NODES = 50;

    private const MAX_RULES = 20;

    private const DELAY_UNITS = [ 'minutes', 'hours', 'days', 'weeks' ];

    private FlowRepository $flows;

    private FlowRunRepository $runs;

    private FlowLogRepository $logs;

    private EventRepository $events;

    private TriggerRegistry $triggers;

    private ActionRegistry $actions;

    public function __construct( FlowRepository $flows, FlowRunRepository $runs, FlowLogRepository $logs, EventRepository $events, TriggerRegistry $triggers, ActionRegistry $actions )
    {
        $this->flows    = $flows;
        $this->runs     = $runs;
        $this->logs     = $logs;
        $this->events   = $events;
        $this->triggers = $triggers;
        $this->actions  = $actions;
    }

    public function register(): void
    {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes(): void
    {
        $permission = [ $this, 'can_manage' ];
        $id_arg     = [
            'id' => [
                'type'     => 'integer',
                'required' => true,
                'minimum'  => 1,
            ],
        ];

        register_rest_route(
            self::NAMESPACE,
            '/catalog',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'catalog' ],
                'permission_callback' => $permission,
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/flows',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'list_flows' ],
                    'permission_callback' => $permission,
                ],
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [ $this, 'create_flow' ],
                    'permission_callback' => $permission,
                ],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/flows/(?P<id>\d+)',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'get_flow' ],
                    'permission_callback' => $permission,
                    'args'                => $id_arg,
                ],
                [
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => [ $this, 'update_flow' ],
                    'permission_callback' => $permission,
                    'args'                => $id_arg,
                ],
                [
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => [ $this, 'delete_flow' ],
                    'permission_callback' => $permission,
                    'args'                => $id_arg,
                ],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/flows/(?P<id>\d+)/duplicate',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'duplicate_flow' ],
                'permission_callback' => $permission,
                'args'                => $id_arg,
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/flows/(?P<id>\d+)/runs',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'flow_runs' ],
                'permission_callback' => $permission,
                'args'                => $id_arg,
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/runs/(?P<id>\d+)/logs',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'run_logs' ],
                'permission_callback' => $permission,
                'args'                => $id_arg,
            ]
        );
    }

    public function can_manage(): bool
    {
        return current_user_can( AdminMenu::capability() );
    }

    /**
     * Everything the editor needs to render steps: triggers, actions,
     * operators, delay units and recipes.
     */
    public function catalog(): WP_REST_Response
    {
        $triggers = [];
        foreach ( $this->triggers->all() as $trigger ) {
            $triggers[] = [
                'key'         => $trigger->key(),
                'label'       => $trigger->label(),
                'description' => $trigger->description(),
                'group'       => $trigger->group(),
                'fields'      => $trigger->fields(),
            ];
        }

        $actions = [];
        foreach ( $this->actions->all() as $action ) {
            $actions[] = [
                'key'          => $action->key(),
                'label'        => $action->label(),
                'description'  => $action->description(),
                'group'        => $action->group(),
                'configFields' => $action->config_fields(),
                'fields'       => $action->fields(),
            ];
        }

        return new WP_REST_Response(
            [
                'triggers'    => $triggers,
                'actions'     => $actions,
                'operators'   => ConditionEvaluator::OPERATORS,
                'delayUnits'  => self::DELAY_UNITS,
                'recipes'     => Recipes::catalog(),
                'woocommerce' => WoocommerceIntegration::available(),
            ],
            200
        );
    }

    public function list_flows(): WP_REST_Response
    {
        $stats  = $this->events->stats_by_flow();
        $counts = $this->runs->status_counts();
        $items  = [];

        foreach ( $this->flows->all() as $flow ) {
            $items[] = $this->prepare_flow( $flow, $stats, $counts, false );
        }

        return new WP_REST_Response( $items, 200 );
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function get_flow( WP_REST_Request $request )
    {
        $flow = $this->flows->find( (int) $request['id'] );

        if ( null === $flow ) {
            return $this->not_found();
        }

        return new WP_REST_Response( $this->prepare_flow( $flow, $this->events->stats_by_flow(), $this->runs->status_counts(), true ), 200 );
    }

    /**
     * Create a flow from scratch or from a recipe.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function create_flow( WP_REST_Request $request )
    {
        $recipe_key = sanitize_key( (string) $request->get_param( 'recipe' ) );

        if ( '' !== $recipe_key ) {
            $recipe = Recipes::get( $recipe_key );
            if ( null === $recipe || ( $recipe['requires_woo'] && ! WoocommerceIntegration::available() ) ) {
                return new WP_Error( 'bwsm_unknown_recipe', __( 'This recipe is not available.', 'beziworld-shop-marketing' ), [ 'status' => 400 ] );
            }

            $id = $this->flows->create( (string) $recipe['name'], (string) $recipe['trigger'], (array) $recipe['graph'], FlowRepository::STATUS_DRAFT, $recipe_key );

            return $this->created( $id );
        }

        $name = sanitize_text_field( (string) $request->get_param( 'name' ) );
        if ( '' === $name ) {
            $name = __( 'New flow', 'beziworld-shop-marketing' );
        }

        $trigger_key = sanitize_key( (string) $request->get_param( 'trigger_key' ) );
        $graph       = $request->get_param( 'graph' );
        $graph       = is_array( $graph ) ? $this->sanitize_graph( $graph ) : [ 'start' => '', 'nodes' => [] ];

        if ( $graph instanceof WP_Error ) {
            return $graph;
        }

        if ( '' !== $trigger_key && null === $this->triggers->get( $trigger_key ) ) {
            return new WP_Error( 'bwsm_unknown_trigger', __( 'Unknown trigger.', 'beziworld-shop-marketing' ), [ 'status' => 400 ] );
        }

        return $this->created( $this->flows->create( $name, $trigger_key, $graph ) );
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function update_flow( WP_REST_Request $request )
    {
        $id   = (int) $request['id'];
        $flow = $this->flows->find( $id );

        if ( null === $flow ) {
            return $this->not_found();
        }

        $fields = [];

        if ( null !== $request->get_param( 'name' ) ) {
            $fields['name'] = sanitize_text_field( (string) $request->get_param( 'name' ) );
        }

        if ( null !== $request->get_param( 'trigger_key' ) ) {
            $trigger_key = sanitize_key( (string) $request->get_param( 'trigger_key' ) );
            if ( '' !== $trigger_key && null === $this->triggers->get( $trigger_key ) ) {
                return new WP_Error( 'bwsm_unknown_trigger', __( 'Unknown trigger.', 'beziworld-shop-marketing' ), [ 'status' => 400 ] );
            }
            $fields['trigger_key'] = $trigger_key;
        }

        if ( null !== $request->get_param( 'graph' ) ) {
            $graph = $this->sanitize_graph( (array) $request->get_param( 'graph' ) );
            if ( $graph instanceof WP_Error ) {
                return $graph;
            }
            $fields['graph'] = $graph;
        }

        if ( null !== $request->get_param( 'status' ) ) {
            $status = sanitize_key( (string) $request->get_param( 'status' ) );
            if ( ! in_array( $status, FlowRepository::STATUSES, true ) ) {
                return new WP_Error( 'bwsm_invalid_status', __( 'Invalid status.', 'beziworld-shop-marketing' ), [ 'status' => 400 ] );
            }

            if ( FlowRepository::STATUS_ACTIVE === $status ) {
                $trigger_key = $fields['trigger_key'] ?? (string) $flow->trigger_key;
                $graph       = $fields['graph'] ?? json_decode( (string) $flow->graph, true );

                if ( '' === $trigger_key || null === $this->triggers->get( $trigger_key ) ) {
                    return new WP_Error( 'bwsm_cannot_activate', __( 'Choose a trigger before activating the flow.', 'beziworld-shop-marketing' ), [ 'status' => 400 ] );
                }
                if ( ! is_array( $graph ) || empty( FlowRunner::normalize_nodes( $graph ) ) ) {
                    return new WP_Error( 'bwsm_cannot_activate', __( 'Add at least one step before activating the flow.', 'beziworld-shop-marketing' ), [ 'status' => 400 ] );
                }
            }

            $fields['status'] = $status;
        }

        $this->flows->update( $id, $fields );

        return new WP_REST_Response( $this->prepare_flow( (object) $this->flows->find( $id ), $this->events->stats_by_flow(), $this->runs->status_counts(), true ), 200 );
    }

    /**
     * Delete a flow together with its runs, logs and statistics.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function delete_flow( WP_REST_Request $request )
    {
        $id = (int) $request['id'];

        if ( null === $this->flows->find( $id ) ) {
            return $this->not_found();
        }

        $this->runs->delete_for_flow( $id );
        $this->logs->delete_for_flow( $id );
        $this->events->delete_for_flow( $id );
        $this->flows->delete( $id );

        return new WP_REST_Response(
            [
                'deleted' => true,
                'id'      => $id,
            ],
            200
        );
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function duplicate_flow( WP_REST_Request $request )
    {
        $flow = $this->flows->find( (int) $request['id'] );

        if ( null === $flow ) {
            return $this->not_found();
        }

        $graph = json_decode( (string) $flow->graph, true );

        return $this->created(
            $this->flows->create(
                sprintf(
                    /* translators: %s: name of the copied flow. */
                    __( '%s (copy)', 'beziworld-shop-marketing' ),
                    (string) $flow->name
                ),
                (string) $flow->trigger_key,
                is_array( $graph ) ? $graph : [],
                FlowRepository::STATUS_DRAFT,
                (string) $flow->recipe
            )
        );
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function flow_runs( WP_REST_Request $request )
    {
        if ( null === $this->flows->find( (int) $request['id'] ) ) {
            return $this->not_found();
        }

        return new WP_REST_Response( $this->runs->latest_for_flow( (int) $request['id'], 20 ), 200 );
    }

    public function run_logs( WP_REST_Request $request ): WP_REST_Response
    {
        $logs = [];
        foreach ( $this->logs->for_run( (int) $request['id'] ) as $log ) {
            $logs[] = [
                'node_id'    => (string) $log->node_id,
                'level'      => (string) $log->level,
                'message'    => (string) $log->message,
                'created_at' => (string) $log->created_at,
            ];
        }

        return new WP_REST_Response( $logs, 200 );
    }

    /**
     * Validate and sanitise a graph submitted by the editor.
     *
     * @param array<string, mixed> $graph
     * @return array<string, mixed>|WP_Error
     */
    public function sanitize_graph( array $graph )
    {
        $raw_nodes = isset( $graph['nodes'] ) && is_array( $graph['nodes'] ) ? $graph['nodes'] : [];

        if ( count( $raw_nodes ) > self::MAX_NODES ) {
            return $this->invalid( __( 'A flow can have at most 50 steps.', 'beziworld-shop-marketing' ) );
        }

        $nodes = [];
        foreach ( FlowRunner::normalize_nodes( [ 'nodes' => $raw_nodes ] ) as $id => $node ) {
            if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', (string) $id ) ) {
                return $this->invalid( __( 'Invalid step identifier.', 'beziworld-shop-marketing' ) );
            }

            $clean = $this->sanitize_node( $node );
            if ( $clean instanceof WP_Error ) {
                return $clean;
            }
            $nodes[ (string) $id ] = $clean;
        }

        foreach ( $nodes as $node ) {
            foreach ( [ 'next', 'yes', 'no' ] as $link ) {
                if ( isset( $node[ $link ] ) && '' !== $node[ $link ] && ! isset( $nodes[ $node[ $link ] ] ) ) {
                    return $this->invalid( __( 'A step points to a step that does not exist.', 'beziworld-shop-marketing' ) );
                }
            }
        }

        $start = isset( $graph['start'] ) ? (string) $graph['start'] : '';
        if ( '' !== $start && ! isset( $nodes[ $start ] ) ) {
            return $this->invalid( __( 'The first step does not exist.', 'beziworld-shop-marketing' ) );
        }
        if ( '' === $start && ! empty( $nodes ) ) {
            $start = (string) array_key_first( $nodes );
        }

        if ( $this->has_cycle( $nodes ) ) {
            return $this->invalid( __( 'Steps cannot loop back to an earlier step.', 'beziworld-shop-marketing' ) );
        }

        return [
            'start' => $start,
            'nodes' => $nodes,
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>|WP_Error
     */
    private function sanitize_node( array $node )
    {
        $type   = (string) ( $node['type'] ?? 'action' );
        $config = isset( $node['config'] ) && is_array( $node['config'] ) ? $node['config'] : [];
        $link   = static fn( $value ): string => is_string( $value ) ? (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value ) : '';

        switch ( $type ) {
            case 'delay':
                return [
                    'type'   => 'delay',
                    'config' => [
                        'amount' => max( 0, min( 365, (int) ( $config['amount'] ?? 1 ) ) ),
                        'unit'   => in_array( $config['unit'] ?? '', self::DELAY_UNITS, true ) ? (string) $config['unit'] : 'hours',
                    ],
                    'next'   => $link( $node['next'] ?? '' ),
                ];

            case 'condition':
                $rules = [];
                foreach ( array_slice( isset( $config['rules'] ) && is_array( $config['rules'] ) ? $config['rules'] : [], 0, self::MAX_RULES ) as $rule ) {
                    if ( ! is_array( $rule ) ) {
                        continue;
                    }
                    $rules[] = [
                        'left'  => sanitize_text_field( (string) ( $rule['left'] ?? '' ) ),
                        'op'    => in_array( $rule['op'] ?? '', ConditionEvaluator::OPERATORS, true ) ? (string) $rule['op'] : '==',
                        'right' => sanitize_text_field( (string) ( $rule['right'] ?? '' ) ),
                    ];
                }

                return [
                    'type'   => 'condition',
                    'config' => [
                        'logic' => 'or' === ( $config['logic'] ?? '' ) ? 'or' : 'and',
                        'rules' => $rules,
                    ],
                    'yes'    => $link( $node['yes'] ?? '' ),
                    'no'     => $link( $node['no'] ?? '' ),
                ];

            case 'action':
                $key    = sanitize_key( (string) ( $node['action'] ?? '' ) );
                $action = $this->actions->get( $key );

                if ( null === $action ) {
                    return $this->invalid( __( 'Choose an action for every action step.', 'beziworld-shop-marketing' ) );
                }

                $clean = [];
                foreach ( $action->config_fields() as $field ) {
                    $field_key = (string) $field['key'];
                    $value     = $config[ $field_key ] ?? ( $field['default'] ?? '' );

                    switch ( (string) ( $field['type'] ?? 'text' ) ) {
                        case 'html':
                        case 'textarea':
                            $clean[ $field_key ] = wp_kses_post( (string) $value );
                            break;
                        case 'checkbox':
                            $clean[ $field_key ] = (bool) $value;
                            break;
                        case 'number':
                            $clean[ $field_key ] = is_numeric( $value ) || false !== strpos( (string) $value, '{{' ) ? sanitize_text_field( (string) $value ) : '';
                            break;
                        case 'select':
                            $options             = isset( $field['options'] ) && is_array( $field['options'] ) ? array_keys( $field['options'] ) : [];
                            $clean[ $field_key ] = in_array( (string) $value, array_map( 'strval', $options ), true ) ? (string) $value : (string) ( $field['default'] ?? '' );
                            break;
                        default:
                            $clean[ $field_key ] = sanitize_text_field( (string) $value );
                    }
                }

                return [
                    'type'   => 'action',
                    'action' => $key,
                    'config' => $clean,
                    'next'   => $link( $node['next'] ?? '' ),
                ];

            default:
                return $this->invalid( __( 'Unknown step type.', 'beziworld-shop-marketing' ) );
        }
    }

    /**
     * Depth-first search for a cycle among step links.
     *
     * @param array<string, array<string, mixed>> $nodes
     */
    private function has_cycle( array $nodes ): bool
    {
        $state = [];

        $visit = function ( string $id ) use ( &$visit, &$state, $nodes ): bool {
            if ( isset( $state[ $id ] ) ) {
                return 'active' === $state[ $id ];
            }
            $state[ $id ] = 'active';
            foreach ( [ 'next', 'yes', 'no' ] as $link ) {
                $target = (string) ( $nodes[ $id ][ $link ] ?? '' );
                if ( '' !== $target && isset( $nodes[ $target ] ) && $visit( $target ) ) {
                    return true;
                }
            }
            $state[ $id ] = 'done';
            return false;
        };

        foreach ( array_keys( $nodes ) as $id ) {
            if ( $visit( (string) $id ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Shape a flow row for the editor.
     *
     * @param array<int, array<string, float|int>> $stats
     * @param array<int, array<string, int>>       $counts
     * @return array<string, mixed>
     */
    private function prepare_flow( object $flow, array $stats, array $counts, bool $with_graph ): array
    {
        $id      = (int) $flow->id;
        $trigger = $this->triggers->get( (string) $flow->trigger_key );
        $runs    = $counts[ $id ] ?? [];
        $graph   = json_decode( (string) $flow->graph, true );

        $data = [
            'id'           => $id,
            'name'         => (string) $flow->name,
            'status'       => (string) $flow->status,
            'trigger_key'  => (string) $flow->trigger_key,
            'triggerLabel' => null === $trigger ? '' : $trigger->label(),
            'recipe'       => (string) $flow->recipe,
            'version'      => (int) $flow->version,
            'steps'        => is_array( $graph ) ? count( FlowRunner::normalize_nodes( $graph ) ) : 0,
            'updated_at'   => (string) $flow->updated_at,
            'stats'        => ( $stats[ $id ] ?? [] ) + [
                'sent'         => 0,
                'opened'       => 0,
                'clicked'      => 0,
                'unsubscribed' => 0,
                'conversions'  => 0,
                'revenue'      => 0.0,
            ],
            'runs'         => [
                'active'    => ( $runs[ FlowRunRepository::STATUS_RUNNING ] ?? 0 ) + ( $runs[ FlowRunRepository::STATUS_WAITING ] ?? 0 ) + ( $runs[ FlowRunRepository::STATUS_PROCESSING ] ?? 0 ),
                'completed' => $runs[ FlowRunRepository::STATUS_COMPLETED ] ?? 0,
                'failed'    => $runs[ FlowRunRepository::STATUS_FAILED ] ?? 0,
                'cancelled' => $runs[ FlowRunRepository::STATUS_CANCELLED ] ?? 0,
            ],
        ];

        if ( $with_graph ) {
            $data['graph'] = is_array( $graph ) ? $graph : [ 'start' => '', 'nodes' => (object) [] ];
        }

        return $data;
    }

    private function created( int $id ): WP_REST_Response
    {
        $flow = $this->flows->find( $id );

        return new WP_REST_Response( null === $flow ? [] : $this->prepare_flow( $flow, [], [], true ), 201 );
    }

    private function not_found(): WP_Error
    {
        return new WP_Error( 'bwsm_not_found', __( 'Flow not found.', 'beziworld-shop-marketing' ), [ 'status' => 404 ] );
    }

    private function invalid( string $message ): WP_Error
    {
        return new WP_Error( 'bwsm_invalid_graph', $message, [ 'status' => 400 ] );
    }
}
