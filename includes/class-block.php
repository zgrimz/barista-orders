<?php
/**
 * Registers the Order Form and Barista Queue blocks and the [barista_order_form] shortcode.
 *
 * @package BaristaOrders
 */

defined( 'ABSPATH' ) || exit;

class Barista_Block {

	const NAME  = 'barista/order-form';
	const QUEUE = 'barista/queue';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_block_type( BARISTA_DIR . 'build/order-form' );
		register_block_type( BARISTA_DIR . 'build/barista-queue' );
		add_shortcode( 'barista_order_form', array( __CLASS__, 'shortcode' ) );
		add_action( 'enqueue_block_assets', array( __CLASS__, 'theme_defaults' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'theme_defaults' ) );
	}

	/**
	 * Pass the theme's own button styles to the form as defaults, so the form
	 * matches the site without any setup. Block-sidebar overrides still win.
	 */
	public static function theme_defaults() {
		static $done = false;
		if ( $done || ! function_exists( 'wp_get_global_styles' ) ) {
			return;
		}
		$handles = array();
		foreach ( array( self::NAME, self::QUEUE ) as $name ) {
			$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
			if ( $type && ! empty( $type->style_handles ) ) {
				$handles = array_merge( $handles, $type->style_handles );
			}
		}
		if ( ! $handles ) {
			return;
		}

		$button = wp_get_global_styles( array( 'elements', 'button' ) );
		$button = is_array( $button ) ? $button : array();
		$pick   = static function ( array $path ) use ( $button ) {
			$value = $button;
			foreach ( $path as $key ) {
				if ( ! is_array( $value ) || ! isset( $value[ $key ] ) ) {
					return '';
				}
				$value = $value[ $key ];
			}
			return is_string( $value ) ? self::css_value( $value ) : '';
		};

		$page = wp_get_global_styles( array( 'color', 'background' ) );
		$page = is_string( $page ) ? self::css_value( $page ) : '';

		$vars = array_filter(
			array(
				'--barista-theme-page'        => $page,
				'--barista-theme-accent'      => $pick( array( 'color', 'background' ) ),
				'--barista-theme-on-accent'   => $pick( array( 'color', 'text' ) ),
				'--barista-theme-radius'      => $pick( array( 'border', 'radius' ) ),
				'--barista-theme-button-font' => $pick( array( 'typography', 'fontFamily' ) ),
				'--barista-theme-button-weight' => $pick( array( 'typography', 'fontWeight' ) ),
			)
		);
		if ( ! $vars ) {
			return;
		}

		$css = '.barista-order,.barista-queue{';
		foreach ( $vars as $name => $value ) {
			$css .= $name . ':' . $value . ';';
		}
		$css .= '}';

		foreach ( $handles as $handle ) {
			wp_add_inline_style( $handle, $css );
		}
		$done = true;
	}

	/**
	 * Turn a theme.json value into safe CSS: "var:preset|color|brand" becomes
	 * var(--wp--preset--color--brand); anything that could break out of a
	 * declaration is dropped.
	 */
	private static function css_value( $value ) {
		$value = trim( $value );
		if ( 0 === strpos( $value, 'var:' ) ) {
			$value = 'var(--wp--' . str_replace( '|', '--', substr( $value, 4 ) ) . ')';
		}
		// CSS-wide keywords would make the custom property itself inherit; let the CSS defaults apply instead.
		if ( in_array( strtolower( $value ), array( 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ), true ) ) {
			return '';
		}
		if ( '' === $value || preg_match( '/[;{}<>\\\\]|\/\*/', $value ) ) {
			return '';
		}
		return $value;
	}

	public static function default_required() {
		return Barista_Orders::default_required();
	}

	/**
	 * [barista_order_form drink_label="Your drink" submit_label="Order"]
	 *
	 * Attribute names are the block attribute names in snake_case.
	 */
	public static function shortcode( $atts ) {
		$atts  = is_array( $atts ) ? $atts : array();
		$attrs = array();
		foreach ( $atts as $key => $value ) {
			$camel           = lcfirst( str_replace( ' ', '', ucwords( str_replace( '_', ' ', (string) $key ) ) ) );
			$attrs[ $camel ] = esc_html( (string) $value );
		}
		return render_block(
			array(
				'blockName'    => self::NAME,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}
}
