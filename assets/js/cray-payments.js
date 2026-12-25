/* Cray Payments: payment form, currency + method picker and live status screen. No dependencies. */
( function () {
	'use strict';

	var cfg = window.CrayPayments || {};
	var t = cfg.i18n || {};
	var FINAL = [ 'paid', 'failed', 'expired', 'review', 'cancelled' ];
	var CURRENCIES = cfg.currencies || {};

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( k ) {
				if ( attrs[ k ] === null || attrs[ k ] === undefined ) {
					return;
				}
				if ( k === 'text' ) {
					node.textContent = attrs[ k ];
				} else if ( k === 'class' ) {
					node.className = attrs[ k ];
				} else {
					node.setAttribute( k, attrs[ k ] );
				}
			} );
		}
		( children || [] ).forEach( function ( c ) {
			if ( c ) {
				node.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
			}
		} );
		return node;
	}

	function decimalsOf( code ) {
		return CURRENCIES[ code ] ? CURRENCIES[ code ].decimals : 2;
	}

	function fmt( amount, code ) {
		var n = Number( amount );
		var info = CURRENCIES[ code ] || {};
		if ( isNaN( n ) ) {
			return code + ' ' + amount;
		}
		var d = decimalsOf( code );
		var num = n.toLocaleString( undefined, { minimumFractionDigits: d, maximumFractionDigits: d } );
		if ( code === 'USDT' ) {
			return num + ' USDT';
		}
		return ( info.symbol || code + ' ' ) + num;
	}

	function sprintf( str, value ) {
		return String( str || '%s' ).replace( '%s', value );
	}

	// ------------------------------------------------------------- utilities

	function copy( value, btn, label ) {
		var done = function () {
			btn.textContent = t.copied || 'Copied';
			btn.classList.add( 'is-done' );
			setTimeout( function () {
				btn.textContent = label;
				btn.classList.remove( 'is-done' );
			}, 1600 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( value ).then( done );
			return;
		}
		var tmp = el( 'textarea', { 'aria-hidden': 'true', class: 'cray-pay-sr' } );
		tmp.value = value;
		document.body.appendChild( tmp );
		tmp.select();
		try {
			document.execCommand( 'copy' );
			done();
		} catch ( e ) {}
		document.body.removeChild( tmp );
	}

	function copyButton( value, label ) {
		label = label || t.copy || 'Copy';
		return el( 'button', { type: 'button', class: 'cray-pay-copy', 'data-copy': value, 'data-label': label, text: label } );
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest && e.target.closest( '.cray-pay-copy[data-copy]' );
		if ( btn ) {
			copy( btn.getAttribute( 'data-copy' ), btn, btn.getAttribute( 'data-label' ) || btn.textContent );
		}
	} );

	function drawQr( node ) {
		if ( ! node || node.getAttribute( 'data-drawn' ) || ! window.CrayQR ) {
			return;
		}
		var svg = window.CrayQR.svg( node.getAttribute( 'data-qr' ), node.getAttribute( 'data-label' ) || ( t.address || 'Address' ) );
		if ( svg ) {
			node.innerHTML = svg; // Generated SVG markup, no user input.
			node.setAttribute( 'data-drawn', '1' );
		}
	}

	function icon( name ) {
		var paths = {
			ok: '<path d="M5 12.5 10 17l9-10"/>',
			bad: '<path d="M7 7l10 10M17 7 7 17"/>',
			wait: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
			phone: '<rect x="6.5" y="2.5" width="11" height="19" rx="2.5"/><path d="M10.5 18.5h3"/>',
			bank: '<path d="M3 9.5 12 4l9 5.5M5 10v7M9.5 10v7M14.5 10v7M19 10v7M3 20h18"/>',
			coin: '<circle cx="12" cy="12" r="9"/><path d="M8 8h8M12 8v9M8.5 11.2c1 .5 2.2.8 3.5.8s2.5-.3 3.5-.8"/>',
			check: '<path d="M12 3.5 4.5 6.5v5c0 4.3 3.1 7.8 7.5 9 4.4-1.2 7.5-4.7 7.5-9v-5z"/><path d="M9 12l2 2 4-4"/>',
		};
		var span = el( 'span', { class: 'cray-pay-slip-icon cray-pay-slip-icon--' + name, 'aria-hidden': 'true' } );
		span.innerHTML = '<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' + ( paths[ name ] || '' ) + '</svg>';
		return span;
	}

	// copyValue: what the Copy button puts on the clipboard (raw number / account / address), or null.
	function row( label, value, copyValue, big ) {
		return el( 'div', { class: 'cray-pay-row' + ( big ? ' cray-pay-row--big' : '' ) }, [
			el( 'dt', { text: label } ),
			el( 'dd', null, [ el( 'span', { class: 'cray-pay-row-value', text: value } ), copyValue ? copyButton( String( copyValue ) ) : null ] ),
		] );
	}

	// Plain digits for pasting into a bank or wallet app: "1000.00", "10.01".
	function rawAmount( amount, code ) {
		var n = Number( amount );
		return isNaN( n ) ? String( amount ) : n.toFixed( decimalsOf( code ) );
	}

	// ------------------------------------------------------------------ status

	function slip( tone, iconName, title, body ) {
		return el( 'div', { class: 'cray-pay-slip cray-pay-slip--' + tone }, [
			el( 'div', { class: 'cray-pay-slip-head' }, [
				icon( iconName ),
				el( 'div', null, [
					el( 'h3', { class: 'cray-pay-slip-title', text: title, tabindex: '-1' } ),
					body ? el( 'p', { class: 'cray-pay-slip-body', text: body } ) : null,
				] ),
			] ),
		] );
	}

	function footer( view ) {
		return el( 'p', { class: 'cray-pay-ref' }, [ ( t.reference || 'Reference' ) + ' ', el( 'code', { text: view.reference } ) ] );
	}

	function waiting() {
		return el( 'p', { class: 'cray-pay-waiting', role: 'status' }, [ el( 'span', { class: 'cray-pay-spinner', 'aria-hidden': 'true' } ), t.waiting ] );
	}

	function render( container, view ) {
		container.hidden = false;
		container.textContent = '';
		container.setAttribute( 'data-status', view.status );
		var ins = view.instructions || {};
		var box;

		if ( view.status === 'paid' ) {
			box = slip( 'ok', 'ok', t.paidTitle, t.paidBody );
			box.appendChild( el( 'dl', { class: 'cray-pay-rows' }, [
				row( t.amount, fmt( view.amount, view.currency ), null, true ),
				view.pay_currency === 'USDT' && view.currency !== 'USDT' ? row( 'USDT', fmt( view.pay_amount, 'USDT' ) ) : null,
			] ) );
			box.appendChild( footer( view ) );
			container.appendChild( box );
			if ( cfg.successUrl && container.getAttribute( 'data-context' ) !== 'woocommerce' && ! container.hasAttribute( 'data-preview' ) ) {
				setTimeout( function () { window.location.href = cfg.successUrl; }, 3000 );
			}
			return;
		}
		if ( view.status === 'review' ) {
			box = slip( 'info', 'check', t.reviewTitle, t.reviewBody );
			box.appendChild( footer( view ) );
			container.appendChild( box );
			return;
		}
		if ( view.status === 'failed' || view.status === 'expired' || view.status === 'cancelled' ) {
			var expired = view.status === 'expired';
			box = slip( 'bad', 'bad', expired ? t.expiredTitle : t.failedTitle, view.message || ( expired ? t.expiredBody : '' ) );
			if ( view.return_url ) {
				box.appendChild( el( 'a', { class: 'cray-pay-button', href: view.return_url, text: t.tryAgain } ) );
			}
			box.appendChild( footer( view ) );
			container.appendChild( box );
			return;
		}

		// Pending.
		if ( ins.type === 'bank_transfer' ) {
			box = slip( 'pending', 'bank', t.transferTitle, t.transferBody );
			box.appendChild( el( 'dl', { class: 'cray-pay-rows' }, [
				row( t.amount, fmt( ins.amount, ins.currency ), rawAmount( ins.amount, ins.currency ), true ),
				row( t.accountNumber, ins.account_number, ins.account_number, true ),
				row( t.bank, ins.bank ),
				row( t.accountName, ins.account_name ),
			] ) );
			if ( ins.expires_at ) {
				box.appendChild( countdown( new Date( ins.expires_at ).getTime() ) );
			}
		} else if ( ins.type === 'crypto' ) {
			box = slip( 'pending', 'coin', t.cryptoTitle, sprintf( t.cryptoBody, fmt( ins.amount, 'USDT' ) ) );
			var qr = el( 'div', { class: 'cray-pay-qr', 'data-qr': ins.address } );
			box.appendChild( el( 'div', { class: 'cray-pay-crypto' }, [
				qr,
				el( 'dl', { class: 'cray-pay-rows' }, [
					row( t.amount, fmt( ins.amount, 'USDT' ), rawAmount( ins.amount, 'USDT' ), true ),
					row( t.network, ins.network ),
					row( t.address, ins.address, ins.address ),
				] ),
			] ) );
			box.appendChild( el( 'p', { class: 'cray-pay-warn', text: sprintf( t.cryptoWarning, ins.network ) } ) );
			drawQr( qr );
		} else if ( ins.type === 'mobile_money_prompt' ) {
			box = slip( 'pending', 'phone', t.momoTitle, sprintf( t.momoBody, '+' + ( ins.phone || '' ) ) );
			box.classList.add( 'is-ringing' );
			box.appendChild( el( 'dl', { class: 'cray-pay-rows' }, [
				row( t.amount, fmt( view.amount, view.currency ), null, true ),
				ins.provider ? row( t.provider, ins.provider ) : null,
			] ) );
		} else if ( ins.type === 'redirect' && ins.redirect_url ) {
			// Shown when the payer comes back from the provider's page: lead with the confirmation, not another "pay" call.
			box = slip( 'pending', 'wait', t.confirmTitle, t.confirmBody );
			box.appendChild( el( 'dl', { class: 'cray-pay-rows' }, [
				row( t.amount, fmt( view.pay_amount || view.amount, view.pay_currency || view.currency ), null, true ),
			] ) );
			box.appendChild( el( 'a', { class: 'cray-pay-link cray-pay-link--plain', href: ins.redirect_url, text: t.notPaidYet } ) );
			if ( ins.other_urls ) {
				Object.keys( ins.other_urls ).forEach( function ( k ) {
					box.appendChild( el( 'a', { class: 'cray-pay-link', href: ins.other_urls[ k ], text: k.replace( /_url$/, '' ) } ) );
				} );
			}
		} else {
			box = slip( 'pending', 'wait', t.waiting, '' );
		}
		box.appendChild( waiting() );
		box.appendChild( footer( view ) );
		container.appendChild( box );
	}

	function countdown( until ) {
		var total = Math.max( 1, until - Date.now() );
		var bar = el( 'span', { class: 'cray-pay-meter-fill' } );
		var label = el( 'span', { class: 'cray-pay-meter-label' } );
		var wrap = el( 'div', { class: 'cray-pay-meter' }, [ label, el( 'span', { class: 'cray-pay-meter-track', 'aria-hidden': 'true' }, [ bar ] ) ] );
		function tick() {
			var leftMs = Math.max( 0, until - Date.now() );
			var left = Math.floor( leftMs / 1000 );
			var m = Math.floor( left / 60 );
			var s = left % 60;
			label.textContent = left > 0 ? t.expiresIn + ' ' + m + ':' + ( s < 10 ? '0' : '' ) + s : t.closed;
			bar.style.transform = 'scaleX(' + ( leftMs / total ) + ')';
			wrap.classList.toggle( 'is-low', left < 300 );
			if ( left > 0 && document.body.contains( wrap ) ) {
				setTimeout( tick, 1000 );
			}
		}
		setTimeout( tick, 0 );
		return wrap;
	}

	function poll( container, token ) {
		var started = Date.now();
		function next() {
			var elapsed = Date.now() - started;
			if ( elapsed > 6 * 60 * 60 * 1000 ) {
				return;
			}
			setTimeout( check, elapsed > 5 * 60 * 1000 ? 15000 : 5000 );
		}
		function check() {
			fetch( cfg.restUrl + 'payments/' + token, { headers: { 'X-WP-Nonce': cfg.nonce }, credentials: 'same-origin', cache: 'no-store' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( body ) {
					if ( body && body.transaction ) {
						if ( container.getAttribute( 'data-status' ) !== body.transaction.status ) {
							render( container, body.transaction );
							var title = container.querySelector( '.cray-pay-slip-title' );
							if ( title ) {
								title.focus();
							}
						}
						if ( FINAL.indexOf( body.transaction.status ) !== -1 ) {
							return;
						}
					}
					next();
				} )
				.catch( next );
		}
		next();
	}

	function showStatus( container, view ) {
		container.setAttribute( 'data-token', view.token );
		render( container, view );
		if ( FINAL.indexOf( view.status ) === -1 ) {
			poll( container, view.token );
		}
	}

	// ------------------------------------------------------------ method picker

	function scopeOf( node ) {
		return node.closest( '.cray-pay-form' ) || node.closest( '.payment_box' ) || node.closest( 'form' ) || document;
	}

	function currencyOf( scope ) {
		var methods = scope.querySelector( '.cray-pay-methods' );
		return methods ? methods.getAttribute( 'data-currency' ) : '';
	}

	function fillProviders( scope, currency, country ) {
		var select = scope.querySelector( '.cray-pay-provider' );
		if ( ! select ) {
			return;
		}
		var momo = cfg.momo || {};
		var list = {};
		if ( currency === 'XOF' ) {
			var c = ( momo.xofCountries || {} )[ country ];
			list = c ? c.providers : {};
		} else {
			list = ( momo.providers || {} )[ currency ] || {};
		}
		var keep = select.value;
		select.textContent = '';
		select.appendChild( el( 'option', { value: '', text: t.selectProvider } ) );
		Object.keys( list ).forEach( function ( k ) {
			select.appendChild( el( 'option', { value: k, text: list[ k ] } ) );
		} );
		if ( list[ keep ] ) {
			select.value = keep;
		}
	}

	function checkedMethod( scope ) {
		var checked = scope.querySelector( 'input[name="cray_method"]:checked' );
		return checked ? checked.value : '';
	}

	function syncExtras( scope ) {
		var method = checkedMethod( scope );
		scope.querySelectorAll( '.cray-pay-extra' ).forEach( function ( box ) {
			box.hidden = box.getAttribute( 'data-for' ) !== method;
			if ( ! box.hidden ) {
				drawQr( box.querySelector( '.cray-pay-qr' ) );
			}
		} );
		scope.querySelectorAll( '.cray-pay-method' ).forEach( function ( tile ) {
			tile.classList.toggle( 'is-checked', tile.getAttribute( 'data-method' ) === method );
		} );
	}

	document.addEventListener( 'change', function ( e ) {
		var target = e.target;
		if ( target.name === 'cray_method' ) {
			syncExtras( scopeOf( target ) );
		}
		if ( target.classList && target.classList.contains( 'cray-pay-country' ) ) {
			fillProviders( scopeOf( target ), currencyOf( scopeOf( target ) ), target.value );
		}
	} );

	// ---------------------------------------------------------------- the form

	function initForm( form ) {
		var root = form.closest( '.cray-pay' );
		var status = root.querySelector( '.cray-pay-status' );
		var message = form.querySelector( '.cray-pay-message' );
		var submit = form.querySelector( '.cray-pay-submit' );
		var amountInput = form.querySelector( 'input[name="amount"]' );
		var currencySelect = form.querySelector( 'select.cray-pay-currency' );
		var hint = form.querySelector( '.cray-pay-amount-field .cray-pay-hint' );
		var data = {};
		try { data = JSON.parse( form.getAttribute( 'data-form' ) || '{}' ); } catch ( e ) {}
		var currency = data.default;

		function amountValue() {
			if ( ! data.custom ) {
				return Number( data.amount );
			}
			// "1,000.50" and "1000,50" (decimal comma) both mean 1000.50.
			var v = String( amountInput.value || '' ).replace( /\s/g, '' );
			if ( /,\d{1,2}$/.test( v ) && v.indexOf( '.' ) === -1 ) {
				v = v.replace( /\./g, '' ).replace( ',', '.' );
			}
			v = v.replace( /[^0-9.]/g, '' );
			return v === '' || isNaN( Number( v ) ) ? 0 : Number( v );
		}

		function minimumFor( method ) {
			var row2 = data.currencies[ currency ] || {};
			var min = Number( row2.min || 0 );
			if ( method === 'eft' ) {
				min = Math.max( min, 1 );
			}
			if ( method === 'mobile_money' ) {
				if ( currency === 'XOF' || currency === 'XAF' ) {
					min = Math.max( min, 200 );
				}
				var prov = form.querySelector( '.cray-pay-provider' );
				if ( currency === 'NGN' && prov && prov.value === 'palmpay' ) {
					min = Math.max( min, 100 );
				}
			}
			return min;
		}

		function updateButton() {
			var method = checkedMethod( form );
			var amount = amountValue();
			if ( method === 'usdt' ) {
				submit.textContent = t.usdtButton;
			} else if ( method === 'bank_transfer' ) {
				submit.textContent = t.transferButton;
			} else {
				submit.textContent = amount > 0 ? data.button + ' ' + fmt( amount, currency ) : data.button;
			}
			var est = form.querySelector( '.cray-pay-usdt-estimate' );
			if ( est ) {
				var rate = Number( ( cfg.usdtRates || {} )[ currency ] || 0 );
				est.textContent = amount > 0 && rate > 0 ? sprintf( t.usdtEstimate, fmt( Math.ceil( amount / rate * 100 ) / 100, 'USDT' ) ) : '';
			}
		}

		function renderPresets() {
			var wrap = form.querySelector( '.cray-pay-presets' );
			wrap.textContent = '';
			var presets = data.custom && data.currencies[ currency ] ? data.currencies[ currency ].presets : [];
			wrap.hidden = ! presets.length;
			presets.forEach( function ( p ) {
				var btn = el( 'button', { type: 'button', class: 'cray-pay-preset', 'aria-pressed': 'false', 'data-amount': p, text: fmt( p, currency ) } );
				btn.addEventListener( 'click', function () {
					amountInput.value = p;
					markPreset();
					updateButton();
					validateAmount( false );
				} );
				wrap.appendChild( btn );
			} );
			markPreset();
		}

		function markPreset() {
			form.querySelectorAll( '.cray-pay-preset' ).forEach( function ( b ) {
				var on = amountInput && Number( b.getAttribute( 'data-amount' ) ) === amountValue();
				b.classList.toggle( 'is-active', on );
				b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			} );
		}

		function validateAmount( strict ) {
			if ( ! data.custom ) {
				return true;
			}
			var amount = amountValue();
			var min = minimumFor( checkedMethod( form ) );
			var msg = '';
			if ( amount <= 0 ) {
				msg = strict ? t.enterAmount : '';
			} else if ( min > 0 && amount < min ) {
				msg = sprintf( t.minimum, fmt( min, currency ) );
			}
			hint.textContent = msg;
			hint.classList.toggle( 'is-error', msg !== '' );
			amountInput.setAttribute( 'aria-invalid', msg !== '' ? 'true' : 'false' );
			return msg === '';
		}

		function applyCurrency( code ) {
			currency = code;
			var info = CURRENCIES[ code ] || {};
			form.querySelector( '.cray-pay-symbol' ).textContent = info.symbol || code;
			var nameNode = form.querySelector( '.cray-pay-currency-name' );
			if ( nameNode ) {
				nameNode.textContent = info.name || '';
			}
			var methodsBox = form.querySelector( '.cray-pay-methods' );
			methodsBox.setAttribute( 'data-currency', code );
			var allowed = ( data.currencies[ code ] || {} ).methods || [];
			var current = checkedMethod( form );
			form.querySelectorAll( '.cray-pay-method' ).forEach( function ( tile ) {
				var on = allowed.indexOf( tile.getAttribute( 'data-method' ) ) !== -1;
				tile.hidden = ! on;
				tile.querySelector( 'input' ).disabled = ! on;
			} );
			if ( allowed.indexOf( current ) === -1 ) {
				form.querySelectorAll( 'input[name="cray_method"]' ).forEach( function ( r ) { r.checked = false; } );
				var first = form.querySelector( '.cray-pay-method:not([hidden]) input' );
				if ( first ) {
					first.checked = true;
				}
			}
			methodsBox.classList.toggle( 'is-single', allowed.length === 1 );

			// Mobile money: XOF needs a country, XAF is Cameroon, others send none.
			var countryField = form.querySelector( '.cray-pay-country-field' );
			if ( countryField ) {
				var countrySelect = countryField.querySelector( 'select' );
				countryField.hidden = code !== 'XOF';
				countrySelect.disabled = code !== 'XOF';
				fillProviders( form, code, countrySelect.value );
			}
			if ( amountInput ) {
				amountInput.setAttribute( 'inputmode', decimalsOf( code ) ? 'decimal' : 'numeric' );
			}
			renderPresets();
			syncExtras( form );
			updateButton();
			validateAmount( false );
		}

		if ( currencySelect ) {
			currencySelect.addEventListener( 'change', function () {
				applyCurrency( currencySelect.value );
			} );
		}
		if ( amountInput ) {
			amountInput.addEventListener( 'input', function () {
				markPreset();
				updateButton();
				if ( hint.classList.contains( 'is-error' ) ) {
					validateAmount( false );
				}
			} );
			amountInput.addEventListener( 'blur', function () {
				validateAmount( false );
			} );
		}
		form.addEventListener( 'change', function ( e ) {
			if ( e.target.name === 'cray_method' || e.target.classList.contains( 'cray-pay-provider' ) ) {
				updateButton();
				if ( amountValue() > 0 ) {
					validateAmount( false );
				}
			}
		} );

		applyCurrency( currency );

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			message.textContent = '';
			if ( ! validateAmount( true ) ) {
				amountInput.focus();
				return;
			}
			if ( ! form.reportValidity() ) {
				return;
			}
			var fd = new FormData( form );
			var method = fd.get( 'cray_method' );
			var payload = {
				config: fd.get( 'config' ),
				sig: fd.get( 'sig' ),
				currency: currency,
				amount: data.custom ? String( amountValue() ) : '',
				name: fd.get( 'name' ),
				email: fd.get( 'email' ),
				method: method,
				phone: fd.get( 'cray_phone' ) || '',
				momo_provider: fd.get( 'cray_momo_provider' ) || '',
				momo_country: currency === 'XAF' ? 'cameroon' : ( fd.get( 'cray_momo_country' ) || '' ),
				return_url: window.location.href,
			};
			var label = submit.textContent;
			submit.disabled = true;
			submit.classList.add( 'is-busy' );
			submit.textContent = t.processing;

			fetch( cfg.restUrl + 'payments', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
				body: JSON.stringify( payload ),
			} )
				.then( function ( r ) { return r.json().then( function ( body ) { return { ok: r.ok, body: body }; } ); } )
				.then( function ( res ) {
					if ( ! res.ok || ! res.body.transaction ) {
						throw new Error( ( res.body && res.body.message ) || t.genericError );
					}
					var view = res.body.transaction;
					var ins = view.instructions || {};
					if ( ins.type === 'redirect' && ins.redirect_url ) {
						submit.textContent = t.redirecting;
						window.location.href = ins.redirect_url;
						return;
					}
					form.hidden = true;
					showStatus( status, view );
					var title = status.querySelector( '.cray-pay-slip-title' );
					status.scrollIntoView( { behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth', block: 'start' } );
					if ( title ) {
						title.focus( { preventScroll: true } );
					}
				} )
				.catch( function ( err ) {
					message.textContent = err.message || t.genericError;
					submit.disabled = false;
					submit.classList.remove( 'is-busy' );
					submit.textContent = label;
				} );
		} );
	}

	function boot() {
		document.querySelectorAll( '.cray-pay-form' ).forEach( initForm );
		document.querySelectorAll( '.cray-pay-status[data-token]' ).forEach( function ( node ) {
			var initial = {};
			try { initial = JSON.parse( node.getAttribute( 'data-initial' ) || '{}' ); } catch ( e ) {}
			if ( node.hasAttribute( 'data-preview' ) ) {
				render( node, initial ); // Admin preview: show the screen only, never poll or redirect.
			} else if ( initial && initial.token ) {
				showStatus( node, initial );
			}
		} );
		// WooCommerce classic checkout re-renders the payment box after each update.
		var syncAll = function () {
			document.querySelectorAll( '.cray-pay-methods' ).forEach( function ( m ) {
				if ( ! m.closest( '.cray-pay-form' ) ) {
					syncExtras( scopeOf( m ) );
				}
			} );
		};
		syncAll();
		if ( window.jQuery ) {
			window.jQuery( document.body ).on( 'updated_checkout payment_method_selected', syncAll );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
