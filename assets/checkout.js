/* Robo Call Pakistan for WooCommerce: saves the phone/email typed at checkout so the store can remind shoppers who
   leave without ordering. Works with the classic and the block checkout. Sends nothing until a valid phone or email
   is entered, and at most once every few seconds. */
( function () {
	'use strict';
	var C = window.RCWC_CHECKOUT;
	if ( ! C || ! window.fetch ) { return; }
	var last = '', timer = null;
	var val = function ( sels ) {
		for ( var i = 0; i < sels.length; i++ ) {
			var el = document.querySelector( sels[ i ] );
			if ( el && el.value ) { return el.value.trim(); }
		}
		return '';
	};
	var send = function () {
		var phone = val( [ '#billing_phone', '#billing-phone', '#shipping-phone', '#shipping_phone', 'input[autocomplete="tel"]' ] );
		var email = val( [ '#billing_email', '#email', 'input[type="email"]' ] );
		var digits = phone.replace( /\D/g, '' );
		if ( digits.length < 10 && email.indexOf( '@' ) < 1 ) { return; }
		var first = val( [ '#billing_first_name', '#billing-first_name', '#shipping-first_name', '#shipping_first_name' ] );
		var lastn = val( [ '#billing_last_name', '#billing-last_name', '#shipping-last_name', '#shipping_last_name' ] );
		var city = val( [ '#billing_city', '#billing-city', '#shipping-city', '#shipping_city' ] );
		var sig = [ digits, email, first, lastn, city ].join( '|' );
		if ( sig === last ) { return; }
		last = sig;
		var body = new FormData();
		body.append( 'action', 'rcwc_capture' );
		body.append( 'nonce', C.nonce );
		body.append( 'phone', phone );
		body.append( 'email', email );
		body.append( 'name', ( first + ' ' + lastn ).trim() );
		body.append( 'city', city );
		fetch( C.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).catch( function () {} );
	};
	var queue = function () {
		clearTimeout( timer );
		timer = setTimeout( send, 1500 );
	};
	document.addEventListener( 'change', queue, true );
	document.addEventListener( 'blur', function ( e ) {
		if ( e.target && e.target.tagName === 'INPUT' ) { queue(); }
	}, true );
}() );
