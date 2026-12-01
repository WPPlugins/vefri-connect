<?php
/**
 * Signed HTTP client for Vefri API.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Posts JSON payloads to Vefri with HMAC signatures.
 */
class Vefri_Api_Client {

	/**
	 * POST JSON to a path under the configured API base.
	 *
	 * @param string               $path          Path starting with /api/...
	 * @param array<string,mixed>  $payload       Body data.
	 * @param array<string,string> $extra_headers Optional extra headers.
	 * @return array{success:bool,code:int,body:string,message:string}
	 */
	public static function post( $path, array $payload, array $extra_headers = array() ) {
		$base = Vefri_Plugin::api_base_url();
		if ( '' === $base ) {
			return array(
				'success' => false,
				'code'    => 0,
				'body'    => '',
				'message' => __( 'API base URL is not configured.', 'vefri-connect' ),
			);
		}

		$url  = $base . '/' . ltrim( $path, '/' );
		$body = wp_json_encode( $payload );
		if ( false === $body ) {
			return array(
				'success' => false,
				'code'    => 0,
				'body'    => '',
				'message' => __( 'Failed to encode JSON payload.', 'vefri-connect' ),
			);
		}

		$secret    = Vefri_Plugin::webhook_secret();
		$signature = self::sign( $body, $secret );
		$store_url = home_url( '/' );

		$headers = array_merge(
			array(
				'Content-Type'      => 'application/json',
				'Accept'            => 'application/json',
				'X-Vefri-Signature' => $signature,
				'X-Vefri-Store'     => $store_url,
				'User-Agent'        => 'VefriConnect/' . VEFRI_CONNECT_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
			),
			$extra_headers
		);

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 20,
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'code'    => 0,
				'body'    => '',
				'message' => $response->get_error_message(),
			);
		}

		$code          = (int) wp_remote_retrieve_response_code( $response );
		$response_body = (string) wp_remote_retrieve_body( $response );

		return array(
			'success' => $code >= 200 && $code < 300,
			'code'    => $code,
			'body'    => $response_body,
			'message' => $code >= 200 && $code < 300
				? __( 'OK', 'vefri-connect' )
				: sprintf(
					/* translators: %d: HTTP status code */
					__( 'HTTP %d from Vefri', 'vefri-connect' ),
					$code
				),
		);
	}

	/**
	 * HMAC-SHA256 hex digest of the raw body.
	 *
	 * @param string $body   Raw request body.
	 * @param string $secret Shared secret.
	 * @return string Hex-encoded signature (empty if no secret).
	 */
	public static function sign( $body, $secret ) {
		if ( '' === (string) $secret ) {
			return '';
		}
		return hash_hmac( 'sha256', $body, $secret );
	}

	/**
	 * Push an order payload.
	 *
	 * @param array<string,mixed> $payload Order data.
	 * @return array{success:bool,code:int,body:string,message:string}
	 */
	public static function push_order( array $payload ) {
		return self::post( '/api/v1/webhooks/woocommerce/orders', $payload );
	}

	/**
	 * Push a customer payload.
	 *
	 * @param array<string,mixed> $payload Customer data.
	 * @return array{success:bool,code:int,body:string,message:string}
	 */
	public static function push_customer( array $payload ) {
		return self::post( '/api/v1/webhooks/woocommerce/customers', $payload );
	}

	/**
	 * Push a return request payload.
	 *
	 * @param array<string,mixed> $payload Return data.
	 * @return array{success:bool,code:int,body:string,message:string}
	 */
	public static function push_return( array $payload ) {
		return self::post( '/api/v1/webhooks/woocommerce/returns', $payload );
	}

	/**
	 * Handshake / connect registration.
	 *
	 * @param array<string,mixed> $payload Handshake body.
	 * @return array{success:bool,code:int,body:string,message:string}
	 */
	public static function handshake( array $payload ) {
		$extra = array();
		$token = Vefri_Plugin::pairing_token();
		if ( '' !== $token ) {
			$extra['X-Vefri-Pairing-Token'] = $token;
		}
		return self::post( '/api/v1/integrations/woocommerce/plugin/handshake', $payload, $extra );
	}

	/**
	 * Optional disconnect notification.
	 *
	 * @param array<string,mixed> $payload Disconnect body.
	 * @return array{success:bool,code:int,body:string,message:string}
	 */
	public static function disconnect( array $payload ) {
		return self::post( '/api/v1/integrations/woocommerce/plugin/disconnect', $payload );
	}
}
