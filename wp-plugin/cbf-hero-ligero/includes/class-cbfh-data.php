<?php
/**
 * Data model: one "cbf_hero" post per slider, slides and settings stored as JSON meta.
 *
 * @package CBF_Hero_Ligero
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the post type and meta, and normalizes slider data.
 */
class CBFH_Data {

	const POST_TYPE    = 'cbf_hero';
	const META_SLIDES  = '_cbfh_slides';
	const META_OPTIONS = '_cbfh_settings';

	/**
	 * Register the post type and its meta.
	 */
	public static function register() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'          => __( 'Slider ligero', 'cbf-hero-ligero' ),
					'singular_name' => __( 'Slider', 'cbf-hero-ligero' ),
					'add_new'       => __( 'Añadir slider', 'cbf-hero-ligero' ),
					'add_new_item'  => __( 'Nuevo slider', 'cbf-hero-ligero' ),
					'edit_item'     => __( 'Editar slider', 'cbf-hero-ligero' ),
					'all_items'     => __( 'Todos los sliders', 'cbf-hero-ligero' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'show_in_rest'    => true,
				'menu_icon'       => 'dashicons-images-alt2',
				'menu_position'   => 58,
				'supports'        => array( 'title', 'custom-fields' ),
				'capability_type' => 'page',
				'map_meta_cap'    => true,
			)
		);

		foreach ( array( self::META_SLIDES, self::META_OPTIONS ) as $key ) {
			register_post_meta(
				self::POST_TYPE,
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => self::META_SLIDES === $key ? array( __CLASS__, 'sanitize_slides_json' ) : array( __CLASS__, 'sanitize_settings_json' ),
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', $post_id );
					},
				)
			);
		}
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'effect'      => 'fade',  // fade | slide | zoom.
			'interval'    => 6000,    // ms each slide stays.
			'speed'       => 900,     // ms of the transition.
			'autoplay'    => true,
			'pause_hover' => true,
			'dots'        => false,
			'bp_mobile'   => 480,     // px, mobile up to this width.
			'bp_tablet'   => 1024,    // px, tablet up to this width.
			'ratio_d'     => '',      // e.g. 1920/730. Empty: from the first desktop image.
			'ratio_t'     => '',
			'ratio_m'     => '',
		);
	}

	/**
	 * Default slide.
	 *
	 * @return array
	 */
	public static function default_slide() {
		return array(
			'img_d'       => 0,
			'img_t'       => 0,
			'img_m'       => 0,
			'img_badge'   => 0,       // small logo under the button (optional).
			'alt'         => '',
			'link'        => '',
			'kicker'      => '',
			'title'       => '',
			'text'        => '',
			'btn_text'    => '',
			'btn_url'     => '',
			'pos'         => 'left',  // left | center | right.
			'm_pos'       => '',      // '' (same) | left | center | right, on mobile.
			'vpos'        => 'middle', // top | middle | bottom.
			'm_vpos'      => '',      // '' (same) | top | middle | bottom, on mobile.
			'tsize'       => 'm',     // s | m | l: title size.
			'theme'       => 'dark',  // dark text | light text.
			'hide_text_d' => false,   // image already carries the text on desktop/tablet.
			'm_mode'      => 'same',  // same | custom | none.
			'm_kicker'    => '',
			'm_title'     => '',
			'm_text'      => '',
			'm_btn_text'  => '',
		);
	}

	/**
	 * Sanitize the slides JSON.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_slides_json( $value ) {
		$list = is_string( $value ) ? json_decode( $value, true ) : $value;
		if ( ! is_array( $list ) ) {
			return '[]';
		}
		$out = array();
		foreach ( $list as $raw ) {
			if ( is_array( $raw ) ) {
				$out[] = self::sanitize_slide( $raw );
			}
		}
		return wp_json_encode( $out );
	}

	/**
	 * Sanitize one slide.
	 *
	 * @param array $raw Raw slide.
	 * @return array
	 */
	public static function sanitize_slide( array $raw ) {
		$s = self::default_slide();
		foreach ( array( 'img_d', 'img_t', 'img_m', 'img_badge' ) as $k ) {
			$s[ $k ] = isset( $raw[ $k ] ) ? absint( $raw[ $k ] ) : 0;
		}
		foreach ( array( 'alt', 'kicker', 'btn_text', 'm_kicker', 'm_btn_text' ) as $k ) {
			$s[ $k ] = isset( $raw[ $k ] ) ? sanitize_text_field( $raw[ $k ] ) : '';
		}
		// Titles and texts may carry a line break or simple emphasis.
		$allowed = array(
			'br'     => array(),
			'strong' => array(),
			'em'     => array(),
			'span'   => array( 'class' => true ),
		);
		foreach ( array( 'title', 'text', 'm_title', 'm_text' ) as $k ) {
			$s[ $k ] = isset( $raw[ $k ] ) ? wp_kses( (string) $raw[ $k ], $allowed ) : '';
		}
		foreach ( array( 'link', 'btn_url' ) as $k ) {
			$s[ $k ] = isset( $raw[ $k ] ) ? esc_url_raw( $raw[ $k ] ) : '';
		}
		$s['pos']         = isset( $raw['pos'] ) && in_array( $raw['pos'], array( 'left', 'center', 'right' ), true ) ? $raw['pos'] : 'left';
		$s['m_pos']       = isset( $raw['m_pos'] ) && in_array( $raw['m_pos'], array( 'left', 'center', 'right' ), true ) ? $raw['m_pos'] : '';
		$s['vpos']        = isset( $raw['vpos'] ) && in_array( $raw['vpos'], array( 'top', 'middle', 'bottom' ), true ) ? $raw['vpos'] : 'middle';
		$s['m_vpos']      = isset( $raw['m_vpos'] ) && in_array( $raw['m_vpos'], array( 'top', 'middle', 'bottom' ), true ) ? $raw['m_vpos'] : '';
		$s['tsize']       = isset( $raw['tsize'] ) && in_array( $raw['tsize'], array( 's', 'm', 'l' ), true ) ? $raw['tsize'] : 'm';
		$s['theme']       = isset( $raw['theme'] ) && 'light' === $raw['theme'] ? 'light' : 'dark';
		$s['hide_text_d'] = ! empty( $raw['hide_text_d'] );
		$s['m_mode']      = isset( $raw['m_mode'] ) && in_array( $raw['m_mode'], array( 'same', 'custom', 'none' ), true ) ? $raw['m_mode'] : 'same';
		return $s;
	}

	/**
	 * Sanitize the settings JSON.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_settings_json( $value ) {
		$raw = is_string( $value ) ? json_decode( $value, true ) : $value;
		$raw = is_array( $raw ) ? $raw : array();
		$s   = self::default_settings();

		$s['effect'] = isset( $raw['effect'] ) && in_array( $raw['effect'], array( 'fade', 'slide', 'zoom' ), true ) ? $raw['effect'] : 'fade';
		foreach ( array(
			'interval'  => array( 2000, 30000 ),
			'speed'     => array( 200, 3000 ),
			'bp_mobile' => array( 320, 900 ),
			'bp_tablet' => array( 600, 1600 ),
		) as $k => $range ) {
			if ( isset( $raw[ $k ] ) ) {
				$s[ $k ] = min( $range[1], max( $range[0], absint( $raw[ $k ] ) ) );
			}
		}
		foreach ( array( 'autoplay', 'pause_hover', 'dots' ) as $k ) {
			if ( isset( $raw[ $k ] ) ) {
				$s[ $k ] = (bool) $raw[ $k ];
			}
		}
		foreach ( array( 'ratio_d', 'ratio_t', 'ratio_m' ) as $k ) {
			$s[ $k ] = isset( $raw[ $k ] ) ? self::clean_ratio( $raw[ $k ] ) : '';
		}
		return wp_json_encode( $s );
	}

	/**
	 * Keep a ratio like "1920/730" or "3/2"; anything else becomes empty.
	 *
	 * @param mixed $v Raw ratio.
	 * @return string
	 */
	public static function clean_ratio( $v ) {
		$v = str_replace( array( ' ', ':', 'x', 'X' ), array( '', '/', '/', '/' ), (string) $v );
		return preg_match( '#^\d{1,5}(\.\d+)?/\d{1,5}(\.\d+)?$#', $v ) ? $v : '';
	}

	/**
	 * Load a slider.
	 *
	 * @param int $post_id Slider post id.
	 * @return array{slides: array, settings: array}|null
	 */
	public static function get( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$slides = json_decode( (string) get_post_meta( $post_id, self::META_SLIDES, true ), true );
		$opts   = json_decode( (string) get_post_meta( $post_id, self::META_OPTIONS, true ), true );
		$slides = is_array( $slides ) ? array_map( array( __CLASS__, 'sanitize_slide' ), $slides ) : array();
		$opts   = json_decode( self::sanitize_settings_json( is_array( $opts ) ? $opts : array() ), true );
		return array(
			'slides'   => $slides,
			'settings' => $opts,
		);
	}
}
