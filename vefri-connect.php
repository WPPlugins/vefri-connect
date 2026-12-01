<?php
/**
 * Plugin Name:       Vefri Connect
 * Plugin URI:        https://vefri.io/docs#woocommerce
 * Description:       Connect WooCommerce to Vefri — sync orders, customers, and return requests.
 * Version:           1.0.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Vefri
 * Author URI:        https://vefri.io
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vefri-connect
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

define( 'VEFRI_CONNECT_VERSION', '1.0.1' );
define( 'VEFRI_CONNECT_FILE', __FILE__ );
define( 'VEFRI_CONNECT_PATH', plugin_dir_path( __FILE__ ) );
define( 'VEFRI_CONNECT_URL', plugin_dir_url( __FILE__ ) );
define( 'VEFRI_CONNECT_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Whether WooCommerce is active.
 *
 * @return bool
 */
function vefri_connect_is_woocommerce_active() {
	if ( class_exists( 'WooCommerce' ) ) {
		return true;
	}

	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	return is_plugin_active( 'woocommerce/woocommerce.php' )
		|| is_plugin_active_for_network( 'woocommerce/woocommerce.php' );
}

/**
 * Admin notice when WooCommerce is missing (plugins screens only — Guideline 11).
 */
function vefri_connect_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen ) {
		return;
	}
	$allowed = array( 'plugins', 'plugins-network', 'dashboard' );
	if ( ! in_array( $screen->id, $allowed, true ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'Vefri Connect requires WooCommerce to be installed and active.', 'vefri-connect' );
	echo '</p></div>';
}

register_activation_hook( __FILE__, 'vefri_connect_activate' );
register_deactivation_hook( __FILE__, 'vefri_connect_deactivate' );

/**
 * Activation: require WooCommerce and create returns table.
 */
function vefri_connect_activate() {
	if ( ! vefri_connect_is_woocommerce_active() ) {
		deactivate_plugins( VEFRI_CONNECT_BASENAME );
		wp_die(
			esc_html__( 'Vefri Connect requires WooCommerce. Please install and activate WooCommerce first.', 'vefri-connect' ),
			esc_html__( 'Plugin Activation Error', 'vefri-connect' ),
			array( 'back_link' => true )
		);
	}

	require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-activator.php';
	Vefri_Activator::activate();
}

/**
 * Soft deactivation — connection data cleared only via Disconnect.
 */
function vefri_connect_deactivate() {
	flush_rewrite_rules();
}

/**
 * Bootstrap after plugins_loaded.
 *
 * Translations for WordPress.org plugins load automatically since WP 4.6;
 * no load_plugin_textdomain() call is required.
 */
function vefri_connect_init() {
	if ( ! vefri_connect_is_woocommerce_active() ) {
		add_action( 'admin_notices', 'vefri_connect_missing_woocommerce_notice' );
		return;
	}

	require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-plugin.php';
	Vefri_Plugin::instance()->init();
}

add_action( 'plugins_loaded', 'vefri_connect_init', 20 );
