/*
 * Cray Payments dashboard: light/dark and colour scheme. Loaded in <head> so the
 * page paints in the chosen look straight away. Any colour can be chosen; this
 * nudges it lighter or darker until text and marks stay readable on each surface.
 */
( function () {
	'use strict';

	var SURFACE = { light: '#ffffff', dark: '#191919' };

	function rgb( hex ) {
		hex = String( hex || '' ).replace( '#', '' );
		if ( 3 === hex.length ) {
			hex = hex.replace( /(.)/g, '$1$1' );
		}
		var n = parseInt( hex, 16 );
		return isNaN( n ) || 6 !== hex.length ? null : [ ( n >> 16 ) & 255, ( n >> 8 ) & 255, n & 255 ];
	}
	function hex( c ) {
		return '#' + c.map( function ( v ) { return ( '0' + Math.round( Math.max( 0, Math.min( 255, v ) ) ).toString( 16 ) ).slice( -2 ); } ).join( '' );
	}
	function lum( c ) {
		var a = c.map( function ( v ) {
			v /= 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * a[ 0 ] + 0.7152 * a[ 1 ] + 0.0722 * a[ 2 ];
	}
	function contrast( a, b ) {
		var x = lum( a ), y = lum( b );
		return ( Math.max( x, y ) + 0.05 ) / ( Math.min( x, y ) + 0.05 );
	}
	function mix( a, b, t ) {
		return [ 0, 1, 2 ].map( function ( i ) { return a[ i ] + ( b[ i ] - a[ i ] ) * t; } );
	}
	/** Moves c toward white or black, in small steps, until it reaches ratio against bg. */
	function reach( c, bg, ratio ) {
		var target = lum( bg ) > 0.5 ? [ 0, 0, 0 ] : [ 255, 255, 255 ];
		var out = c;
		for ( var i = 1; i <= 40 && contrast( out, bg ) < ratio; i++ ) {
			out = mix( c, target, i / 40 );
		}
		return out;
	}
	function onColor( c ) {
		return contrast( c, [ 255, 255, 255 ] ) >= contrast( c, [ 11, 11, 11 ] ) ? '#ffffff' : '#0b0b0b';
	}

	/** Every colour the dashboard derives from one base colour, for each surface. */
	function palette( base ) {
		var c = rgb( base ) || rgb( '#1f5fbf' );
		var out = {};
		[ 'light', 'dark' ].forEach( function ( mode ) {
			var bg = rgb( SURFACE[ mode ] );
			var accent = reach( c, bg, 4.5 );
			var series = reach( c, bg, 3 );
			var seriesOn = 'light' === mode ? mix( series, [ 0, 0, 0 ], 0.22 ) : mix( series, [ 255, 255, 255 ], 0.3 );
			out[ mode ] = {
				accent: hex( accent ),
				onAccent: onColor( accent ),
				series: hex( series ),
				seriesOn: hex( seriesOn ),
				wash: hex( mix( series, bg, 'light' === mode ? 0.88 : 0.78 ) )
			};
		} );
		return out;
	}

	function baseFor( prefs, data ) {
		if ( 'custom' === prefs.scheme && rgb( prefs.custom ) ) {
			return prefs.custom;
		}
		if ( 'brand' === prefs.scheme ) {
			return data.brand || data.schemes.blue;
		}
		return data.schemes[ prefs.scheme ] || data.schemes.blue;
	}

	function apply( prefs, data ) {
		var root = document.documentElement;
		var p = palette( baseFor( prefs, data ) );
		root.setAttribute( 'data-theme', prefs.theme );
		[ 'light', 'dark' ].forEach( function ( mode ) {
			var k = 'light' === mode ? 'l' : 'd';
			root.style.setProperty( '--cd-accent-' + k, p[ mode ].accent );
			root.style.setProperty( '--cd-on-accent-' + k, p[ mode ].onAccent );
			root.style.setProperty( '--cd-series-' + k, p[ mode ].series );
			root.style.setProperty( '--cd-series-on-' + k, p[ mode ].seriesOn );
			root.style.setProperty( '--cd-series-wash-' + k, p[ mode ].wash );
		} );
	}

	var el = document.getElementById( 'cd-theme' );
	var data = el ? JSON.parse( el.textContent ) : { prefs: { theme: 'system', scheme: 'blue' }, schemes: { blue: '#1f5fbf' } };
	window.CDTheme = { data: data, apply: apply, palette: palette, baseFor: baseFor, rgb: rgb };
	apply( data.prefs, data );
}() );
