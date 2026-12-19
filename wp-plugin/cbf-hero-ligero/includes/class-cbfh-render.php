<?php
/**
 * Front-end output of the [cbf_hero] shortcode.
 *
 * The first slide is plain HTML with a high-priority image, so it paints without
 * waiting for any script. The rest load after the page and rotate with ~2 KB of JS.
 *
 * @package CBF_Hero_Ligero
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders sliders.
 */
class CBFH_Render {

	/**
	 * Whether the shared CSS was printed on this page.
	 *
	 * @var bool
	 */
	private static $css_done = false;

	/**
	 * Whether the script was queued for the footer.
	 *
	 * @var bool
	 */
	private static $js_queued = false;

	/**
	 * Shortcode handler: [cbf_hero id="123"].
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'cbf_hero' );
		return self::render( absint( $atts['id'] ) );
	}

	/**
	 * Build the slider HTML.
	 *
	 * @param int $post_id Slider id.
	 * @return string
	 */
	public static function render( $post_id ) {
		$data = CBFH_Data::get( $post_id );
		if ( ! $data || empty( $data['slides'] ) ) {
			return current_user_can( 'edit_posts' ) ? '<!-- cbf_hero: slider vacío o inexistente -->' : '';
		}
		$opt    = $data['settings'];
		$slides = array_values(
			array_filter(
				$data['slides'],
				static function ( $s ) {
					return $s['img_d'] || $s['img_m'] || $s['img_t'];
				}
			)
		);
		if ( ! $slides ) {
			return '';
		}

		$uid     = 'cbfh-' . $post_id;
		$ratio_d = $opt['ratio_d'] ? $opt['ratio_d'] : self::ratio_of( $slides[0]['img_d'] ? $slides[0]['img_d'] : ( $slides[0]['img_t'] ? $slides[0]['img_t'] : $slides[0]['img_m'] ) );
		$ratio_t = $opt['ratio_t'] ? $opt['ratio_t'] : ( $slides[0]['img_t'] ? self::ratio_of( $slides[0]['img_t'] ) : $ratio_d );
		$ratio_m = $opt['ratio_m'] ? $opt['ratio_m'] : ( $slides[0]['img_m'] ? self::ratio_of( $slides[0]['img_m'] ) : $ratio_t );
		$bp_m    = (int) $opt['bp_mobile'];
		$bp_t    = (int) $opt['bp_tablet'];

		$html = '';
		if ( ! self::$css_done ) {
			self::$css_done = true;
			$html          .= '<style id="cbfh-css" data-no-optimize="1">' . self::asset( 'front.css' ) . '</style>';
		}
		$html .= sprintf(
			'<style data-no-optimize="1">#%1$s{aspect-ratio:%2$s}@media (max-width:%3$dpx){#%1$s{aspect-ratio:%4$s}}@media (max-width:%5$dpx){#%1$s{aspect-ratio:%6$s}#%1$s .cbfh-only-dt{display:none}#%1$s .cbfh-box{width:var(--cbfh-wm,62%%)}#%1$s .cbfh-mp-left{justify-content:flex-start;text-align:left}#%1$s .cbfh-mp-center{justify-content:center;text-align:center}#%1$s .cbfh-mp-right{justify-content:flex-end;text-align:right}#%1$s .cbfh-mv-top{align-items:flex-start}#%1$s .cbfh-mv-middle{align-items:center}#%1$s .cbfh-mv-bottom{align-items:flex-end}}@media (min-width:%7$dpx){#%1$s .cbfh-only-m{display:none}}</style>',
			esc_attr( $uid ),
			esc_attr( $ratio_d ),
			$bp_t,
			esc_attr( $ratio_t ),
			$bp_m,
			esc_attr( $ratio_m ),
			$bp_m + 1
		);

		$conf = array(
			'i' => (int) $opt['interval'],
			's' => (int) $opt['speed'],
			'a' => $opt['autoplay'] ? 1 : 0,
			'p' => $opt['pause_hover'] ? 1 : 0,
		);

		$html .= sprintf(
			'<div id="%1$s" class="cbfh cbfh--%2$s" style="--cbfh-sp:%3$dms;--cbfh-iv:%4$dms" data-cbfh="%5$s" role="region" aria-roledescription="carrusel" aria-label="%6$s">',
			esc_attr( $uid ),
			esc_attr( $opt['effect'] ),
			(int) $opt['speed'],
			(int) $opt['interval'],
			esc_attr( wp_json_encode( $conf ) ),
			esc_attr( get_the_title( $post_id ) )
		);

		$total = count( $slides );
		foreach ( $slides as $i => $s ) {
			$html .= self::slide( $s, $i, $total, $bp_m, $bp_t );
		}

		if ( $opt['dots'] && $total > 1 ) {
			$html .= '<div class="cbfh-dots">';
			for ( $i = 0; $i < $total; $i++ ) {
				$html .= sprintf(
					'<button type="button" class="cbfh-dot%1$s" data-go="%2$d" aria-label="%3$s"></button>',
					0 === $i ? ' is-on' : '',
					$i,
					/* translators: %d: slide number. */
					esc_attr( sprintf( __( 'Ir al slide %d', 'cbf-hero-ligero' ), $i + 1 ) )
				);
			}
			$html .= '</div>';
		}
		$html .= '</div>';

		if ( $total > 1 && ! self::$js_queued ) {
			self::$js_queued = true;
			add_action( 'wp_footer', array( __CLASS__, 'print_js' ), 99 );
		}
		return $html;
	}

	/**
	 * One slide.
	 *
	 * @param array $s     Slide.
	 * @param int   $i     Index.
	 * @param int   $total Count.
	 * @param int   $bp_m  Mobile breakpoint.
	 * @param int   $bp_t  Tablet breakpoint.
	 * @return string
	 */
	private static function slide( array $s, $i, $total, $bp_m, $bp_t ) {
		$first = ( 0 === $i );
		$main  = $s['img_d'] ? $s['img_d'] : ( $s['img_t'] ? $s['img_t'] : $s['img_m'] );
		$src   = wp_get_attachment_image_src( $main, 'full' );
		if ( ! $src ) {
			return '';
		}
		$alt = $s['alt'] ? $s['alt'] : wp_strip_all_tags( $s['title'] );
		if ( '' === $alt ) {
			$alt = (string) get_post_meta( $main, '_wp_attachment_image_alt', true );
		}

		// Later slides keep their files in data-* until the script asks for them.
		$a_src    = $first ? 'src' : 'data-src';
		$a_srcset = $first ? 'srcset' : 'data-srcset';

		$sources = '';
		if ( $s['img_m'] && $s['img_m'] !== $main ) {
			$sources .= self::source( $s['img_m'], '(max-width:' . $bp_m . 'px)', $a_srcset );
		}
		if ( $s['img_t'] && $s['img_t'] !== $main ) {
			$sources .= self::source( $s['img_t'], '(max-width:' . $bp_t . 'px)', $a_srcset );
		}
		$srcset = wp_get_attachment_image_srcset( $main, 'full' );
		$img    = sprintf(
			'<img class="cbfh-i skip-lazy" data-skip-lazy="1" data-no-lazy="1" %1$s="%2$s"%3$s sizes="100vw" width="%4$d" height="%5$d" alt="%6$s" decoding="async"%7$s>',
			$a_src,
			esc_url( $src[0] ),
			$srcset ? sprintf( ' %s="%s"', $a_srcset, esc_attr( $srcset ) ) : '',
			(int) $src[1],
			(int) $src[2],
			esc_attr( $alt ),
			$first ? ' fetchpriority="high"' : ''
		);

		$out  = sprintf(
			'<div class="cbfh-s%1$s" role="group" aria-roledescription="slide" aria-label="%2$s"%3$s>',
			$first ? ' is-on' : '',
			/* translators: 1: slide number, 2: total. */
			esc_attr( sprintf( __( '%1$d de %2$d', 'cbf-hero-ligero' ), $i + 1, $total ) ),
			$first ? '' : ' aria-hidden="true"'
		);
		$out .= '<picture>' . $sources . $img . '</picture>';
		if ( $s['link'] ) {
			$out .= sprintf( '<a class="cbfh-link" href="%1$s" aria-label="%2$s"%3$s></a>', esc_url( $s['link'] ), esc_attr( $alt ), $first ? '' : ' tabindex="-1"' );
		}
		$out .= self::texts( $s, $first );
		$out .= '</div>';
		return $out;
	}

	/**
	 * Text blocks, per device.
	 *
	 * @param array $s     Slide.
	 * @param bool  $first Whether it is the first slide.
	 * @return string
	 */
	private static function texts( array $s, $first ) {
		$desk = array(
			'kicker'   => $s['kicker'],
			'title'    => $s['title'],
			'text'     => $s['text'],
			'btn_text' => $s['btn_text'],
		);
		$mob  = 'custom' === $s['m_mode'] ? array(
			'kicker'   => $s['m_kicker'],
			'title'    => $s['m_title'],
			'text'     => $s['m_text'],
			'btn_text' => $s['m_btn_text'],
		) : $desk;

		$show_d = ! $s['hide_text_d'];
		$show_m = 'none' !== $s['m_mode'];

		if ( $show_d && $show_m && 'custom' !== $s['m_mode'] ) {
			return self::block( $desk, $s, '', $first );
		}
		$out = '';
		if ( $show_d ) {
			$out .= self::block( $desk, $s, 'cbfh-only-dt', $first );
		}
		if ( $show_m ) {
			$out .= self::block( $mob, $s, 'cbfh-only-m', $first );
		}
		return $out;
	}

	/**
	 * One text block.
	 *
	 * @param array  $t     Texts.
	 * @param array  $s     Slide.
	 * @param string $class Device class.
	 * @param bool   $first Whether it is the first slide.
	 * @return string
	 */
	private static function block( array $t, array $s, $class, $first ) {
		if ( '' === trim( $t['kicker'] . $t['title'] . $t['text'] . $t['btn_text'] ) && ! $s['img_badge'] ) {
			return '';
		}
		$allowed = array(
			'br'     => array(),
			'strong' => array(),
			'em'     => array(),
			'span'   => array( 'class' => true ),
		);
		$extra = ' cbfh-v-' . $s['vpos'] . ' cbfh-ts-' . $s['tsize'];
		$extra .= $s['m_pos'] ? ' cbfh-mp-' . $s['m_pos'] : '';
		$extra .= $s['m_vpos'] ? ' cbfh-mv-' . $s['m_vpos'] : '';
		$out    = sprintf( '<div class="cbfh-c cbfh-%1$s cbfh-th-%2$s %3$s%4$s"><div class="cbfh-box">', esc_attr( $s['pos'] ), esc_attr( $s['theme'] ), esc_attr( $class ), esc_attr( $extra ) );
		if ( '' !== $t['kicker'] ) {
			$out .= '<p class="cbfh-k">' . esc_html( $t['kicker'] ) . '</p>';
		}
		if ( '' !== $t['title'] ) {
			$out .= '<p class="cbfh-t" role="heading" aria-level="2">' . wp_kses( $t['title'], $allowed ) . '</p>';
		}
		if ( '' !== $t['text'] ) {
			$out .= '<p class="cbfh-x">' . wp_kses( $t['text'], $allowed ) . '</p>';
		}
		if ( '' !== $t['btn_text'] ) {
			$url  = $s['btn_url'] ? $s['btn_url'] : $s['link'];
			$out .= $url
				? sprintf( '<a class="cbfh-b" href="%1$s"%3$s>%2$s</a>', esc_url( $url ), esc_html( $t['btn_text'] ), $first ? '' : ' tabindex="-1"' )
				: '<span class="cbfh-b">' . esc_html( $t['btn_text'] ) . '</span>';
		}
		if ( $s['img_badge'] ) {
			$b = wp_get_attachment_image_src( $s['img_badge'], 'full' );
			if ( $b ) {
				$out .= sprintf( '<img class="cbfh-badge skip-lazy" data-skip-lazy="1" data-no-lazy="1" %1$s="%2$s" width="%3$d" height="%4$d" alt="" decoding="async">', $first ? 'src' : 'data-src', esc_url( $b[0] ), (int) $b[1], (int) $b[2] );
			}
		}
		return $out . '</div></div>';
	}

	/**
	 * A <source> for a device image.
	 *
	 * @param int    $id    Attachment id.
	 * @param string $media Media query.
	 * @param string $attr  srcset or data-srcset.
	 * @return string
	 */
	private static function source( $id, $media, $attr ) {
		$src = wp_get_attachment_image_src( $id, 'full' );
		if ( ! $src ) {
			return '';
		}
		$set = wp_get_attachment_image_srcset( $id, 'full' );
		return sprintf(
			'<source media="%1$s" %2$s="%3$s" sizes="100vw" width="%4$d" height="%5$d">',
			esc_attr( $media ),
			$attr,
			esc_attr( $set ? $set : $src[0] ),
			(int) $src[1],
			(int) $src[2]
		);
	}

	/**
	 * Width/height ratio of an attachment, as "w/h".
	 *
	 * @param int $id Attachment id.
	 * @return string
	 */
	private static function ratio_of( $id ) {
		$src = $id ? wp_get_attachment_image_src( $id, 'full' ) : false;
		return ( $src && $src[1] && $src[2] ) ? (int) $src[1] . '/' . (int) $src[2] : '16/9';
	}

	/**
	 * Read a bundled asset.
	 *
	 * @param string $file File name in assets/.
	 * @return string
	 */
	private static function asset( $file ) {
		$path = CBFH_DIR . '/assets/' . $file;
		return is_readable( $path ) ? trim( (string) file_get_contents( $path ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Print the rotation script once, in the footer.
	 */
	public static function print_js() {
		echo '<script id="cbfh-js" data-no-optimize="1" data-no-defer="1">' . self::asset( 'front.js' ) . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
