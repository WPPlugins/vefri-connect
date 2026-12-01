<?php
/**
 * Uninstall cleanup for Vefri Connect.
 *
 * @package VefriConnect
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$key_id = (int) get_option( 'vefri_api_key_id', 0 );
if ( $key_id > 0 ) {
	$wpdb->delete(
		$wpdb->prefix . 'woocommerce_api_keys',
		array( 'key_id' => $key_id ),
		array( '%d' )
	);
}

$webhook_ids = get_option( 'vefri_webhook_ids', array() );
if ( is_array( $webhook_ids ) ) {
	foreach ( $webhook_ids as $webhook_id ) {
		$webhook_id = (int) $webhook_id;
		if ( $webhook_id <= 0 ) {
			continue;
		}
		$wpdb->delete(
			$wpdb->prefix . 'wc_webhooks',
			array( 'webhook_id' => $webhook_id ),
			array( '%d' )
		);
	}
}

$options = array(
	'vefri_api_base_url',
	'vefri_pairing_token',
	'vefri_connected',
	'vefri_connected_at',
	'vefri_webhook_secret',
	'vefri_webhook_ids',
	'vefri_api_key_id',
	'vefri_consumer_key_hint',
	'vefri_handshake_status',
	'vefri_last_error',
	'vefri_connect_db_version',
	'vefri_flush_rewrite',
);

foreach ( $options as $option ) {
	delete_option( $option );
}

// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is prefixed and fixed.
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'vefri_return_requests' );
