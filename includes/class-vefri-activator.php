<?php
/**
 * Fired on plugin activation.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates the returns table and default options.
 */
class Vefri_Activator {

	/**
	 * Run activation tasks.
	 */
	public static function activate() {
		self::create_returns_table();
		self::set_default_options();
		// Endpoint registers on init; flush on next load.
		update_option( 'vefri_flush_rewrite', 1 );
		flush_rewrite_rules();
	}

	/**
	 * Create custom returns table.
	 */
	private static function create_returns_table() {
		global $wpdb;

		$table           = $wpdb->prefix . 'vefri_return_requests';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			items longtext NOT NULL,
			reason text NULL,
			status varchar(32) NOT NULL DEFAULT 'pending',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY customer_id (customer_id),
			KEY status (status)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'vefri_connect_db_version', VEFRI_CONNECT_VERSION );
	}

	/**
	 * Seed default options without overwriting existing values.
	 */
	private static function set_default_options() {
		$defaults = array(
			'vefri_api_base_url'     => '',
			'vefri_pairing_token'    => '',
			'vefri_connected'        => false,
			'vefri_handshake_status' => '',
			'vefri_last_error'       => '',
			'vefri_webhook_secret'   => '',
			'vefri_api_key_id'       => 0,
			'vefri_webhook_ids'      => array(),
		);

		foreach ( $defaults as $key => $value ) {
			if ( false === get_option( $key, false ) ) {
				add_option( $key, $value );
			}
		}
	}
}
