<?php
/**
 * Plugin Name: Slider ligero Colombia Birdfair
 * Description: Slider de portada muy liviano: el primer slide sale en el HTML (aparece de inmediato), con fundido, deslizamiento o zoom suave, imágenes y textos por dispositivo, y sin librerías externas. Se usa con el código corto [cbf_hero id="123"].
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: cbf-hero-ligero
 *
 * @package CBF_Hero_Ligero
 */

defined( 'ABSPATH' ) || exit;

define( 'CBFH_VERSION', '1.0.0' );
define( 'CBFH_DIR', __DIR__ );
define( 'CBFH_URL', plugin_dir_url( __FILE__ ) );

require_once CBFH_DIR . '/includes/class-cbfh-data.php';
require_once CBFH_DIR . '/includes/class-cbfh-render.php';
require_once CBFH_DIR . '/includes/class-cbfh-admin.php';

add_action( 'init', array( 'CBFH_Data', 'register' ) );
add_shortcode( 'cbf_hero', array( 'CBFH_Render', 'shortcode' ) );

if ( is_admin() ) {
	CBFH_Admin::init();
}
