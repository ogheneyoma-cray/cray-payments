/* Cray Payments: WooCommerce Checkout block integration (no build step). */
( function () {
	'use strict';

	var registry = window.wc && window.wc.wcBlocksRegistry;
	var getSetting = window.wc && window.wc.wcSettings && window.wc.wcSettings.getSetting;
	var element = window.wp && window.wp.element;
	if ( ! registry || ! getSetting || ! element ) {
		return;
	}

	var h = element.createElement;
	var useState = element.useState;
	var useEffect = element.useEffect;
	var __ = ( window.wp.i18n && window.wp.i18n.__ ) || function ( s ) { return s; };
	var decode = ( window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities ) || function ( s ) { return s; };

	var data = getSetting( 'cray_data', {} );
	// Wording from the Appearance page, with the built-in text as fallback.
	function tx( key, fallback ) {
		return data.texts && data.texts[ key ] ? data.texts[ key ] : fallback;
	}
	var methods = data.methods || [];
	var currency = data.currency || '';
	var momo = data.momo || {};
	var title = decode( data.title || 'Cray' );

	function providersFor( country ) {
		if ( currency === 'XOF' ) {
			var c = ( momo.xofCountries || {} )[ country ];
			return c ? c.providers : {};
		}
		return ( momo.providers || {} )[ currency ] || {};
	}

	function countries() {
		if ( currency !== 'XOF' ) {
			return {};
		}
		var out = {};
		Object.keys( momo.xofCountries || {} ).forEach( function ( k ) { out[ k ] = momo.xofCountries[ k ].label; } );
		return out;
	}

	function select( id, label, value, options, onChange, placeholder ) {
		return h( 'div', { className: 'cray-pay-field' },
			h( 'label', { htmlFor: id }, label ),
			h( 'select', { id: id, value: value, onChange: function ( e ) { onChange( e.target.value ); } },
				[ h( 'option', { key: '', value: '' }, placeholder ) ].concat( Object.keys( options ).map( function ( k ) {
					return h( 'option', { key: k, value: k }, options[ k ] );
				} ) )
			)
		);
	}

	function Content( props ) {
		var _m = useState( methods.length ? methods[ 0 ].value : '' );
		var method = _m[ 0 ], setMethod = _m[ 1 ];
		var _c = useState( currency === 'XAF' ? 'cameroon' : '' );
		var country = _c[ 0 ], setCountry = _c[ 1 ];
		var _p = useState( '' );
		var provider = _p[ 0 ], setProvider = _p[ 1 ];
		var _ph = useState( '' );
		var phone = _ph[ 0 ], setPhone = _ph[ 1 ];

		var onPaymentSetup = props.eventRegistration.onPaymentSetup;
		var responseTypes = props.emitResponse.responseTypes;

		useEffect( function () {
			return onPaymentSetup( function () {
				if ( ! method ) {
					return { type: responseTypes.ERROR, message: __( 'Please choose how you would like to pay.', 'cray-payments' ) };
				}
				if ( method === 'mobile_money' ) {
					if ( currency === 'XOF' && ! country ) {
						return { type: responseTypes.ERROR, message: __( 'Please choose your country.', 'cray-payments' ) };
					}
					if ( ! provider ) {
						return { type: responseTypes.ERROR, message: __( 'Please choose your mobile money provider.', 'cray-payments' ) };
					}
					if ( ! /^\+?[0-9]{8,15}$/.test( phone.replace( /[\s\-().]/g, '' ) ) ) {
						return { type: responseTypes.ERROR, message: __( 'Enter the mobile money number in international format, digits only.', 'cray-payments' ) };
					}
				}
				return {
					type: responseTypes.SUCCESS,
					meta: {
						paymentMethodData: {
							cray_method: method,
							cray_momo_country: country,
							cray_momo_provider: provider,
							cray_phone: method === 'mobile_money' ? phone : '',
						},
					},
				};
			} );
		}, [ onPaymentSetup, method, country, provider, phone ] );

		var children = [];
		if ( data.description ) {
			children.push( h( 'p', { key: 'd' }, decode( data.description ) ) );
		}
		children.push( h( 'fieldset', { key: 'm', className: 'cray-pay-methods' },
			h( 'legend', null, tx( 'payWith', __( 'Pay with', 'cray-payments' ) ) ),
			methods.map( function ( m ) {
				return h( 'label', { key: m.value, className: 'cray-pay-method' },
					h( 'input', { type: 'radio', name: 'cray_method_block', value: m.value, checked: method === m.value, onChange: function () { setMethod( m.value ); } } ),
					h( 'span', { className: 'cray-pay-method-label' }, m.label )
				);
			} )
		) );

		if ( method === 'mobile_money' ) {
			var extra = [];
			if ( currency === 'XOF' ) {
				extra.push( h( 'div', { key: 'c' }, select( 'cray-blk-country', tx( 'countryLabel', __( 'Country', 'cray-payments' ) ), country, countries(), function ( v ) { setCountry( v ); setProvider( '' ); }, tx( 'chooseCountry', __( 'Select country', 'cray-payments' ) ) ) ) );
			}
			extra.push( h( 'div', { key: 'p' }, select( 'cray-blk-provider', tx( 'providerLabel', __( 'Mobile money provider', 'cray-payments' ) ), provider, providersFor( country ), setProvider, tx( 'selectProvider', __( 'Select provider', 'cray-payments' ) ) ) ) );
			extra.push( h( 'div', { key: 'n', className: 'cray-pay-field' },
				h( 'label', { htmlFor: 'cray-blk-phone' }, tx( 'phoneLabel', __( 'Mobile money number', 'cray-payments' ) ) ),
				h( 'input', { id: 'cray-blk-phone', type: 'tel', value: phone, placeholder: '233201234567', onChange: function ( e ) { setPhone( e.target.value ); } } )
			) );
			children.push( h( 'div', { key: 'mm', className: 'cray-pay-extra' }, extra ) );
		}

		if ( method === 'usdt' && data.wallet ) {
			children.push( h( 'div', { key: 'usdt', className: 'cray-pay-extra' },
				h( 'p', { className: 'cray-pay-label' }, tx( 'usdtAddressLabel', __( 'Our USDT address', 'cray-payments' ) ), ' ', h( 'span', { className: 'cray-pay-chip' }, data.wallet.network ) ),
				h( 'p', { className: 'cray-pay-address' }, h( 'code', null, data.wallet.address ) ),
				h( 'p', { className: 'cray-pay-hint' }, __( 'Place the order to get the exact USDT amount to send.', 'cray-payments' ) ),
				h( 'p', { className: 'cray-pay-warn' }, tx( 'cryptoWarning', __( 'Send only USDT on %s. Any other token or network is lost.', 'cray-payments' ) ).replace( '%s', data.wallet.network ) )
			) );
		}

		// Brand colours from the Appearance settings, as CSS custom properties.
		var style = {};
		String( data.style || '' ).split( ';' ).forEach( function ( pair ) {
			var i = pair.indexOf( ':' );
			if ( i > 0 ) {
				style[ pair.slice( 0, i ).trim() ] = pair.slice( i + 1 ).trim();
			}
		} );
		return h( 'div', { className: 'cray-pay cray-pay--wc', style: style }, children );
	}

	registry.registerPaymentMethod( {
		name: 'cray',
		label: h( 'span', null, title ),
		ariaLabel: title,
		content: h( Content, null ),
		edit: h( 'p', null, title ),
		canMakePayment: function () { return methods.length > 0; },
		supports: { features: ( data.supports || [ 'products' ] ) },
	} );
} )();
