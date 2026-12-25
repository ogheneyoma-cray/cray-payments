<?php
/**
 * How the payment form looks: the design (layout), brand colours, logo and
 * panel text. All of it comes from the settings; the shortcode has no options.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Appearance {

	const DESIGNS = array( 'classic', 'split', 'spotlight' );
	const CORNERS = array( 'soft', 'square', 'round' );
	const WIDTHS  = array( 'wide', 'full', 'content' );

	/** Original look; an empty brand colour keeps it exactly. */
	const DEFAULT_PANEL = '#17203a';

	public static function defaults() {
		return array(
			'design'         => 'classic',
			'brand_color'    => '',
			'panel_color'    => self::DEFAULT_PANEL,
			'panel_image_id' => 0,
			'logo_id'        => 0,
			'logo_plate'     => 1,
			'headline'       => '',
			'tagline'        => '',
			'corners'        => 'soft',
			'split_width'    => 'wide',
		);
	}

	public static function labels() {
		return array(
			'classic'   => __( 'Classic', 'cray-payments' ),
			'split'     => __( 'Split screen', 'cray-payments' ),
			'spotlight' => __( 'Spotlight', 'cray-payments' ),
		);
	}

	/** Clean values from a settings form or shortcode. */
	public static function sanitize( array $in ) {
		$d   = self::defaults();
		$out = array();

		$out['design']         = isset( $in['design'] ) && in_array( $in['design'], self::DESIGNS, true ) ? $in['design'] : $d['design'];
		$out['brand_color']    = isset( $in['brand_color'] ) ? (string) sanitize_hex_color( trim( (string) $in['brand_color'] ) ) : '';
		$panel                 = isset( $in['panel_color'] ) ? sanitize_hex_color( trim( (string) $in['panel_color'] ) ) : '';
		$out['panel_color']    = $panel ? $panel : $d['panel_color'];
		$out['panel_image_id'] = self::image_id( isset( $in['panel_image_id'] ) ? $in['panel_image_id'] : 0 );
		$out['logo_id']        = self::image_id( isset( $in['logo_id'] ) ? $in['logo_id'] : 0 );
		$out['logo_plate']     = empty( $in['logo_plate'] ) ? 0 : 1;
		$out['headline']       = sanitize_text_field( isset( $in['headline'] ) ? $in['headline'] : '' );
		$out['tagline']        = sanitize_textarea_field( isset( $in['tagline'] ) ? $in['tagline'] : '' );
		$out['corners']        = isset( $in['corners'] ) && in_array( $in['corners'], self::CORNERS, true ) ? $in['corners'] : $d['corners'];
		$out['split_width']    = isset( $in['split_width'] ) && in_array( $in['split_width'], self::WIDTHS, true ) ? $in['split_width'] : $d['split_width'];
		return $out;
	}

	private static function image_id( $id ) {
		$id = absint( $id );
		return ( $id && wp_attachment_is_image( $id ) ) ? $id : 0;
	}

	/** Set by the admin preview: a whole look that stands in for the saved one. */
	public static $override = null;

	/** Site-wide values from the settings. */
	public static function saved() {
		if ( is_array( self::$override ) ) {
			return self::$override;
		}
		$out = array();
		foreach ( self::defaults() as $key => $default ) {
			$value       = Cray_Settings::get( $key );
			$out[ $key ] = null === $value ? $default : $value;
		}
		return $out;
	}

	/** The saved look, resolved to what the markup needs (image URLs, fallbacks). */
	public static function resolve() {
		$look      = self::sanitize( self::saved() );
		$logo_url  = '';
		$image_url = '';

		if ( $look['logo_id'] ) {
			$src      = wp_get_attachment_image_src( $look['logo_id'], 'medium' );
			$logo_url = $src ? $src[0] : '';
		}
		if ( $look['panel_image_id'] ) {
			$src       = wp_get_attachment_image_src( $look['panel_image_id'], 'large' );
			$image_url = $src ? $src[0] : '';
		}

		$business = (string) Cray_Settings::get( 'business_name' );
		$business = '' !== $business ? $business : get_bloginfo( 'name' );

		$look['logo_url']  = $logo_url;
		$look['image_url'] = $image_url;
		$look['logo_alt']  = $look['logo_id'] ? trim( (string) get_post_meta( $look['logo_id'], '_wp_attachment_image_alt', true ) ) : '';
		$look['logo_alt']  = '' !== $look['logo_alt'] ? $look['logo_alt'] : $business;
		$look['business']  = $business;
		$look['headline']  = '' !== $look['headline'] ? $look['headline'] : $business;
		return $look;
	}

	// ------------------------------------------------------------ colours

	/** Inline custom properties for a resolved look. */
	public static function style( array $look ) {
		$vars = array();

		if ( '' !== $look['brand_color'] ) {
			$brand                    = $look['brand_color'];
			$vars['--cp-button']      = $brand;
			$vars['--cp-on-button']   = self::on( $brand );
			$vars['--cp-accent']      = self::readable_on_white( $brand );
		}

		$panel                       = $look['panel_color'];
		$vars['--cp-panel']          = $panel;
		$vars['--cp-on-panel']       = self::on( $panel );
		$vars['--cp-on-panel-soft']  = '#ffffff' === self::on( $panel ) ? 'rgba(255,255,255,.78)' : 'rgba(23,32,58,.74)';
		if ( '' !== $look['image_url'] ) {
			// A panel image always gets the panel colour over it, so the text stays readable.
			$vars['--cp-panel-image'] = 'url("' . esc_url_raw( $look['image_url'] ) . '")';
		}

		$radii = array(
			'square' => array( '4px', '4px', '3px' ),
			'soft'   => array( '18px', '12px', '8px' ),
			'round'  => array( '28px', '20px', '999px' ),
		);
		if ( 'soft' !== $look['corners'] ) {
			list( $lg, $md, $sm )    = $radii[ $look['corners'] ];
			$vars['--cp-radius-lg']  = $lg;
			$vars['--cp-radius']     = $md;
			$vars['--cp-radius-sm']  = $sm;
		}

		$css = '';
		foreach ( $vars as $name => $value ) {
			$css .= $name . ':' . $value . ';';
		}
		return $css;
	}

	/** Black-ish or white text, whichever reads better on $hex. */
	public static function on( $hex ) {
		return self::contrast( $hex, '#ffffff' ) >= self::contrast( $hex, '#17203a' ) ? '#ffffff' : '#17203a';
	}

	/** $hex darkened until it reaches 4.5:1 on white (for accent text, borders and icons). */
	public static function readable_on_white( $hex ) {
		$rgb = self::rgb( $hex );
		for ( $i = 0; $i < 20 && self::contrast( self::hex( $rgb ), '#ffffff' ) < 4.5; $i++ ) {
			$rgb = array_map(
				function ( $c ) {
					return (int) round( $c * 0.88 );
				},
				$rgb
			);
		}
		return self::hex( $rgb );
	}

	public static function contrast( $a, $b ) {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	private static function luminance( $hex ) {
		$out = 0;
		foreach ( array_combine( array( 0.2126, 0.7152, 0.0722 ), self::rgb( $hex ) ) as $weight => $c ) {
			$c    = $c / 255;
			$c    = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
			$out += $weight * $c;
		}
		return $out;
	}

	private static function rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	private static function hex( array $rgb ) {
		return sprintf( '#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2] );
	}

	// ------------------------------------------------------------- markup

	/**
	 * Wrap a form (or status screen) in the chosen design.
	 *
	 * @param array  $look  Resolved look.
	 * @param string $inner Form and status markup.
	 * @param string $id    Wrapper id.
	 * @param array  $methods Method labels shown in the split panel.
	 */
	public static function frame( array $look, $inner, $id = '', array $methods = array() ) {
		$design  = $look['design'];
		$classes = array( 'cray-pay', 'cray-pay--' . $design );
		if ( 'split' === $design && 'content' !== $look['split_width'] ) {
			$classes[] = 'full' === $look['split_width'] ? 'alignfull' : 'alignwide';
		}
		if ( '' !== $look['image_url'] ) {
			$classes[] = 'has-panel-image';
		}

		ob_start();
		?>
		<div class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"<?php echo $id ? ' id="' . esc_attr( $id ) . '"' : ''; ?> style="<?php echo esc_attr( self::style( $look ) ); ?>">
			<?php if ( 'classic' === $design ) : ?>
				<?php echo $inner; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts. ?>
			<?php else : ?>
				<div class="cray-pay-frame">
					<div class="cray-pay-panel">
						<?php echo self::logo( $look ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<div class="cray-pay-panel-text">
							<p class="cray-pay-panel-headline"><?php echo esc_html( $look['headline'] ); ?></p>
							<?php if ( '' !== $look['tagline'] ) : ?>
								<p class="cray-pay-panel-tagline"><?php echo nl2br( esc_html( $look['tagline'] ) ); ?></p>
							<?php endif; ?>
						</div>
						<?php if ( 'split' === $design && ! empty( $methods ) ) : ?>
							<ul class="cray-pay-panel-methods" aria-label="<?php esc_attr_e( 'Ways to pay', 'cray-payments' ); ?>">
								<?php foreach ( $methods as $label ) : ?>
									<li><?php echo esc_html( $label ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>
					<div class="cray-pay-main">
						<?php echo $inner; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/** The logo image, or the business initial on a badge when there is none. */
	public static function logo( array $look ) {
		$plate = $look['logo_plate'] ? ' has-plate' : '';
		if ( '' !== $look['logo_url'] ) {
			return '<div class="cray-pay-logo' . $plate . '"><img src="' . esc_url( $look['logo_url'] ) . '" alt="' . esc_attr( $look['logo_alt'] ) . '" loading="lazy" decoding="async"></div>';
		}
		$initial = function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $look['business'], 0, 1 ) ) : strtoupper( substr( $look['business'], 0, 1 ) );
		return '<div class="cray-pay-logo is-initial' . $plate . '" aria-hidden="true">' . esc_html( $initial ) . '</div>';
	}
}
