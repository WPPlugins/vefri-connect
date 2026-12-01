<?php
/**
 * Push WooCommerce orders to Vefri.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Listens to order lifecycle hooks and POSTs signed payloads.
 */
class Vefri_Orders {

	/**
	 * @var Vefri_Orders|null
	 */
	private static $instance = null;

	/**
	 * @return Vefri_Orders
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
		add_action( 'woocommerce_new_order', array( $this, 'on_order_created' ), 20, 1 );
		add_action( 'woocommerce_update_order', array( $this, 'on_order_updated' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 20, 4 );
	}

	/**
	 * @param int $order_id Order ID.
	 */
	public function on_order_created( $order_id ) {
		$this->push( $order_id, 'order.created' );
	}

	/**
	 * @param int $order_id Order ID.
	 */
	public function on_order_updated( $order_id ) {
		$this->push( $order_id, 'order.updated' );
	}

	/**
	 * @param int      $order_id   Order ID.
	 * @param string   $from       Old status.
	 * @param string   $to         New status.
	 * @param WC_Order $order      Order object.
	 */
	public function on_status_changed( $order_id, $from, $to, $order ) {
		unset( $from, $to, $order );
		$this->push( $order_id, 'order.updated' );
	}

	/**
	 * Build and send order payload.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $event    Event name.
	 */
	private function push( $order_id, $event ) {
		if ( ! Vefri_Plugin::can_push() ) {
			if ( Vefri_Plugin::is_connected() ) {
				update_option(
					'vefri_last_error',
					__( 'Order push skipped: handshake not synced with Vefri. Reconnect from Vefri Connect settings.', 'vefri-connect' )
				);
			}
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$payload = self::serialize( $order, $event );
		$result  = Vefri_Api_Client::push_order( $payload );

		if ( ! $result['success'] ) {
			update_option( 'vefri_last_error', 'Order push: ' . $result['message'] );
		}
	}

	/**
	 * Serialize a WC order for Vefri.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $event Event name.
	 * @return array<string,mixed>
	 */
	public static function serialize( $order, $event = 'order.updated' ) {
		$items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$product = $item->get_product();
			$items[] = array(
				'id'           => (int) $item_id,
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'name'         => $item->get_name(),
				'sku'          => $product ? $product->get_sku() : '',
				'quantity'     => (int) $item->get_quantity(),
				'subtotal'     => (string) $item->get_subtotal(),
				'total'        => (string) $item->get_total(),
			);
		}

		return array(
			'event'              => $event,
			'id'                 => $order->get_id(),
			'number'             => $order->get_order_number(),
			'status'             => $order->get_status(),
			'currency'           => $order->get_currency(),
			'total'              => $order->get_total(),
			'subtotal'           => $order->get_subtotal(),
			'shipping_total'     => $order->get_shipping_total(),
			'tax_total'          => $order->get_total_tax(),
			'discount_total'     => $order->get_discount_total(),
			'payment_method'     => $order->get_payment_method(),
			'payment_method_title' => $order->get_payment_method_title(),
			'customer_id'        => $order->get_customer_id(),
			'customer_email'     => $order->get_billing_email(),
			'billing'            => array(
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'company'    => $order->get_billing_company(),
				'address_1'  => $order->get_billing_address_1(),
				'address_2'  => $order->get_billing_address_2(),
				'city'       => $order->get_billing_city(),
				'state'      => $order->get_billing_state(),
				'postcode'   => $order->get_billing_postcode(),
				'country'    => $order->get_billing_country(),
				'email'      => $order->get_billing_email(),
				'phone'      => $order->get_billing_phone(),
			),
			'shipping'           => array(
				'first_name' => $order->get_shipping_first_name(),
				'last_name'  => $order->get_shipping_last_name(),
				'company'    => $order->get_shipping_company(),
				'address_1'  => $order->get_shipping_address_1(),
				'address_2'  => $order->get_shipping_address_2(),
				'city'       => $order->get_shipping_city(),
				'state'      => $order->get_shipping_state(),
				'postcode'   => $order->get_shipping_postcode(),
				'country'    => $order->get_shipping_country(),
			),
			'line_items'         => $items,
			'date_created'       => $order->get_date_created() ? $order->get_date_created()->format( 'c' ) : null,
			'date_modified'      => $order->get_date_modified() ? $order->get_date_modified()->format( 'c' ) : null,
			'store_url'          => home_url( '/' ),
		);
	}
}
