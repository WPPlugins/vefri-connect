<?php
/**
 * Connect / disconnect handshake with Vefri.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates Connect (keys + webhooks + handshake) and Disconnect cleanup.
 */
class Vefri_Handshake {

	/**
	 * Connect the store to Vefri.
	 *
	 * If the Vefri handshake endpoint is unreachable, keys/webhooks stay local
	 * and status is marked `local_only`. Plugin-side pushes will NOT work until
	 * handshake status is `synced` (backend must store the webhook secret).
	 *
	 * @param string $api_base_url  Vefri API base URL.
	 * @param string $pairing_token Pairing token from Vefri dashboard (optional for local/dev).
	 * @return array{success:bool,message:string,handshake_status?:string}
	 */
	public static function connect( $api_base_url, $pairing_token ) {
		$api_base_url  = untrailingslashit( esc_url_raw( trim( $api_base_url ) ) );
		$pairing_token = sanitize_text_field( trim( $pairing_token ) );

		if ( '' === $api_base_url ) {
			return array(
				'success' => false,
				'message' => __( 'Please enter a valid Vefri API URL.', 'vefri-connect' ),
			);
		}

		/**
		 * Filter whether the Vefri API base URL must use HTTPS.
		 *
		 * @param bool   $require_https Whether HTTPS is required.
		 * @param string $api_base_url  Normalized API base URL.
		 */
		$require_https = (bool) apply_filters( 'vefri_handshake_require_https', true, $api_base_url );
		if ( $require_https && 0 !== stripos( $api_base_url, 'https://' ) ) {
			return array(
				'success' => false,
				'message' => __( 'Vefri API URL must use HTTPS.', 'vefri-connect' ),
			);
		}

		if ( Vefri_Plugin::is_connected() ) {
			self::disconnect( false );
		}

		update_option( 'vefri_api_base_url', $api_base_url );
		update_option( 'vefri_pairing_token', $pairing_token );
		update_option( 'vefri_last_error', '' );

		$secret = bin2hex( random_bytes( 32 ) );
		update_option( 'vefri_webhook_secret', $secret );

		$keys = Vefri_Keys::create();
		if ( ! $keys['success'] ) {
			update_option( 'vefri_last_error', $keys['message'] );
			update_option( 'vefri_handshake_status', 'failed' );
			delete_option( 'vefri_webhook_secret' );
			return array(
				'success' => false,
				'message' => $keys['message'],
			);
		}

		$webhooks = Vefri_Webhooks::register( $secret );
		if ( ! $webhooks['success'] ) {
			Vefri_Keys::delete();
			delete_option( 'vefri_webhook_secret' );
			update_option( 'vefri_last_error', $webhooks['message'] );
			update_option( 'vefri_handshake_status', 'failed' );
			return array(
				'success' => false,
				'message' => $webhooks['message'],
			);
		}

		$payload = array(
			'store_url'             => home_url( '/' ),
			'store_name'            => get_bloginfo( 'name' ),
			'admin_email'           => get_option( 'admin_email' ),
			'wordpress_version'     => get_bloginfo( 'version' ),
			'woocommerce_version'   => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'plugin_version'        => VEFRI_CONNECT_VERSION,
			'consumer_key'          => $keys['consumer_key'],
			'consumer_secret'       => $keys['consumer_secret'],
			'webhook_secret'        => $secret,
			'webhook_ids'           => $webhooks['ids'],
			'currency'              => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'timezone'              => wp_timezone_string(),
			'pairing_token'         => $pairing_token,
		);

		$result = Vefri_Api_Client::handshake( $payload );

		update_option( 'vefri_connected', true );
		update_option( 'vefri_connected_at', current_time( 'mysql' ) );
		update_option( 'vefri_consumer_key_hint', substr( $keys['consumer_key'], 0, 10 ) . '…' );

		if ( $result['success'] ) {
			update_option( 'vefri_handshake_status', 'synced' );
			update_option( 'vefri_last_error', '' );
			return array(
				'success'          => true,
				'message'          => __( 'Connected to Vefri successfully. Credentials synced.', 'vefri-connect' ),
				'handshake_status' => 'synced',
			);
		}

		// Backend may not be ready — keep local keys/webhooks, but pushes need a synced handshake.
		update_option( 'vefri_handshake_status', 'local_only' );
		update_option( 'vefri_last_error', $result['message'] );

		return array(
			'success'          => true,
			'message'          => sprintf(
				/* translators: %s: error detail from handshake */
				__( 'Store linked locally (API keys + webhooks ready). Handshake with Vefri did not complete: %s. Orders/returns will NOT appear on the Vefri dashboard until you reconnect successfully (status: handshake synced).', 'vefri-connect' ),
				$result['message']
			),
			'handshake_status' => 'local_only',
		);
	}

	/**
	 * Disconnect from Vefri and clean up local resources.
	 *
	 * @param bool $notify_api Whether to call the disconnect endpoint.
	 * @return array{success:bool,message:string}
	 */
	public static function disconnect( $notify_api = true ) {
		if ( $notify_api && Vefri_Plugin::api_base_url() ) {
			Vefri_Api_Client::disconnect(
				array(
					'store_url'       => home_url( '/' ),
					'disconnected_at' => gmdate( 'c' ),
					'plugin_version'  => VEFRI_CONNECT_VERSION,
				)
			);
		}

		Vefri_Webhooks::delete_all();
		Vefri_Keys::delete();

		delete_option( 'vefri_webhook_secret' );
		delete_option( 'vefri_connected_at' );
		delete_option( 'vefri_consumer_key_hint' );
		update_option( 'vefri_connected', false );
		update_option( 'vefri_handshake_status', 'disconnected' );
		update_option( 'vefri_last_error', '' );
		// Keep api URL + pairing token so reconnect is easier.

		return array(
			'success' => true,
			'message' => __( 'Disconnected from Vefri. API keys and webhooks removed.', 'vefri-connect' ),
		);
	}
}
