<?php
/**
 * WooCommerce REST API key management for Vefri.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and removes a dedicated WooCommerce API key pair.
 */
class Vefri_Keys {

	const DESCRIPTION = 'Vefri Connect';

	/**
	 * Create a read_write API key for a Shop Manager / admin user.
	 *
	 * @return array{success:bool,key_id:int,consumer_key:string,consumer_secret:string,message:string}
	 */
	public static function create() {
		if ( ! function_exists( 'wc_rand_hash' ) || ! function_exists( 'wc_api_hash' ) ) {
			return array(
				'success'         => false,
				'key_id'          => 0,
				'consumer_key'    => '',
				'consumer_secret' => '',
				'message'         => __( 'WooCommerce API helpers are unavailable.', 'vefri-connect' ),
			);
		}

		// Remove any previous Vefri key first.
		self::delete();

		global $wpdb;

		$user_id = self::resolve_key_user_id();
		$consumer_key    = 'ck_' . wc_rand_hash();
		$consumer_secret = 'cs_' . wc_rand_hash();

		// Match WC_Auth::create_keys schema (truncated_key required; no "truncated" column).
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'woocommerce_api_keys',
			array(
				'user_id'         => $user_id,
				'description'     => self::DESCRIPTION,
				'permissions'     => 'read_write',
				'consumer_key'    => wc_api_hash( $consumer_key ),
				'consumer_secret' => $consumer_secret,
				'truncated_key'   => substr( $consumer_key, -7 ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			$db_error = $wpdb->last_error ? $wpdb->last_error : __( 'unknown database error', 'vefri-connect' );
			return array(
				'success'         => false,
				'key_id'          => 0,
				'consumer_key'    => '',
				'consumer_secret' => '',
				'message'         => sprintf(
					/* translators: %s: database error */
					__( 'Failed to create WooCommerce API key: %s', 'vefri-connect' ),
					$db_error
				),
			);
		}

		$key_id = (int) $wpdb->insert_id;
		update_option( 'vefri_api_key_id', $key_id );

		return array(
			'success'         => true,
			'key_id'          => $key_id,
			'consumer_key'    => $consumer_key,
			'consumer_secret' => $consumer_secret,
			'message'         => __( 'API key created.', 'vefri-connect' ),
		);
	}

	/**
	 * Delete the stored Vefri API key (if any).
	 *
	 * @return bool
	 */
	public static function delete() {
		global $wpdb;

		$key_id = (int) get_option( 'vefri_api_key_id', 0 );
		if ( $key_id > 0 ) {
			$wpdb->delete(
				$wpdb->prefix . 'woocommerce_api_keys',
				array( 'key_id' => $key_id ),
				array( '%d' )
			);
		}

		// Also clean by description in case option drifted.
		$wpdb->delete(
			$wpdb->prefix . 'woocommerce_api_keys',
			array( 'description' => self::DESCRIPTION ),
			array( '%s' )
		);

		delete_option( 'vefri_api_key_id' );
		return true;
	}

	/**
	 * Prefer current user with manage_woocommerce, else a Shop Manager, else an Administrator.
	 *
	 * @return int
	 */
	private static function resolve_key_user_id() {
		$user_id = get_current_user_id();
		if ( $user_id && user_can( $user_id, 'manage_woocommerce' ) ) {
			return $user_id;
		}

		$managers = get_users(
			array(
				'role'   => 'shop_manager',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		if ( ! empty( $managers ) ) {
			return (int) $managers[0];
		}

		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		if ( ! empty( $admins ) ) {
			return (int) $admins[0];
		}

		return $user_id ? $user_id : 1;
	}
}
