/**
 * Beziworld - Shop Marketing: cart capture on the classic checkout.
 *
 * Sends the billing email to the shop only after the shopper ticks the cart
 * reminder checkbox, and tells the shop to forget the cart when the box is
 * unticked. Nothing is sent to third parties.
 */
( function ( $, settings ) {
	'use strict';

	if ( ! settings || ! $ ) {
		return;
	}

	var timer = null;
	var lastPayload = '';

	function send() {
		var email = String( $( '#billing_email' ).val() || '' ).trim();
		var consent = $( '#' + settings.field ).is( ':checked' );
		var payload = JSON.stringify( [ email, consent ] );

		if ( payload === lastPayload ) {
			return;
		}
		lastPayload = payload;

		$.post( settings.url, {
			nonce: settings.nonce,
			email: email,
			first_name: String( $( '#billing_first_name' ).val() || '' ).trim(),
			consent: consent ? 1 : 0
		} );
	}

	function schedule() {
		window.clearTimeout( timer );
		timer = window.setTimeout( send, 800 );
	}

	$( document.body ).on( 'change', '#billing_email, #billing_first_name, #' + settings.field, schedule );
	$( document.body ).on( 'blur', '#billing_email', schedule );
} )( window.jQuery, window.bwsmCheckout );
