/* Robo Call Pakistan: checkout phone verification (OTP). Works with the classic and the block checkout.
   The code is created, sent and checked by the platform; this script only asks for it and shows the result. */
( function () {
	'use strict';
	var C = window.RCWC_OTP;
	if ( ! C || ! window.fetch ) { return; }
	var T = C.i18n, box = null, state = { verified: C.verified || '', sentTo: '', timer: null, unavailable: '' };

	var digits = function ( v ) { return String( v || '' ).replace( /\D/g, '' ); };
	var norm = function ( v ) {
		var d = digits( v );
		if ( d.indexOf( '0092' ) === 0 ) { d = d.slice( 2 ); }
		if ( d.length === 12 && d.indexOf( '92' ) === 0 ) { return d; }
		if ( d.length === 11 && d.charAt( 0 ) === '0' ) { return '92' + d.slice( 1 ); }
		if ( d.length === 10 && d.charAt( 0 ) === '3' ) { return '92' + d; }
		return '';
	};
	var phoneInput = function () {
		return document.querySelector( '#billing_phone' ) || document.querySelector( '#billing-phone' ) || document.querySelector( '#shipping-phone' ) || document.querySelector( '.wc-block-checkout input[autocomplete="tel"]' );
	};
	var payment = function () {
		var el = document.querySelector( 'input[name="payment_method"]:checked' ) || document.querySelector( 'input[name="radio-control-wc-payment-method-options"]:checked' );
		return el ? el.value : '';
	};
	var needed = function () { return C.mode === 'all' || ( C.mode === 'cod' && payment() === 'cod' ); };
	var el = function ( tag, cls, text ) { var e = document.createElement( tag ); if ( cls ) { e.className = cls; } if ( text ) { e.textContent = text; } return e; };

	var post = function ( action, data ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', C.nonce );
		Object.keys( data ).forEach( function ( k ) { body.append( k, data[ k ] ); } );
		return fetch( C.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json().catch( function () { return { success: false, data: { message: T.error } }; } );
		} ).catch( function () { return { success: false, data: { message: T.error } }; } );
	};

	var build = function () {
		box = el( 'div', 'rcwc-otp' );
		box.setAttribute( 'role', 'group' );
		box.setAttribute( 'aria-labelledby', 'rcwc-otp-title' );
		var title = el( 'p', 'rcwc-otp__title', T.title ); title.id = 'rcwc-otp-title';
		var hint = el( 'p', 'rcwc-otp__hint', T.hint );
		var row = el( 'div', 'rcwc-otp__row' );
		var send = el( 'button', 'rcwc-otp__btn button', T.send ); send.type = 'button';
		var code = el( 'input', 'rcwc-otp__code input-text' );
		code.type = 'text'; code.inputMode = 'numeric'; code.autocomplete = 'one-time-code'; code.maxLength = C.length || 6;
		code.placeholder = T.code; code.setAttribute( 'aria-label', T.code ); code.hidden = true;
		var verify = el( 'button', 'rcwc-otp__btn button alt', T.verify ); verify.type = 'button'; verify.hidden = true;
		var msg = el( 'p', 'rcwc-otp__msg' ); msg.setAttribute( 'role', 'status' ); msg.setAttribute( 'aria-live', 'polite' );
		row.appendChild( code ); row.appendChild( verify ); row.appendChild( send );
		box.appendChild( title ); box.appendChild( hint ); box.appendChild( row ); box.appendChild( msg );
		box._ = { send: send, code: code, verify: verify, msg: msg, hint: hint, row: row };

		send.addEventListener( 'click', function () {
			var p = phoneInput();
			if ( ! p || ! norm( p.value ) ) { say( T.nophone, true ); if ( p ) { p.focus(); } return; }
			send.disabled = true; send.textContent = T.sending; say( '' );
			post( 'rcwc_otp_send', { phone: p.value } ).then( function ( r ) {
				send.textContent = T.resend;
				var d = r.data || {};
				if ( r.success && d.unavailable ) { state.unavailable = norm( p.value ); say( d.message, false ); send.disabled = false; render(); return; }
				if ( ! r.success ) { say( d.message || T.error, true ); cooldown( send, d.retry_after || 0 ); return; }
				state.sentTo = norm( p.value ); tried = '';
				code.hidden = false; verify.hidden = false; code.value = ''; code.focus();
				say( T.sent.replace( '%s', d.phone ), false );
				cooldown( send, d.resend_after || 60 );
			} );
		} );
		var busy = false, tried = '';
		var doVerify = function () {
			var v = digits( code.value );
			if ( v.length < 4 ) { say( T.code, true ); code.focus(); return; }
			if ( busy || v === tried ) { return; } // auto-submit + click must not use two tries on the same code
			busy = true; tried = v;
			verify.disabled = true; verify.textContent = T.checking;
			post( 'rcwc_otp_verify', { code: v } ).then( function ( r ) {
				busy = false;
				verify.disabled = false; verify.textContent = T.verify;
				var d = r.data || {};
				if ( r.success ) { state.verified = state.sentTo; render(); return; }
				say( d.message || T.error, true );
				if ( d.new_code ) { code.hidden = true; verify.hidden = true; tried = ''; }
				code.select();
			} );
		};
		verify.addEventListener( 'click', doVerify );
		code.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { e.preventDefault(); doVerify(); } } );
		code.addEventListener( 'input', function () { if ( digits( code.value ).length >= ( C.length || 6 ) ) { doVerify(); } } );
	};

	var say = function ( text, bad ) {
		if ( ! box ) { return; }
		box._.msg.textContent = text || '';
		box._.msg.className = 'rcwc-otp__msg' + ( bad ? ' is-error' : '' );
	};
	var cooldown = function ( btn, secs ) {
		clearInterval( state.timer );
		if ( ! secs ) { btn.disabled = false; return; }
		var left = secs;
		btn.disabled = true;
		btn.textContent = T.wait.replace( '%s', left );
		state.timer = setInterval( function () {
			left--;
			if ( left <= 0 ) { clearInterval( state.timer ); btn.disabled = false; btn.textContent = T.resend; return; }
			btn.textContent = T.wait.replace( '%s', left );
		}, 1000 );
	};

	var place = function () {
		var p = phoneInput();
		if ( ! p ) { return false; }
		if ( ! box ) { build(); }
		var slot = document.getElementById( 'rcwc-otp-slot' );
		var anchor = p.closest( '.form-row, .wc-block-components-text-input, .wc-block-components-address-form__phone' ) || p.parentNode;
		var target = slot || anchor;
		if ( slot ) { if ( box.parentNode !== slot ) { slot.appendChild( box ); } }
		else if ( box.previousSibling !== target ) { target.parentNode.insertBefore( box, target.nextSibling ); }
		return true;
	};

	var render = function () {
		if ( ! place() ) { return; }
		var p = phoneInput(), current = p ? norm( p.value ) : '';
		box.hidden = ! needed();
		if ( state.verified && current && state.verified === current ) {
			box.classList.add( 'is-verified' );
			box._.hint.textContent = '✓ ' + T.ok;
			box._.row.hidden = true;
			say( '' );
		} else if ( state.unavailable && state.unavailable === current ) {
			box._.row.hidden = true;
		} else {
			box.classList.remove( 'is-verified' );
			box._.hint.textContent = T.hint;
			box._.row.hidden = false;
		}
	};

	document.addEventListener( 'change', function ( e ) {
		var t = e.target;
		if ( t && ( t.name === 'payment_method' || t.name === 'radio-control-wc-payment-method-options' || t === phoneInput() ) ) { render(); }
	}, true );
	document.addEventListener( 'input', function ( e ) { if ( e.target === phoneInput() ) { render(); } }, true );
	if ( window.jQuery ) { window.jQuery( document.body ).on( 'updated_checkout payment_method_selected', render ); }
	// block checkout renders later and re-renders: keep the box in place
	var mo = new MutationObserver( function () { if ( ! box || ! document.body.contains( box ) ) { render(); } } );
	mo.observe( document.body, { childList: true, subtree: true } );
	render();
} )();
