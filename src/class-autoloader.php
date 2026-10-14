<?php
/**
 * Class autoloader for the Beziworld\ShopMarketing namespace.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Maps class names under the plugin namespace to files inside src/.
 *
 * Convention: Beziworld\ShopMarketing\Admin\AdminMenu resolves to
 * src/admin/class-admin-menu.php. Namespace segments map to kebab-case
 * folders; the leaf type becomes "class-", "interface-" or "trait-" followed
 * by its kebab-case name.
 */
final class Autoloader
{
    private const NAMESPACE_PREFIX = 'Beziworld\\ShopMarketing\\';

    public static function register(): void
    {
        spl_autoload_register( [ self::class, 'load' ] );
    }

    public static function load( string $class_name ): void
    {
        if ( 0 !== strpos( $class_name, self::NAMESPACE_PREFIX ) ) {
            return;
        }

        $parts = explode( '\\', substr( $class_name, strlen( self::NAMESPACE_PREFIX ) ) );
        $leaf  = self::kebab( (string) array_pop( $parts ) );
        $dir   = BWSM_PLUGIN_DIR . 'src/';

        foreach ( $parts as $segment ) {
            $dir .= self::kebab( $segment ) . '/';
        }

        foreach ( [ 'class-', 'interface-', 'trait-' ] as $prefix ) {
            $file = $dir . $prefix . $leaf . '.php';
            if ( is_readable( $file ) ) {
                require_once $file;
                return;
            }
        }
    }

    private static function kebab( string $name ): string
    {
        return strtolower( (string) preg_replace( '/(?<!^)([A-Z])/', '-$1', $name ) );
    }
}
