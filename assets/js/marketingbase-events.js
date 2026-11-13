/**
 * MarketingBase shopping events for WooCommerce.
 *
 * Passes the events the plugin prepared for this page to the MarketingBase
 * pixel: a product viewed, an item added to the cart, checkout started, a
 * search run. A purchase is never sent from here; MarketingBase takes orders
 * from the store itself, so a sale is counted once.
 *
 * Settings arrive in window.marketingbaseEvents, printed by the plugin:
 *   events      - [{ name, params, once? }] for this page
 *   fragmentKey - where add-to-cart events ride on WooCommerce's AJAX response
 *   checkout    - true on the checkout page
 */
( function () {
	'use strict';

	var settings = window.marketingbaseEvents || {};

	// The pixel loads asynchronously. Until it arrives, calls wait in a queue
	// that the pixel empties when it starts.
	window.lk = window.lk || function () {
		( window.lk.q = window.lk.q || [] ).push( arguments );
	};

	/**
	 * True the first time it is asked about a key in this browser session.
	 * Used so reloading a page does not repeat an event that happened once.
	 */
	function firstTime( key ) {
		try {
			if ( window.sessionStorage.getItem( key ) ) {
				return false;
			}
			window.sessionStorage.setItem( key, '1' );
		} catch ( error ) {
			// Without storage there is no way to tell; send the event.
		}
		return true;
	}

	function send( events ) {
		( events || [] ).forEach( function ( event ) {
			if ( ! event || ! event.name ) {
				return;
			}
			if ( event.once && ! firstTime( 'mb_ev_' + event.once ) ) {
				return;
			}
			window.lk( 'track', event.name, event.params || {} );
		} );
	}

	send( settings.events );

	// An item added with WooCommerce's AJAX button does not reload the page.
	// The plugin attaches the event to that request's response.
	if ( window.jQuery && settings.fragmentKey ) {
		window.jQuery( document.body ).on( 'added_to_cart', function ( domEvent, fragments ) {
			try {
				var payload = fragments && fragments[ settings.fragmentKey ];
				if ( payload ) {
					send( JSON.parse( payload ) );
				}
			} catch ( error ) {
				// A malformed payload is dropped; the cart itself is unaffected.
			}
		} );
	}

	if ( ! settings.checkout ) {
		return;
	}

	// At checkout, tell the pixel who the customer is, from the billing email
	// field. The pixel hashes the address in the browser and sends only the
	// hash. '#billing_email' is the classic checkout's field, '#email' the
	// block checkout's.
	var lastIdentified = '';

	function identify( value ) {
		var email = ( value || '' ).trim().toLowerCase();
		if ( email === lastIdentified || ! /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test( email ) ) {
			return;
		}
		lastIdentified = email;
		window.lk( 'identify', email );
	}

	function identifyFromForm() {
		var field = document.querySelector( '#billing_email, #email' );
		if ( field ) {
			identify( field.value );
		}
	}

	document.addEventListener( 'change', function ( domEvent ) {
		var target = domEvent.target;
		if ( target && ( 'billing_email' === target.id || 'email' === target.id ) ) {
			identify( target.value );
		}
	}, true );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', identifyFromForm );
	} else {
		identifyFromForm();
	}
} )();
