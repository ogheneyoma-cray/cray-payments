/*
 * Cray Payments: a small QR code encoder (byte mode, error correction M,
 * versions 1-6, up to 106 bytes), enough for any wallet address.
 * Follows ISO/IEC 18004; structure after Project Nayuki's reference encoder.
 * Usage: CrayQR.svg( 'TX8yh5...' ) returns an <svg> string, or '' if too long.
 */
( function () {
	'use strict';

	// [total codewords, EC codewords per block, number of blocks] for level M.
	var VERSIONS = [ null, [ 26, 10, 1 ], [ 44, 16, 1 ], [ 70, 26, 1 ], [ 100, 18, 2 ], [ 134, 24, 2 ], [ 172, 16, 4 ] ];
	var ALIGN = [ null, 0, 18, 22, 26, 30, 34 ];

	function gfMul( x, y ) {
		var z = 0;
		for ( var i = 7; i >= 0; i-- ) {
			z = ( z << 1 ) ^ ( ( z >>> 7 ) * 0x11d );
			z ^= ( ( y >>> i ) & 1 ) * x;
		}
		return z & 0xff;
	}

	function rsDivisor( degree ) {
		var result = [];
		for ( var i = 0; i < degree - 1; i++ ) {
			result.push( 0 );
		}
		result.push( 1 );
		var root = 1;
		for ( var k = 0; k < degree; k++ ) {
			for ( var j = 0; j < result.length; j++ ) {
				result[ j ] = gfMul( result[ j ], root );
				if ( j + 1 < result.length ) {
					result[ j ] ^= result[ j + 1 ];
				}
			}
			root = gfMul( root, 0x02 );
		}
		return result;
	}

	function rsRemainder( data, divisor ) {
		var result = divisor.map( function () { return 0; } );
		data.forEach( function ( b ) {
			var factor = b ^ result.shift();
			result.push( 0 );
			divisor.forEach( function ( coef, i ) {
				result[ i ] ^= gfMul( coef, factor );
			} );
		} );
		return result;
	}

	function utf8( text ) {
		var out = [];
		var s = unescape( encodeURIComponent( text ) );
		for ( var i = 0; i < s.length; i++ ) {
			out.push( s.charCodeAt( i ) );
		}
		return out;
	}

	function encode( text ) {
		var bytes = utf8( text );
		var version = 0;
		for ( var v = 1; v <= 6; v++ ) {
			var dataCw = VERSIONS[ v ][ 0 ] - VERSIONS[ v ][ 1 ] * VERSIONS[ v ][ 2 ];
			if ( 4 + 8 + bytes.length * 8 <= dataCw * 8 ) {
				version = v;
				break;
			}
		}
		if ( ! version ) {
			return null;
		}
		var spec = VERSIONS[ version ];
		var dataLen = spec[ 0 ] - spec[ 1 ] * spec[ 2 ];

		// Bit stream: mode 0100, 8-bit length, data, terminator, padding.
		var bits = [];
		function put( val, len ) {
			for ( var i = len - 1; i >= 0; i-- ) {
				bits.push( ( val >>> i ) & 1 );
			}
		}
		put( 4, 4 );
		put( bytes.length, 8 );
		bytes.forEach( function ( b ) { put( b, 8 ); } );
		put( 0, Math.min( 4, dataLen * 8 - bits.length ) );
		put( 0, ( 8 - bits.length % 8 ) % 8 );
		for ( var pad = 0xec; bits.length < dataLen * 8; pad ^= 0xec ^ 0x11 ) {
			put( pad, 8 );
		}
		var data = [];
		for ( var b = 0; b < bits.length; b += 8 ) {
			var byte = 0;
			for ( var k = 0; k < 8; k++ ) {
				byte = ( byte << 1 ) | bits[ b + k ];
			}
			data.push( byte );
		}

		// Blocks (equal length for versions 1-6 at level M), EC, interleave.
		var blocks = spec[ 2 ];
		var per = dataLen / blocks;
		var divisor = rsDivisor( spec[ 1 ] );
		var dBlocks = [];
		var eBlocks = [];
		for ( var n = 0; n < blocks; n++ ) {
			var d = data.slice( n * per, ( n + 1 ) * per );
			dBlocks.push( d );
			eBlocks.push( rsRemainder( d, divisor ) );
		}
		var codewords = [];
		for ( var i1 = 0; i1 < per; i1++ ) {
			dBlocks.forEach( function ( blk ) { codewords.push( blk[ i1 ] ); } );
		}
		for ( var i2 = 0; i2 < spec[ 1 ]; i2++ ) {
			eBlocks.forEach( function ( blk ) { codewords.push( blk[ i2 ] ); } );
		}

		var size = version * 4 + 17;
		var modules = [];
		var isFn = [];
		for ( var y = 0; y < size; y++ ) {
			modules.push( new Array( size ).fill( false ) );
			isFn.push( new Array( size ).fill( false ) );
		}
		function setFn( x, y2, dark ) {
			modules[ y2 ][ x ] = dark;
			isFn[ y2 ][ x ] = true;
		}

		for ( var t = 0; t < size; t++ ) {
			setFn( 6, t, t % 2 === 0 );
			setFn( t, 6, t % 2 === 0 );
		}
		[ [ 3, 3 ], [ size - 4, 3 ], [ 3, size - 4 ] ].forEach( function ( c ) {
			for ( var dy = -4; dy <= 4; dy++ ) {
				for ( var dx = -4; dx <= 4; dx++ ) {
					var dist = Math.max( Math.abs( dx ), Math.abs( dy ) );
					var xx = c[ 0 ] + dx;
					var yy = c[ 1 ] + dy;
					if ( xx >= 0 && xx < size && yy >= 0 && yy < size ) {
						setFn( xx, yy, dist !== 2 && dist !== 4 );
					}
				}
			}
		} );
		if ( ALIGN[ version ] ) {
			var a = ALIGN[ version ];
			for ( var ay = -2; ay <= 2; ay++ ) {
				for ( var ax = -2; ax <= 2; ax++ ) {
					setFn( a + ax, a + ay, Math.max( Math.abs( ax ), Math.abs( ay ) ) !== 1 );
				}
			}
		}

		function drawFormat( mask ) {
			var dataBits = ( 0 << 3 ) | mask; // Level M = 0.
			var rem = dataBits;
			for ( var i = 0; i < 10; i++ ) {
				rem = ( rem << 1 ) ^ ( ( rem >>> 9 ) * 0x537 );
			}
			var fmt = ( ( dataBits << 10 ) | rem ) ^ 0x5412;
			function bit( i3 ) { return ( ( fmt >>> i3 ) & 1 ) !== 0; }
			for ( var i4 = 0; i4 <= 5; i4++ ) {
				setFn( 8, i4, bit( i4 ) );
			}
			setFn( 8, 7, bit( 6 ) );
			setFn( 8, 8, bit( 7 ) );
			setFn( 7, 8, bit( 8 ) );
			for ( var i5 = 9; i5 < 15; i5++ ) {
				setFn( 14 - i5, 8, bit( i5 ) );
			}
			for ( var i6 = 0; i6 < 8; i6++ ) {
				setFn( size - 1 - i6, 8, bit( i6 ) );
			}
			for ( var i7 = 8; i7 < 15; i7++ ) {
				setFn( 8, size - 15 + i7, bit( i7 ) );
			}
			setFn( 8, size - 8, true );
		}
		drawFormat( 0 ); // Reserve the format areas.

		var idx = 0;
		for ( var right = size - 1; right >= 1; right -= 2 ) {
			if ( right === 6 ) {
				right = 5;
			}
			for ( var vert = 0; vert < size; vert++ ) {
				for ( var j = 0; j < 2; j++ ) {
					var x = right - j;
					var upward = ( ( right + 1 ) & 2 ) === 0;
					var yy2 = upward ? size - 1 - vert : vert;
					if ( ! isFn[ yy2 ][ x ] && idx < codewords.length * 8 ) {
						modules[ yy2 ][ x ] = ( ( codewords[ idx >>> 3 ] >>> ( 7 - ( idx & 7 ) ) ) & 1 ) !== 0;
						idx++;
					}
				}
			}
		}

		function maskFn( m, x, y3 ) {
			switch ( m ) {
				case 0: return ( x + y3 ) % 2 === 0;
				case 1: return y3 % 2 === 0;
				case 2: return x % 3 === 0;
				case 3: return ( x + y3 ) % 3 === 0;
				case 4: return ( Math.floor( x / 3 ) + Math.floor( y3 / 2 ) ) % 2 === 0;
				case 5: return ( x * y3 ) % 2 + ( x * y3 ) % 3 === 0;
				case 6: return ( ( x * y3 ) % 2 + ( x * y3 ) % 3 ) % 2 === 0;
				default: return ( ( x + y3 ) % 2 + ( x * y3 ) % 3 ) % 2 === 0;
			}
		}
		function applyMask( m ) {
			for ( var y4 = 0; y4 < size; y4++ ) {
				for ( var x4 = 0; x4 < size; x4++ ) {
					if ( ! isFn[ y4 ][ x4 ] && maskFn( m, x4, y4 ) ) {
						modules[ y4 ][ x4 ] = ! modules[ y4 ][ x4 ];
					}
				}
			}
		}
		// Simplified penalty: long runs, 2x2 blocks and dark/light balance.
		function penalty() {
			var score = 0;
			var dark = 0;
			for ( var y5 = 0; y5 < size; y5++ ) {
				var runR = 1;
				var runC = 1;
				for ( var x5 = 0; x5 < size; x5++ ) {
					if ( modules[ y5 ][ x5 ] ) {
						dark++;
					}
					if ( x5 > 0 ) {
						runR = modules[ y5 ][ x5 ] === modules[ y5 ][ x5 - 1 ] ? runR + 1 : 1;
						runC = modules[ x5 ][ y5 ] === modules[ x5 - 1 ][ y5 ] ? runC + 1 : 1;
						score += ( runR === 5 ? 3 : runR > 5 ? 1 : 0 ) + ( runC === 5 ? 3 : runC > 5 ? 1 : 0 );
					}
					if ( x5 > 0 && y5 > 0 ) {
						var c0 = modules[ y5 ][ x5 ];
						if ( c0 === modules[ y5 - 1 ][ x5 ] && c0 === modules[ y5 ][ x5 - 1 ] && c0 === modules[ y5 - 1 ][ x5 - 1 ] ) {
							score += 3;
						}
					}
				}
			}
			score += Math.floor( Math.abs( dark * 20 - size * size * 10 ) / ( size * size ) ) * 10;
			return score;
		}
		var best = 0;
		var bestScore = Infinity;
		for ( var m = 0; m < 8; m++ ) {
			applyMask( m );
			drawFormat( m );
			var sc = penalty();
			if ( sc < bestScore ) {
				bestScore = sc;
				best = m;
			}
			applyMask( m ); // Undo (XOR).
		}
		applyMask( best );
		drawFormat( best );
		return modules;
	}

	function svg( text, label ) {
		var modules = encode( String( text ) );
		if ( ! modules ) {
			return '';
		}
		var size = modules.length;
		var quiet = 4;
		var path = '';
		for ( var y = 0; y < size; y++ ) {
			for ( var x = 0; x < size; x++ ) {
				if ( modules[ y ][ x ] ) {
					path += 'M' + ( x + quiet ) + ' ' + ( y + quiet ) + 'h1v1h-1z';
				}
			}
		}
		var dim = size + quiet * 2;
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + dim + ' ' + dim + '" shape-rendering="crispEdges" role="img" aria-label="' + String( label || '' ).replace( /"/g, '&quot;' ) + '"><rect width="100%" height="100%" fill="#fff"/><path d="' + path + '" fill="currentColor"/></svg>';
	}

	window.CrayQR = { svg: svg, encode: encode };
} )();
