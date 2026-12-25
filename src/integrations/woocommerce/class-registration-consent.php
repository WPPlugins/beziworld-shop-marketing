<?php
/**
 * Marketing consent given while creating an account.
 *
 * @package Beziworld\ShopMarketing
 */

declare(strict_types=1);

namespace Beziworld\ShopMarketing\Integrations\Woocommerce;

use Beziworld\ShopMarketing\Integrations\Core\UserRegisteredTrigger;
use Beziworld\ShopMarketing\Repositories\FlowRepository;
use Beziworld\ShopMarketing\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Asks for marketing consent when a visitor creates an account and stores the
 * answer, with proof, in the user's meta before the registration trigger reads
 * it.
 *
 * The checkbox is shown on the My Account registration form of WooCommerce and
 * on the WordPress registration form, only while an active flow uses the
 * registration trigger and the setting "registration_consent_required" is on.
 * An account created at checkout takes over the consent given there. Accounts
 * created in any other way, for example by the shop, have no consent.
 */
final class RegistrationConsent
{
    public const META        = '_bwsm_marketing_consent';
    public const AT_META     = '_bwsm_marketing_consent_at';
    public const LABEL_META  = '_bwsm_marketing_consent_label';
    public const SOURCE_META = '_bwsm_marketing_consent_source';

    public const SOURCE_ACCOUNT   = 'my_account';
    public const SOURCE_WORDPRESS = 'wp_registration';

    private const FIELD = 'bwsm_registration_consent';

    /**
     * Consent of the block checkout request being processed, or null.
     */
    private ?bool $block_consent = null;

    public function register(): void
    {
        if ( ! self::needed() ) {
            return;
        }

        add_action( 'woocommerce_register_form', [ $this, 'render_account_field' ], 15 );
        add_action( 'register_form', [ $this, 'render_wordpress_field' ] );
        add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ $this, 'remember_block_consent' ], 10, 2 );

        // Before the registration trigger, which runs at priority 20.
        add_action( 'user_register', [ $this, 'store' ], 10, 1 );
    }

    /**
     * Whether consent has to be asked for on the registration forms.
     */
    public static function needed(): bool
    {
        return (bool) Settings::get( 'registration_consent_required' ) && FlowRepository::is_trigger_active( UserRegisteredTrigger::KEY );
    }

    /**
     * The consent stored for a user: "yes" or "no".
     */
    public static function of_user( int $user_id ): string
    {
        return 'yes' === get_user_meta( $user_id, self::META, true ) ? 'yes' : 'no';
    }

    public function render_account_field(): void
    {
        echo '<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">'
            . '<label class="woocommerce-form__label woocommerce-form__label-for-checkbox">'
            . '<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox" name="' . esc_attr( self::FIELD ) . '" value="1"> '
            . '<span>' . esc_html( Settings::registration_consent_label() ) . '</span></label></p>';
    }

    public function render_wordpress_field(): void
    {
        echo '<p style="margin-bottom:16px;"><label><input type="checkbox" name="' . esc_attr( self::FIELD ) . '" value="1"> '
            . esc_html( Settings::registration_consent_label() ) . '</label></p>';
    }

    /**
     * Block checkout: note the choice sent with the order that is about to
     * create an account.
     *
     * @param mixed $customer
     * @param mixed $request
     */
    public function remember_block_consent( $customer, $request ): void
    {
        $fields = $request instanceof \WP_REST_Request ? $request->get_param( 'additional_fields' ) : null;

        $this->block_consent = is_array( $fields ) && ! empty( $fields[ OrderData::CONSENT_FIELD ] );
    }

    /**
     * Store the consent of a new user.
     *
     * @param int $user_id
     */
    public function store( $user_id ): void
    {
        [ $consent, $source, $label ] = $this->submitted_consent();

        if ( '' === $source ) {
            return;
        }

        update_user_meta( (int) $user_id, self::META, $consent ? 'yes' : 'no' );
        update_user_meta( (int) $user_id, self::AT_META, gmdate( 'Y-m-d H:i:s' ) );
        update_user_meta( (int) $user_id, self::LABEL_META, $label );
        update_user_meta( (int) $user_id, self::SOURCE_META, $source );
    }

    /**
     * The choice submitted with the current request.
     *
     * @return array{0: bool, 1: string, 2: string} Consent, source and the label shown; the source is empty when the account is not created by a visitor's form.
     */
    private function submitted_consent(): array
    {
        if ( null !== $this->block_consent ) {
            return [ $this->block_consent, OrderData::SOURCE_BLOCK, Settings::consent_label() ];
        }

        $verified = static function ( string $field, string $action ): bool {
            return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) && false !== wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ $field ] ) ), $action );
        };

        if ( $verified( 'woocommerce-register-nonce', 'woocommerce-register' ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the condition above.
            return [ ! empty( $_POST[ self::FIELD ] ), self::SOURCE_ACCOUNT, Settings::registration_consent_label() ];
        }

        if ( $verified( 'woocommerce-process-checkout-nonce', 'woocommerce-process_checkout' ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the condition above.
            return [ ! empty( $_POST[ CartTracker::CLASSIC_FIELD ] ), OrderData::SOURCE_CLASSIC, Settings::consent_label() ];
        }

        // The WordPress registration form has no nonce; it is open to every visitor and only its own page fires this action.
        if ( did_action( 'login_form_register' ) > 0 ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- See above.
            return [ ! empty( $_POST[ self::FIELD ] ), self::SOURCE_WORDPRESS, Settings::registration_consent_label() ];
        }

        return [ false, '', '' ];
    }
}
