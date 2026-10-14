<?php
/**
 * Trigger: a post is published.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Core;

use Beziworld\ShopMarketing\Engine\Contracts\Trigger;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Fires when a post of a public type is published for the first time.
 */
final class PostPublishedTrigger implements Trigger
{
    public function key(): string
    {
        return 'core_post_published';
    }

    public function label(): string
    {
        return __( 'Post is published', 'beziworld-shop-marketing' );
    }

    public function description(): string
    {
        return __( 'A post, page, product or other public content is published for the first time.', 'beziworld-shop-marketing' );
    }

    public function group(): string
    {
        return __( 'WordPress', 'beziworld-shop-marketing' );
    }

    public function register( callable $dispatch ): void
    {
        add_action(
            'transition_post_status',
            static function ( $new_status, $old_status, $post ) use ( $dispatch ): void {
                if ( 'publish' !== $new_status || 'publish' === $old_status || ! $post instanceof WP_Post ) {
                    return;
                }

                $type = get_post_type_object( $post->post_type );
                if ( ! $type || ! $type->public ) {
                    return;
                }

                $dispatch(
                    [
                        'post_id'   => (int) $post->ID,
                        'title'     => get_the_title( $post ),
                        'post_type' => (string) $post->post_type,
                        'url'       => (string) get_permalink( $post ),
                        'author_id' => (int) $post->post_author,
                        'excerpt'   => has_excerpt( $post ) ? (string) get_the_excerpt( $post ) : '',
                    ],
                    'post:' . (int) $post->ID
                );
            },
            20,
            3
        );
    }

    public function fields(): array
    {
        return [
            'post_id'   => __( 'Post ID', 'beziworld-shop-marketing' ),
            'title'     => __( 'Title', 'beziworld-shop-marketing' ),
            'post_type' => __( 'Post type', 'beziworld-shop-marketing' ),
            'url'       => __( 'URL', 'beziworld-shop-marketing' ),
            'author_id' => __( 'Author ID', 'beziworld-shop-marketing' ),
            'excerpt'   => __( 'Excerpt', 'beziworld-shop-marketing' ),
        ];
    }
}
