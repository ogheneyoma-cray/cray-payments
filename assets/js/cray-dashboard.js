/* Cray Payments: front-end dashboard for administrators. No dependencies. */
( function () {
	'use strict';

	var cfg = JSON.parse( document.getElementById( 'cd-config' ).textContent );
	var app = document.getElementById( 'cd-app' );
	var SVGNS = 'http://www.w3.org/2000/svg';

	// ------------------------------------------------------------ helpers

	/** Element builder. Text always goes in as textContent (payer data is untrusted). */
	function h( tag, attrs, kids ) {
		var el = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( null === v || undefined === v || false === v ) {
				return;
			}
			if ( 'text' === k ) {
				el.textContent = v;
			} else if ( 'on' === k ) {
				Object.keys( v ).forEach( function ( ev ) { el.addEventListener( ev, v[ ev ] ); } );
			} else if ( 'class' === k ) {
				el.className = v;
			} else if ( true === v ) {
				el.setAttribute( k, '' );
			} else {
				el.setAttribute( k, v );
			}
		} );
		( kids || [] ).forEach( function ( c ) {
			if ( null === c || undefined === c || false === c ) {
				return;
			}
			el.appendChild( 'string' === typeof c || 'number' === typeof c ? document.createTextNode( String( c ) ) : c );
		} );
		return el;
	}

	function s( tag, attrs ) {
		var el = document.createElementNS( SVGNS, tag );
		Object.keys( attrs || {} ).forEach( function ( k ) { el.setAttribute( k, attrs[ k ] ); } );
		return el;
	}

	function decimals( cur ) {
		return cfg.zeroDec.indexOf( cur ) > -1 ? 0 : 2;
	}

	var numCache = {};
	function num( v, dec ) {
		var key = dec;
		if ( ! numCache[ key ] ) {
			numCache[ key ] = new Intl.NumberFormat( cfg.locale, { minimumFractionDigits: dec, maximumFractionDigits: dec } );
		}
		return numCache[ key ].format( v );
	}

	function money( v, cur ) {
		var sym = cfg.symbols[ cur ];
		var n = num( Number( v ) || 0, decimals( cur ) );
		return sym ? sym + n : cur + ' ' + n;
	}

	var compactFmt = new Intl.NumberFormat( cfg.locale, { notation: 'compact', maximumFractionDigits: 1 } );
	function tick( v ) {
		return v >= 10000 ? compactFmt.format( v ) : num( v, v % 1 ? 1 : 0 );
	}

	function parseDay( d ) {
		var p = d.split( '-' );
		return new Date( Date.UTC( +p[ 0 ], +p[ 1 ] - 1, +p[ 2 ] ) );
	}
	function iso( date ) {
		return date.toISOString().slice( 0, 10 );
	}
	function addDays( d, n ) {
		var x = parseDay( d );
		x.setUTCDate( x.getUTCDate() + n );
		return iso( x );
	}
	var dayFmt = new Intl.DateTimeFormat( cfg.locale, { month: 'short', day: 'numeric', timeZone: 'UTC' } );
	var dayLongFmt = new Intl.DateTimeFormat( cfg.locale, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' } );
	function dayLabel( d ) { return dayFmt.format( parseDay( d ) ); }
	function dayLong( d ) { return dayLongFmt.format( parseDay( d ) ); }

	function api( path, params, method, body ) {
		var url = cfg.rest + path;
		if ( params ) {
			var q = Object.keys( params ).filter( function ( k ) { return '' !== params[ k ] && null !== params[ k ]; } )
				.map( function ( k ) { return encodeURIComponent( k ) + '=' + encodeURIComponent( params[ k ] ); } ).join( '&' );
			if ( q ) {
				url += ( url.indexOf( '?' ) > -1 ? '&' : '?' ) + q;
			}
		}
		var headers = { 'X-WP-Nonce': cfg.nonce, Accept: 'application/json' };
		if ( body ) {
			headers[ 'Content-Type' ] = 'application/json';
		}
		return fetch( url, { method: method || 'GET', credentials: 'same-origin', headers: headers, body: body ? JSON.stringify( body ) : undefined } )
			.then( function ( r ) {
				return r.json().catch( function () { return {}; } ).then( function ( body ) {
					if ( ! r.ok ) {
						var err = new Error( body && body.message ? body.message : 'Request failed (' + r.status + ')' );
						err.status = r.status;
						throw err;
					}
					return body;
				} );
			} );
	}

	// ------------------------------------------------------------- icons

	var ICONS = {
		paid: 'M4 8.5l2.5 2.5L12 5.5',
		pending: 'M8 4.5V8l2.5 1.5',
		review: 'M8 4.5v4.2M8 11.2v.3',
		failed: 'M5.5 5.5l5 5M10.5 5.5l-5 5',
		expired: 'M5 8h6',
		cancelled: 'M5 8h6'
	};
	function statusIcon( status ) {
		var svg = s( 'svg', { viewBox: '0 0 16 16', width: 16, height: 16, 'aria-hidden': 'true', 'class': 'cd-ico cd-ico--' + status } );
		svg.appendChild( s( 'circle', { cx: 8, cy: 8, r: 7.25 } ) );
		svg.appendChild( s( 'path', { d: ICONS[ status ] || ICONS.expired } ) );
		return svg;
	}
	function statusChip( status ) {
		return h( 'span', { 'class': 'cd-status cd-status--' + status }, [ statusIcon( status ), cfg.statuses[ status ] || status ] );
	}

	// ------------------------------------------------------------- state

	var PRESETS = [
		{ id: 'today', label: 'Today' },
		{ id: '7', label: '7 days' },
		{ id: '30', label: '30 days' },
		{ id: '90', label: '90 days' },
		{ id: 'month', label: 'This month' },
		{ id: 'custom', label: 'Custom' }
	];

	var state = {
		preset: '30',
		from: addDays( cfg.today, -29 ),
		to: cfg.today,
		env: cfg.env,
		currency: '',
		list: { status: '', method: '', currency: '', search: '', page: 1 },
		summary: null
	};

	( function readHash() {
		var p = new URLSearchParams( location.hash.slice( 1 ) );
		if ( p.get( 'env' ) && cfg.envs[ p.get( 'env' ) ] ) {
			state.env = p.get( 'env' );
		}
		if ( p.get( 'range' ) ) {
			state.preset = p.get( 'range' );
		}
		if ( 'custom' === state.preset && /^\d{4}-\d{2}-\d{2}$/.test( p.get( 'from' ) || '' ) && /^\d{4}-\d{2}-\d{2}$/.test( p.get( 'to' ) || '' ) ) {
			state.from = p.get( 'from' );
			state.to = p.get( 'to' );
		}
		if ( p.get( 'cur' ) ) {
			state.currency = p.get( 'cur' ).toUpperCase();
		}
		state.view = [ 'settings', 'form', 'logs' ].indexOf( p.get( 'view' ) ) > -1 ? p.get( 'view' ) : 'overview';
		state.sub = p.get( 'tab' ) || '';
		applyPreset( state.preset );
	}() );

	function applyPreset( id ) {
		var t = cfg.today;
		state.preset = id;
		if ( 'today' === id ) {
			state.from = t; state.to = t;
		} else if ( '7' === id || '30' === id || '90' === id ) {
			state.from = addDays( t, 1 - parseInt( id, 10 ) ); state.to = t;
		} else if ( 'month' === id ) {
			state.from = t.slice( 0, 8 ) + '01'; state.to = t;
		} else if ( 'custom' !== id ) {
			applyPreset( '30' );
		}
	}

	function writeHash() {
		var p = new URLSearchParams();
		if ( 'overview' !== state.view ) {
			p.set( 'view', state.view );
			if ( state.sub ) {
				p.set( 'tab', state.sub );
			}
			history.replaceState( null, '', '#' + p.toString() );
			return;
		}
		p.set( 'env', state.env );
		p.set( 'range', state.preset );
		if ( 'custom' === state.preset ) {
			p.set( 'from', state.from );
			p.set( 'to', state.to );
		}
		if ( state.currency ) {
			p.set( 'cur', state.currency );
		}
		history.replaceState( null, '', '#' + p.toString() );
	}

	function rangeParams() {
		return { env: state.env, from: state.from, to: state.to };
	}

	// ------------------------------------------------------------ layout

	var ui = {};

	function build() {
		app.removeAttribute( 'aria-busy' );

		// Filter row: date range first, then environment. Scopes everything below.
		ui.presets = h( 'div', { 'class': 'cd-seg', role: 'group', 'aria-label': 'Date range' },
			PRESETS.map( function ( p ) {
				return h( 'button', { type: 'button', 'data-preset': p.id, text: p.label, on: { click: function () {
					applyPreset( p.id );
					syncControls();
					if ( 'custom' === p.id ) {
						ui.from.focus();
						return;
					}
					reload( true );
				} } } );
			} ) );
		ui.from = h( 'input', { type: 'date', 'aria-label': 'From', max: cfg.today } );
		ui.to = h( 'input', { type: 'date', 'aria-label': 'To', max: cfg.today } );
		function custom() {
			if ( ! ui.from.value || ! ui.to.value ) {
				return;
			}
			state.preset = 'custom';
			state.from = ui.from.value < ui.to.value ? ui.from.value : ui.to.value;
			state.to = ui.from.value < ui.to.value ? ui.to.value : ui.from.value;
			syncControls();
			reload( true );
		}
		ui.from.addEventListener( 'change', custom );
		ui.to.addEventListener( 'change', custom );
		ui.custom = h( 'div', { 'class': 'cd-custom' }, [ ui.from, h( 'span', { 'aria-hidden': 'true', text: '–' } ), ui.to ] );

		ui.env = h( 'div', { 'class': 'cd-seg cd-seg--env', role: 'group', 'aria-label': 'Environment' },
			Object.keys( cfg.envs ).map( function ( env ) {
				return h( 'button', { type: 'button', 'data-env': env, text: cfg.envs[ env ], on: { click: function () {
					state.env = env;
					syncControls();
					reload( true );
				} } } );
			} ) );
		ui.refresh = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Refresh', on: { click: function () { reload( false ); } } } );
		ui.updated = h( 'span', { 'class': 'cd-updated', 'aria-live': 'polite' } );

		var filters = h( 'div', { 'class': 'cd-filters' }, [
			h( 'div', { 'class': 'cd-filters-main' }, [ ui.presets, ui.custom ] ),
			h( 'div', { 'class': 'cd-filters-side' }, [ ui.env, ui.refresh, ui.updated ] )
		] );

		ui.testNote = h( 'p', { 'class': 'cd-testnote', role: 'note' } );

		ui.received = h( 'section', { 'class': 'cd-received', 'aria-labelledby': 'cd-received-h' } );
		ui.chart = h( 'section', { 'class': 'cd-card cd-chart', 'aria-labelledby': 'cd-chart-h' } );
		ui.methods = h( 'section', { 'class': 'cd-card cd-methods', 'aria-labelledby': 'cd-methods-h' } );
		ui.statuses = h( 'section', { 'class': 'cd-card cd-statuses', 'aria-labelledby': 'cd-statuses-h' } );
		ui.list = h( 'section', { 'class': 'cd-card cd-list', 'aria-labelledby': 'cd-list-h' } );
		ui.error = h( 'div', { 'class': 'cd-error', role: 'alert', hidden: true } );

		ui.main = h( 'main', { 'class': 'cd-main' }, [
			filters,
			ui.testNote,
			ui.error,
			ui.received,
			ui.chart,
			h( 'div', { 'class': 'cd-pair' }, [ ui.methods, ui.statuses ] ),
			ui.list
		] );
		app.appendChild( ui.main );
		buildList();
		ui.dialog = h( 'dialog', { 'class': 'cd-dialog', 'aria-labelledby': 'cd-dialog-h' } );
		document.body.appendChild( ui.dialog );
		ui.tip = h( 'div', { 'class': 'cd-tip', role: 'presentation', hidden: true } );
		document.body.appendChild( ui.tip );
		syncControls();
	}

	function syncControls() {
		Array.prototype.forEach.call( ui.presets.children, function ( b ) {
			b.setAttribute( 'aria-pressed', b.getAttribute( 'data-preset' ) === state.preset ? 'true' : 'false' );
		} );
		Array.prototype.forEach.call( ui.env.children, function ( b ) {
			b.setAttribute( 'aria-pressed', b.getAttribute( 'data-env' ) === state.env ? 'true' : 'false' );
		} );
		ui.custom.hidden = 'custom' !== state.preset;
		ui.from.value = state.from;
		ui.to.value = state.to;
		var isTest = 'sandbox' === state.env;
		document.body.classList.toggle( 'cd-is-test', isTest );
		ui.testNote.hidden = ! isTest;
		ui.testNote.textContent = isTest ? 'You are looking at Test payments. No real money moved.' : '';
		writeHash();
	}

	// ------------------------------------------------------------ loading

	var seq = 0;
	function reload( resetPage ) {
		var mine = ++seq;
		if ( resetPage ) {
			state.list.page = 1;
		}
		ui.main.classList.add( 'is-loading' );
		ui.main.setAttribute( 'aria-busy', 'true' );
		return Promise.all( [ api( 'summary', rangeParams() ), loadList( true ) ] ).then( function ( res ) {
			if ( mine !== seq ) {
				return;
			}
			ui.error.hidden = true;
			state.summary = res[ 0 ];
			renderSummary();
			ui.updated.textContent = 'Updated ' + new Intl.DateTimeFormat( cfg.locale, { hour: 'numeric', minute: '2-digit' } ).format( new Date() );
		} ).catch( showError ).then( function () {
			if ( mine === seq ) {
				ui.main.classList.remove( 'is-loading' );
				ui.main.removeAttribute( 'aria-busy' );
			}
		} );
	}

	function showError( e ) {
		ui.error.hidden = false;
		ui.error.textContent = 401 === e.status || 403 === e.status
			? 'Your login has expired. Reload the page to sign in again.'
			: 'Could not load payments: ' + e.message;
	}

	// ----------------------------------------------------------- summary

	function renderSummary() {
		var d = state.summary;
		var curs = d.received.map( function ( r ) { return r.currency; } );
		if ( curs.indexOf( state.currency ) < 0 ) {
			state.currency = curs.length ? curs[ 0 ] : '';
		}
		writeHash();
		renderReceived();
		renderChart();
		renderMethods();
		renderStatuses();
	}

	function periodText() {
		var d = state.summary;
		if ( d.from === d.to ) {
			return dayLong( d.from );
		}
		return dayLabel( d.from ) + ' – ' + dayLong( d.to );
	}

	function renderReceived() {
		var d = state.summary;
		var box = ui.received;
		box.textContent = '';
		box.appendChild( h( 'h2', { id: 'cd-received-h', 'class': 'cd-h', text: 'Money received' } ) );
		box.appendChild( h( 'p', { 'class': 'cd-period', text: periodText() } ) );

		if ( ! d.received.length ) {
			box.appendChild( h( 'div', { 'class': 'cd-empty cd-empty--hero' }, [
				h( 'p', { 'class': 'cd-empty-title', text: 'Nothing received in this period.' } ),
				h( 'p', { text: 'Choose a longer range above. Payments made through your payment form appear here once they are paid.' } )
			] ) );
			return;
		}

		var sel = d.received.filter( function ( r ) { return r.currency === state.currency; } )[ 0 ];
		var hero = h( 'div', { 'class': 'cd-hero' }, [
			h( 'p', { 'class': 'cd-hero-value', text: money( sel.total, sel.currency ) } ),
			h( 'p', { 'class': 'cd-hero-meta', text: sel.count + ( 1 === sel.count ? ' payment' : ' payments' ) + ' in ' + sel.currency +
				( sel.count ? ' · average ' + money( sel.total / sel.count, sel.currency ) : '' ) } )
		] );

		var ledger = null;
		if ( d.received.length > 1 ) {
			ledger = h( 'div', { 'class': 'cd-ledger', role: 'group', 'aria-label': 'Currency shown' },
				d.received.map( function ( r ) {
					return h( 'button', {
						type: 'button',
						'class': 'cd-ledger-row',
						'aria-pressed': r.currency === state.currency ? 'true' : 'false',
						on: { click: function () {
							state.currency = r.currency;
							writeHash();
							renderReceived();
							renderChart();
							renderMethods();
						} }
					}, [
						h( 'span', { 'class': 'cd-ledger-cur', text: r.currency } ),
						h( 'span', { 'class': 'cd-ledger-total', text: money( r.total, r.currency ) } ),
						h( 'span', { 'class': 'cd-ledger-n', text: String( r.count ) } )
					] );
				} ) );
		}
		if ( ledger ) {
			hero.appendChild( h( 'p', { 'class': 'cd-note', text: 'Each currency is counted on its own; amounts are never converted or added together. Select a currency to chart it. USDT counts what was sent, including the identifying cents.' } ) );
		}
		box.appendChild( h( 'div', { 'class': 'cd-received-body' + ( ledger ? '' : ' is-single' ) }, [ hero, ledger ] ) );
	}

	// ------------------------------------------------------------- chart

	function niceStep( max, count ) {
		var raw = max / count;
		var pow = Math.pow( 10, Math.floor( Math.log10( raw ) ) );
		var f = raw / pow;
		return ( f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10 ) * pow;
	}

	function colPath( x, y, w, hgt, r ) {
		r = Math.min( r, w / 2, hgt );
		return 'M' + x + ',' + ( y + hgt ) + 'V' + ( y + r ) + 'Q' + x + ',' + y + ' ' + ( x + r ) + ',' + y +
			'H' + ( x + w - r ) + 'Q' + ( x + w ) + ',' + y + ' ' + ( x + w ) + ',' + ( y + r ) + 'V' + ( y + hgt ) + 'Z';
	}

	function renderChart() {
		var box = ui.chart;
		var d = state.summary;
		var cur = state.currency;
		box.textContent = '';
		box.appendChild( h( 'div', { 'class': 'cd-card-head' }, [
			h( 'h2', { id: 'cd-chart-h', 'class': 'cd-h', text: cur ? 'Received per day, ' + cur : 'Received per day' } ),
			h( 'p', { 'class': 'cd-card-sub', text: periodText() } )
		] ) );
		var series = cur && d.daily[ cur ] ? d.daily[ cur ] : null;
		if ( ! series ) {
			box.appendChild( h( 'p', { 'class': 'cd-empty', text: 'Days with payments appear here as columns.' } ) );
			return;
		}

		var plot = h( 'div', { 'class': 'cd-plot' } );
		box.appendChild( plot );
		drawColumns( plot, series, cur );

		// Table view: every value reachable without hovering.
		var rows = series.filter( function ( p ) { return p.count; } );
		box.appendChild( h( 'details', { 'class': 'cd-tableview' }, [
			h( 'summary', { text: 'Show days as a table' } ),
			h( 'table', { 'class': 'cd-table cd-table--compact' }, [
				h( 'thead', {}, [ h( 'tr', {}, [ h( 'th', { scope: 'col', text: 'Day' } ), h( 'th', { scope: 'col', 'class': 'num', text: 'Received' } ), h( 'th', { scope: 'col', 'class': 'num', text: 'Payments' } ) ] ) ] ),
				h( 'tbody', {}, rows.length ? rows.map( function ( p ) {
					return h( 'tr', {}, [ h( 'td', { text: dayLong( p.day ) } ), h( 'td', { 'class': 'num', text: money( p.total, cur ) } ), h( 'td', { 'class': 'num', text: String( p.count ) } ) ] );
				} ) : [ h( 'tr', {}, [ h( 'td', { colspan: 3, text: 'No payments on any day.' } ) ] ) ] )
			] )
		] ) );
	}

	function drawColumns( plot, series, cur ) {
		var W = Math.max( 280, plot.clientWidth || 600 );
		var H = W < 520 ? 200 : 240;
		var max = series.reduce( function ( m, p ) { return Math.max( m, p.total ); }, 0 );
		var step = niceStep( max || 1, 4 );
		var top = Math.ceil( ( max || 1 ) / step ) * step;
		var ticks = [];
		for ( var t = 0; t <= top + step / 2; t += step ) {
			ticks.push( t );
		}
		var probe = Math.max.apply( null, ticks.map( function ( v ) { return tick( v ).length; } ) );
		var m = { l: Math.max( 28, probe * 7 + 12 ), r: 8, t: 22, b: 26 };
		var pw = W - m.l - m.r;
		var ph = H - m.t - m.b;
		var n = series.length;
		var band = pw / n;
		var bw = Math.max( 1, Math.min( 24, band - 2 ) );
		var y = function ( v ) { return m.t + ph - ( v / top ) * ph; };

		var svg = s( 'svg', { width: W, height: H, viewBox: '0 0 ' + W + ' ' + H, 'class': 'cd-svg', role: 'img', tabindex: '0',
			'aria-label': 'Columns of money received per day in ' + cur + '. Use the left and right arrow keys to read each day.' } );

		ticks.forEach( function ( v ) {
			svg.appendChild( s( 'line', { x1: m.l, x2: W - m.r, y1: y( v ), y2: y( v ), 'class': 0 === v ? 'cd-axis' : 'cd-grid' } ) );
			var lbl = s( 'text', { x: m.l - 8, y: y( v ) + 4, 'text-anchor': 'end', 'class': 'cd-tick' } );
			lbl.textContent = tick( v );
			svg.appendChild( lbl );
		} );

		// X labels, spaced so they never collide.
		var every = Math.max( 1, Math.ceil( 64 / band ) );
		series.forEach( function ( p, i ) {
			if ( i % every && i !== n - 1 ) {
				return;
			}
			if ( i === n - 1 && i % every && ( i % every ) * band < 64 ) {
				return;
			}
			var cx = m.l + band * i + band / 2;
			var lbl = s( 'text', { x: cx, y: H - 6, 'text-anchor': 1 === n ? 'middle' : i === 0 ? 'start' : i === n - 1 ? 'end' : 'middle', 'class': 'cd-tick' } );
			if ( n > 1 && 0 === i ) {
				lbl.setAttribute( 'x', m.l + band * i + band / 2 - bw / 2 );
			}
			if ( n > 1 && i === n - 1 ) {
				lbl.setAttribute( 'x', m.l + band * i + band / 2 + bw / 2 );
			}
			lbl.textContent = dayLabel( p.day );
			svg.appendChild( lbl );
		} );

		var bars = [];
		var peak = -1;
		series.forEach( function ( p, i ) {
			if ( p.total > 0 && ( peak < 0 || p.total > series[ peak ].total ) ) {
				peak = i;
			}
			var x = m.l + band * i + ( band - bw ) / 2;
			var hh = p.total > 0 ? Math.max( 2, ph - ( y( p.total ) - m.t ) ) : 0;
			var bar = hh ? s( 'path', { d: colPath( x, m.t + ph - hh, bw, hh, 4 ), 'class': 'cd-bar' } ) : null;
			if ( bar ) {
				svg.appendChild( bar );
			}
			bars.push( bar );
		} );

		// One direct label: the best day.
		if ( peak > -1 ) {
			var px = m.l + band * peak + band / 2;
			var pl = s( 'text', { x: px, y: y( series[ peak ].total ) - 6, 'text-anchor': px < m.l + 40 ? 'start' : px > W - 40 ? 'end' : 'middle', 'class': 'cd-peak' } );
			pl.textContent = money( series[ peak ].total, cur );
			svg.appendChild( pl );
		}

		// Hit areas: the whole band, full height.
		var active = -1;
		function show( i, anchor ) {
			bars.forEach( function ( b, j ) { if ( b ) { b.classList.toggle( 'is-active', j === i ); } } );
			active = i;
			var p = series[ i ];
			ui.tip.textContent = '';
			ui.tip.appendChild( h( 'strong', { text: money( p.total, cur ) } ) );
			ui.tip.appendChild( h( 'span', { text: dayLong( p.day ) } ) );
			ui.tip.appendChild( h( 'span', { text: p.count + ( 1 === p.count ? ' payment' : ' payments' ) } ) );
			ui.tip.hidden = false;
			var r = svg.getBoundingClientRect();
			var cx = r.left + ( m.l + band * i + band / 2 ) * ( r.width / W );
			var tw = ui.tip.offsetWidth;
			var left = Math.min( Math.max( 8, cx - tw / 2 ), document.documentElement.clientWidth - tw - 8 );
			ui.tip.style.left = left + window.scrollX + 'px';
			ui.tip.style.top = r.top + window.scrollY + ( anchor || m.t ) * ( r.height / H ) - ui.tip.offsetHeight - 10 + 'px';
			live.textContent = dayLong( p.day ) + ': ' + money( p.total, cur ) + ', ' + p.count + ' payments';
		}
		function hide() {
			ui.tip.hidden = true;
			bars.forEach( function ( b ) { if ( b ) { b.classList.remove( 'is-active' ); } } );
		}
		series.forEach( function ( p, i ) {
			var hit = s( 'rect', { x: m.l + band * i, y: m.t, width: band, height: ph, 'class': 'cd-hit' } );
			hit.addEventListener( 'pointerenter', function () { show( i, Math.min( y( p.total ), m.t + ph - 4 ) ); } );
			hit.addEventListener( 'pointerleave', hide );
			svg.appendChild( hit );
		} );
		svg.addEventListener( 'keydown', function ( e ) {
			if ( 'ArrowRight' !== e.key && 'ArrowLeft' !== e.key && 'Home' !== e.key && 'End' !== e.key ) {
				return;
			}
			e.preventDefault();
			var i = active < 0 ? ( peak > -1 ? peak : n - 1 ) : active;
			i = 'Home' === e.key ? 0 : 'End' === e.key ? n - 1 : Math.max( 0, Math.min( n - 1, i + ( 'ArrowRight' === e.key ? 1 : -1 ) ) );
			show( i, y( series[ i ].total ) );
		} );
		svg.addEventListener( 'focus', function () {
			var i = active < 0 ? ( peak > -1 ? peak : n - 1 ) : active;
			show( i, y( series[ i ].total ) );
		} );
		svg.addEventListener( 'blur', hide );

		var live = h( 'p', { 'class': 'cd-sr', 'aria-live': 'polite' } );
		plot.textContent = '';
		plot.appendChild( svg );
		plot.appendChild( live );
	}

	window.addEventListener( 'scroll', function () {
		if ( ui.tip && document.activeElement && 'svg' !== document.activeElement.nodeName ) {
			ui.tip.hidden = true;
		}
	}, { passive: true } );

	var resizeTimer;
	window.addEventListener( 'resize', function () {
		clearTimeout( resizeTimer );
		resizeTimer = setTimeout( function () {
			if ( state.summary ) {
				ui.tip.hidden = true;
				renderChart();
			}
		}, 150 );
	} );

	// ----------------------------------------------------------- methods

	function renderMethods() {
		var box = ui.methods;
		var cur = state.currency;
		box.textContent = '';
		box.appendChild( h( 'div', { 'class': 'cd-card-head' }, [
			h( 'h2', { id: 'cd-methods-h', 'class': 'cd-h', text: cur ? 'How it was paid, ' + cur : 'How it was paid' } )
		] ) );
		var rows = state.summary.methods.filter( function ( r ) { return r.currency === cur; } );
		if ( ! rows.length ) {
			box.appendChild( h( 'p', { 'class': 'cd-empty', text: 'Card, bank transfer, mobile money and USDT totals appear here.' } ) );
			return;
		}
		var max = rows[ 0 ].total || 1;
		var sum = rows.reduce( function ( a, r ) { return a + r.total; }, 0 ) || 1;
		box.appendChild( h( 'ul', { 'class': 'cd-hbars' }, rows.map( function ( r ) {
			var share = Math.round( r.total / sum * 100 );
			var label = cfg.methods[ r.method ] || r.method;
			return h( 'li', { 'class': 'cd-hbar', tabindex: '0',
				title: label + ': ' + money( r.total, cur ) + ', ' + r.count + ' payments, ' + share + '%' }, [
				h( 'span', { 'class': 'cd-hbar-label', text: label } ),
				h( 'span', { 'class': 'cd-hbar-track' }, [
					h( 'span', { 'class': 'cd-hbar-fill', style: 'width:' + Math.max( 0.5, r.total / max * 76 ) + '%' } ),
					h( 'span', { 'class': 'cd-hbar-value', text: money( r.total, cur ) } )
				] ),
				h( 'span', { 'class': 'cd-hbar-meta', text: r.count + ( 1 === r.count ? ' payment' : ' payments' ) + ' · ' + share + '%' } )
			] );
		} ) ) );
	}

	// ---------------------------------------------------------- statuses

	function renderStatuses() {
		var box = ui.statuses;
		var st = state.summary.statuses;
		box.textContent = '';
		box.appendChild( h( 'div', { 'class': 'cd-card-head' }, [
			h( 'h2', { id: 'cd-statuses-h', 'class': 'cd-h', text: 'Payment attempts' } ),
			h( 'p', { 'class': 'cd-card-sub', text: 'All currencies. Select one to list those payments.' } )
		] ) );
		var order = [ 'paid', 'pending', 'review', 'failed', 'expired', 'cancelled' ];
		box.appendChild( h( 'ul', { 'class': 'cd-statlist' }, order.filter( function ( k ) {
			return st[ k ] || 'paid' === k || 'pending' === k || 'review' === k;
		} ).map( function ( k ) {
			return h( 'li', {}, [ h( 'button', {
				type: 'button',
				'class': 'cd-stat' + ( 'review' === k && st[ k ] ? ' is-alert' : '' ),
				'aria-pressed': state.list.status === k ? 'true' : 'false',
				on: { click: function () {
					state.list.status = state.list.status === k ? '' : k;
					ui.fStatus.value = state.list.status;
					state.list.page = 1;
					renderStatuses();
					loadList();
					ui.list.scrollIntoView( { behavior: matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth', block: 'start' } );
				} }
			}, [ statusChip( k ), h( 'span', { 'class': 'cd-stat-n', text: num( st[ k ] || 0, 0 ) } ) ] ) ] );
		} ) ) );
		if ( st.review ) {
			box.appendChild( h( 'p', { 'class': 'cd-note', text: 'Needs attention: money arrived that did not match an open payment, or a payment Cray could not confirm. Open it to see why.' } ) );
		}
	}

	// -------------------------------------------------------------- list

	function select( label, options, onChange ) {
		var el = h( 'select', { 'aria-label': label, on: { change: function () { onChange( el.value ); } } },
			options.map( function ( o ) { return h( 'option', { value: o[ 0 ], text: o[ 1 ] } ); } ) );
		return el;
	}

	function buildList() {
		var box = ui.list;
		var searchTimer;
		ui.fSearch = h( 'input', { type: 'search', placeholder: 'Name, email, phone or reference', 'aria-label': 'Search payments', on: { input: function () {
			clearTimeout( searchTimer );
			searchTimer = setTimeout( function () {
				state.list.search = ui.fSearch.value.trim();
				state.list.page = 1;
				loadList();
			}, 300 );
		} } } );
		ui.fStatus = select( 'Status', [ [ '', 'All statuses' ] ].concat( Object.keys( cfg.statuses ).map( function ( k ) { return [ k, cfg.statuses[ k ] ]; } ) ), function ( v ) {
			state.list.status = v; state.list.page = 1; loadList(); if ( state.summary ) { renderStatuses(); }
		} );
		ui.fMethod = select( 'Method', [ [ '', 'All methods' ] ].concat( Object.keys( cfg.methods ).map( function ( k ) { return [ k, cfg.methods[ k ] ]; } ) ), function ( v ) {
			state.list.method = v; state.list.page = 1; loadList();
		} );
		ui.fCurrency = select( 'Currency paid in', [ [ '', 'All currencies' ] ].concat( cfg.currencies.map( function ( c ) { return [ c, c ]; } ) ), function ( v ) {
			state.list.currency = v; state.list.page = 1; loadList();
		} );
		ui.export = h( 'a', { 'class': 'cd-btn', href: '#', text: 'Download CSV' } );

		box.appendChild( h( 'div', { 'class': 'cd-card-head' }, [
			h( 'h2', { id: 'cd-list-h', 'class': 'cd-h', text: 'Payments' } ),
			ui.export
		] ) );
		box.appendChild( h( 'div', { 'class': 'cd-listfilters' }, [ ui.fSearch, ui.fStatus, ui.fMethod, ui.fCurrency ] ) );
		ui.count = h( 'p', { 'class': 'cd-count', 'aria-live': 'polite' } );
		ui.tbody = h( 'tbody' );
		box.appendChild( ui.count );
		box.appendChild( h( 'div', { 'class': 'cd-tablewrap' }, [
			h( 'table', { 'class': 'cd-table cd-table--list' }, [
				h( 'thead', {}, [ h( 'tr', {}, [
					h( 'th', { scope: 'col', text: 'Date' } ),
					h( 'th', { scope: 'col', text: 'Payer' } ),
					h( 'th', { scope: 'col', text: 'Method' } ),
					h( 'th', { scope: 'col', 'class': 'num', text: 'Amount' } ),
					h( 'th', { scope: 'col', text: 'Status' } ),
					h( 'th', { scope: 'col' }, [ h( 'span', { 'class': 'cd-sr', text: 'Details' } ) ] )
				] ) ] ),
				ui.tbody
			] )
		] ) );
		ui.prev = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Previous', on: { click: function () { state.list.page--; loadList(); } } } );
		ui.next = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Next', on: { click: function () { state.list.page++; loadList(); } } } );
		ui.pageInfo = h( 'span', { 'class': 'cd-pageinfo' } );
		box.appendChild( h( 'nav', { 'class': 'cd-pager', 'aria-label': 'Pages' }, [ ui.prev, ui.pageInfo, ui.next ] ) );
	}

	function listParams() {
		var p = rangeParams();
		Object.keys( state.list ).forEach( function ( k ) { p[ k ] = state.list[ k ]; } );
		return p;
	}

	var listSeq = 0;
	function loadList( quiet ) {
		var mine = ++listSeq;
		var params = listParams();
		var exp = Object.assign( {}, params, { _wpnonce: cfg.nonce } );
		delete exp.page;
		ui.export.href = cfg.rest + 'export' + ( cfg.rest.indexOf( '?' ) > -1 ? '&' : '?' ) + new URLSearchParams( exp ).toString();
		if ( ! quiet ) {
			ui.list.classList.add( 'is-loading' );
		}
		return api( 'transactions', params ).then( function ( d ) {
			if ( mine !== listSeq ) {
				return;
			}
			renderRows( d );
		} ).catch( function ( e ) {
			if ( ! quiet ) {
				showError( e );
			} else {
				throw e;
			}
		} ).then( function () {
			if ( mine === listSeq ) {
				ui.list.classList.remove( 'is-loading' );
			}
		} );
	}

	function amountCell( t ) {
		var kids = [ h( 'span', { 'class': 'cd-amt', text: money( t.pay_amount, t.pay_currency ) } ) ];
		if ( t.pay_currency !== t.currency ) {
			kids.push( h( 'span', { 'class': 'cd-amt-sub', text: 'for ' + money( t.amount, t.currency ) } ) );
		}
		return h( 'td', { 'class': 'num' }, kids );
	}

	function renderRows( d ) {
		var rows = d.items;
		ui.tbody.textContent = '';
		var first = ( d.page - 1 ) * cfg.perPage + 1;
		ui.count.textContent = d.total ? ( d.total > rows.length ? 'Showing ' + first + '–' + ( first + rows.length - 1 ) + ' of ' + d.total : d.total + ( 1 === d.total ? ' payment' : ' payments' ) ) : '';
		if ( ! rows.length ) {
			var filtered = state.list.status || state.list.method || state.list.currency || state.list.search;
			ui.tbody.appendChild( h( 'tr', {}, [ h( 'td', { colspan: 6, 'class': 'cd-empty' }, [
				filtered ? 'No payments match these filters in this period. ' : 'No payments in this period.',
				filtered ? h( 'button', { type: 'button', 'class': 'cd-link', text: 'Clear filters', on: { click: clearFilters } } ) : null
			] ) ] ) );
		}
		rows.forEach( function ( t ) {
			var open = h( 'button', { type: 'button', 'class': 'cd-link', text: 'Details', 'aria-label': 'Details for ' + t.reference, on: { click: function () { openDetail( t ); } } } );
			ui.tbody.appendChild( h( 'tr', { 'class': 'cd-row', on: { click: function ( e ) {
				if ( e.target === open ) {
					return;
				}
				if ( window.getSelection && String( window.getSelection() ) ) {
					return;
				}
				openDetail( t );
			} } }, [
				h( 'td', { 'class': 'cd-when', text: t.when } ),
				h( 'td', {}, [
					h( 'span', { 'class': 'cd-payer', text: t.customer_name || t.customer_email || '—' } ),
					t.customer_name && t.customer_email ? h( 'span', { 'class': 'cd-payer-sub', text: t.customer_email } ) : null
				] ),
				h( 'td', {}, [ h( 'span', { text: t.method_label } ), t.provider && 'usdt' !== t.method ? h( 'span', { 'class': 'cd-payer-sub', text: t.provider } ) : null ] ),
				amountCell( t ),
				h( 'td', {}, [ statusChip( t.status ) ] ),
				h( 'td', { 'class': 'cd-open' }, [ open ] )
			] ) );
		} );
		ui.prev.disabled = d.page <= 1;
		ui.next.disabled = d.page >= d.pages;
		ui.pageInfo.textContent = d.pages > 1 ? 'Page ' + d.page + ' of ' + d.pages : '';
		ui.prev.hidden = ui.next.hidden = d.pages <= 1;
	}

	function clearFilters() {
		state.list = { status: '', method: '', currency: '', search: '', page: 1 };
		ui.fSearch.value = ui.fStatus.value = ui.fMethod.value = ui.fCurrency.value = '';
		if ( state.summary ) {
			renderStatuses();
		}
		loadList();
	}

	// ------------------------------------------------------------ detail

	function openDetail( t ) {
		var dlg = ui.dialog;
		dlg.textContent = '';
		var msg = h( 'p', { 'class': 'cd-dialog-msg', role: 'status' } );
		var fields = [
			[ 'Amount to pay', money( t.pay_amount, t.pay_currency ) ],
			t.pay_currency !== t.currency ? [ 'Price', money( t.amount, t.currency ) ] : null,
			t.amount_received ? [ 'Received', money( t.amount_received, t.pay_currency ) ] : null,
			[ 'Method', t.method_label + ( t.provider && 'usdt' !== t.method ? ' (' + t.provider + ')' : '' ) ],
			[ 'Payer', t.customer_name ],
			[ 'Email', t.customer_email ],
			[ 'Phone', t.customer_phone ],
			[ 'For', t.description ],
			[ 'Started', t.created ],
			[ 'Paid', t.paid ],
			'pending' === t.status ? [ 'Expires', t.expires ] : null,
			[ 'Last checked with Cray', t.checked ],
			[ 'Reference', t.reference ],
			[ 'Cray reference', t.provider_reference ],
			[ 'Paid to', t.pay_to ],
			[ 'Environment', cfg.envs[ t.environment ] || t.environment ],
			[ 'Note', t.status_note ]
		].filter( function ( f ) { return f && f[ 1 ]; } );

		var actions = h( 'div', { 'class': 'cd-dialog-actions' } );
		function act( path, label, confirmText, getBody ) {
			var b = h( 'button', { type: 'button', 'class': 'cd-btn', text: label, on: { click: function () {
				var body = getBody ? getBody() : undefined;
				if ( getBody && ! body ) {
					msg.textContent = 'Enter the transaction ID from your Cray dashboard first.';
					return;
				}
				if ( confirmText && ! window.confirm( confirmText ) ) {
					return;
				}
				b.disabled = true;
				msg.textContent = 'Working…';
				api( 'transactions/' + t.id + '/' + path, null, 'POST', body ).then( function ( row ) {
					openDetail( row );
					ui.dialog.querySelector( '.cd-dialog-msg' ).textContent = 'Status: ' + ( cfg.statuses[ row.status ] || row.status ) + '.';
					reload( false );
				} ).catch( function ( e ) {
					b.disabled = false;
					msg.textContent = e.message;
				} );
			} } } );
			return b;
		}
		if ( t.can_recheck ) {
			actions.appendChild( act( 'recheck', 'Check with Cray' ) );
		}
		var link = null;
		if ( t.can_link ) {
			var txid = h( 'input', { type: 'text', id: 'cd-txid', autocomplete: 'off', spellcheck: 'false', maxlength: '100' } );
			link = h( 'div', { 'class': 'cd-dialog-link' }, [
				h( 'label', { 'for': 'cd-txid', text: 'Paid, but not confirmed? Enter the Cray transaction ID' } ),
				h( 'div', { 'class': 'cd-dialog-link-row' }, [
					txid,
					act( 'deposit', 'Confirm payment', 'Only do this if your Cray dashboard shows this transaction paid ' + money( t.pay_amount, t.pay_currency ) + ' into account ' + t.pay_to + '. Continue?', function () {
						var v = txid.value.trim();
						return v ? { transaction_id: v } : null;
					} )
				] )
			] );
		}
		if ( t.can_mark ) {
			actions.appendChild( act( 'received', 'Mark as received', 'Only do this after you have confirmed in your Cray dashboard that ' + money( t.pay_amount, t.pay_currency ) + ' arrived at the USDT address. Mark this payment as received?' ) );
		}
		if ( t.order_url ) {
			actions.appendChild( h( 'a', { 'class': 'cd-btn cd-btn--quiet', href: t.order_url, text: 'Open order #' + t.order_id } ) );
		}
		var close = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Close', on: { click: function () { dlg.close(); } } } );
		actions.appendChild( close );

		dlg.appendChild( h( 'div', { 'class': 'cd-dialog-head' }, [
			h( 'h2', { id: 'cd-dialog-h', 'class': 'cd-h', text: money( t.pay_amount, t.pay_currency ) } ),
			statusChip( t.status )
		] ) );
		dlg.appendChild( h( 'dl', { 'class': 'cd-dl' }, fields.reduce( function ( acc, f ) {
			acc.push( h( 'dt', { text: f[ 0 ] } ) );
			acc.push( h( 'dd', { text: f[ 1 ] } ) );
			return acc;
		}, [] ) ) );
		if ( link ) {
			dlg.appendChild( link );
		}
		dlg.appendChild( msg );
		dlg.appendChild( actions );
		if ( ! dlg.open ) {
			dlg.showModal();
		}
		close.focus();
	}

	// -------------------------------------------------------------- boot

	// ------------------------------------------------------ views & look

	/** Shared with cray-dashboard-admin.js, which adds the Settings and Payment form views. */
	var CD = window.CD = {
		cfg: cfg,
		h: h,
		s: s,
		api: api,
		state: state,
		writeHash: writeHash,
		dialog: function () { return ui.dialog; },
		views: {},
		dirty: function () { return false; },
		refreshOverview: function () { if ( state.summary ) { reload( false ); } }
	};

	var viewRoots = {};
	var overviewLoaded = false;

	function showView( name, force ) {
		if ( ! force && name !== state.view && CD.dirty() && ! window.confirm( 'You have unsaved changes on this screen. Leave without saving?' ) ) {
			syncNav();
			return;
		}
		if ( name !== state.view ) {
			state.sub = ''; // A view's sub-tab belongs to that view; its show() restores its own.
		}
		state.view = name;
		if ( 'overview' !== name && ! viewRoots[ name ] ) {
			viewRoots[ name ] = h( 'main', { 'class': 'cd-main cd-view cd-view--' + name } );
			app.appendChild( viewRoots[ name ] );
			if ( CD.views[ name ] ) {
				CD.views[ name ].mount( viewRoots[ name ] );
			}
		}
		ui.main.hidden = 'overview' !== name;
		Object.keys( viewRoots ).forEach( function ( k ) { viewRoots[ k ].hidden = k !== name; } );
		if ( 'overview' === name ) {
			state.sub = '';
			if ( ! overviewLoaded ) {
				overviewLoaded = true;
				reload( true );
			} else {
				reload( false );
			}
		} else if ( CD.views[ name ] && CD.views[ name ].show ) {
			CD.views[ name ].show();
		}
		writeHash();
		syncNav();
		window.scrollTo( 0, 0 );
	}
	CD.showView = showView;

	function syncNav() {
		Array.prototype.forEach.call( document.querySelectorAll( '#cd-views [data-view]' ), function ( a ) {
			if ( a.getAttribute( 'data-view' ) === state.view ) {
				a.setAttribute( 'aria-current', 'page' );
			} else {
				a.removeAttribute( 'aria-current' );
			}
		} );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '#cd-views [data-view]' ), function ( a ) {
		a.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			showView( a.getAttribute( 'data-view' ) );
		} );
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( CD.dirty() ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );

	// Look: light/dark and colour scheme, saved per user.
	function buildLook() {
		var T = window.CDTheme;
		var prefs = Object.assign( {}, T.data.prefs );
		var saveTimer;
		function save() {
			T.apply( prefs, T.data );
			clearTimeout( saveTimer );
			saveTimer = setTimeout( function () {
				api( 'prefs', null, 'POST', prefs ).catch( function () {} );
			}, 400 );
			sync();
			if ( state.summary && 'overview' === state.view ) {
				renderChart();
			}
		}
		var themeBtns = [ [ 'system', 'System' ], [ 'light', 'Light' ], [ 'dark', 'Dark' ] ].map( function ( t ) {
			return h( 'button', { type: 'button', 'data-theme': t[ 0 ], text: t[ 1 ], on: { click: function () { prefs.theme = t[ 0 ]; save(); } } } );
		} );
		var names = { brand: 'Your brand colour', blue: 'Blue', teal: 'Teal', green: 'Green', violet: 'Violet', rose: 'Rose', amber: 'Amber', graphite: 'Graphite' };
		var swatches = Object.keys( T.data.schemes ).map( function ( k ) {
			var base = 'brand' === k ? ( T.data.brand || T.data.schemes.blue ) : T.data.schemes[ k ];
			return h( 'button', { type: 'button', 'class': 'cd-swatch', 'data-scheme': k, 'aria-label': names[ k ] || k, title: names[ k ] || k, style: '--sw:' + base, on: { click: function () { prefs.scheme = k; save(); } } } );
		} );
		var custom = h( 'input', { type: 'color', 'class': 'cd-swatch-input', 'aria-label': 'Custom colour', value: T.rgb( prefs.custom ) ? prefs.custom : '#1f5fbf' } );
		custom.addEventListener( 'input', function () { prefs.scheme = 'custom'; prefs.custom = custom.value; save(); } );
		var customWrap = h( 'label', { 'class': 'cd-swatch cd-swatch--custom', 'data-scheme': 'custom', title: 'Custom colour' }, [ custom ] );

		var panel = h( 'div', { 'class': 'cd-look-panel', id: 'cd-look-panel', hidden: true, role: 'dialog', 'aria-label': 'Appearance' }, [
			h( 'p', { 'class': 'cd-look-h', text: 'Mode' } ),
			h( 'div', { 'class': 'cd-seg cd-seg--theme', role: 'group', 'aria-label': 'Mode' }, themeBtns ),
			h( 'p', { 'class': 'cd-look-h', text: 'Colour' } ),
			h( 'div', { 'class': 'cd-swatches', role: 'group', 'aria-label': 'Colour scheme' }, swatches.concat( [ customWrap ] ) ),
			h( 'p', { 'class': 'cd-look-note', text: 'Saved for your account. Colours are adjusted where needed so text stays readable.' } )
		] );
		var toggle = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet cd-look-btn', 'aria-expanded': 'false', 'aria-controls': 'cd-look-panel' }, [
			h( 'span', { 'class': 'cd-look-dot', 'aria-hidden': 'true' } ), 'Appearance'
		] );
		function open( on ) {
			panel.hidden = ! on;
			toggle.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
		}
		toggle.addEventListener( 'click', function () { open( panel.hidden ); } );
		document.addEventListener( 'click', function ( e ) {
			if ( ! panel.hidden && ! panel.contains( e.target ) && ! toggle.contains( e.target ) ) {
				open( false );
			}
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && ! panel.hidden ) {
				open( false );
				toggle.focus();
			}
		} );
		function sync() {
			themeBtns.forEach( function ( b ) { b.setAttribute( 'aria-pressed', b.getAttribute( 'data-theme' ) === prefs.theme ? 'true' : 'false' ); } );
			swatches.concat( [ customWrap ] ).forEach( function ( b ) {
				var on = b.getAttribute( 'data-scheme' ) === prefs.scheme;
				b.classList.toggle( 'is-on', on );
				if ( 'BUTTON' === b.nodeName ) {
					b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
				}
			} );
		}
		sync();
		var tools = document.getElementById( 'cd-tools' );
		tools.insertBefore( h( 'div', { 'class': 'cd-look' }, [ toggle, panel ] ), tools.firstChild );
	}

	build();
	buildLook();
	// The settings and form views come from a second script; start once every script has run.
	function firstView() { showView( state.view, true ); }
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', firstView );
	} else {
		setTimeout( firstView, 0 );
	}
	// A pasted or bookmarked #view= link on an open dashboard switches the view.
	window.addEventListener( 'hashchange', function () {
		var v = new URLSearchParams( location.hash.slice( 1 ) ).get( 'view' );
		v = [ 'settings', 'form', 'logs' ].indexOf( v ) > -1 ? v : 'overview';
		if ( v !== state.view ) {
			showView( v );
			if ( v !== state.view ) {
				writeHash(); // Stayed put to keep unsaved changes.
			}
		}
	} );
	document.addEventListener( 'visibilitychange', function () {
		if ( ! document.hidden && state.summary && 'overview' === state.view ) {
			reload( false );
		}
	} );
	ui.dialog.addEventListener( 'click', function ( e ) {
		if ( e.target === ui.dialog ) {
			ui.dialog.close();
		}
	} );
}() );
