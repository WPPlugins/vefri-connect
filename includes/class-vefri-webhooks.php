<?php
/**
 * WooCommerce webhook registration for Vefri delivery URLs.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and removes WooCommerce webhooks that POST to Vefri.
 */
class Vefri_Webhooks {

	/**
	 * Topics registered on Connect.
	 *
	 * @return array<string,string> topic => display name
	 */
	public static function topics() {
		return array(
			'order.created'     => 'Vefri — Order Created',
			'order.updated'     => 'Vefri — Order Updated',
			'customer.created'  => 'Vefri — Customer Created',
			'customer.updated'  => 'Vefri — Customer Updated',
		);
	}

	/**
	 * Delivery URL for a topic on the Vefri API.
	 *
	 * @param string $topic WC webhook topic.
	 * @return string
	 */
	public static function delivery_url( $topic ) {
		$base = Vefri_Plugin::api_base_url();
		if ( 0 === strpos( $topic, 'order.' ) ) {
			return $base . '/api/v1/webhooks/woocommerce/orders';
		}
		if ( 0 === strpos( $topic, 'customer.' ) ) {
			return $base . '/api/v1/webhooks/woocommerce/customers';
		}
		return $base . '/api/v1/webhooks/woocommerce';
	}

	/**
	 * Register all required webhooks. Replaces any previous Vefri webhooks.
	 *
	 * @param string $secret Shared delivery secret.
	 * @return array{success:bool,ids:int[],message:string}
	 */
	public static function register( $secret ) {
		if ( ! class_exists( 'WC_Webhook' ) ) {
			return array(
				'success' => false,
				'ids'     => array(),
				'message' => __( 'WooCommerce webhooks are unavailable.', 'vefri-connect' ),
			);
		}

		self::delete_all();

		$ids     = array();
		$errors  = array();
		$user_id = get_current_user_id() ? get_current_user_id() : 1;

		foreach ( self::topics() as $topic => $name ) {
			$webhook = new WC_Webhook();
			$webhook->set_name( $name );
			$webhook->set_user_id( $user_id );
			$webhook->set_topic( $topic );
			$webhook->set_delivery_url( self::delivery_url( $topic ) );
			$webhook->set_secret( $secret );
			$webhook->set_status( 'active' );
			$webhook->save();

			$id = (int) $webhook->get_id();
			if ( $id > 0 ) {
				$ids[] = $id;
			} else {
				$errors[] = $topic;
			}
		}

		update_option( 'vefri_webhook_ids', $ids );

		if ( ! empty( $errors ) ) {
			return array(
				'success' => false,
				'ids'     => $ids,
				'message' => sprintf(
					/* translators: %s: comma-separated topics */
					__( 'Failed to register webhooks for: %s', 'vefri-connect' ),
					implode( ', ', $errors )
				),
			);
		}

		return array(
			'success' => true,
			'ids'     => $ids,
			'message' => __( 'Webhooks registered.', 'vefri-connect' ),
		);
	}

	/**
	 * Delete all Vefri-managed webhooks.
	 *
	 * @return void
	 */
	public static function delete_all() {
		$ids = get_option( 'vefri_webhook_ids', array() );
		if ( ! is_array( $ids ) ) {
			$ids = array();
		}

		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || ! class_exists( 'WC_Webhook' ) ) {
				continue;
			}
			$webhook = new WC_Webhook( $id );
			if ( $webhook->get_id() ) {
				$webhook->delete( true );
			}
		}

		// Cleanup by name prefix in case IDs drifted.
		if ( function_exists( 'wc_get_webhook_ids' ) ) {
			$all_ids = wc_get_webhook_ids( 'all' );
			foreach ( (array) $all_ids as $id ) {
				$webhook = new WC_Webhook( (int) $id );
				$name    = (string) $webhook->get_name();
				if ( 0 === strpos( $name, 'Vefri —' ) || 0 === strpos( $name, 'Vefri -' ) ) {
					$webhook->delete( true );
				}
			}
		}

		delete_option( 'vefri_webhook_ids' );
	}
}
