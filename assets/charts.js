/* Robo Call Pakistan: dashboard charts (dependency-free SVG). Every chart has a hover/focus tooltip, a legend for
   multi-series data and a "Table" view, so no value depends on color or hovering alone. */
( function () {
	'use strict';
	var root = document.querySelector( '[data-rcwc-dash]' );
	if ( ! root || ! window.RCWC ) { return; }
	var D = window.RCWC;
	var NS = 'http://www.w3.org/2000/svg';
	// fixed entity → color (categorical slots 1–4, validated order); the same entity keeps its color in every chart
	var SERIES = [
		{ key: 'confirmed', label: 'Confirmed (key press)', color: '#2a78d6' },
		{ key: 'cancelled', label: 'Cancelled (key press)', color: '#eb6834' },
		{ key: 'no_key', label: 'Answered, no decision', color: '#1baf7a' },
		{ key: 'not_reached', label: 'Not reached', color: '#eda100' }
	];
	var tip = document.createElement( 'div' );
	tip.className = 'rcwc-tip';
	tip.setAttribute( 'role', 'status' );
	tip.hidden = true;
	document.body.appendChild( tip );

	var el = function ( name, attrs, parent ) {
		var n = document.createElementNS( NS, name );
		Object.keys( attrs || {} ).forEach( function ( k ) { n.setAttribute( k, attrs[ k ] ); } );
		if ( parent ) { parent.appendChild( n ); }
		return n;
	};
	var fmt = function ( n ) { return Number( n || 0 ).toLocaleString(); };
	var money = function ( n, cur ) { return ( cur || '' ) + ' ' + Math.round( n || 0 ).toLocaleString(); };
	var day = function ( iso, long ) {
		var d = new Date( iso + 'T00:00:00' );
		return d.toLocaleDateString( undefined, long ? { weekday: 'short', day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short' } );
	};
	var showTip = function ( evt, title, rows ) {
		tip.textContent = '';
		var h = document.createElement( 'div' );
		h.className = 'rcwc-tip__title';
		h.textContent = title;
		tip.appendChild( h );
		rows.forEach( function ( r ) {
			var line = document.createElement( 'div' );
			line.className = 'rcwc-tip__row';
			if ( r.color ) {
				var sw = document.createElement( 'span' );
				sw.className = 'rcwc-tip__sw';
				sw.style.background = r.color;
				line.appendChild( sw );
			}
			var v = document.createElement( 'strong' );
			v.textContent = r.value;
			line.appendChild( v );
			line.appendChild( document.createTextNode( ' ' + r.label ) );
			tip.appendChild( line );
		} );
		tip.hidden = false;
		var x = evt.clientX, y = evt.clientY;
		if ( x === undefined ) { var b = evt.target.getBoundingClientRect(); x = b.left + b.width / 2; y = b.top; }
		var w = tip.offsetWidth, hgt = tip.offsetHeight;
		var left = Math.min( window.innerWidth - w - 8, Math.max( 8, x + 14 ) );
		var top = y - hgt - 12 < 8 ? y + 16 : y - hgt - 12;
		tip.style.left = left + 'px';
		tip.style.top = top + 'px';
	};
	var hideTip = function () { tip.hidden = true; };
	var niceMax = function ( v ) {
		if ( v <= 20 ) { return Math.max( 4, Math.ceil( v / 4 ) * 4 ); } // whole-number ticks for small counts
		var p = Math.pow( 10, Math.floor( Math.log10( v ) ) ), m = v / p;
		var steps = [ 1, 1.2, 1.6, 2, 2.4, 3, 4, 5, 6, 8, 10 ]; // each divides cleanly into 4 gridlines
		for ( var i = 0; i < steps.length; i++ ) { if ( m <= steps[ i ] + 1e-9 ) { return steps[ i ] * p; } }
		return 10 * p;
	};
	var legend = function ( host, items ) {
		var ul = document.createElement( 'ul' );
		ul.className = 'rcwc-legend';
		items.forEach( function ( it ) {
			var li = document.createElement( 'li' );
			var sw = document.createElement( 'span' );
			sw.className = 'rcwc-legend__sw';
			sw.style.background = it.color;
			li.appendChild( sw );
			li.appendChild( document.createTextNode( it.label ) );
			if ( it.value !== undefined ) {
				var v = document.createElement( 'strong' );
				v.textContent = ' ' + it.value;
				li.appendChild( v );
			}
			ul.appendChild( li );
		} );
		host.appendChild( ul );
	};
	var table = function ( host, head, rows ) {
		var t = document.createElement( 'table' );
		t.className = 'rcwc-table rcwc-table--compact rcwc-charttable';
		var tr = document.createElement( 'tr' );
		head.forEach( function ( h ) { var th = document.createElement( 'th' ); th.textContent = h; th.scope = 'col'; tr.appendChild( th ); } );
		var thead = document.createElement( 'thead' ); thead.appendChild( tr ); t.appendChild( thead );
		var tb = document.createElement( 'tbody' );
		rows.forEach( function ( r ) {
			var row = document.createElement( 'tr' );
			r.forEach( function ( c ) { var td = document.createElement( 'td' ); td.textContent = c; row.appendChild( td ); } );
			tb.appendChild( row );
		} );
		t.appendChild( tb );
		var wrap = document.createElement( 'div' );
		wrap.className = 'rcwc-tablewrap rcwc-charttable-wrap';
		wrap.hidden = true;
		wrap.appendChild( t );
		host.appendChild( wrap );
		return wrap;
	};
	var empty = function ( host, text ) {
		var p = document.createElement( 'p' );
		p.className = 'rcwc-chart-empty';
		p.textContent = text;
		host.appendChild( p );
	};

	/* Vertical bars; series stack bottom→top in SERIES order with a 2px surface gap; rounded top on the top segment. */
	function bars( host, opts ) {
		var W = Math.max( 280, host.clientWidth ), H = opts.height || 220, m = { t: 12, r: 8, b: 26, l: 36 };
		var iw = W - m.l - m.r, ih = H - m.t - m.b;
		var n = opts.points.length;
		var totals = opts.points.map( function ( p ) { return opts.series.reduce( function ( s, sr ) { return s + ( p[ sr.key ] || 0 ); }, 0 ); } );
		var max = niceMax( Math.max.apply( null, totals.concat( [ 0 ] ) ) );
		var svg = el( 'svg', { viewBox: '0 0 ' + W + ' ' + H, width: '100%', height: H, role: 'img', 'aria-label': opts.label, class: 'rcwc-svg' }, host );
		el( 'title', {}, svg ).textContent = opts.label;
		for ( var g = 0; g <= 4; g++ ) {
			var gy = m.t + ih - ( ih * g / 4 );
			el( 'line', { x1: m.l, x2: W - m.r, y1: gy, y2: gy, class: g ? 'rcwc-gridline' : 'rcwc-axis' }, svg );
			var lab = el( 'text', { x: m.l - 6, y: gy + 4, 'text-anchor': 'end', class: 'rcwc-ticktext' }, svg );
			lab.textContent = opts.yfmt ? opts.yfmt( max * g / 4 ) : fmt( Math.round( max * g / 4 * 10 ) / 10 );
		}
		var slot = iw / n, bw = Math.max( 3, Math.min( 28, slot * 0.62 ) );
		var every = Math.ceil( n / Math.max( 2, Math.floor( iw / 64 ) ) );
		opts.points.forEach( function ( p, i ) {
			var x = m.l + slot * i + ( slot - bw ) / 2, base = m.t + ih;
			var drawn = opts.series.filter( function ( s ) { return ( p[ s.key ] || 0 ) > 0; } );
			drawn.forEach( function ( s, j ) {
				var h = ih * p[ s.key ] / max;
				var top = base - h, gap = j < drawn.length - 1 ? 2 : 0;
				var hh = Math.max( 1, h - gap );
				var r = j === drawn.length - 1 ? Math.min( 4, bw / 2, hh ) : 0;
				var d = 'M' + x + ',' + base + 'V' + ( top + r ) + ( r ? 'Q' + x + ',' + top + ' ' + ( x + r ) + ',' + top : '' ) + 'H' + ( x + bw - r ) + ( r ? 'Q' + ( x + bw ) + ',' + top + ' ' + ( x + bw ) + ',' + ( top + r ) : '' ) + 'V' + base + 'Z';
				el( 'path', { d: d, fill: s.color }, svg );
				base = top;
			} );
			// the last label is always shown; a regular label too close to it is skipped so they never overlap
			if ( ( i % every === 0 && ( n - 1 - i >= every || i === n - 1 ) ) || i === n - 1 ) {
				var t = el( 'text', { x: m.l + slot * i + slot / 2, y: H - 8, 'text-anchor': 'middle', class: 'rcwc-ticktext' }, svg );
				t.textContent = opts.xlabel( p, false );
			}
			// hit target: the whole column, bigger than the mark
			var hit = el( 'rect', { x: m.l + slot * i, y: m.t, width: slot, height: ih, class: 'rcwc-hit', tabindex: 0, 'aria-label': opts.xlabel( p, true ) + ': ' + opts.series.map( function ( s ) { return fmt( p[ s.key ] ) + ' ' + s.label; } ).join( ', ' ) }, svg );
			var on = function ( e ) {
				hit.classList.add( 'is-hover' );
				showTip( e, opts.xlabel( p, true ), opts.series.slice().reverse().map( function ( s ) { return { color: opts.series.length > 1 ? s.color : null, value: opts.vfmt ? opts.vfmt( p, s ) : fmt( p[ s.key ] ), label: s.label }; } ) );
			};
			hit.addEventListener( 'pointermove', on );
			hit.addEventListener( 'focus', on );
			hit.addEventListener( 'pointerleave', function () { hit.classList.remove( 'is-hover' ); hideTip(); } );
			hit.addEventListener( 'blur', function () { hit.classList.remove( 'is-hover' ); hideTip(); } );
		} );
	}

	/* Donut: 2px surface ring between segments; centre shows the total; each segment is focusable. */
	function donut( host, items, center ) {
		var total = items.reduce( function ( s, it ) { return s + it.value; }, 0 );
		var S = 200, R = 84, r = 58;
		var wrap = document.createElement( 'div' );
		wrap.className = 'rcwc-donut';
		host.appendChild( wrap );
		var svg = el( 'svg', { viewBox: '0 0 ' + S + ' ' + S, width: S, height: S, role: 'img', 'aria-label': 'Call outcomes', class: 'rcwc-svg' }, wrap );
		el( 'title', {}, svg ).textContent = 'Call outcomes';
		var a0 = -Math.PI / 2;
		if ( ! total ) {
			el( 'circle', { cx: S / 2, cy: S / 2, r: ( R + r ) / 2, fill: 'none', stroke: '#e2e8f0', 'stroke-width': R - r }, svg );
		}
		items.forEach( function ( it ) {
			if ( ! it.value ) { return; }
			var a1 = a0 + 2 * Math.PI * it.value / total;
			var large = a1 - a0 > Math.PI ? 1 : 0;
			var p = function ( rad, a ) { return ( S / 2 + rad * Math.cos( a ) ) + ',' + ( S / 2 + rad * Math.sin( a ) ); };
			var d = it.value === total
				? 'M' + p( R, 0 ) + 'A' + R + ',' + R + ' 0 1,1 ' + p( R, Math.PI ) + 'A' + R + ',' + R + ' 0 1,1 ' + p( R, 0 ) + 'M' + p( r, 0 ) + 'A' + r + ',' + r + ' 0 1,0 ' + p( r, Math.PI ) + 'A' + r + ',' + r + ' 0 1,0 ' + p( r, 0 ) + 'Z'
				: 'M' + p( R, a0 ) + 'A' + R + ',' + R + ' 0 ' + large + ',1 ' + p( R, a1 ) + 'L' + p( r, a1 ) + 'A' + r + ',' + r + ' 0 ' + large + ',0 ' + p( r, a0 ) + 'Z';
			var seg = el( 'path', { d: d, fill: it.color, stroke: '#fff', 'stroke-width': 2, 'fill-rule': 'evenodd', tabindex: 0, class: 'rcwc-seg', 'aria-label': it.label + ': ' + fmt( it.value ) + ' (' + Math.round( 100 * it.value / total ) + '%)' }, svg );
			var on = function ( e ) { showTip( e, it.label, [ { value: fmt( it.value ), label: 'calls · ' + Math.round( 100 * it.value / total ) + '%' } ] ); };
			seg.addEventListener( 'pointermove', on );
			seg.addEventListener( 'focus', on );
			seg.addEventListener( 'pointerleave', hideTip );
			seg.addEventListener( 'blur', hideTip );
			a0 = a1;
		} );
		var t1 = el( 'text', { x: S / 2, y: S / 2 - 2, 'text-anchor': 'middle', class: 'rcwc-donut__num' }, svg );
		t1.textContent = center.value;
		var t2 = el( 'text', { x: S / 2, y: S / 2 + 18, 'text-anchor': 'middle', class: 'rcwc-ticktext' }, svg );
		t2.textContent = center.label;
		legend( wrap, items.map( function ( it ) { return { color: it.color, label: it.label, value: fmt( it.value ) + ( total ? ' · ' + Math.round( 100 * it.value / total ) + '%' : '' ) }; } ) );
	}

	function kpis( data ) {
		var t = data.totals, v = data.value, cur = data.currency;
		var items = [
			[ 'Calls placed', fmt( t.placed ), t.in_progress ? fmt( t.in_progress ) + ' in progress' : 'Last ' + data.days + ' days' ],
			[ 'Answer rate', t.answer_rate === null ? '—' : t.answer_rate + '%', fmt( t.answered ) + ' answered' ],
			[ 'Confirmation rate', t.confirm_rate === null ? '—' : t.confirm_rate + '%', 'of customers who replied' ],
			[ 'Confirmed order value', money( v.confirmed, cur ), fmt( data.orders.confirmed ) + ( data.orders.confirmed === 1 ? ' order' : ' orders' ) + ' confirmed by customer' ],
			[ 'Cancelled before shipping', money( v.cancelled, cur ), fmt( data.orders.cancelled ) + ( data.orders.cancelled === 1 ? ' order' : ' orders' ) + ' you did not ship' ],
			[ 'SMS sent', fmt( t.sms ), 'Last ' + data.days + ' days' ]
		];
		var host = root.querySelector( '[data-kpis]' );
		host.textContent = '';
		items.forEach( function ( k ) {
			var c = document.createElement( 'div' );
			c.className = 'rcwc-card rcwc-stat rcwc-stat--kpi';
			var l = document.createElement( 'div' ); l.className = 'rcwc-stat__label'; l.textContent = k[ 0 ];
			var n = document.createElement( 'div' ); n.className = 'rcwc-stat__value'; n.textContent = k[ 1 ];
			var s = document.createElement( 'div' ); s.className = 'rcwc-muted'; s.textContent = k[ 2 ];
			c.appendChild( l ); c.appendChild( n ); c.appendChild( s );
			host.appendChild( c );
		} );
	}

	function render( data ) {
		kpis( data );
		var daily = data.daily.map( function ( d ) {
			return { date: d.date, confirmed: d.confirmed, cancelled: d.cancelled, no_key: Math.max( 0, d.answered - d.confirmed - d.cancelled ), not_reached: d.not_reached, sms: d.sms };
		} );
		var xl = function ( p, long ) { return day( p.date, long ); };

		var c1 = root.querySelector( '[data-chart="daily"]' );
		c1.textContent = '';
		var anyCalls = daily.some( function ( d ) { return d.confirmed + d.cancelled + d.no_key + d.not_reached > 0; } );
		if ( ! anyCalls ) { empty( c1, 'No calls in this period yet. Calls from your automations will show here day by day.' ); } else {
			legend( c1, SERIES.map( function ( s ) { return { color: s.color, label: s.label }; } ) );
			bars( c1, { label: 'Calls per day by outcome', points: daily, series: SERIES, xlabel: xl, height: 280 } );
		}
		var t1 = table( c1, [ 'Day', 'Confirmed', 'Cancelled', 'Answered, no decision', 'Not reached' ], daily.map( function ( d ) { return [ day( d.date, true ), d.confirmed, d.cancelled, d.no_key, d.not_reached ]; } ) );

		var c2 = root.querySelector( '[data-chart="outcomes"]' );
		c2.textContent = '';
		var items = SERIES.map( function ( s ) { return { label: s.label, color: s.color, value: data.outcomes[ s.key ] || 0 }; } );
		donut( c2, items, { value: fmt( items.reduce( function ( s, it ) { return s + it.value; }, 0 ) ), label: 'calls' } );
		var t2 = table( c2, [ 'Outcome', 'Calls' ], items.map( function ( it ) { return [ it.label, it.value ]; } ) );

		var c3 = root.querySelector( '[data-chart="hours"]' );
		c3.textContent = '';
		var hours = data.hours.map( function ( h, i ) { return { hour: i, rate: h.placed ? Math.round( 100 * h.answered / h.placed ) : 0, placed: h.placed, answered: h.answered }; } );
		var hl = function ( p, long ) {
			var a = ( p.hour % 12 || 12 ) + ( p.hour < 12 ? 'am' : 'pm' );
			return long ? a + '–' + ( ( p.hour + 1 ) % 12 || 12 ) + ( p.hour + 1 < 12 || p.hour + 1 === 24 ? 'am' : 'pm' ) : a;
		};
		if ( ! hours.some( function ( h ) { return h.placed; } ) ) { empty( c3, 'Answer rates by hour appear once calls have been placed.' ); } else {
			bars( c3, { label: 'Answer rate by hour of day', points: hours, series: [ { key: 'rate', label: 'answer rate', color: '#2a78d6' } ], xlabel: hl, height: 200,
				yfmt: function ( v ) { return Math.round( v ) + '%'; },
				vfmt: function ( p ) { return p.rate + '%'; } } );
		}
		var t3 = table( c3, [ 'Hour', 'Calls', 'Answered', 'Answer rate' ], hours.filter( function ( h ) { return h.placed; } ).map( function ( h ) { return [ hl( h, true ), h.placed, h.answered, h.rate + '%' ]; } ) );

		var c4 = root.querySelector( '[data-chart="sms"]' );
		c4.textContent = '';
		if ( ! daily.some( function ( d ) { return d.sms; } ) ) { empty( c4, 'No SMS sent in this period.' ); } else {
			bars( c4, { label: 'SMS sent per day', points: daily, series: [ { key: 'sms', label: 'SMS sent', color: '#2a78d6' } ], xlabel: xl, height: 200 } );
		}
		var t4 = table( c4, [ 'Day', 'SMS sent' ], daily.map( function ( d ) { return [ day( d.date, true ), d.sms ]; } ) );

		[ [ 'daily', t1 ], [ 'outcomes', t2 ], [ 'hours', t3 ], [ 'sms', t4 ] ].forEach( function ( pair ) {
			var btn = root.querySelector( '[data-table-toggle="' + pair[ 0 ] + '"]' );
			if ( ! btn ) { return; }
			btn.setAttribute( 'aria-pressed', 'false' );
			btn.textContent = 'Table';
			btn.onclick = function () {
				var on = btn.getAttribute( 'aria-pressed' ) !== 'true';
				btn.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
				btn.textContent = on ? 'Chart' : 'Table';
				pair[ 1 ].hidden = ! on;
				[].forEach.call( pair[ 1 ].parentNode.children, function ( ch ) { if ( ch !== pair[ 1 ] ) { ch.hidden = on; } } );
			};
		} );
	}

	var current = null;
	function failed() {
		var k = root.querySelector( '[data-kpis]' );
		k.textContent = '';
		var p = document.createElement( 'p' );
		p.className = 'rcwc-chart-empty';
		p.textContent = 'Could not load the charts. Reload the page to try again.';
		k.appendChild( p );
	}
	function load( days ) {
		root.classList.add( 'is-loading' );
		var url = D.ajax + '?action=rcwc_dashboard_data&nonce=' + encodeURIComponent( D.nonce ) + '&days=' + days;
		fetch( url, { credentials: 'same-origin' } ).then( function ( r ) { return r.json(); } ).then( function ( j ) {
			root.classList.remove( 'is-loading' );
			if ( j && j.success ) { current = j.data; render( current ); }
			else { failed(); }
		} ).catch( function () { root.classList.remove( 'is-loading' ); failed(); } );
	}
	[].forEach.call( root.querySelectorAll( '[data-range]' ), function ( b ) {
		b.addEventListener( 'click', function () {
			[].forEach.call( root.querySelectorAll( '[data-range]' ), function ( x ) { x.setAttribute( 'aria-pressed', x === b ? 'true' : 'false' ); } );
			load( b.getAttribute( 'data-range' ) );
		} );
	} );
	var rt;
	window.addEventListener( 'resize', function () { clearTimeout( rt ); rt = setTimeout( function () { if ( current ) { render( current ); } }, 200 ); } );
	var init = root.querySelector( '[data-range][aria-pressed="true"]' );
	load( init ? init.getAttribute( 'data-range' ) : 30 );
}() );
