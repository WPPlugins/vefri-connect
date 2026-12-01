<?php
/**
 * Authenticated REST API for Vefri → plugin write-backs.
 *
 * Narrowly scoped: updates only rows in the plugin's return-requests table.
 * Does not log in users, elevate capabilities, or perform WordPress admin actions.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers routes under the `vefri/v1` namespace.
 *
 * Auth: shared handshake webhook secret via secure headers only
 * (`X-Vefri-Webhook-Secret` or `Authorization: Bearer <secret>`).
 * HTTPS is required. Secrets are never accepted from query strings.
 */
class Vefri_Rest {

	/**
	 * @var Vefri_Rest|null
	 */
	private static $instance = null;

	/**
	 * @return Vefri_Rest
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire REST hooks.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register return status routes.
	 */
	public function register_routes() {
		// EDITABLE is the comma-separated string "POST, PUT, PATCH". Passing
		// array( EDITABLE, CREATABLE ) registers the literal method name
		// "POST, PUT, PATCH", so PUT/PATCH 404 — only bare POST matched.
		$write_methods = WP_REST_Server::EDITABLE;

		register_rest_route(
			'vefri/v1',
			'/returns/(?P<id>\d+)',
			array(
				array(
					'methods'             => $write_methods,
					'callback'            => array( $this, 'update_return' ),
					'permission_callback' => array( $this, 'can_write_returns' ),
					'args'                => $this->status_args(),
				),
			)
		);

		register_rest_route(
			'vefri/v1',
			'/returns/by-order/(?P<order_id>\d+)',
			array(
				array(
					'methods'             => $write_methods,
					'callback'            => array( $this, 'update_return_by_order' ),
					'permission_callback' => array( $this, 'can_write_returns' ),
					'args'                => $this->status_args(),
				),
			)
		);
	}

	/**
	 * Shared status argument schema.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function status_args() {
		return array(
			'status' => array(
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => static function ( $value ) {
					// Accept writable STATUSES plus legacy received/completed (normalized on write).
					return '' !== Vefri_Returns::normalize_status( (string) $value );
				},
			),
		);
	}

	/**
	 * Permission: valid shared write-back secret over HTTPS. No WP user session.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_write_returns( $request ) {
		if ( ! $this->is_https_request() ) {
			return new WP_Error(
				'vefri_rest_https_required',
				__( 'HTTPS is required for Vefri return write-backs.', 'vefri-connect' ),
				array( 'status' => 403 )
			);
		}

		$provided = $this->extract_writeback_secret( $request );
		$expected = Vefri_Plugin::webhook_secret();

		if ( '' === $expected || '' === $provided || ! hash_equals( $expected, $provided ) ) {
			return new WP_Error(
				'vefri_rest_unauthorized',
				__( 'Authentication required. Send the Vefri write-back secret in X-Vefri-Webhook-Secret or Authorization: Bearer.', 'vefri-connect' ),
				array( 'status' => 401 )
			);
		}

		if ( ! Vefri_Plugin::is_connected() ) {
			return new WP_Error(
				'vefri_rest_not_connected',
				__( 'Store is not connected to Vefri.', 'vefri-connect' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Whether the inbound request arrived over HTTPS (incl. TLS-terminating proxies).
	 *
	 * @return bool
	 */
	private function is_https_request() {
		/**
		 * Filter whether HTTPS is required for Vefri return write-backs.
		 * Default true. Local/dev may return false only in trusted environments.
		 *
		 * @param bool $require_https Whether HTTPS is required.
		 */
		$require = (bool) apply_filters( 'vefri_rest_require_https', true );
		if ( ! $require ) {
			return true;
		}

		if ( is_ssl() ) {
			return true;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- protocol header only.
		$forwarded = isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ? strtolower( (string) wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) : '';
		if ( 'https' === $forwarded ) {
			return true;
		}

		return false;
	}

	/**
	 * Read write-back secret from headers only (never query string / body).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string
	 */
	private function extract_writeback_secret( $request ) {
		$header = $request->get_header( 'x_vefri_webhook_secret' );
		if ( is_string( $header ) && '' !== $header ) {
			return $header;
		}

		// Some stacks normalize differently.
		$header = $request->get_header( 'X-Vefri-Webhook-Secret' );
		if ( is_string( $header ) && '' !== $header ) {
			return $header;
		}

		$auth = $request->get_header( 'authorization' );
		if ( ! is_string( $auth ) || '' === $auth ) {
			return '';
		}

		if ( 0 === stripos( $auth, 'bearer ' ) ) {
			return trim( substr( $auth, 7 ) );
		}

		return '';
	}

	/**
	 * Update a return by plugin row id.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_return( $request ) {
		$id     = absint( $request['id'] );
		$status = Vefri_Returns::normalize_status( (string) $request['status'] );

		$row = Vefri_Returns::get( $id );
		if ( ! $row ) {
			return new WP_Error(
				'vefri_return_not_found',
				__( 'Return request not found.', 'vefri-connect' ),
				array( 'status' => 404 )
			);
		}

		return $this->apply_status_update( $id, $status );
	}

	/**
	 * Update the latest open return for an order (fallback when pluginReturnId missing).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_return_by_order( $request ) {
		$order_id = absint( $request['order_id'] );
		$status   = Vefri_Returns::normalize_status( (string) $request['status'] );

		$row = Vefri_Returns::get_latest_open_for_order( $order_id );
		if ( ! $row ) {
			$row = Vefri_Returns::get_latest_for_order( $order_id );
		}
		if ( ! $row ) {
			return new WP_Error(
				'vefri_return_not_found',
				__( 'No return request found for this order.', 'vefri-connect' ),
				array( 'status' => 404 )
			);
		}

		return $this->apply_status_update( (int) $row['id'], $status );
	}

	/**
	 * Persist status from Vefri without re-pushing outbound (avoids sync loops).
	 * Touches only the plugin custom table — no WP user / capability elevation.
	 *
	 * @param int    $id     Return request id.
	 * @param string $status New status.
	 * @return WP_REST_Response|WP_Error
	 */
	private function apply_status_update( $id, $status ) {
		$updated = Vefri_Returns::update_status( $id, $status, array( 'source' => 'vefri' ) );
		if ( ! $updated ) {
			return new WP_Error(
				'vefri_return_update_failed',
				__( 'Could not update return status.', 'vefri-connect' ),
				array( 'status' => 500 )
			);
		}

		$row = Vefri_Returns::get( $id );
		return rest_ensure_response(
			array(
				'success'  => true,
				'id'       => (int) $id,
				'order_id' => $row ? (int) $row['order_id'] : 0,
				'status'   => $row ? (string) $row['status'] : $status,
			)
		);
	}
}
