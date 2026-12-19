<?php
/**
 * Admin editor for sliders: a repeater of slides plus the slider settings.
 *
 * @package CBF_Hero_Ligero
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens.
 */
class CBFH_Admin {

	/**
	 * Hook into wp-admin.
	 */
	public static function init() {
		add_action( 'add_meta_boxes_' . CBFH_Data::POST_TYPE, array( __CLASS__, 'boxes' ) );
		add_action( 'save_post_' . CBFH_Data::POST_TYPE, array( __CLASS__, 'save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'manage_' . CBFH_Data::POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . CBFH_Data::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
	}

	/**
	 * Register meta boxes.
	 */
	public static function boxes() {
		remove_meta_box( 'postcustom', CBFH_Data::POST_TYPE, 'normal' );
		add_meta_box( 'cbfh_slides', __( 'Slides', 'cbf-hero-ligero' ), array( __CLASS__, 'box_slides' ), CBFH_Data::POST_TYPE, 'normal', 'high' );
		add_meta_box( 'cbfh_settings', __( 'Ajustes del slider', 'cbf-hero-ligero' ), array( __CLASS__, 'box_settings' ), CBFH_Data::POST_TYPE, 'side' );
	}

	/**
	 * Load the editor script on our screens only.
	 *
	 * @param string $hook Current screen hook.
	 */
	public static function assets( $hook ) {
		$screen = get_current_screen();
		if ( ! $screen || CBFH_Data::POST_TYPE !== $screen->post_type || ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'cbfh-admin', CBFH_URL . 'assets/admin.css', array(), CBFH_VERSION );
		wp_enqueue_script( 'cbfh-admin', CBFH_URL . 'assets/admin.js', array( 'jquery' ), CBFH_VERSION, true );
	}

	/**
	 * Slides box: the repeater is built by admin.js from the JSON in the hidden field.
	 *
	 * @param WP_Post $post Slider.
	 */
	public static function box_slides( $post ) {
		wp_nonce_field( 'cbfh_save', 'cbfh_nonce' );
		$data   = CBFH_Data::get( $post->ID );
		$slides = $data ? $data['slides'] : array();
		$thumbs = array();
		foreach ( $slides as $s ) {
			foreach ( array( 'img_d', 'img_t', 'img_m', 'img_badge' ) as $k ) {
				if ( $s[ $k ] && ! isset( $thumbs[ $s[ $k ] ] ) ) {
					$t                   = wp_get_attachment_image_src( $s[ $k ], 'medium' );
					$thumbs[ $s[ $k ] ] = $t ? $t[0] : '';
				}
			}
		}
		printf(
			'<input type="hidden" id="cbfh-slides-json" name="cbfh_slides_json" value="%1$s"><input type="hidden" id="cbfh-thumbs" value="%2$s"><input type="hidden" id="cbfh-default-slide" value="%3$s">',
			esc_attr( wp_json_encode( $slides ) ),
			esc_attr( wp_json_encode( (object) $thumbs ) ),
			esc_attr( wp_json_encode( CBFH_Data::default_slide() ) )
		);
		echo '<div id="cbfh-list"></div>';
		echo '<p><button type="button" class="button button-primary" id="cbfh-add">' . esc_html__( 'Añadir slide', 'cbf-hero-ligero' ) . '</button></p>';
		if ( 'auto-draft' !== $post->post_status ) {
			printf(
				'<p class="cbfh-code">%1$s <code>[cbf_hero id="%2$d"]</code></p>',
				esc_html__( 'Para mostrarlo, pega este código en la página (en WPBakery, con un elemento de texto o de código):', 'cbf-hero-ligero' ),
				(int) $post->ID
			);
		}
	}

	/**
	 * Settings box.
	 *
	 * @param WP_Post $post Slider.
	 */
	public static function box_settings( $post ) {
		$data = CBFH_Data::get( $post->ID );
		$o    = $data ? $data['settings'] : CBFH_Data::default_settings();
		?>
		<div class="cbfh-set">
			<p><label><?php esc_html_e( 'Efecto', 'cbf-hero-ligero' ); ?><br>
				<select name="cbfh_set[effect]">
					<?php
					foreach ( array(
						'fade'  => __( 'Fundido', 'cbf-hero-ligero' ),
						'slide' => __( 'Deslizar', 'cbf-hero-ligero' ),
						'zoom'  => __( 'Fundido con zoom suave', 'cbf-hero-ligero' ),
					) as $k => $label ) {
						printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $k ), selected( $o['effect'], $k, false ), esc_html( $label ) );
					}
					?>
				</select></label></p>
			<p><label><?php esc_html_e( 'Segundos por slide', 'cbf-hero-ligero' ); ?><br>
				<input type="number" min="2" max="30" step="0.5" name="cbfh_set[interval_s]" value="<?php echo esc_attr( $o['interval'] / 1000 ); ?>"></label></p>
			<p><label><?php esc_html_e( 'Duración de la transición (ms)', 'cbf-hero-ligero' ); ?><br>
				<input type="number" min="200" max="3000" step="50" name="cbfh_set[speed]" value="<?php echo esc_attr( $o['speed'] ); ?>"></label></p>
			<p><label><input type="checkbox" name="cbfh_set[autoplay]" value="1" <?php checked( $o['autoplay'] ); ?>> <?php esc_html_e( 'Pasar solo', 'cbf-hero-ligero' ); ?></label><br>
				<label><input type="checkbox" name="cbfh_set[pause_hover]" value="1" <?php checked( $o['pause_hover'] ); ?>> <?php esc_html_e( 'Pausar con el mouse encima', 'cbf-hero-ligero' ); ?></label><br>
				<label><input type="checkbox" name="cbfh_set[dots]" value="1" <?php checked( $o['dots'] ); ?>> <?php esc_html_e( 'Mostrar puntos', 'cbf-hero-ligero' ); ?></label></p>
			<details><summary><?php esc_html_e( 'Tamaños y dispositivos', 'cbf-hero-ligero' ); ?></summary>
				<p><label><?php esc_html_e( 'Celular hasta (px)', 'cbf-hero-ligero' ); ?><br><input type="number" name="cbfh_set[bp_mobile]" value="<?php echo esc_attr( $o['bp_mobile'] ); ?>"></label></p>
				<p><label><?php esc_html_e( 'Tablet hasta (px)', 'cbf-hero-ligero' ); ?><br><input type="number" name="cbfh_set[bp_tablet]" value="<?php echo esc_attr( $o['bp_tablet'] ); ?>"></label></p>
				<p class="description"><?php esc_html_e( 'Proporción ancho/alto. Vacío: se toma de la imagen del primer slide.', 'cbf-hero-ligero' ); ?></p>
				<p><label><?php esc_html_e( 'Computador', 'cbf-hero-ligero' ); ?> <input type="text" placeholder="1920/730" name="cbfh_set[ratio_d]" value="<?php echo esc_attr( $o['ratio_d'] ); ?>"></label></p>
				<p><label><?php esc_html_e( 'Tablet', 'cbf-hero-ligero' ); ?> <input type="text" placeholder="4/3" name="cbfh_set[ratio_t]" value="<?php echo esc_attr( $o['ratio_t'] ); ?>"></label></p>
				<p><label><?php esc_html_e( 'Celular', 'cbf-hero-ligero' ); ?> <input type="text" placeholder="3/2" name="cbfh_set[ratio_m]" value="<?php echo esc_attr( $o['ratio_m'] ); ?>"></label></p>
			</details>
		</div>
		<?php
	}

	/**
	 * Save slides and settings from the editor.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 */
	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['cbfh_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['cbfh_nonce'] ), 'cbfh_save' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( isset( $_POST['cbfh_slides_json'] ) ) {
			// Sanitized field by field in CBFH_Data::sanitize_slides_json().
			update_post_meta( $post_id, CBFH_Data::META_SLIDES, wp_slash( CBFH_Data::sanitize_slides_json( wp_unslash( $_POST['cbfh_slides_json'] ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		$raw = isset( $_POST['cbfh_set'] ) && is_array( $_POST['cbfh_set'] ) ? wp_unslash( $_POST['cbfh_set'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$set = array(
			'effect'      => isset( $raw['effect'] ) ? sanitize_key( $raw['effect'] ) : 'fade',
			'interval'    => isset( $raw['interval_s'] ) ? (int) round( (float) $raw['interval_s'] * 1000 ) : 6000,
			'speed'       => isset( $raw['speed'] ) ? absint( $raw['speed'] ) : 900,
			'autoplay'    => ! empty( $raw['autoplay'] ),
			'pause_hover' => ! empty( $raw['pause_hover'] ),
			'dots'        => ! empty( $raw['dots'] ),
			'bp_mobile'   => isset( $raw['bp_mobile'] ) ? absint( $raw['bp_mobile'] ) : 480,
			'bp_tablet'   => isset( $raw['bp_tablet'] ) ? absint( $raw['bp_tablet'] ) : 1024,
			'ratio_d'     => isset( $raw['ratio_d'] ) ? sanitize_text_field( $raw['ratio_d'] ) : '',
			'ratio_t'     => isset( $raw['ratio_t'] ) ? sanitize_text_field( $raw['ratio_t'] ) : '',
			'ratio_m'     => isset( $raw['ratio_m'] ) ? sanitize_text_field( $raw['ratio_m'] ) : '',
		);
		update_post_meta( $post_id, CBFH_Data::META_OPTIONS, wp_slash( CBFH_Data::sanitize_settings_json( $set ) ) );
	}

	/**
	 * List table columns.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public static function columns( $cols ) {
		$cols['cbfh_code'] = __( 'Código corto', 'cbf-hero-ligero' );
		return $cols;
	}

	/**
	 * List table cell.
	 *
	 * @param string $col     Column.
	 * @param int    $post_id Post id.
	 */
	public static function column( $col, $post_id ) {
		if ( 'cbfh_code' === $col ) {
			printf( '<code>[cbf_hero id="%d"]</code>', (int) $post_id );
		}
	}
}
