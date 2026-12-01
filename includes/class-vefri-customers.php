<?php
/**
 * Push WooCommerce customers to Vefri.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Listens to customer create/update hooks and POSTs signed payloads.
 */
class Vefri_Customers {

	/**
	 * @var Vefri_Customers|null
	 */
	private static $instance = null;

	/**
	 * @return Vefri_Customers
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'woocommerce_created_customer', array( $this, 'on_customer_created' ), 20, 1 );
		add_action( 'woocommerce_update_customer', array( $this, 'on_customer_updated' ), 20, 1 );
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 20, 1 );
		add_action( 'user_register', array( $this, 'on_user_register' ), 20, 1 );
	}

	/**
	 * @param int $customer_id User ID.
	 */
	public function on_customer_created( $customer_id ) {
		$this->push( $customer_id, 'customer.created' );
	}

	/**
	 * @param int $customer_id User ID.
	 */
	public function on_customer_updated( $customer_id ) {
		$this->push( $customer_id, 'customer.updated' );
	}

	/**
	 * @param int $user_id User ID.
	 */
	public function on_profile_update( $user_id ) {
		if ( ! $this->is_customer( $user_id ) ) {
			return;
		}
		$this->push( $user_id, 'customer.updated' );
	}

	/**
	 * @param int $user_id User ID.
	 */
	public function on_user_register( $user_id ) {
		if ( ! $this->is_customer( $user_id ) ) {
			return;
		}
		$this->push( $user_id, 'customer.created' );
	}

	/**
	 * Whether the user has a customer role (or is a WC customer).
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function is_customer( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		$roles = (array) $user->roles;
		return in_array( 'customer', $roles, true ) || in_array( 'subscriber', $roles, true );
	}

	/**
	 * Build and send customer payload.
	 *
	 * @param int    $customer_id User ID.
	 * @param string $event       Event name.
	 */
	private function push( $customer_id, $event ) {
		if ( ! Vefri_Plugin::can_push() ) {
			if ( Vefri_Plugin::is_connected() ) {
				update_option(
					'vefri_last_error',
					__( 'Customer push skipped: handshake not synced with Vefri. Reconnect from Vefri Connect settings.', 'vefri-connect' )
				);
			}
			return;
		}

		$customer_id = (int) $customer_id;
		if ( $customer_id <= 0 ) {
			return;
		}

		$payload = self::serialize( $customer_id, $event );
		if ( empty( $payload ) ) {
			return;
		}

		$result = Vefri_Api_Client::push_customer( $payload );
		if ( ! $result['success'] ) {
			update_option( 'vefri_last_error', 'Customer push: ' . $result['message'] );
		}
	}

	/**
	 * Serialize a customer for Vefri.
	 *
	 * @param int    $customer_id User ID.
	 * @param string $event       Event name.
	 * @return array<string,mixed>
	 */
	public static function serialize( $customer_id, $event = 'customer.updated' ) {
		if ( ! class_exists( 'WC_Customer' ) ) {
			return array();
		}

		try {
			$customer = new WC_Customer( $customer_id );
		} catch ( Exception $e ) {
			return array();
		}

		return array(
			'event'        => $event,
			'id'           => $customer->get_id(),
			'email'        => $customer->get_email(),
			'first_name'   => $customer->get_first_name(),
			'last_name'    => $customer->get_last_name(),
			'username'     => $customer->get_username(),
			'role'         => $customer->get_role(),
			'billing'      => array(
				'first_name' => $customer->get_billing_first_name(),
				'last_name'  => $customer->get_billing_last_name(),
				'company'    => $customer->get_billing_company(),
				'address_1'  => $customer->get_billing_address_1(),
				'address_2'  => $customer->get_billing_address_2(),
				'city'       => $customer->get_billing_city(),
				'state'      => $customer->get_billing_state(),
				'postcode'   => $customer->get_billing_postcode(),
				'country'    => $customer->get_billing_country(),
				'email'      => $customer->get_billing_email(),
				'phone'      => $customer->get_billing_phone(),
			),
			'shipping'     => array(
				'first_name' => $customer->get_shipping_first_name(),
				'last_name'  => $customer->get_shipping_last_name(),
				'company'    => $customer->get_shipping_company(),
				'address_1'  => $customer->get_shipping_address_1(),
				'address_2'  => $customer->get_shipping_address_2(),
				'city'       => $customer->get_shipping_city(),
				'state'      => $customer->get_shipping_state(),
				'postcode'   => $customer->get_shipping_postcode(),
				'country'    => $customer->get_shipping_country(),
			),
			'date_created' => $customer->get_date_created() ? $customer->get_date_created()->format( 'c' ) : null,
			'store_url'    => home_url( '/' ),
		);
	}
}
