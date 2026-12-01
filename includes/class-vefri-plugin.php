<?php
/**
 * Main plugin orchestrator.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Singleton bootstrap for Vefri Connect.
 */
class Vefri_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Vefri_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return Vefri_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Load dependencies and wire hooks.
	 */
	public function init() {
		$this->includes();
		$this->hooks();
	}

	/**
	 * Require class files.
	 */
	private function includes() {
		require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-api-client.php';
		require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-keys.php';
		require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-webhooks.php';
		require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-handshake.php';
		require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-admin.php';
		require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-orders.php';
		require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-customers.php';
		require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-returns.php';
		require_once VEFRI_CONNECT_PATH . 'includes/class-vefri-rest.php';
	}

	/**
	 * Register module hooks.
	 */
	private function hooks() {
		Vefri_Admin::instance()->init();
		Vefri_Orders::instance()->init();
		Vefri_Customers::instance()->init();
		Vefri_Returns::instance()->init();
		Vefri_Rest::instance()->init();

		add_action( 'init', array( $this, 'maybe_flush_rewrite' ), 99 );
	}

	/**
	 * Flush rewrite rules once after activation (My Account Returns endpoint).
	 */
	public function maybe_flush_rewrite() {
		if ( ! get_option( 'vefri_flush_rewrite' ) ) {
			return;
		}
		flush_rewrite_rules( false );
		delete_option( 'vefri_flush_rewrite' );
	}

	/**
	 * Whether the store is currently connected.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return (bool) get_option( 'vefri_connected', false );
	}

	/**
	 * Whether handshake with Vefri backend completed (secret + store registered).
	 * local_only means keys exist locally but pushes will get HTTP 401.
	 *
	 * @return bool
	 */
	public static function is_handshake_synced() {
		return self::is_connected()
			&& 'synced' === (string) get_option( 'vefri_handshake_status', '' )
			&& '' !== self::api_base_url()
			&& '' !== self::webhook_secret();
	}

	/**
	 * Whether plugin-side order/customer/return pushes can succeed.
	 *
	 * @return bool
	 */
	public static function can_push() {
		return self::is_handshake_synced();
	}

	/**
	 * Normalized API base URL (no trailing slash).
	 *
	 * @return string
	 */
	public static function api_base_url() {
		$url = (string) get_option( 'vefri_api_base_url', '' );
		return untrailingslashit( trim( $url ) );
	}

	/**
	 * Webhook / HMAC secret.
	 *
	 * @return string
	 */
	public static function webhook_secret() {
		return (string) get_option( 'vefri_webhook_secret', '' );
	}

	/**
	 * Pairing token from Vefri dashboard.
	 *
	 * @return string
	 */
	public static function pairing_token() {
		return (string) get_option( 'vefri_pairing_token', '' );
	}
}
