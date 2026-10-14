<?php
/**
 * WordPress core integration provider.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Core;

use Beziworld\ShopMarketing\Email\Mailer;
use Beziworld\ShopMarketing\Engine\ActionRegistry;
use Beziworld\ShopMarketing\Engine\TriggerRegistry;
use Beziworld\ShopMarketing\Repositories\DatastoreRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Registers the always-available WordPress triggers and actions.
 */
final class CoreIntegration
{
    private DatastoreRepository $store;

    private Mailer $mailer;

    public function __construct( DatastoreRepository $store, Mailer $mailer )
    {
        $this->store  = $store;
        $this->mailer = $mailer;
    }

    public function provide( TriggerRegistry $triggers, ActionRegistry $actions ): void
    {
        $triggers->add( new UserRegisteredTrigger() );
        $triggers->add( new PostPublishedTrigger() );

        $actions->add( new SendEmailAction( $this->mailer ) );
        $actions->add( new SetDatastoreAction( $this->store ) );
    }
}
