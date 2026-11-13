/**
 * MarketingBase checkout attribution bridge.
 *
 * Keeps the advertising click IDs and campaign (UTM) parameters from the
 * address of the page a visitor arrives on, together with that landing page and
 * its referrer, for the length of the browser session, so the order they place
 * later can be matched to the ad that brought them.
 *
 * The values live in sessionStorage and are mirrored into a session cookie.
 * The classic checkout receives them through hidden form fields this script
 * fills in. The block checkout has no form to put fields in, so the server
 * reads the cookie there instead.
 *
 * Settings arrive in window.marketingbaseBridge, printed by the plugin:
 *   keys   - the names to keep (gclid, fbclid, utm_source, ...)
 *   cookie - the name of the session cookie
 */
( function () {
	'use strict';

	var settings = window.marketingbaseBridge || {};
	var keys = settings.keys || [];
	var cookieName = settings.cookie || 'mb_attr';
	var storagePrefix = 'mb_';
	var maxLength = 500;

	/**
	 * Store this page's click IDs and UTM parameters, record the landing page
	 * on the first page of the visit, and refresh the cookie copy.
	 */
	function remember() {
		try {
			var query = new URLSearchParams( window.location.search );
			keys.forEach( function ( key ) {
				var value = query.get( key );
				if ( value ) {
					window.sessionStorage.setItem( storagePrefix + key, value );
				}
			} );

			if ( ! window.sessionStorage.getItem( storagePrefix + 'landing_url' ) ) {
				window.sessionStorage.setItem( storagePrefix + 'landing_url', window.location.href );
				window.sessionStorage.setItem( storagePrefix + 'referrer', document.referrer || '' );
			}

			var kept = {};
			keys.forEach( function ( key ) {
				var value = window.sessionStorage.getItem( storagePrefix + key );
				if ( value ) {
					kept[ key ] = String( value ).slice( 0, maxLength );
				}
			} );

			var cookie = cookieName + '=' + encodeURIComponent( JSON.stringify( kept ) ) + '; path=/; SameSite=Lax';
			if ( 'https:' === window.location.protocol ) {
				cookie += '; Secure';
			}
			document.cookie = cookie;
		} catch ( error ) {
			// Storage can be unavailable (private mode, blocked cookies). Nothing to keep then.
		}
	}

	/**
	 * Copy the kept values into the classic checkout's hidden fields.
	 */
	function fillCheckoutFields() {
		keys.forEach( function ( key ) {
			var field = document.querySelector( '[name="_mb_' + key + '"]' );
			if ( ! field ) {
				return;
			}
			try {
				field.value = window.sessionStorage.getItem( storagePrefix + key ) || '';
			} catch ( error ) {
				// Leave the field empty.
			}
		} );
	}

	remember();

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', fillCheckoutFields );
	} else {
		fillCheckoutFields();
	}

	// WooCommerce redraws the classic checkout form after each update.
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'updated_checkout', fillCheckoutFields );
	}
} )();
