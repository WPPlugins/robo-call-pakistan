/* Robo Call Pakistan for WooCommerce — admin interactions (no dependencies). */
( function () {
	'use strict';
	var D = window.RCWC || { voices: [], senders: [], templates: [], statuses: {}, sources: {}, i18n: {} };
	var T = D.i18n || {};
	var $ = function ( s, r ) { return ( r || document ).querySelector( s ); };
	var $$ = function ( s, r ) { return Array.prototype.slice.call( ( r || document ).querySelectorAll( s ) ); };
	var esc = function ( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	};
	var voiceById = function ( id ) {
		for ( var i = 0; i < D.voices.length; i++ ) { if ( String( D.voices[ i ].id ) === String( id ) ) { return D.voices[ i ]; } }
		return null;
	};
	var tplById = function ( id ) {
		for ( var i = 0; i < D.templates.length; i++ ) { if ( String( D.templates[ i ].id ) === String( id ) ) { return D.templates[ i ]; } }
		return null;
	};
	var placeholders = function ( text ) {
		var out = [], m, re = /{{\s*([a-zA-Z0-9_.]+)\s*}}/g;
		while ( ( m = re.exec( text || '' ) ) ) { if ( out.indexOf( m[ 1 ] ) < 0 ) { out.push( m[ 1 ] ); } }
		return out;
	};
	var guess = function ( name, slot ) {
		var n = String( name || '' ).toLowerCase();
		if ( /amount|total|price/.test( n ) || slot === 'amount' ) { return 'order_total'; }
		if ( /order/.test( n ) ) { return 'order_number'; }
		if ( /store|brand|shop/.test( n ) || slot === 'text1' ) { return 'store_name'; }
		if ( /name/.test( n ) ) { return 'first_name'; }
		if ( /city/.test( n ) ) { return 'city'; }
		if ( /track|cn/.test( n ) ) { return 'tracking'; }
		if ( slot === 'text2' ) { return 'order_number'; }
		return '';
	};

	// ---------------------------------------------------------------- generic
	document.addEventListener( 'click', function ( e ) {
		var a = e.target.closest( '[data-confirm]' );
		if ( a && ! window.confirm( a.getAttribute( 'data-confirm' ) ) ) { e.preventDefault(); }
		var ins = e.target.closest( '[data-insert]' );
		if ( ins ) {
			var ta = ins.closest( '.rcwc-field' ).querySelector( 'textarea' );
			if ( ta ) {
				var p = ta.selectionStart || ta.value.length;
				ta.value = ta.value.slice( 0, p ) + ins.getAttribute( 'data-insert' ) + ta.value.slice( p );
				ta.dispatchEvent( new Event( 'input' ) );
				ta.focus();
			}
		}
	} );

	document.addEventListener( 'change', function ( e ) {
		if ( e.target.matches && e.target.matches( '[data-rcwc-checkall]' ) ) {
			$$( 'input[name="ids[]"]' ).forEach( function ( c ) { c.checked = e.target.checked; } );
		}
	} );

	$$( 'select[data-rcwc-toggle]' ).forEach( function ( sel ) {
		var name = sel.getAttribute( 'data-rcwc-toggle' );
		var apply = function () {
			$$( '[data-rcwc-show^="' + name + ':"]' ).forEach( function ( el ) {
				el.hidden = el.getAttribute( 'data-rcwc-show' ) !== name + ':' + sel.value;
			} );
		};
		sel.addEventListener( 'change', apply );
		apply();
	} );

	// SMS counter: GSM-7 (160 / 153) or Unicode (70 / 67)
	var gsm = /^[@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&'()*+,\-./0-9:;<=>?¡A-ZÄÖÑÜ§¿a-zäöñüà^{}\\[~\]|€]*$/;
	var smsCount = function ( text ) {
		var uni = ! gsm.test( text );
		var len = text.length;
		if ( ! uni ) { len += ( text.match( /[\^{}\\[~\]|€]/g ) || [] ).length; }
		var single = uni ? 70 : 160, multi = uni ? 67 : 153;
		return { len: text.length, segs: len === 0 ? 0 : ( len <= single ? 1 : Math.ceil( len / multi ) ), uni: uni };
	};
	$$( 'textarea[data-rcwc-counter]' ).forEach( function ( ta ) {
		var c = document.createElement( 'div' );
		c.className = 'rcwc-counter';
		c.setAttribute( 'aria-live', 'polite' );
		ta.insertAdjacentElement( 'afterend', c );
		var upd = function () {
			var r = smsCount( ta.value );
			c.textContent = r.len + ' ' + ( T.chars || 'characters' ) + ' · ' + r.segs + ' ' + ( T.segments || 'SMS' ) + ( r.uni ? ' · Unicode (Urdu)' : '' ) + ( /{{/.test( ta.value ) ? ' · ±' : '' );
			c.classList.toggle( 'is-over', r.segs > 6 );
		};
		ta.addEventListener( 'input', upd );
		upd();
	} );

	// drop zone
	$$( '[data-rcwc-drop]' ).forEach( function ( z ) {
		var input = $( 'input[type=file]', z ), label = $( '[data-rcwc-filename]', z );
		[ 'dragenter', 'dragover' ].forEach( function ( ev ) { z.addEventListener( ev, function () { z.classList.add( 'is-over' ); } ); } );
		[ 'dragleave', 'drop' ].forEach( function ( ev ) { z.addEventListener( ev, function () { z.classList.remove( 'is-over' ); } ); } );
		input.addEventListener( 'change', function () { if ( input.files[ 0 ] ) { label.textContent = input.files[ 0 ].name; } } );
	} );

	// "+ Create a new status…" in any call-result action select
	document.addEventListener( 'change', function ( e ) {
		var sel = e.target;
		if ( ! sel.matches || ! sel.matches( 'select[data-rcwc-action]' ) || sel.value !== '__new' ) { return; }
		var prev = sel.getAttribute( 'data-prev' ) || '';
		var name = window.prompt( T.newStatusPrompt || 'Name of the new order status (e.g. Call Later):' );
		if ( ! name || ! name.trim() ) { sel.value = prev; return; }
		var body = new FormData();
		body.append( 'action', 'rcwc_create_status' ); body.append( 'nonce', D.nonce ); body.append( 'label', name.trim() );
		fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) { return r.json(); } ).then( function ( j ) {
			if ( ! j || ! j.success ) { window.alert( ( j && j.data && j.data.message ) || 'Could not create the status.' ); sel.value = prev; return; }
			D.statuses[ j.data.slug ] = j.data.label;
			$$( 'select[data-rcwc-action]' ).forEach( function ( s2 ) {
				if ( ! s2.querySelector( 'option[value="status:' + j.data.slug + '"]' ) ) {
					var o = document.createElement( 'option' ); o.value = 'status:' + j.data.slug; o.textContent = j.data.label;
					( s2.querySelector( 'optgroup' ) || s2 ).appendChild( o );
				}
			} );
			sel.value = 'status:' + j.data.slug;
			sel.setAttribute( 'data-prev', sel.value );
		} ).catch( function () { sel.value = prev; } );
	} );
	document.addEventListener( 'focusin', function ( e ) { if ( e.target.matches && e.target.matches( 'select[data-rcwc-action]' ) ) { e.target.setAttribute( 'data-prev', e.target.value ); } } );

	// ---------------------------------------------------------------- rule editor
	var form = $( '.rcwc-editor' );
	if ( form ) {
		var rule = {};
		try { rule = JSON.parse( form.getAttribute( 'data-rule' ) || '{}' ); } catch ( err ) { rule = {}; }
		rule.call = rule.call || {};
		rule.sms = rule.sms || {};
		var savedVars = rule.call.vars || {}, savedKeys = rule.call.keys || {};
		var voiceSel = $( '[data-rcwc-voice]', form );
		var sourceOptions = function ( selected ) {
			var h = '<option value="">' + esc( T.none || '—' ) + '</option>';
			Object.keys( D.sources ).forEach( function ( k ) {
				h += '<option value="' + esc( k ) + '"' + ( k === selected ? ' selected' : '' ) + '>' + esc( D.sources[ k ] ) + '</option>';
			} );
			return h;
		};
		var statusOptions = function ( selected ) {
			var h = '<option value="">' + esc( T.none ) + '</option><option value="note"' + ( selected === 'note' ? ' selected' : '' ) + '>' + esc( T.note ) + '</option><optgroup label="' + esc( T.moveTo ) + '">';
			Object.keys( D.statuses ).forEach( function ( k ) {
				if ( k === 'checkout-draft' ) { return; }
				h += '<option value="status:' + esc( k ) + '"' + ( selected === 'status:' + k ? ' selected' : '' ) + '>' + esc( D.statuses[ k ] ) + '</option>';
			} );
			return h + '</optgroup><option value="__new">+ ' + esc( T.newStatus || 'Create a new status…' ) + '</option>';
		};
		var renderVoice = function () {
			var v = voiceById( voiceSel.value ), vars = $( '[data-rcwc-vars]', form ), keys = $( '[data-rcwc-keys]', form ), info = $( '[data-rcwc-voiceinfo]', form );
			if ( ! v ) { vars.innerHTML = ''; keys.innerHTML = ''; info.hidden = true; return; }
			info.hidden = false;
			info.innerHTML = ( v.script ? '<q>' + esc( v.script ) + '</q><br>' : '' ) + '<span class="rcwc-muted">' + esc( v.purpose === 'marketing' ? 'Marketing' : 'Transactional' ) + ' · ' + esc( v.units_per_call ) + ' unit(s) per answered call</span>';
			var hv = '';
			( v.variables || [] ).forEach( function ( x ) {
				var saved = savedVars[ x.name ] || {};
				var src = saved.source || guess( x.name, x.slot );
				var base = 'rule[call][vars][' + esc( x.name ) + ']';
				hv += '<div class="rcwc-maprow"><div class="rcwc-maprow__label">' + esc( x.label || x.name ) + ( x.required ? ' <span class="rcwc-badge rcwc-badge--amber">' + esc( T.required ) + '</span>' : '' ) + '<small>{{' + esc( x.name ) + '}}' + ( x.slot ? ' · ' + esc( x.slot ) : '' ) + '</small></div>' +
					'<select name="' + base + '[source]" data-src aria-label="' + esc( x.label || x.name ) + '">' + sourceOptions( src ) + '</select>' +
					'<input type="text" name="' + base + '[value]" value="' + esc( saved.value || '' ) + '" placeholder="' + ( src === 'meta' ? '_meta_key' : '' ) + '" data-val' + ( src === 'text' || src === 'meta' ? '' : ' hidden' ) + '></div>';
			} );
			vars.innerHTML = hv || '<p class="rcwc-muted">' + esc( T.noVars ) + '</p>';
			var hk = '';
			( v.keypresses || [] ).forEach( function ( k ) {
				var has = function ( st ) { return Object.prototype.hasOwnProperty.call( D.statuses, st ); };
				var cur = Object.prototype.hasOwnProperty.call( savedKeys, k.key ) ? savedKeys[ k.key ] : ( /cancel/i.test( k.label ) ? 'status:' + ( has( 'rcpk-cancelled' ) ? 'rcpk-cancelled' : 'cancelled' ) : ( /confirm|yes/i.test( k.label ) ? 'status:' + ( has( 'rcpk-confirmed' ) ? 'rcpk-confirmed' : 'processing' ) : ( /call ?back|later/i.test( k.label ) && has( 'rcpk-callback' ) ? 'status:rcpk-callback' : '' ) ) );
				hk += '<div class="rcwc-maprow"><div class="rcwc-maprow__label"><span class="rcwc-key">' + esc( k.key ) + '</span>' + esc( k.label ) + '</div>' +
					'<select name="rule[call][keys][' + esc( k.key ) + ']" data-rcwc-action aria-label="' + esc( k.label ) + '">' + statusOptions( cur ) + '</select><span></span></div>';
			} );
			keys.innerHTML = hk || '<p class="rcwc-muted">' + esc( T.noKeys ) + '</p>';
		};
		form.addEventListener( 'change', function ( e ) {
			if ( e.target.matches( '[data-src]' ) ) {
				var val = e.target.parentNode.querySelector( '[data-val]' );
				val.hidden = ! ( e.target.value === 'text' || e.target.value === 'meta' );
				val.placeholder = e.target.value === 'meta' ? '_meta_key' : '';
			}
			summary();
		} );
		if ( voiceSel ) { voiceSel.addEventListener( 'change', renderVoice ); renderVoice(); }

		$$( '[data-rcwc-section]', form ).forEach( function ( cb ) {
			var apply = function () { cb.closest( '.rcwc-channel' ).classList.toggle( 'is-disabled', ! cb.checked ); };
			cb.addEventListener( 'change', apply );
			apply();
		} );

		var senderSel = $( '[data-rcwc-sender]', form ), tplSel = $( '[data-rcwc-template]', form );
		var renderSms = function () {
			var purpose = ( senderSel.value.split( '|' )[ 0 ] ) || 'transactional';
			$$( '[data-rcwc-sms]', form ).forEach( function ( el ) { el.hidden = el.getAttribute( 'data-rcwc-sms' ) !== purpose; } );
			var t = tplById( tplSel.value ), pv = $( '[data-rcwc-tplpreview]', form );
			if ( t && purpose === 'transactional' ) {
				var ph = placeholders( t.body );
				pv.innerHTML = '<div class="rcwc-bubble">' + esc( t.body ) + '</div>' + ( ph.length ? '<p class="rcwc-muted rcwc-small">' + ph.map( function ( p ) { return '<code>{{' + esc( p ) + '}}</code>'; } ).join( ' ' ) + '</p>' : '' );
			} else {
				pv.innerHTML = '';
			}
		};
		if ( senderSel ) { senderSel.addEventListener( 'change', renderSms ); tplSel.addEventListener( 'change', renderSms ); renderSms(); }

		var summary = function () {
			var el = $( '[data-rcwc-summary]', form );
			if ( ! el ) { return; }
			var trig = $( '[name="rule[trigger]"]', form ), parts = [];
			var call = $( '[name="rule[call][enabled]"]', form ), sms = $( '[name="rule[sms][enabled]"]', form );
			var v = voiceById( voiceSel.value );
			if ( call.checked ) { parts.push( 'Call' + ( v ? ' “' + v.name + '”' : '' ) ); }
			if ( sms.checked && senderSel.value ) { parts.push( 'SMS from ' + senderSel.value.split( '|' )[ 1 ] ); }
			el.textContent = trig.options[ trig.selectedIndex ].text + ' → ' + ( parts.join( ' + ' ) || '—' );
		};
		summary();
	}

	// ---------------------------------------------------------------- test status poll
	var live = $( '[data-rcwc-test]' );
	if ( live && live.getAttribute( 'data-rcwc-test' ) !== '0' ) {
		var tries = 0;
		var poll = function () {
			tries++;
			var url = D.ajax + '?action=rcwc_test_status&nonce=' + encodeURIComponent( D.nonce ) + '&id=' + encodeURIComponent( live.getAttribute( 'data-rcwc-test' ) );
			fetch( url, { credentials: 'same-origin' } ).then( function ( r ) { return r.json(); } ).then( function ( j ) {
				if ( j && j.success ) {
					$( '[data-rcwc-test-text]', live ).innerHTML = j.data.html;
					if ( j.data.done ) { live.classList.add( 'is-done' ); return; }
				}
				if ( tries < 40 ) { setTimeout( poll, 6000 ); }
			} ).catch( function () { if ( tries < 40 ) { setTimeout( poll, 8000 ); } } );
		};
		setTimeout( poll, 4000 );
	}

	// ---------------------------------------------------------------- bulk send
	var bulk = $( '.rcwc-bulk' );
	if ( bulk ) {
		var cfg = JSON.parse( bulk.getAttribute( 'data-bulk' ) );
		var colOptions = function ( selected, withText ) {
			var h = '<option value="">—</option>';
			cfg.headers.forEach( function ( c ) { h += '<option value="' + esc( c ) + '"' + ( c === selected ? ' selected' : '' ) + '>' + esc( c ) + '</option>'; } );
			if ( withText ) { h += '<option value="__text"' + ( selected === '__text' ? ' selected' : '' ) + '>' + esc( D.sources.text || 'Fixed text…' ) + '</option>'; }
			return h;
		};
		var bestCol = function ( name ) {
			var n = String( name ).toLowerCase().replace( /[^a-z0-9]/g, '' ), norm = function ( h ) { return h.toLowerCase().replace( /[^a-z0-9]/g, '' ); };
			var hit = cfg.headers.filter( function ( h ) { return norm( h ) === n; } )[ 0 ] || ( n.length > 3 ? cfg.headers.filter( function ( h ) { return norm( h ).indexOf( n ) >= 0; } )[ 0 ] : '' );
			if ( hit ) { return hit; }
			if ( /store|brand|shop/.test( n ) ) { return ''; }
			if ( /amount|total|price/.test( n ) ) { return cfg.headers.filter( function ( h ) { return /amount|total|price/i.test( h ); } )[ 0 ] || ''; }
			if ( /order/.test( n ) ) { return cfg.headers.filter( function ( h ) { return /order|ref|invoice/i.test( h ); } )[ 0 ] || ''; }
			if ( /name/.test( n ) ) { return cfg.headers.filter( function ( h ) { return /name/i.test( h ); } )[ 0 ] || ''; }
			return '';
		};
		var mapRow = function ( key, label, attr ) {
			var col = bestCol( key ), text = '';
			if ( ! col && /store|brand|shop/i.test( key ) ) { col = '__text'; text = cfg.store || ''; } // store name: same for every row
			return '<div class="rcwc-maprow" ' + attr + '="' + esc( key ) + '"><div class="rcwc-maprow__label">' + esc( label ) + '<small>{{' + esc( key ) + '}}</small></div><select data-col aria-label="' + esc( label ) + '">' + colOptions( col, true ) + '</select><input type="text" data-text value="' + esc( text ) + '" aria-label="' + esc( label ) + '"' + ( col === '__text' ? '' : ' hidden' ) + '></div>';
		};
		var chan = function () { return ( $( '[data-rcwc-bulkchan]:checked', bulk ) || {} ).value || 'call'; };
		var get = function ( k ) { var el = $( '[data-b="' + k + '"]', bulk ); return el ? el.value : ''; };
		var renderChan = function () {
			$( '[data-bulk-call]', bulk ).hidden = chan() !== 'call';
			$( '[data-bulk-sms]', bulk ).hidden = chan() !== 'sms';
			reset();
		};
		var renderVoiceVars = function () {
			var v = voiceById( get( 'voice' ) ), box = $( '[data-bulk-vars]', bulk ), h = '';
			( v ? v.variables : [] ).forEach( function ( x ) { h += mapRow( x.name, ( x.label || x.name ) + ( x.required ? ' *' : '' ), 'data-var' ); } );
			box.innerHTML = h;
			reset();
		};
		var renderSender = function () {
			var p = get( 'sender' ).split( '|' )[ 0 ];
			$( '[data-bulk-tpl]', bulk ).hidden = p !== 'transactional';
			$( '[data-bulk-body]', bulk ).hidden = p === 'transactional';
			renderTplVars();
		};
		var renderTplVars = function () {
			var box = $( '[data-bulk-tplvars]', bulk ), t = tplById( get( 'template' ) ), p = get( 'sender' ).split( '|' )[ 0 ];
			if ( p !== 'transactional' || ! t ) { box.hidden = true; box.innerHTML = ''; reset(); return; }
			var h = '<div class="rcwc-bubble">' + esc( t.body ) + '</div>';
			placeholders( t.body ).forEach( function ( ph ) { h += mapRow( ph, ph, 'data-tvar' ); } );
			box.innerHTML = h;
			box.hidden = false;
			reset();
		};
		bulk.addEventListener( 'change', function ( e ) {
			if ( e.target.matches( '[data-col]' ) ) {
				e.target.parentNode.querySelector( '[data-text]' ).hidden = e.target.value !== '__text';
			}
			if ( e.target.matches( '[data-rcwc-bulkchan]' ) ) { renderChan(); } else if ( e.target.matches( '[data-b="voice"]' ) ) { renderVoiceVars(); } else if ( e.target.matches( '[data-b="sender"]' ) ) { renderSender(); } else if ( e.target.matches( '[data-b="template"]' ) ) { renderTplVars(); } else { reset(); }
		} );
		bulk.addEventListener( 'input', function ( e ) { if ( e.target.matches( 'textarea,[data-text]' ) ) { reset(); } } );
		var collect = function ( attr ) {
			var out = {};
			$$( '[' + attr + ']', bulk ).forEach( function ( row ) {
				var sel = $( '[data-col]', row ), txt = $( '[data-text]', row );
				out[ row.getAttribute( attr ) ] = sel.value === '__text' ? { text: txt.value } : { col: sel.value };
			} );
			return out;
		};
		var config = function () {
			return { channel: chan(), phone: get( 'phone' ), ref: get( 'ref' ), voice: get( 'voice' ), retries: get( 'retries' ), vars: collect( 'data-var' ), sender: get( 'sender' ), template: get( 'template' ), body: get( 'body' ), tplvars: collect( 'data-tvar' ) };
		};
		var result = $( '[data-bulk-result]', bulk ), sendBtn = $( '[data-bulk-go="send"]', bulk ), dryBtn = $( '[data-bulk-go="dry"]', bulk ), prog = $( '[data-bulk-progress]', bulk );
		var checked = false;
		function reset() {
			if ( checked ) { checked = false; sendBtn.disabled = true; result.innerHTML = '<p class="rcwc-muted">' + esc( 'Settings changed: check the list again.' ) + '</p>'; }
		}
		// Settings go as normal form fields (cfg[phone], cfg[vars][name][col], ...) so the server sanitizes each one.
		var addFields = function ( fd, prefix, obj ) {
			Object.keys( obj ).forEach( function ( k ) {
				var v = obj[ k ], key = prefix + '[' + k + ']';
				if ( v && typeof v === 'object' ) { addFields( fd, key, v ); } else { fd.append( key, v === null || v === undefined ? '' : v ); }
			} );
		};
		var post = function ( mode, chunk ) {
			var body = new FormData();
			body.append( 'action', 'rcwc_bulk_run' );
			body.append( 'nonce', D.nonce );
			body.append( 'mode', mode );
			body.append( 'chunk', chunk );
			addFields( body, 'cfg', config() );
			return fetch( D.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) { return r.json(); } );
		};
		var show = function ( agg, mode ) {
			var unit = chan() === 'call' ? 'call units' : 'SMS';
			var h = '<dl><dt>' + ( mode === 'dry' ? 'Ready to send' : 'Sent' ) + '</dt><dd>' + agg.accepted + '</dd>' +
				'<dt>Already sent before</dt><dd>' + agg.duplicates + '</dd><dt>Skipped (invalid)</dt><dd>' + agg.skipped + '</dd>' +
				'<dt>' + ( mode === 'dry' ? 'Max ' : 'Reserved ' ) + unit + '</dt><dd>' + agg.units + '</dd>' +
				( agg.available !== null ? '<dt>Balance</dt><dd>' + agg.available + '</dd>' : '' ) + '</dl>';
			if ( mode === 'dry' && agg.available !== null && agg.available < agg.units ) {
				h += '<div class="rcwc-alert rcwc-alert--warning">Not enough balance for the whole list. Top up first, or nothing is sent for a part that does not fit.</div>';
			}
			if ( mode === 'dry' && chan() === 'call' ) { h += '<p class="rcwc-muted rcwc-small">Calls are charged only when answered; this is the most it can use.</p>'; }
			if ( agg.errors.length ) {
				h += '<ul class="rcwc-errlist">' + agg.errors.slice( 0, 100 ).map( function ( e ) { return '<li>Row ' + e.row + ( e.number ? ' (' + esc( e.number ) + ')' : '' ) + ': ' + esc( e.error ) + '</li>'; } ).join( '' ) + '</ul>';
			}
			if ( mode === 'send' && agg.batches.length ) { h += '<div class="rcwc-alert rcwc-alert--success">Queued. Follow the results in Activity.</div>'; }
			result.innerHTML = h;
		};
		var go = function ( mode ) {
			if ( mode === 'send' && ! window.confirm( T.confirmBulk ) ) { return; }
			var chunks = Math.max( 1, Math.ceil( cfg.count / cfg.chunk ) ), i = 0;
			var agg = { accepted: 0, duplicates: 0, skipped: 0, units: 0, available: null, errors: [], batches: [] };
			dryBtn.disabled = sendBtn.disabled = true;
			prog.hidden = false;
			$( 'span', prog ).style.width = '2%';
			result.innerHTML = '<p class="rcwc-muted">' + esc( T.working ) + '</p>';
			var next = function () {
				if ( i >= chunks ) {
					prog.hidden = true;
					dryBtn.disabled = false;
					show( agg, mode );
					checked = mode === 'dry' && agg.accepted > 0;
					sendBtn.disabled = ! checked;
					return;
				}
				post( mode, i ).then( function ( j ) {
					if ( ! j || ! j.success ) {
						prog.hidden = true;
						dryBtn.disabled = false;
						var msg = j && j.data && j.data.message ? j.data.message : 'Request failed.';
						result.innerHTML = ( agg.accepted && mode === 'send' ? '<p>' + agg.accepted + ' sent before the error.</p>' : '' ) + '<div class="rcwc-alert rcwc-alert--error">' + esc( msg ) + '</div>';
						return;
					}
					var d = j.data;
					agg.accepted += d.accepted; agg.duplicates += d.duplicates; agg.skipped += d.skipped; agg.units += d.units;
					if ( d.available !== null ) { agg.available = d.available; }
					agg.errors = agg.errors.concat( d.errors );
					if ( d.batch_id ) { agg.batches.push( d.batch_id ); }
					i++;
					$( 'span', prog ).style.width = Math.round( 100 * i / chunks ) + '%';
					next();
				} ).catch( function () {
					prog.hidden = true;
					dryBtn.disabled = false;
					result.innerHTML = '<div class="rcwc-alert rcwc-alert--error">Network error. Nothing more was sent; check Activity before trying again.</div>';
				} );
			};
			next();
		};
		dryBtn.addEventListener( 'click', function () { go( 'dry' ); } );
		sendBtn.addEventListener( 'click', function () { go( 'send' ); } );
		renderChan();
	}
}() );
