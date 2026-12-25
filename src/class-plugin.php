<?php
/**
 * Plugin container.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing;

use Beziworld\ShopMarketing\Admin\AboutPage;
use Beziworld\ShopMarketing\Admin\AdminMenu;
use Beziworld\ShopMarketing\Admin\QueuePage;
use Beziworld\ShopMarketing\Admin\SettingsPage;
use Beziworld\ShopMarketing\Cli\Commands;
use Beziworld\ShopMarketing\Data\TokenEngine;
use Beziworld\ShopMarketing\Email\EmailPreview;
use Beziworld\ShopMarketing\Email\Mailer;
use Beziworld\ShopMarketing\Email\TrackingEndpoint;
use Beziworld\ShopMarketing\Engine\ActionRegistry;
use Beziworld\ShopMarketing\Engine\ConditionEvaluator;
use Beziworld\ShopMarketing\Engine\Dispatcher;
use Beziworld\ShopMarketing\Engine\FlowRunner;
use Beziworld\ShopMarketing\Engine\Maintenance;
use Beziworld\ShopMarketing\Engine\QueueMonitor;
use Beziworld\ShopMarketing\Engine\Scheduler;
use Beziworld\ShopMarketing\Engine\TriggerRegistry;
use Beziworld\ShopMarketing\Integrations\Core\CoreIntegration;
use Beziworld\ShopMarketing\Integrations\Woocommerce\CartTracker;
use Beziworld\ShopMarketing\Integrations\Woocommerce\RegistrationConsent;
use Beziworld\ShopMarketing\Integrations\Woocommerce\WoocommerceIntegration;
use Beziworld\ShopMarketing\Privacy\Privacy;
use Beziworld\ShopMarketing\Repositories\CartRepository;
use Beziworld\ShopMarketing\Repositories\DatastoreRepository;
use Beziworld\ShopMarketing\Repositories\EventRepository;
use Beziworld\ShopMarketing\Repositories\FlowLogRepository;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use Beziworld\ShopMarketing\Repositories\FlowRunRepository;
use Beziworld\ShopMarketing\Repositories\Installer;
use Beziworld\ShopMarketing\Repositories\SuppressionRepository;
use Beziworld\ShopMarketing\Rest\RestController;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Singleton plugin container.
 *
 * Builds the shared services once, fills the trigger and action registries
 * (built-in integrations first, then third-party code through
 * `bwsm_register_triggers` and `bwsm_register_actions`) and calls register()
 * on every component.
 */
final class Plugin
{
    private static ?Plugin $instance = null;

    private bool $booted = false;

    /** @var array<string, object> */
    private array $services = [];

    public static function instance(): Plugin
    {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
    }

    /**
     * Uses the translations shipped in languages/ when WordPress has none for
     * the locale in wp-content/languages/plugins/.
     *
     * Older WordPress versions do not look inside the plugin folder on their
     * own. Language packs from translate.wordpress.org keep precedence.
     *
     * @param mixed  $path   Directory WordPress found, or false.
     * @param string $domain Text domain.
     * @param string $locale Locale.
     * @return mixed
     */
    public static function bundled_languages( $path, $domain, $locale )
    {
        if ( 'beziworld-shop-marketing' !== $domain || ( is_string( $path ) && '' !== $path ) ) {
            return $path;
        }
        $dir = BWSM_PLUGIN_DIR . 'languages/';

        return is_readable( $dir . 'beziworld-shop-marketing-' . $locale . '.mo' ) ? $dir : $path;
    }

    public function boot(): void
    {
        if ( $this->booted ) {
            return;
        }
        $this->booted = true;

        add_filter( 'lang_dir_for_domain', [ self::class, 'bundled_languages' ], 10, 3 );

        // An update that replaces the files does not fire the activation hook.
        Installer::maybe_upgrade();

        $this->build_services();
        $this->register_integrations();
        $this->register_components();

        /**
         * Fires once the plugin has booted and its services are available.
         *
         * @param Plugin $plugin The plugin container.
         */
        do_action( 'bwsm_booted', $this );
    }

    /**
     * Retrieve a shared service by key.
     *
     * @throws \RuntimeException When the key is not registered.
     */
    public function service( string $key ): object
    {
        if ( ! isset( $this->services[ $key ] ) ) {
            throw new \RuntimeException( esc_html( sprintf( 'Shop Marketing service "%s" is not registered.', $key ) ) );
        }

        return $this->services[ $key ];
    }

    private function build_services(): void
    {
        $flows        = new FlowRepository();
        $runs         = new FlowRunRepository();
        $logs         = new FlowLogRepository();
        $datastore    = new DatastoreRepository();
        $events       = new EventRepository();
        $suppressions = new SuppressionRepository();
        $carts        = new CartRepository();

        $triggers = new TriggerRegistry();
        $actions  = new ActionRegistry();
        $tokens   = new TokenEngine();
        $mailer   = new Mailer( $suppressions, $events );
        $runner   = new FlowRunner( $flows, $runs, $logs, $actions, $tokens, new ConditionEvaluator( $tokens ) );

        $this->services = [
            'flows'        => $flows,
            'runs'         => $runs,
            'logs'         => $logs,
            'datastore'    => $datastore,
            'events'       => $events,
            'suppressions' => $suppressions,
            'carts'        => $carts,
            'triggers'     => $triggers,
            'actions'      => $actions,
            'tokens'       => $tokens,
            'runner'       => $runner,
            'mailer'       => $mailer,
            'preview'      => new EmailPreview( $triggers, $actions, $tokens, $mailer, $carts ),
            'dispatcher'   => new Dispatcher( $triggers, $flows, $runner ),
            'scheduler'    => new Scheduler( $runs, $runner ),
            'monitor'      => new QueueMonitor( $runs, $logs, $flows ),
            'maintenance'  => new Maintenance( $runs, $logs, $events, $carts, $datastore ),
        ];

        if ( WoocommerceIntegration::available() ) {
            $this->services['woocommerce']  = new WoocommerceIntegration( $runs );
            $this->services['cart_tracker'] = new CartTracker( $carts, $runs, $events );
        }
    }

    private function register_integrations(): void
    {
        /** @var TriggerRegistry $triggers */
        $triggers = $this->service( 'triggers' );
        /** @var ActionRegistry $actions */
        $actions = $this->service( 'actions' );

        /** @var DatastoreRepository $datastore */
        $datastore = $this->service( 'datastore' );
        /** @var Mailer $mailer */
        $mailer = $this->service( 'mailer' );

        ( new CoreIntegration( $datastore, $mailer ) )->provide( $triggers, $actions );

        if ( isset( $this->services['woocommerce'] ) ) {
            /** @var WoocommerceIntegration $woocommerce */
            $woocommerce = $this->services['woocommerce'];
            $woocommerce->provide( $triggers, $actions );
        }

        /**
         * Register additional triggers.
         *
         * @param TriggerRegistry $triggers The trigger registry.
         */
        do_action( 'bwsm_register_triggers', $triggers );

        /**
         * Register additional actions.
         *
         * @param ActionRegistry $actions The action registry.
         */
        do_action( 'bwsm_register_actions', $actions );
    }

    private function register_components(): void
    {
        $s = $this->services;

        $components = [
            new AdminMenu(),
            new QueuePage( $s['monitor'], $s['runs'], $s['logs'], $s['flows'], $s['events'] ),
            new SettingsPage( $s['suppressions'] ),
            new AboutPage(),
            new RestController( $s['flows'], $s['runs'], $s['logs'], $s['events'], $s['triggers'], $s['actions'], $s['preview'] ),
            new TrackingEndpoint( $s['events'], $s['suppressions'], $s['runs'] ),
            new Privacy( $s['carts'], $s['runs'], $s['suppressions'], $s['logs'] ),
            $s['dispatcher'],
            $s['scheduler'],
            $s['monitor'],
            $s['maintenance'],
            new RegistrationConsent(),
        ];

        if ( isset( $s['woocommerce'] ) ) {
            $components[] = $s['woocommerce'];
            $components[] = $s['cart_tracker'];
        }

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            $components[] = new Commands( $s['flows'], $s['runs'], $s['carts'], $s['suppressions'], $s['scheduler'], $s['maintenance'], $s['cart_tracker'] ?? null, $s['monitor'] );
        }

        foreach ( $components as $component ) {
            if ( method_exists( $component, 'register' ) ) {
                $component->register();
            }
        }
    }
}
