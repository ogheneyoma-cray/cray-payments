/*
 * Cray Payments dashboard: Settings and Payment form views. Everything the
 * wp-admin screens do, through the dashboard's admin REST routes.
 * Secrets never come to the browser: the server reports only whether each is set.
 */
( function () {
	'use strict';

	var CD = window.CD;
	if ( ! CD ) {
		return;
	}
	var h = CD.h;
	var api = CD.api;

	// ------------------------------------------------------------ shared

	var uid = 0;
	function id( prefix ) {
		uid += 1;
		return 'cd-' + prefix + '-' + uid;
	}

	/** Label + control + optional help, as one row. */
	function row( label, control, help, opts ) {
		opts = opts || {};
		if ( 'LABEL' === control.nodeName || ( ( 'DIV' === control.nodeName || 'P' === control.nodeName ) && ! control.labelFor ) ) {
			opts.group = true;
		}
		var cid = control.id || ( control.id = id( 'f' ) );
		var forId = control.labelFor || cid;
		var helpEl = help ? h( 'p', { 'class': 'cd-help', id: cid + '-help', text: help } ) : null;
		if ( helpEl && control.setAttribute ) {
			control.setAttribute( 'aria-describedby', cid + '-help' );
		}
		return h( 'div', { 'class': 'cd-field' + ( opts.className ? ' ' + opts.className : '' ) }, [
			opts.group
				? h( 'p', { 'class': 'cd-label', id: cid + '-label', text: label } )
				: h( 'label', { 'class': 'cd-label', 'for': forId, text: label } ),
			h( 'div', { 'class': 'cd-control' }, [ control, helpEl ] )
		] );
	}

	function input( value, attrs ) {
		var el = h( 'input', Object.assign( { type: 'text' }, attrs || {} ) );
		el.value = null === value || undefined === value ? '' : String( value );
		return el;
	}

	function select( options, value, attrs ) {
		var el = h( 'select', attrs || {}, options.map( function ( o ) {
			return h( 'option', { value: o[ 0 ], text: o[ 1 ] } );
		} ) );
		el.value = String( value );
		return el;
	}

	function toggle( checked, label ) {
		var box = h( 'input', { type: 'checkbox', role: 'switch' } );
		box.checked = !! checked;
		var wrap = h( 'label', { 'class': 'cd-switch' }, [ box, h( 'span', { 'class': 'cd-switch-track', 'aria-hidden': 'true' } ), h( 'span', { text: label } ) ] );
		wrap.box = box;
		return wrap;
	}

	function card( title, sub, kids, extra ) {
		return h( 'section', { 'class': 'cd-card cd-form-card' + ( extra ? ' ' + extra : '' ) }, [
			h( 'div', { 'class': 'cd-card-head' }, [
				h( 'div', {}, [ h( 'h2', { 'class': 'cd-h', text: title } ), sub ? h( 'p', { 'class': 'cd-card-sub', text: sub } ) : null ] )
			] )
		].concat( kids ) );
	}

	/** One message line per view, announced to screen readers. */
	function notice( el, type, text ) {
		el.textContent = '';
		el.className = 'cd-notice cd-notice--' + ( type || 'info' );
		el.hidden = ! text;
		if ( text ) {
			el.appendChild( h( 'p', { text: text } ) );
		}
	}

	function copyButton( text ) {
		var b = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet cd-btn--small', text: 'Copy' } );
		b.addEventListener( 'click', function () {
			( navigator.clipboard ? navigator.clipboard.writeText( text ) : Promise.reject() ).then( function () {
				b.textContent = 'Copied';
				setTimeout( function () { b.textContent = 'Copy'; }, 1500 );
			} ).catch( function () {
				window.prompt( 'Copy this:', text );
			} );
		} );
		return b;
	}

	/** Sticky bar shown while a view has unsaved changes. */
	function saveBar( onSave, onDiscard ) {
		var msg = h( 'span', { 'class': 'cd-savebar-msg', text: 'Unsaved changes' } );
		var save = h( 'button', { type: 'button', 'class': 'cd-btn', text: 'Save changes' } );
		var discard = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Discard' } );
		save.addEventListener( 'click', onSave );
		discard.addEventListener( 'click', onDiscard );
		var bar = h( 'div', { 'class': 'cd-savebar', hidden: true, role: 'region', 'aria-label': 'Unsaved changes' }, [ msg, h( 'div', { 'class': 'cd-savebar-actions' }, [ discard, save ] ) ] );
		bar.save = save;
		bar.msg = msg;
		return bar;
	}

	var dirtyViews = {};
	CD.dirty = function () {
		return Object.keys( dirtyViews ).some( function ( k ) { return dirtyViews[ k ]; } );
	};

	function subTabs( items, current, onPick ) {
		var nav = h( 'div', { 'class': 'cd-subtabs', role: 'tablist' } );
		items.forEach( function ( it ) {
			var b = h( 'button', { type: 'button', role: 'tab', 'data-key': it[ 0 ], 'aria-selected': it[ 0 ] === current ? 'true' : 'false', tabindex: it[ 0 ] === current ? '0' : '-1' }, it[ 2 ] ? [ h( 'span', { 'class': 'cd-tab-dot', 'aria-hidden': 'true' } ), it[ 1 ] ] : [ it[ 1 ] ] );
			b.classList.toggle( 'is-in-use', !! it[ 2 ] );
			b.addEventListener( 'click', function () { onPick( it[ 0 ] ); } );
			b.addEventListener( 'keydown', function ( e ) {
				var d = 'ArrowRight' === e.key ? 1 : 'ArrowLeft' === e.key ? -1 : 0;
				if ( d ) {
					e.preventDefault();
					var i = ( items.findIndex( function ( x ) { return x[ 0 ] === it[ 0 ]; } ) + d + items.length ) % items.length;
					onPick( items[ i ][ 0 ], true );
				}
			} );
			nav.appendChild( b );
		} );
		return nav;
	}

	// ========================================================== SETTINGS

	var S = { root: null, data: null, draft: {}, tab: 'connection', env: null, status: {}, busy: false };

	function setDraft( key, value ) {
		S.draft[ key ] = value;
		dirtyViews.settings = true;
		S.bar.hidden = false;
	}

	function settingsMount( root ) {
		S.root = root;
		S.notice = h( 'div', { 'class': 'cd-notice', hidden: true, role: 'status', 'aria-live': 'polite' } );
		S.body = h( 'div', { 'class': 'cd-settings-body' } );
		S.bar = saveBar( settingsSave, function () {
			S.draft = {};
			dirtyViews.settings = false;
			S.bar.hidden = true;
			renderSettings();
		} );
		root.appendChild( h( 'div', { 'class': 'cd-view-head' }, [
			h( 'h2', { 'class': 'cd-view-title', text: 'Settings' } ),
			h( 'p', { 'class': 'cd-card-sub', text: 'The same settings as Cray Payments → Settings in WordPress admin.' } )
		] ) );
		root.appendChild( S.notice );
		root.appendChild( S.body );
		root.appendChild( S.bar );
		var t = CD.state.sub;
		S.tab = [ 'connection', 'payments', 'general' ].indexOf( t ) > -1 ? t : 'connection';
		S.body.appendChild( h( 'p', { 'class': 'cd-empty', text: 'Loading settings…' } ) );
		api( 'settings' ).then( function ( d ) {
			S.data = d;
			S.env = S.env || d.environment;
			renderSettings();
		} ).catch( function ( e ) { notice( S.notice, 'error', e.message ); } );
	}

	function settingsSave() {
		if ( S.busy ) {
			return;
		}
		var body = Object.assign( {}, S.draft );
		var keyChanged = Object.keys( body ).filter( function ( k ) { return /_api_key$/.test( k ) && body[ k ]; } ).map( function ( k ) { return k.replace( '_api_key', '' ); } );
		var slugChanged = 'dashboard_slug' in body && body.dashboard_slug !== S.data.dashboard_slug;
		S.busy = true;
		S.bar.save.disabled = true;
		S.bar.msg.textContent = 'Saving…';
		api( 'settings', null, 'POST', body ).then( function ( r ) {
			S.data = r.settings;
			S.draft = {};
			dirtyViews.settings = false;
			S.bar.hidden = true;
			notice( S.notice, r.type, r.message );
			renderSettings();
			CD.refreshOverview();
			if ( slugChanged && r.dashboard_url && r.dashboard_url.split( '#' )[ 0 ] !== location.href.split( '#' )[ 0 ] && -1 !== ( r.changed || [] ).indexOf( 'dashboard_slug' ) ) {
				notice( S.notice, 'info', r.message + ' The dashboard moved; opening its new address…' );
				setTimeout( function () { location.href = r.dashboard_url + '#view=settings&tab=general'; }, 1500 );
				return;
			}
			// A new API key: check it and fetch its subaccounts straight away.
			keyChanged.forEach( function ( env ) {
				if ( S.data.envs[ env ].configured ) {
					S.env = env;
					connectionAction( env, 'test' ).then( function () {
						if ( S.status[ env ] && S.status[ env ].ok ) {
							return connectionAction( env, 'subaccounts', S.status[ env ].message );
						}
					} );
				}
			} );
		} ).catch( function ( e ) {
			notice( S.notice, 'error', e.message );
		} ).then( function () {
			S.busy = false;
			S.bar.save.disabled = false;
			S.bar.msg.textContent = 'Unsaved changes';
		} );
	}

	/** Runs a connection action; `before` is an earlier message to keep in front. */
	function connectionAction( env, action, before ) {
		S.status[ env ] = { type: 'info', message: ( before ? before + ' ' : '' ) + ( 'subaccounts' === action ? 'Loading subaccounts from Cray…' : 'Checking the connection…' ), busy: true };
		renderSettings();
		return api( 'connection/' + env + '/' + action, null, 'POST' ).then( function ( r ) {
			S.data = r.settings;
			S.status[ env ] = { type: before && 'success' === r.type ? 'success' : r.type, message: ( before ? before + ' ' : '' ) + r.message, ok: !! r.ok };
		} ).catch( function ( e ) {
			S.status[ env ] = { type: 'error', message: ( before ? before + ' ' : '' ) + e.message };
		} ).then( renderSettings );
	}

	function usdtAction( env, method ) {
		if ( 'DELETE' === method && ! window.confirm( 'Remove this USDT address from the plugin? Payers will no longer see it and new deposits to it will not be matched. The address still exists in Cray.' ) ) {
			return;
		}
		if ( 'POST' === method && ! window.confirm( 'Ask Cray to create a permanent USDT address on ' + networkLabel( env ) + '? This cannot be undone from here; the network cannot change afterwards.' ) ) {
			return;
		}
		S.status[ env ] = { type: 'info', message: 'POST' === method ? 'Asking Cray for a USDT address…' : 'Removing the address…', busy: true };
		renderSettings();
		api( 'connection/' + env + '/usdt', null, method ).then( function ( r ) {
			S.data = r.settings;
			S.status[ env ] = { type: r.type, message: r.message };
		} ).catch( function ( e ) {
			S.status[ env ] = { type: 'error', message: e.message };
		} ).then( renderSettings );
	}

	function networkLabel( env ) {
		var key = ( env + '_usdt_network' ) in S.draft ? S.draft[ env + '_usdt_network' ] : S.data.envs[ env ].usdt_network;
		var n = S.data.envs[ env ].usdt_networks.filter( function ( x ) { return x.key === key; } )[ 0 ];
		return n ? n.label : key;
	}

	function val( key, fallback ) {
		return key in S.draft ? S.draft[ key ] : fallback;
	}

	function renderSettings() {
		var d = S.data;
		if ( ! d ) {
			return;
		}
		var keep = document.activeElement && S.body.contains( document.activeElement ) ? document.activeElement.id : '';
		S.body.textContent = '';
		if ( d.key_failed ) {
			S.body.appendChild( h( 'div', { 'class': 'cd-notice cd-notice--error' }, [ h( 'p', { text: 'Some saved keys cannot be decrypted: the WordPress security keys or the encryption key changed. Payments stay off until you enter those keys again below.' } ) ] ) );
		}
		S.body.appendChild( subTabs( [ [ 'connection', 'Connection' ], [ 'payments', 'Payment methods' ], [ 'general', 'General' ] ], S.tab, function ( t, focus ) {
			S.tab = t;
			CD.state.sub = t;
			CD.writeHash();
			renderSettings();
			if ( focus ) {
				S.body.querySelector( '.cd-subtabs [aria-selected="true"]' ).focus();
			}
		} ) );
		if ( 'connection' === S.tab ) {
			renderConnection();
		} else if ( 'payments' === S.tab ) {
			renderPayments();
		} else {
			renderGeneral();
		}
		if ( keep && document.getElementById( keep ) ) {
			document.getElementById( keep ).focus();
		}
	}

	function renderConnection() {
		var d = S.data;
		var live = 'live' === val( 'environment', d.environment );

		// What payments use right now: the real switch, not a filter.
		var sw = toggle( live, 'Live mode' );
		sw.box.addEventListener( 'change', function () {
			if ( sw.box.checked && ! window.confirm( 'Turn on Live mode? After you save, payments use your Live keys and real money moves.' ) ) {
				sw.box.checked = false;
				return;
			}
			setDraft( 'environment', sw.box.checked ? 'live' : 'sandbox' );
			renderSettings();
		} );
		var mode = card( 'Which keys payments use', '', [
			h( 'div', { 'class': 'cd-mode' + ( live ? ' is-live' : '' ) }, [
				sw,
				h( 'p', { 'class': 'cd-help', text: live ? 'On: payments use the Live settings and real money moves.' : 'Off: payments use the Test settings (Cray staging). No real money moves.' } ),
				live && ! d.envs.live.configured ? h( 'p', { 'class': 'cd-warn', text: 'The Live API key is not saved yet. Until it is, the payment form and checkout stay hidden in Live mode.' } ) : null,
				'environment' in S.draft ? h( 'p', { 'class': 'cd-help', text: 'Takes effect when you save.' } ) : null
			] )
		] );
		S.body.appendChild( mode );

		var hook = card( 'Webhook', 'Add this URL in the Cray dashboard for both environments.', [
			h( 'div', { 'class': 'cd-copyline' }, [ h( 'code', { text: d.webhook_url } ), copyButton( d.webhook_url ) ] ),
			d.https ? null : h( 'p', { 'class': 'cd-warn', text: 'Cray only delivers webhooks to HTTPS addresses, and this site is on HTTP. Card and mobile money still settle through status checks. Bank transfers and USDT need the webhook: without it, open the payment and enter its Cray transaction ID (bank transfer) or use "Mark as received" (USDT).' } )
		] );
		S.body.appendChild( hook );

		S.env = S.env || d.environment;
		var envTabs = subTabs( [ [ 'sandbox', d.envs.sandbox.label + ' settings', 'sandbox' === val( 'environment', d.environment ) ], [ 'live', d.envs.live.label + ' settings', 'live' === val( 'environment', d.environment ) ] ], S.env, function ( e, focus ) {
			S.env = e;
			renderSettings();
			if ( focus ) {
				S.body.querySelector( '.cd-envtabs [aria-selected="true"]' ).focus();
			}
		} );
		envTabs.classList.add( 'cd-envtabs' );
		S.body.appendChild( envTabs );
		S.body.appendChild( envCard( S.env ) );
	}

	function secretRow( env, key, label, help, multiline ) {
		var e = S.data.envs[ env ];
		var st = e.secrets[ key ];
		var name = env + '_' + key;
		var state = {
			saved: [ 'ok', 'Saved, encrypted' ],
			unreadable: [ 'bad', 'Saved, but cannot be decrypted. Enter it again or remove it.' ],
			empty: [ 'none', 'Not set' ],
			constant: [ 'ok', 'Set in wp-config.php (' + st.constant + ')' ]
		}[ st.state ];
		if ( 'constant' === st.state ) {
			return row( label, h( 'p', { 'class': 'cd-keystate is-ok', text: state[ 1 ] } ), help );
		}
		var field = multiline
			? h( 'textarea', { rows: 4, 'class': 'cd-code', autocomplete: 'off', spellcheck: 'false', placeholder: 'empty' === st.state ? '' : 'Paste a new value to replace the saved one' } )
			: h( 'input', { type: 'password', 'class': 'cd-code', autocomplete: 'new-password', spellcheck: 'false', placeholder: 'empty' === st.state ? '' : 'Enter a new value to replace the saved one' } );
		field.value = S.draft[ name ] || '';
		field.addEventListener( 'input', function () {
			if ( field.value.trim() ) {
				setDraft( name, field.value );
			} else {
				delete S.draft[ name ];
			}
		} );
		var kids = [ h( 'p', { 'class': 'cd-keystate is-' + state[ 0 ], text: state[ 1 ] } ), field ];
		if ( 'empty' !== st.state ) {
			var rm = h( 'input', { type: 'checkbox' } );
			rm.checked = !! S.draft[ 'clear_' + name ];
			rm.addEventListener( 'change', function () {
				if ( rm.checked ) {
					setDraft( 'clear_' + name, 1 );
				} else {
					delete S.draft[ 'clear_' + name ];
				}
			} );
			kids.push( h( 'label', { 'class': 'cd-check cd-check--small' }, [ rm, ' Remove saved value' ] ) );
		}
		var wrap = h( 'div', { 'class': 'cd-secret' }, kids );
		field.id = id( 'f' );
		wrap.labelFor = field.id;
		return row( label, wrap, help );
	}

	function envCard( env ) {
		var d = S.data;
		var e = d.envs[ env ];
		var p = env + '_';
		var inUse = val( 'environment', d.environment ) === env;
		var status = S.status[ env ];

		var testBtn = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Test connection', disabled: ! e.configured || ( status && status.busy ) } );
		testBtn.addEventListener( 'click', function () { connectionAction( env, 'test' ); } );
		var subBtn = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Load subaccounts', disabled: ! e.configured || ( status && status.busy ) } );
		subBtn.addEventListener( 'click', function () { connectionAction( env, 'subaccounts' ); } );

		var base = input( val( p + 'base_url', e.base_url ), { type: 'url', 'class': 'cd-code', spellcheck: 'false' } );
		base.addEventListener( 'input', function () { setDraft( p + 'base_url', base.value ); } );

		var sign = toggle( !! +val( p + 'sign_requests', e.sign_requests ), 'Sign every request with an ES256 key (X-Signature)' );
		sign.box.addEventListener( 'change', function () { setDraft( p + 'sign_requests', sign.box.checked ? 1 : 0 ); } );

		var kid;
		if ( e.signing_key_id_constant ) {
			kid = h( 'p', { 'class': 'cd-keystate is-ok', text: 'Set in wp-config.php (' + e.signing_key_id_constant + ')' } );
		} else {
			kid = input( val( p + 'signing_key_id', e.signing_key_id ), { 'class': 'cd-code', spellcheck: 'false' } );
			kid.addEventListener( 'input', function () { setDraft( p + 'signing_key_id', kid.value ); } );
		}

		var sub;
		if ( e.subaccount_constant ) {
			sub = h( 'p', { 'class': 'cd-keystate is-ok', text: 'Set in wp-config.php (' + e.subaccount_constant + ')' } );
		} else if ( e.subaccounts.length ) {
			var opts = [ [ '', 'Select a subaccount' ] ].concat( e.subaccounts.map( function ( x ) { return [ x.id, ( x.name + ' ' + x.email ).trim() || x.id ]; } ) );
			sub = select( opts, val( p + 'subaccount_id', e.subaccount ) );
			sub.addEventListener( 'change', function () { setDraft( p + 'subaccount_id', sub.value ); } );
		} else {
			sub = h( 'div', {}, [
				h( 'p', { 'class': 'cd-keystate is-' + ( e.subaccount_set ? 'ok' : 'none' ), text: e.subaccount_set ? 'A subaccount is set. Load subaccounts to see or change it.' : 'None yet. Save the API key, then load subaccounts from Cray.' } ),
				h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet cd-btn--small', text: 'Load subaccounts', disabled: ! e.configured, on: { click: function () { connectionAction( env, 'subaccounts' ); } } } )
			] );
		}

		var usdt;
		if ( e.wallet ) {
			usdt = h( 'div', { 'class': 'cd-wallet' }, [
				h( 'div', { 'class': 'cd-copyline' }, [ h( 'code', { text: e.wallet.address } ), copyButton( e.wallet.address ) ] ),
				h( 'p', { 'class': 'cd-help', text: 'Permanent · ' + e.wallet.network + ' · asset ' + e.wallet.asset + '. Shown to every payer who picks USDT; each payment asks for a slightly different amount so deposits can be matched.' } ),
				h( 'button', { type: 'button', 'class': 'cd-link cd-link--danger', text: 'Remove address', on: { click: function () { usdtAction( env, 'DELETE' ); } } } )
			] );
		} else {
			var net = select( e.usdt_networks.map( function ( n ) { return [ n.key, n.label ]; } ), val( p + 'usdt_network', e.usdt_network ), { 'aria-label': 'USDT network' } );
			net.addEventListener( 'change', function () { setDraft( p + 'usdt_network', net.value ); renderSettings(); } );
			var unsavedNet = ( p + 'usdt_network' ) in S.draft;
			var req = h( 'button', { type: 'button', 'class': 'cd-btn', text: 'Request permanent USDT address', disabled: ! e.configured || unsavedNet } );
			req.addEventListener( 'click', function () { usdtAction( env, 'POST' ); } );
			usdt = h( 'div', { 'class': 'cd-inline' }, [ net, req,
				! e.configured ? h( 'p', { 'class': 'cd-warn', text: 'Save this environment\'s API key first.' } ) : null,
				unsavedNet ? h( 'p', { 'class': 'cd-help', text: 'Save the network change first.' } ) : null
			] );
		}

		var statusEl = status ? h( 'div', { 'class': 'cd-notice cd-notice--' + status.type, role: 'status' }, [ h( 'p', { text: status.message } ) ] ) : null;

		return h( 'section', { 'class': 'cd-card cd-form-card cd-envcard cd-envcard--' + env, role: 'tabpanel' }, [
			h( 'div', { 'class': 'cd-card-head' }, [
				h( 'div', {}, [
					h( 'h2', { 'class': 'cd-h', text: e.label + ' settings' } ),
					h( 'p', { 'class': 'cd-card-sub', text: inUse ? 'Payments use these settings.' : ( 'live' === env ? 'Not in use. Turn on Live mode above to use them.' : 'Not in use. Turn off Live mode above to use them.' ) } )
				] ),
				h( 'span', { 'class': 'cd-pill ' + ( e.configured ? 'is-ok' : 'is-missing' ), text: e.configured ? 'API key set' : 'API key missing' } )
			] ),
			h( 'div', { 'class': 'cd-inline cd-envactions' }, [ testBtn, subBtn, h( 'span', { 'class': 'cd-help', text: 'Uses the saved values. Save first after changing anything.' } ) ] ),
			statusEl,
			row( 'API base URL', base, 'live' === env ? 'Cray production API, e.g. https://pay.connectramp.com/api' : 'Cray staging API. No real money moves here.' ),
			secretRow( env, 'api_key', 'API key (Secret Key)', 'live' === env ? 'Your live Secret Key from the Cray dashboard. Webhooks are verified with it too.' : 'Your staging Secret Key from the Cray dashboard.' ),
			row( 'Card subaccount', sub, 'Card payments use Cray Hosted Checkout and need a subaccount.' ),
			row( 'USDT address', usdt, e.wallet ? '' : 'Creates one permanent deposit address in Cray on the chosen network. USDT is offered to payers once it exists.' ),
			h( 'details', { 'class': 'cd-advanced' }, [
				h( 'summary', { text: 'Request signing and key rotation' } ),
				row( 'Request signing', sign, 'Turn on if Test connection reports SIGNATURE_REQUIRED.' ),
				secretRow( env, 'signing_key', 'Signing private key (PEM)', 'Generate with: openssl ecparam -name prime256v1 -genkey -noout -out cray-signing-key.pem, and register the public key in the Cray dashboard.', true ),
				row( 'Signing key ID (kid)', kid ),
				secretRow( env, 'webhook_keys', 'Previous API key', 'Only while rotating keys, so webhooks signed with the old Secret Key still verify. Clear it once the rotation is done.', true )
			] )
		] );
	}

	function renderPayments() {
		var d = S.data;
		var methods = val( 'methods', d.methods );
		var mlist = h( 'div', { 'class': 'cd-checks' }, Object.keys( d.method_labels ).map( function ( k ) {
			var box = h( 'input', { type: 'checkbox', value: k } );
			box.checked = methods.indexOf( k ) > -1;
			box.addEventListener( 'change', function () {
				var cur = val( 'methods', d.methods ).filter( function ( m ) { return m !== k; } );
				if ( box.checked ) {
					cur.push( k );
				}
				setDraft( 'methods', cur );
			} );
			return h( 'label', { 'class': 'cd-check' }, [ box, ' ' + d.method_labels[ k ] ] );
		} ) );

		var offered = val( 'currencies', d.currencies.filter( function ( c ) { return c.offered; } ).map( function ( c ) { return c.code; } ) );
		var ctable = h( 'table', { 'class': 'cd-table cd-table--settings' }, [
			h( 'thead', {}, [ h( 'tr', {}, [ h( 'th', { scope: 'col', text: 'Offer' } ), h( 'th', { scope: 'col', text: 'Currency' } ), h( 'th', { scope: 'col', text: 'Ways to pay now' } ), h( 'th', { scope: 'col', text: 'Not available' } ) ] ) ] ),
			h( 'tbody', {}, d.currencies.map( function ( c ) {
				var box = h( 'input', { type: 'checkbox', id: 'cd-cur-' + c.code } );
				box.checked = offered.indexOf( c.code ) > -1;
				box.addEventListener( 'change', function () {
					var cur = val( 'currencies', offered ).filter( function ( x ) { return x !== c.code; } );
					if ( box.checked ) {
						cur.push( c.code );
					}
					setDraft( 'currencies', cur );
				} );
				return h( 'tr', {}, [
					h( 'td', {}, [ box ] ),
					h( 'td', {}, [ h( 'label', { 'for': 'cd-cur-' + c.code }, [ h( 'strong', { text: c.code } ), ' ', h( 'span', { 'class': 'cd-help-inline', text: c.name } ) ] ) ] ),
					h( 'td', { text: c.ways.length ? c.ways.join( ', ' ) : 'None: payers will not see it' , 'class': c.ways.length ? '' : 'cd-warn-text' } ),
					h( 'td', { 'class': 'cd-help-inline', text: c.missing.join( ' · ' ) } )
				] );
			} ) )
		] );

		var cards = String( val( 'card_currencies', d.card_currencies ) ).split( ',' ).map( function ( x ) { return x.trim(); } ).filter( Boolean );
		var clist = h( 'div', { 'class': 'cd-chips' }, d.currencies.map( function ( c ) {
			var box = h( 'input', { type: 'checkbox' } );
			box.checked = cards.indexOf( c.code ) > -1;
			box.addEventListener( 'change', function () {
				var cur = String( val( 'card_currencies', d.card_currencies ) ).split( ',' ).map( function ( x ) { return x.trim(); } ).filter( function ( x ) { return x && x !== c.code; } );
				if ( box.checked ) {
					cur.push( c.code );
				}
				setDraft( 'card_currencies', cur.join( ',' ) );
			} );
			return h( 'label', { 'class': 'cd-chip' }, [ box, h( 'span', { text: c.code } ) ] );
		} ) );

		var fee = select( [ [ 'merchant', 'Merchant (you)' ], [ 'customer', 'Customer' ] ], val( 'fee_bearer', d.fee_bearer ) );
		fee.addEventListener( 'change', function () { setDraft( 'fee_bearer', fee.value ); } );
		var va = select( [ [ 'bloc', 'Bloc' ], [ 'palmpay', 'PalmPay' ] ], val( 'va_provider', d.va_provider ) );
		va.addEventListener( 'change', function () { setDraft( 'va_provider', va.value ); renderSettings(); } );
		var life = input( val( 'va_expiry_seconds', d.va_expiry_seconds ), { type: 'number', min: 1800, max: 86400, step: 60, 'class': 'cd-num' } );
		life.addEventListener( 'input', function () { setDraft( 'va_expiry_seconds', life.value ); } );
		var rates = h( 'textarea', { rows: 5, 'class': 'cd-code', spellcheck: 'false' } );
		rates.value = val( 'usdt_rates', d.usdt_rates );
		rates.addEventListener( 'input', function () { setDraft( 'usdt_rates', rates.value ); } );

		S.body.appendChild( card( 'Payment methods', 'Each payment only shows the methods that work for its currency.', [
			row( 'Enabled methods', mlist, 'Bank transfer is NGN only; mobile money covers NGN, GHS, KES, ZMW, XOF, XAF and MZN; Instant EFT is ZAR only and Cray must turn it on for your account; card uses the card currencies below; USDT needs a USDT address and, for other currencies, a USDT rate.', { group: true } )
		] ) );
		S.body.appendChild( card( 'Currencies offered', 'Payers can switch between the ticked currencies on forms with a custom amount. A currency appears only when at least one way to pay works for it.', [ h( 'div', { 'class': 'cd-tablewrap' }, [ ctable ] ) ] ) );
		S.body.appendChild( card( 'Card', '', [
			row( 'Card currencies', clist, 'Only tick currencies Cray has enabled for card on your account.', { group: true } ),
			row( 'Card fees paid by', fee )
		] ) );
		S.body.appendChild( card( 'Bank transfer', 'Each bank transfer gets its own one-time NGN account.', [
			row( 'Provider', va ),
			'palmpay' === val( 'va_provider', d.va_provider ) ? row( 'Account lifetime (seconds)', life, 'Between 1,800 (30 minutes) and 86,400 (24 hours). Bloc accounts always expire after about 30 minutes.' ) : null
		] ) );
		S.body.appendChild( card( 'USDT rates', '', [
			row( 'Rates', rates, 'One per line: currency units per 1 USDT, e.g. USD=1 or NGN=1600. Payers in these currencies can pay in USDT. Keep them current.' )
		] ) );
	}

	function renderGeneral() {
		var d = S.data;
		var name = input( val( 'business_name', d.business_name ) );
		name.addEventListener( 'input', function () { setDraft( 'business_name', name.value ); } );
		var page = select( [ [ '0', 'Back to the payment page' ] ].concat( d.pages.map( function ( p ) { return [ String( p.id ), p.title ]; } ) ), String( val( 'success_page_id', d.success_page_id ) ) );
		page.addEventListener( 'change', function () { setDraft( 'success_page_id', +page.value ); } );
		var slug = input( val( 'dashboard_slug', d.dashboard_slug ), { 'class': 'cd-code', spellcheck: 'false' } );
		slug.addEventListener( 'input', function () { setDraft( 'dashboard_slug', slug.value ); } );
		var logging = select( [ [ 'full', 'Everything' ], [ 'private', 'Without personal details' ], [ 'off', 'Off' ] ], val( 'logging', d.logging ) );
		logging.addEventListener( 'change', function () { setDraft( 'logging', logging.value ); } );
		var debug = toggle( !! +val( 'debug', d.debug ), 'Log API requests and responses (secrets are hidden)' );
		debug.box.addEventListener( 'change', function () { setDraft( 'debug', debug.box.checked ? 1 : 0 ); } );

		S.body.appendChild( card( 'Business', '', [
			row( 'Business name', name, 'Used as the bank transfer account name and on Cray\'s payment pages.' ),
			row( 'After payment, go to', page, 'For the payment form only. WooCommerce orders use the order-received page.' )
		] ) );
		S.body.appendChild( card( 'This dashboard', '', [
			row( 'Address', ( function () { var w = h( 'div', { 'class': 'cd-prefixed' }, [ h( 'span', { 'class': 'cd-prefix', text: d.home } ), slug ] ); slug.id = id( 'slug' ); w.labelFor = slug.id; return w; }() ), 'Only administrators can open it. After saving a new address, the dashboard moves there.' )
		] ) );
		S.body.appendChild( card( 'Troubleshooting', '', [
			row( 'Logging', logging, 'What the Logs tab keeps: webhooks received and what the plugin did. "Without personal details" hides who paid but keeps amounts and transaction IDs. Applies to new entries. Payments are confirmed the same way whatever you choose.' ),
			row( 'Debug log', debug, 'Also logs every request to Cray and its response. Turn off when done.' ),
			row( 'Key encryption', h( 'p', { 'class': 'cd-keystate is-' + ( 'database' === d.key_source ? 'bad' : 'ok' ), text: {
				constant: 'Keys are encrypted with CRAY_PAYMENTS_ENCRYPTION_KEY from wp-config.php.',
				'wp-config': 'Keys are encrypted with the security keys in wp-config.php. Adding CRAY_PAYMENTS_ENCRYPTION_KEY there keeps them readable if those keys are ever changed.',
				database: 'wp-config.php has no security keys, so the encryption key sits in the database next to the keys. Add CRAY_PAYMENTS_ENCRYPTION_KEY to wp-config.php, then enter the keys again.'
			}[ d.key_source ] } ) )
		] ) );
	}

	CD.views.settings = {
		mount: settingsMount,
		show: function () {
			CD.state.sub = S.tab;
			if ( S.data && ! dirtyViews.settings ) {
				api( 'settings' ).then( function ( d ) { S.data = d; renderSettings(); } ).catch( function () {} );
			}
		}
	};

	// ====================================================== PAYMENT FORM

	var F = { data: null, draft: { look: {}, form: null, texts: {} }, screen: 'form', device: 'desktop', openGroups: {} };

	function fval( key ) {
		if ( key in F.draft.look ) {
			return F.draft.look[ key ];
		}
		return F.data.look[ key ];
	}
	function formVals() {
		return F.draft.form || F.data.form;
	}
	function textVal( key, saved ) {
		return key in F.draft.texts ? F.draft.texts[ key ] : saved;
	}
	function markForm() {
		dirtyViews.form = true;
		F.bar.hidden = false;
		queuePreview();
	}
	function setLook( key, value, rerender ) {
		F.draft.look[ key ] = value;
		markForm();
		if ( rerender ) {
			renderForm();
		}
	}
	function setFormVal( key, value, rerender ) {
		if ( ! F.draft.form ) {
			F.draft.form = JSON.parse( JSON.stringify( F.data.form ) );
		}
		F.draft.form[ key ] = value;
		markForm();
		if ( rerender ) {
			renderForm();
		}
	}

	function formMount( root ) {
		F.root = root;
		F.notice = h( 'div', { 'class': 'cd-notice', hidden: true, role: 'status', 'aria-live': 'polite' } );
		F.editor = h( 'div', { 'class': 'cd-editor' } );
		F.previewCol = h( 'div', { 'class': 'cd-previewcol' } );
		F.bar = saveBar( formSave, function () {
			F.draft = { look: {}, form: null, texts: {} };
			dirtyViews.form = false;
			F.bar.hidden = true;
			renderForm();
			queuePreview();
		} );
		root.appendChild( h( 'div', { 'class': 'cd-view-head' }, [
			h( 'h2', { 'class': 'cd-view-title', text: 'Payment form' } ),
			h( 'div', { 'class': 'cd-copyline' }, [ h( 'span', { 'class': 'cd-help', text: 'Put this on any page:' } ), h( 'code', { text: '[cray_payment_form]' } ), copyButton( '[cray_payment_form]' ) ] )
		] ) );
		root.appendChild( F.notice );
		root.appendChild( h( 'div', { 'class': 'cd-formlayout' }, [ F.editor, F.previewCol ] ) );
		root.appendChild( F.bar );
		F.editor.appendChild( h( 'p', { 'class': 'cd-empty', text: 'Loading the payment form…' } ) );
		api( 'form' ).then( function ( d ) {
			F.data = d;
			renderForm();
			buildPreview();
		} ).catch( function ( e ) { notice( F.notice, 'error', e.message ); } );
	}

	function formSave() {
		var body = Object.assign( {}, F.draft.look );
		if ( F.draft.form ) {
			Object.assign( body, F.draft.form );
		}
		if ( Object.keys( F.draft.texts ).length ) {
			body.texts = F.draft.texts;
		}
		F.bar.save.disabled = true;
		F.bar.msg.textContent = 'Saving…';
		api( 'form', null, 'POST', body ).then( function ( r ) {
			F.data = r.form;
			F.draft = { look: {}, form: null, texts: {} };
			dirtyViews.form = false;
			F.bar.hidden = true;
			notice( F.notice, r.type, r.message );
			renderForm();
			queuePreview();
		} ).catch( function ( e ) {
			notice( F.notice, 'error', e.message );
		} ).then( function () {
			F.bar.save.disabled = false;
			F.bar.msg.textContent = 'Unsaved changes';
		} );
	}

	var THUMBS = {
		classic: '<rect x="34" y="8" width="52" height="64" rx="5" fill="var(--t-paper)" stroke="var(--t-line)"/><rect x="41" y="16" width="26" height="5" rx="2" fill="var(--t-ink)"/><rect x="41" y="28" width="38" height="3" rx="1.5" fill="var(--t-line)"/><rect x="41" y="36" width="38" height="3" rx="1.5" fill="var(--t-line)"/><rect x="41" y="44" width="38" height="8" rx="2" fill="var(--t-line)"/><rect x="41" y="58" width="38" height="7" rx="2" fill="var(--t-btn)"/>',
		split: '<rect x="4" y="8" width="112" height="64" rx="5" fill="var(--t-paper)" stroke="var(--t-line)"/><path d="M9 8h51v64H9a5 5 0 0 1-5-5V13a5 5 0 0 1 5-5z" fill="var(--t-panel)"/><rect x="11" y="15" width="14" height="8" rx="2" fill="#fff"/><rect x="11" y="48" width="36" height="5" rx="2" fill="#fff"/><rect x="11" y="57" width="26" height="3" rx="1.5" fill="#fff" opacity=".7"/><rect x="70" y="22" width="38" height="3" rx="1.5" fill="var(--t-line)"/><rect x="70" y="30" width="38" height="3" rx="1.5" fill="var(--t-line)"/><rect x="70" y="38" width="38" height="8" rx="2" fill="var(--t-line)"/><rect x="70" y="52" width="38" height="7" rx="2" fill="var(--t-btn)"/>',
		spotlight: '<rect x="28" y="4" width="64" height="72" rx="5" fill="var(--t-paper)" stroke="var(--t-line)"/><path d="M33 4h54a5 5 0 0 1 5 5v14H28V9a5 5 0 0 1 5-5z" fill="var(--t-panel)"/><rect x="50" y="15" width="20" height="16" rx="4" fill="#fff" stroke="var(--t-line)"/><rect x="45" y="36" width="30" height="4" rx="2" fill="var(--t-ink)"/><rect x="36" y="46" width="48" height="3" rx="1.5" fill="var(--t-line)"/><rect x="36" y="53" width="48" height="7" rx="2" fill="var(--t-line)"/><rect x="36" y="64" width="48" height="6" rx="2" fill="var(--t-btn)"/>'
	};

	function colorField( key, fallback, allowEmpty ) {
		var cur = fval( key ) || '';
		var picker = h( 'input', { type: 'color', 'class': 'cd-colorpick' } );
		picker.value = /^#[0-9a-f]{6}$/i.test( cur ) ? cur : fallback;
		var text = input( cur, { 'class': 'cd-code cd-colortext', placeholder: allowEmpty ? 'Theme default' : fallback, maxlength: 7, spellcheck: 'false' } );
		picker.addEventListener( 'input', function () { text.value = picker.value; setLook( key, picker.value ); } );
		text.addEventListener( 'change', function () {
			var v = text.value.trim();
			if ( v && ! /^#?[0-9a-f]{6}$/i.test( v ) ) {
				text.value = cur;
				return;
			}
			v = v && '#' !== v[ 0 ] ? '#' + v : v;
			if ( v ) {
				picker.value = v;
			}
			setLook( key, v );
		} );
		var kids = [ picker, text ];
		if ( allowEmpty ) {
			kids.push( h( 'button', { type: 'button', 'class': 'cd-link', text: 'Use theme default', on: { click: function () { text.value = ''; setLook( key, '', true ); } } } ) );
		}
		var wrap = h( 'div', { 'class': 'cd-inline cd-colorfield' }, kids );
		text.id = id( 'c' );
		wrap.labelFor = text.id;
		return wrap;
	}

	function imageField( key, urlKey, label ) {
		var cur = +fval( key ) || 0;
		var url = key in F.draft.look ? F.draft.urls && F.draft.urls[ key ] : F.data.look[ urlKey ];
		var kids = [];
		if ( cur && url ) {
			kids.push( h( 'img', { 'class': 'cd-imgthumb', src: url, alt: '' } ) );
		}
		kids.push( h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet cd-btn--small', text: cur ? 'Replace' : 'Choose image', on: { click: function () {
			pickImage( label, function ( img ) {
				F.draft.urls = F.draft.urls || {};
				F.draft.urls[ key ] = img.url;
				setLook( key, img.id, true );
			} );
		} } } ) );
		if ( cur ) {
			kids.push( h( 'button', { type: 'button', 'class': 'cd-link cd-link--danger', text: 'Remove', on: { click: function () { setLook( key, 0, true ); } } } ) );
		}
		var wrap = h( 'div', { 'class': 'cd-inline cd-imagefield' }, kids );
		wrap.id = id( 'img' );
		return wrap;
	}

	/** Media library picker: choose an existing image or upload one. */
	function pickImage( title, done ) {
		var dlg = h( 'dialog', { 'class': 'cd-dialog cd-dialog--wide', 'aria-label': title } );
		var grid = h( 'div', { 'class': 'cd-imggrid', role: 'list' }, [ h( 'p', { 'class': 'cd-empty', text: 'Loading images…' } ) ] );
		var msg = h( 'p', { 'class': 'cd-dialog-msg', role: 'status' } );
		var file = h( 'input', { type: 'file', accept: 'image/*', 'class': 'cd-sr', id: id( 'up' ) } );
		var up = h( 'label', { 'class': 'cd-btn', 'for': file.id, text: 'Upload an image' } );
		function close() { dlg.close(); dlg.remove(); }
		file.addEventListener( 'change', function () {
			var f = file.files && file.files[ 0 ];
			if ( ! f ) {
				return;
			}
			msg.textContent = 'Uploading ' + f.name + '…';
			fetch( F.data.media, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': CD.cfg.nonce, 'Content-Disposition': 'attachment; filename="' + f.name.replace( /["\\\r\n]/g, '' ) + '"', 'Content-Type': f.type || 'application/octet-stream' },
				body: f
			} ).then( function ( r ) {
				return r.json().then( function ( b ) {
					if ( ! r.ok ) {
						throw new Error( b && b.message ? b.message : 'Upload failed' );
					}
					return b;
				} );
			} ).then( function ( m ) {
				done( { id: m.id, url: ( m.media_details && m.media_details.sizes && m.media_details.sizes.medium ? m.media_details.sizes.medium.source_url : m.source_url ) } );
				close();
			} ).catch( function ( e ) { msg.textContent = e.message; } );
		} );
		dlg.appendChild( h( 'div', { 'class': 'cd-dialog-head' }, [ h( 'h2', { 'class': 'cd-h', text: title } ), h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Close', on: { click: close } } ) ] ) );
		dlg.appendChild( h( 'div', { 'class': 'cd-inline' }, F.data.canUpload ? [ up, file, h( 'span', { 'class': 'cd-help', text: 'or pick one from your media library.' } ) ] : [ h( 'span', { 'class': 'cd-help', text: 'Pick one from your media library.' } ) ] ) );
		dlg.appendChild( grid );
		dlg.appendChild( msg );
		document.body.appendChild( dlg );
		dlg.addEventListener( 'close', function () { dlg.remove(); } );
		dlg.showModal();
		fetch( F.data.media + ( F.data.media.indexOf( '?' ) > -1 ? '&' : '?' ) + 'media_type=image&per_page=40&_fields=id,source_url,media_details,alt_text,title', { credentials: 'same-origin', headers: { 'X-WP-Nonce': CD.cfg.nonce } } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( list ) {
				grid.textContent = '';
				if ( ! Array.isArray( list ) || ! list.length ) {
					grid.appendChild( h( 'p', { 'class': 'cd-empty', text: 'No images in the media library yet. Upload one.' } ) );
					return;
				}
				list.forEach( function ( m ) {
					var sizes = m.media_details && m.media_details.sizes ? m.media_details.sizes : {};
					var thumb = sizes.thumbnail ? sizes.thumbnail.source_url : m.source_url;
					var medium = sizes.medium ? sizes.medium.source_url : m.source_url;
					var name = m.alt_text || ( m.title && m.title.rendered ? m.title.rendered.replace( /<[^>]*>/g, '' ) : 'Image ' + m.id );
					grid.appendChild( h( 'button', { type: 'button', 'class': 'cd-imgpick', role: 'listitem', 'aria-label': name, on: { click: function () { done( { id: m.id, url: medium } ); close(); } } }, [ h( 'img', { src: thumb, alt: '', loading: 'lazy' } ) ] ) );
				} );
			} ).catch( function () { grid.textContent = 'Could not load the media library.'; } );
	}

	function renderForm() {
		var d = F.data;
		if ( ! d ) {
			return;
		}
		F.editor.textContent = '';
		var fv = formVals();
		var fixed = 'fixed' === fv.form_amount_mode;

		// Amount and currency.
		var modes = h( 'div', { 'class': 'cd-radios', role: 'radiogroup' }, [
			[ 'custom', 'Payers enter their own amount (donations, tips, top-ups)' ],
			[ 'fixed', 'Everyone pays the same fixed amount (tickets, fees, dues)' ]
		].map( function ( m ) {
			var r = h( 'input', { type: 'radio', name: 'cd-amount-mode', value: m[ 0 ] } );
			r.checked = fv.form_amount_mode === m[ 0 ];
			r.addEventListener( 'change', function () { setFormVal( 'form_amount_mode', m[ 0 ], true ); } );
			return h( 'label', { 'class': 'cd-check' }, [ r, ' ' + m[ 1 ] ] );
		} ) );
		modes.id = id( 'modes' );
		var cur = select( d.codes.map( function ( c ) { return [ c, c + ' — ' + d.names[ c ] ]; } ), fv.form_currency );
		cur.addEventListener( 'change', function () { setFormVal( 'form_currency', cur.value, true ); } );
		var amountKids = [
			row( 'Amount', modes, '', { group: true } ),
			row( 'Currency', cur, 'The currency the form opens in. The list is the currencies offered under Settings → Payment methods.' )
		];
		if ( fixed ) {
			var amt = input( fv.form_fixed_amount, { inputmode: 'decimal', 'class': 'cd-num' } );
			amt.addEventListener( 'input', function () { setFormVal( 'form_fixed_amount', amt.value ); } );
			amountKids.push( row( 'Fixed amount', amt, 'In the currency above. Payers cannot change it or the currency.' ) );
			if ( ! String( fv.form_fixed_amount || '' ).trim() ) {
				amountKids.push( h( 'p', { 'class': 'cd-warn', text: 'Enter the fixed amount, or the form shows a notice instead of a payment form.' } ) );
			}
		} else {
			var sw = toggle( !! +fv.form_switch, 'Let payers switch to any currency offered' );
			sw.box.addEventListener( 'change', function () { setFormVal( 'form_switch', sw.box.checked ? 1 : 0 ); } );
			amountKids.push( row( 'Other currencies', sw ) );
			var slots = d.presetSlots;
			var trows = d.codes.map( function ( code ) {
				var list = ( fv.form_presets[ code ] || [] ).slice();
				if ( 'string' === typeof fv.form_presets[ code ] ) {
					list = fv.form_presets[ code ].split( ',' );
				}
				var cells = [ h( 'th', { scope: 'row', text: code } ) ];
				for ( var i = 0; i < slots; i++ ) {
					( function ( i ) {
						var box = input( list[ i ] || '', { inputmode: 'decimal', 'aria-label': 'Suggested amount ' + ( i + 1 ) + ' in ' + code } );
						box.addEventListener( 'input', function () {
							var presets = JSON.parse( JSON.stringify( formVals().form_presets || {} ) );
							var arr = Array.isArray( presets[ code ] ) ? presets[ code ] : String( presets[ code ] || '' ).split( ',' ).filter( Boolean );
							while ( arr.length < slots ) {
								arr.push( '' );
							}
							arr[ i ] = box.value;
							presets[ code ] = arr;
							setFormVal( 'form_presets', presets );
						} );
						cells.push( h( 'td', {}, [ box ] ) );
					}( i ) );
				}
				var min = input( ( fv.form_minimums || {} )[ code ] || '', { inputmode: 'decimal', 'aria-label': 'Minimum in ' + code } );
				min.addEventListener( 'input', function () {
					var mins = JSON.parse( JSON.stringify( formVals().form_minimums || {} ) );
					mins[ code ] = min.value;
					setFormVal( 'form_minimums', mins );
				} );
				cells.push( h( 'td', {}, [ min ] ) );
				return h( 'tr', {}, cells );
			} );
			var head = [ h( 'th', { scope: 'col', text: 'Currency' } ), h( 'th', { scope: 'col', colspan: slots, text: 'Suggested amounts' } ), h( 'th', { scope: 'col', text: 'Minimum' } ) ];
			amountKids.push( h( 'div', { 'class': 'cd-field cd-field--wide' }, [
				h( 'p', { 'class': 'cd-label', text: 'Suggested amounts and minimums' } ),
				h( 'div', { 'class': 'cd-tablewrap' }, [ h( 'table', { 'class': 'cd-table cd-table--amounts' }, [ h( 'thead', {}, [ h( 'tr', {}, head ) ] ), h( 'tbody', {}, trows ) ] ) ] ),
				h( 'p', { 'class': 'cd-help', text: 'One amount per box (5,000 and 5000 both work). Leave boxes empty for none. Some methods add their own minimum, e.g. PalmPay 100 NGN.' } )
			] ) );
		}
		F.editor.appendChild( card( 'Amount and currency', '', amountKids ) );

		// Design.
		var design = fval( 'design' );
		var panel = fval( 'panel_color' ) || '#17203a';
		var designs = h( 'div', { 'class': 'cd-designs', role: 'radiogroup', 'aria-label': 'Design' }, Object.keys( d.designs ).map( function ( k ) {
			var r = h( 'input', { type: 'radio', name: 'cd-design', value: k, 'class': 'cd-sr' } );
			r.checked = design === k;
			r.addEventListener( 'change', function () { setLook( 'design', k, true ); } );
			var thumb = h( 'span', { 'class': 'cd-design-thumb', 'aria-hidden': 'true' } );
			thumb.innerHTML = '<svg viewBox="0 0 120 80" width="120" height="80" focusable="false">' + THUMBS[ k ] + '</svg>'; // Static markup, no data.
			return h( 'label', { 'class': 'cd-design' + ( design === k ? ' is-on' : '' ), style: '--t-panel:' + panel }, [ r, thumb, h( 'span', { text: d.designs[ k ] } ) ] );
		} ) );
		F.editor.appendChild( card( 'Design', 'Classic is a single card; Split screen puts your brand beside the form; Spotlight leads with a colour band and your logo.', [ designs ] ) );

		// Brand.
		var plate = toggle( !! +fval( 'logo_plate' ), 'Put the logo on a white tile' );
		plate.box.addEventListener( 'change', function () { setLook( 'logo_plate', plate.box.checked ? 1 : 0 ); } );
		var headline = input( fval( 'headline' ), { placeholder: d.business || '' } );
		headline.addEventListener( 'input', function () { setLook( 'headline', headline.value ); } );
		var tagline = h( 'textarea', { rows: 2 } );
		tagline.value = fval( 'tagline' ) || '';
		tagline.addEventListener( 'input', function () { setLook( 'tagline', tagline.value ); } );
		var corners = select( [ [ 'soft', 'Soft' ], [ 'square', 'Square' ], [ 'round', 'Round' ] ], fval( 'corners' ) );
		corners.addEventListener( 'change', function () { setLook( 'corners', corners.value ); } );
		var brandKids = [
			row( 'Brand colour', colorField( 'brand_color', '#1f5fbf', true ), 'Buttons and highlights. Text on it switches between black and white to stay readable.' ),
			'classic' !== design ? row( 'Panel colour', colorField( 'panel_color', '#17203a', false ) ) : null,
			row( 'Logo', imageField( 'logo_id', 'logo_url', 'Choose a logo' ), 'A square or wide PNG or SVG works best.' ),
			row( 'Logo tile', plate, 'Helps a dark or transparent logo stand out on the panel.' ),
			'classic' !== design ? row( 'Headline', headline, 'Leave empty to use the business name.' ) : null,
			'classic' !== design ? row( 'Tagline', tagline ) : null,
			row( 'Corners', corners )
		];
		if ( 'split' === design ) {
			brandKids.splice( 2, 0, row( 'Panel image', imageField( 'panel_image_id', 'panel_image_url', 'Choose a panel image' ), 'Shown behind the panel colour.' ) );
			var width = select( [ [ 'wide', 'Wide' ], [ 'full', 'Full width' ], [ 'content', 'Content width' ] ], fval( 'split_width' ) );
			width.addEventListener( 'change', function () { setLook( 'split_width', width.value ); } );
			brandKids.push( row( 'Width', width ) );
		}
		F.editor.appendChild( card( 'Brand', '', brandKids ) );

		// Texts.
		var groups = d.texts.map( function ( g ) {
			var changed = g.fields.filter( function ( f ) { return String( textVal( f.key, f.value ) || '' ).trim() !== ''; } ).length;
			var det = h( 'details', { 'class': 'cd-textgroup' }, [
				h( 'summary', {}, [ h( 'span', { text: g.title } ), changed ? h( 'span', { 'class': 'cd-pill is-ok', text: changed + ' changed' } ) : null ] )
			] );
			det.open = !! F.openGroups[ g.key ];
			det.addEventListener( 'toggle', function () { F.openGroups[ g.key ] = det.open; } );
			g.fields.forEach( function ( f ) {
				var el = f.long ? h( 'textarea', { rows: 2, placeholder: f.default } ) : input( '', { placeholder: f.default } );
				el.value = textVal( f.key, f.value ) || '';
				el.addEventListener( 'input', function () {
					F.draft.texts[ f.key ] = el.value;
					markForm();
				} );
				det.appendChild( row( f.label, el, f.note || ( f.default ? 'Leave empty for: ' + f.default : '' ) ) );
			} );
			return det;
		} );
		F.editor.appendChild( card( 'Wording', 'Every text payers see. Leave a box empty to use the default shown in grey.', groups ) );
	}

	// Preview: the real front-end form, rendered by the site with the unsaved values.
	function buildPreview() {
		var screens = [ [ 'form', 'Form' ], [ 'bank', 'Bank transfer details' ], [ 'usdt', 'USDT address' ], [ 'phone', 'Check your phone' ], [ 'return', 'Back from payment page' ], [ 'paid', 'Paid' ], [ 'failed', 'Failed' ] ];
		var scr = select( screens, F.screen, { 'aria-label': 'Screen' } );
		scr.addEventListener( 'change', function () { F.screen = scr.value; queuePreview( true ); } );
		var dev = h( 'div', { 'class': 'cd-seg', role: 'group', 'aria-label': 'Device' }, [ [ 'desktop', 'Desktop' ], [ 'phone', 'Phone' ] ].map( function ( x ) {
			return h( 'button', { type: 'button', 'data-dev': x[ 0 ], 'aria-pressed': F.device === x[ 0 ] ? 'true' : 'false', text: x[ 1 ], on: { click: function () {
				F.device = x[ 0 ];
				Array.prototype.forEach.call( dev.children, function ( b ) { b.setAttribute( 'aria-pressed', b.getAttribute( 'data-dev' ) === F.device ? 'true' : 'false' ); } );
				sizePreview();
			} } } );
		} ) );
		F.frameName = 'cd-preview-' + Date.now();
		F.frame = h( 'iframe', { name: F.frameName, title: 'Payment form preview', 'class': 'cd-frame', tabindex: '-1' } );
		F.stage = h( 'div', { 'class': 'cd-stage' }, [ F.frame ] );
		F.post = h( 'form', { method: 'post', target: F.frameName, hidden: true } );
		F.previewCol.appendChild( h( 'div', { 'class': 'cd-previewbox' }, [
			h( 'div', { 'class': 'cd-inline cd-previewbar' }, [ h( 'span', { 'class': 'cd-h', text: 'Preview' } ), scr, dev ] ),
			F.stage,
			h( 'p', { 'class': 'cd-help', text: 'Shows unsaved changes. Buttons in the preview do not start payments.' } ),
			F.post
		] ) );
		window.addEventListener( 'resize', sizePreview );
		sizePreview();
		queuePreview( true );
	}

	function sizePreview() {
		if ( ! F.stage ) {
			return;
		}
		var w = F.stage.clientWidth || 400;
		var vw = 'phone' === F.device ? 390 : 1280;
		var scale = Math.min( 1, w / vw );
		var vh = 'phone' === F.device ? 780 : 900;
		F.frame.style.width = vw + 'px';
		F.frame.style.height = vh + 'px';
		F.frame.style.transform = 'scale(' + scale + ')';
		F.stage.style.height = Math.round( vh * scale ) + 'px';
		F.stage.classList.toggle( 'is-phone', 'phone' === F.device );
	}

	var previewTimer;
	function queuePreview( now ) {
		if ( ! F.post ) {
			return;
		}
		clearTimeout( previewTimer );
		previewTimer = setTimeout( sendPreview, now ? 0 : 450 );
	}

	function sendPreview() {
		var f = F.post;
		f.textContent = '';
		f.action = F.data.preview;
		function add( name, value ) {
			var el = h( 'input', { type: 'hidden', name: name } );
			el.value = null === value || undefined === value ? '' : String( value );
			f.appendChild( el );
		}
		var map = { design: 'design', color: 'brand_color', panel_color: 'panel_color', logo: 'logo_id', image: 'panel_image_id', plate: 'logo_plate', headline: 'headline', tagline: 'tagline', corners: 'corners', width: 'split_width' };
		Object.keys( map ).forEach( function ( p ) { add( p, fval( map[ p ] ) ); } );
		F.data.texts.forEach( function ( g ) {
			g.fields.forEach( function ( t ) { add( 'texts[' + t.key + ']', textVal( t.key, t.value ) ); } );
		} );
		var fv = formVals();
		[ 'form_amount_mode', 'form_currency', 'form_fixed_amount', 'form_switch' ].forEach( function ( k ) { add( k, fv[ k ] ); } );
		Object.keys( fv.form_presets || {} ).forEach( function ( code ) {
			var list = fv.form_presets[ code ];
			( Array.isArray( list ) ? list : String( list ).split( ',' ) ).forEach( function ( v ) { add( 'form_presets[' + code + '][]', v ); } );
		} );
		Object.keys( fv.form_minimums || {} ).forEach( function ( code ) { add( 'form_minimums[' + code + ']', fv.form_minimums[ code ] ); } );
		add( 'screen', F.screen );
		f.submit();
	}

	CD.views.form = {
		mount: formMount,
		show: function () { sizePreview(); }
	};

	// ============================================================== LOGS

	var L = { show: '', search: '', page: 1, seq: 0 };
	var SIGNATURES = { valid: 'Signature valid', invalid: 'Signature not valid', missing: 'Not signed' };
	var LEVELS = { debug: 'Debug', info: 'Info', warning: 'Warning', error: 'Error' };

	function logsMount( root ) {
		L.tabs = h( 'div', { 'class': 'cd-seg', role: 'group', 'aria-label': 'Show' }, [ [ '', 'Everything' ], [ 'webhooks', 'Webhooks' ], [ 'problems', 'Problems' ] ].map( function ( t ) {
			return h( 'button', { type: 'button', 'data-show': t[ 0 ], text: t[ 1 ], on: { click: function () { L.show = t[ 0 ]; L.page = 1; loadLogs(); } } } );
		} ) );
		var search = h( 'input', { type: 'search', 'aria-label': 'Search logs', placeholder: 'Reference, transaction ID, account number…', maxlength: '100' } );
		var timer;
		search.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( function () { L.search = search.value.trim(); L.page = 1; loadLogs(); }, 300 );
		} );
		L.search_el = search;
		L.count = h( 'p', { 'class': 'cd-count', 'aria-live': 'polite' } );
		L.body = h( 'tbody' );
		L.prev = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Previous', on: { click: function () { L.page--; loadLogs(); } } } );
		L.next = h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Next', on: { click: function () { L.page++; loadLogs(); } } } );
		L.info = h( 'span', { 'class': 'cd-pageinfo' } );
		L.sub = h( 'p', { 'class': 'cd-card-sub', text: 'Every webhook this site receives, and what the plugin did.' } );
		root.appendChild( h( 'section', { 'class': 'cd-card', 'aria-labelledby': 'cd-logs-h' }, [
			h( 'div', { 'class': 'cd-card-head' }, [
				h( 'div', {}, [ h( 'h2', { id: 'cd-logs-h', 'class': 'cd-h', text: 'Logs' } ), L.sub ] ),
				h( 'button', { type: 'button', 'class': 'cd-btn cd-btn--quiet', text: 'Refresh', on: { click: function () { loadLogs(); } } } )
			] ),
			h( 'div', { 'class': 'cd-listfilters' }, [ L.tabs, search ] ),
			L.count,
			h( 'div', { 'class': 'cd-tablewrap' }, [ h( 'table', { 'class': 'cd-table cd-table--logs' }, [
				h( 'thead', {}, [ h( 'tr', {}, [
					h( 'th', { scope: 'col', text: 'Time' } ),
					h( 'th', { scope: 'col', text: 'Entry' } ),
					h( 'th', { scope: 'col', text: 'Result' } ),
					h( 'th', { scope: 'col', text: 'Environment' } ),
					h( 'th', { scope: 'col' }, [ h( 'span', { 'class': 'cd-sr', text: 'Details' } ) ] )
				] ) ] ),
				L.body
			] ) ] ),
			h( 'nav', { 'class': 'cd-pager', 'aria-label': 'Log pages' }, [ L.prev, L.info, L.next ] )
		] ) );
	}

	function loadLogs() {
		var mine = ++L.seq;
		Array.prototype.forEach.call( L.tabs.children, function ( b ) {
			b.setAttribute( 'aria-pressed', b.getAttribute( 'data-show' ) === L.show ? 'true' : 'false' );
		} );
		api( 'logs', { show: L.show, search: L.search, page: L.page } ).then( function ( d ) {
			if ( mine === L.seq ) {
				renderLogs( d );
			}
		} ).catch( function ( e ) {
			if ( mine === L.seq ) {
				L.count.textContent = 'Could not load the logs: ' + e.message;
			}
		} );
	}

	function logResult( r ) {
		if ( r.webhook ) {
			return [
				h( 'span', { 'class': 'cd-payer', text: r.outcome || LEVELS[ r.level ] || r.level } ),
				h( 'span', { 'class': 'cd-payer-sub' + ( 'invalid' === r.signature ? ' cd-warn-text' : '' ), text: SIGNATURES[ r.signature ] || '' } )
			];
		}
		return [ h( 'span', { 'class': 'warning' === r.level || 'error' === r.level ? 'cd-warn-text' : '', text: LEVELS[ r.level ] || r.level } ) ];
	}

	function renderLogs( d ) {
		L.body.textContent = '';
		L.sub.textContent = 'off' === d.logging
			? 'Logging is off, so nothing new is recorded. Turn it on under Settings → General. Existing entries are kept for ' + d.keep_days + ' days.'
			: 'Every webhook this site receives, and what the plugin did. Kept for ' + d.keep_days + ' days.' + ( 'private' === d.logging ? ' Payer details are hidden.' : '' );
		L.count.textContent = d.total ? d.total + ( 1 === d.total ? ' entry' : ' entries' ) : '';
		if ( ! d.items.length ) {
			var kids = [ L.search ? 'Nothing matches that search.' : ( 'off' === d.logging ? 'Logging is off.' : ( 'webhooks' === L.show ? 'No webhooks received yet. ' : 'Nothing logged yet.' ) ) ];
			if ( 'webhooks' === L.show && ! L.search && 'off' !== d.logging ) {
				kids.push( d.https ? 'Check that this address is set in your Cray dashboard: ' : 'Cray only sends webhooks to HTTPS addresses, and this site is on HTTP. Address: ' );
				kids.push( h( 'code', { text: d.webhook_url } ) );
			}
			L.body.appendChild( h( 'tr', {}, [ h( 'td', { colspan: 5, 'class': 'cd-empty' }, kids ) ] ) );
		}
		d.items.forEach( function ( r ) {
			var open = h( 'button', { type: 'button', 'class': 'cd-link', text: 'Details', 'aria-label': 'Details for ' + r.message + ', ' + r.when } );
			var tr = h( 'tr', { 'class': 'cd-row' }, [
				h( 'td', { 'class': 'cd-when', text: r.when } ),
				h( 'td', {}, [
					h( 'span', { 'class': 'cd-payer', text: r.message } ),
					h( 'span', { 'class': 'cd-payer-sub', text: ( r.webhook ? 'Webhook' : 'Activity' ) + ( r.reference ? ' · ' + r.reference : '' ) } )
				] ),
				h( 'td', {}, logResult( r ) ),
				h( 'td', { text: r.environment ? ( CD.cfg.envs[ r.environment ] || r.environment ) : '—' } ),
				h( 'td', { 'class': 'cd-open' }, [ open ] )
			] );
			tr.addEventListener( 'click', function () {
				if ( ! String( window.getSelection ? window.getSelection() : '' ) ) {
					openLog( r );
				}
			} );
			L.body.appendChild( tr );
		} );
		L.prev.hidden = L.next.hidden = d.pages <= 1;
		L.prev.disabled = d.page <= 1;
		L.next.disabled = d.page >= d.pages;
		L.info.textContent = d.pages > 1 ? 'Page ' + d.page + ' of ' + d.pages : '';
	}

	function openLog( r ) {
		var dlg = CD.dialog();
		var fields = [
			[ 'Time', r.when ],
			[ 'Type', r.webhook ? 'Webhook' : 'Activity' ],
			[ 'Level', LEVELS[ r.level ] || r.level ],
			[ 'Signature', SIGNATURES[ r.signature ] ],
			[ 'Result', r.outcome ],
			[ 'Environment', CD.cfg.envs[ r.environment ] ],
			[ 'Payment', r.reference ]
		].filter( function ( f ) { return f[ 1 ]; } );
		var close = h( 'button', { type: 'button', 'class': 'cd-btn', text: 'Close', on: { click: function () { dlg.close(); } } } );
		dlg.textContent = '';
		dlg.appendChild( h( 'div', { 'class': 'cd-dialog-head' }, [ h( 'h2', { id: 'cd-dialog-h', 'class': 'cd-h cd-log-title', text: r.message } ) ] ) );
		dlg.appendChild( h( 'dl', { 'class': 'cd-dl' }, fields.reduce( function ( acc, f ) {
			return acc.concat( [ h( 'dt', { text: f[ 0 ] } ), h( 'dd', { text: f[ 1 ] } ) ] );
		}, [] ) ) );
		if ( r.details ) {
			dlg.appendChild( h( 'pre', { 'class': 'cd-log-json', tabindex: '0', 'aria-label': 'Full entry', text: r.details } ) );
		}
		dlg.appendChild( h( 'div', { 'class': 'cd-dialog-actions' }, [ r.details ? copyButton( r.details ) : null, close ] ) );
		if ( ! dlg.open ) {
			dlg.showModal();
		}
		close.focus();
	}

	CD.views.logs = { mount: logsMount, show: function () { loadLogs(); } };
}() );
