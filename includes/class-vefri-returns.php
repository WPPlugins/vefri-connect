<?php
/**
 * Built-in return requests: My Account form, admin status, push to Vefri.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Simple RMA flow stored in wp_vefri_return_requests.
 */
class Vefri_Returns {

	/**
	 * Writable statuses for admin Update dropdown and outbound push.
	 * Values: pending | approved | rejected.
	 */
	const STATUSES = array( 'pending', 'approved', 'rejected' );

	/**
	 * Legacy DB / inbound values mapped onto STATUSES for display & write-back.
	 */
	const LEGACY_STATUSES = array( 'received', 'completed' );

	/**
	 * Admin list rows per page.
	 */
	const PER_PAGE = 50;

	/**
	 * Normalize a status to a writable STATUSES value.
	 * Maps legacy received/completed → approved. Unknown → empty string.
	 *
	 * @param string $status Raw status.
	 * @return string pending|approved|rejected|''.
	 */
	public static function normalize_status( $status ) {
		$key = sanitize_key( (string) $status );
		if ( in_array( $key, self::STATUSES, true ) ) {
			return $key;
		}
		if ( in_array( $key, self::LEGACY_STATUSES, true ) ) {
			return 'approved';
		}
		return '';
	}

	/**
	 * Admin Update dropdown labels (Pending / Approve / Reject).
	 *
	 * @param string $status Status value.
	 * @return string
	 */
	public static function admin_option_label( $status ) {
		switch ( self::normalize_status( $status ) ) {
			case 'approved':
				return __( 'Approve', 'vefri-connect' );
			case 'rejected':
				return __( 'Reject', 'vefri-connect' );
			case 'pending':
			default:
				return __( 'Pending', 'vefri-connect' );
		}
	}

	/**
	 * Display label for status badges / My Account (Pending / Approved / Rejected).
	 * Legacy completed/received show as Approved.
	 *
	 * @param string $status Raw DB status.
	 * @return string
	 */
	public static function status_label( $status ) {
		switch ( self::normalize_status( $status ) ) {
			case 'approved':
				return __( 'Approved', 'vefri-connect' );
			case 'rejected':
				return __( 'Rejected', 'vefri-connect' );
			case 'pending':
			default:
				return __( 'Pending', 'vefri-connect' );
		}
	}

	/**
	 * @var Vefri_Returns|null
	 */
	private static $instance = null;

	/**
	 * @return Vefri_Returns
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Table name with prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'vefri_return_requests';
	}

	/**
	 * Register frontend + admin hooks.
	 */
	public function init() {
		// My Account endpoint.
		add_action( 'init', array( $this, 'add_endpoint' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'account_menu_items' ) );
		add_action( 'woocommerce_account_vefri-returns_endpoint', array( $this, 'render_account_page' ) );
		add_action( 'template_redirect', array( $this, 'handle_account_submit' ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'order_actions' ), 10, 2 );

		// Admin list under WooCommerce.
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ), 65 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_account_assets' ) );
		add_action( 'admin_init', array( $this, 'handle_admin_status' ) );
	}

	/**
	 * My Account returns form script (no inline <script> tags).
	 */
	public function enqueue_account_assets() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}

		global $wp;
		if ( ! isset( $wp->query_vars['vefri-returns'] ) ) {
			return;
		}

		$js_path = VEFRI_CONNECT_PATH . 'assets/js/account-returns.js';
		wp_enqueue_script(
			'vefri-returns-account',
			VEFRI_CONNECT_URL . 'assets/js/account-returns.js',
			array(),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : VEFRI_CONNECT_VERSION,
			true
		);
	}

	/**
	 * Admin CSS for the returns list page only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		if ( 'woocommerce_page_vefri-returns' !== $hook_suffix ) {
			return;
		}

		$css_path = VEFRI_CONNECT_PATH . 'assets/css/admin-returns.css';
		$js_path  = VEFRI_CONNECT_PATH . 'assets/js/admin-returns.js';

		wp_enqueue_style(
			'vefri-returns-admin',
			VEFRI_CONNECT_URL . 'assets/css/admin-returns.css',
			array(),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : VEFRI_CONNECT_VERSION
		);

		wp_enqueue_script(
			'vefri-returns-admin',
			VEFRI_CONNECT_URL . 'assets/js/admin-returns.js',
			array(),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : VEFRI_CONNECT_VERSION,
			true
		);
	}

	/**
	 * Resolve customer display name, email, and phone from order billing / WP user.
	 *
	 * Phone prefers WC order billing phone, then user meta `billing_phone`.
	 *
	 * @param int $customer_id User ID (0 for guests).
	 * @param int $order_id    Related order ID.
	 * @return array{name:string,email:string,phone:string}
	 */
	public static function get_customer_display( $customer_id, $order_id = 0 ) {
		$name  = '';
		$email = '';
		$phone = '';

		$customer_id = (int) $customer_id;
		$order       = $order_id ? wc_get_order( (int) $order_id ) : false;

		if ( $order ) {
			$billing_name = trim( $order->get_formatted_billing_full_name() );
			if ( $billing_name ) {
				$name = $billing_name;
			}
			$email = (string) $order->get_billing_email();
			$phone = trim( (string) $order->get_billing_phone() );
		}

		if ( $customer_id > 0 ) {
			$user = get_userdata( $customer_id );
			if ( $user ) {
				if ( '' === $name ) {
					$name = $user->display_name ? $user->display_name : $user->user_login;
				}
				if ( '' === $email ) {
					$email = (string) $user->user_email;
				}
				if ( '' === $phone ) {
					$meta_phone = get_user_meta( $customer_id, 'billing_phone', true );
					$phone      = is_string( $meta_phone ) ? trim( $meta_phone ) : '';
				}
			}
		}

		if ( '' === $name ) {
			$name = __( 'Guest', 'vefri-connect' );
		}

		return array(
			'name'  => $name,
			'email' => $email,
			'phone' => $phone,
		);
	}

	/**
	 * Format a MySQL datetime for admin display.
	 *
	 * @param string $mysql_datetime Datetime string.
	 * @return string
	 */
	public static function format_admin_date( $mysql_datetime ) {
		$mysql_datetime = (string) $mysql_datetime;
		if ( '' === $mysql_datetime ) {
			return '—';
		}

		$ts = strtotime( $mysql_datetime );
		if ( ! $ts ) {
			return $mysql_datetime;
		}

		return date_i18n(
			get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
			$ts
		);
	}

	/**
	 * Add "Request return" on eligible My Account order rows.
	 *
	 * @param array    $actions Actions.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public function order_actions( $actions, $order ) {
		if ( ! is_user_logged_in() || (int) $order->get_user_id() !== get_current_user_id() ) {
			return $actions;
		}
		if ( ! in_array( $order->get_status(), array( 'completed', 'processing', 'on-hold' ), true ) ) {
			return $actions;
		}

		$url = add_query_arg(
			'order_id',
			$order->get_id(),
			wc_get_account_endpoint_url( 'vefri-returns' )
		);

		$actions['vefri_return'] = array(
			'url'  => $url,
			'name' => __( 'Request return', 'vefri-connect' ),
		);
		return $actions;
	}

	/**
	 * Register My Account rewrite endpoint.
	 */
	public function add_endpoint() {
		add_rewrite_endpoint( 'vefri-returns', EP_ROOT | EP_PAGES );
	}

	/**
	 * Insert menu item before Customer logout.
	 *
	 * @param array<string,string> $items Menu items.
	 * @return array<string,string>
	 */
	public function account_menu_items( $items ) {
		$new = array();
		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key ) {
				$new['vefri-returns'] = __( 'Returns', 'vefri-connect' );
			}
			$new[ $key ] = $label;
		}
		if ( ! isset( $new['vefri-returns'] ) ) {
			$new['vefri-returns'] = __( 'Returns', 'vefri-connect' );
		}
		return $new;
	}

	/**
	 * Handle return request form POST from My Account.
	 */
	public function handle_account_submit() {
		if ( empty( $_POST['vefri_return_nonce'] ) || empty( $_POST['vefri_return_order_id'] ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['vefri_return_nonce'] ) ), 'vefri_return_request' ) ) {
			wc_add_notice( __( 'Security check failed. Please try again.', 'vefri-connect' ), 'error' );
			return;
		}

		$order_id = absint( $_POST['vefri_return_order_id'] );
		$reason   = isset( $_POST['vefri_return_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['vefri_return_reason'] ) ) : '';
		$item_ids = isset( $_POST['vefri_return_items'] ) && is_array( $_POST['vefri_return_items'] )
			? array_map( 'absint', wp_unslash( $_POST['vefri_return_items'] ) )
			: array();

		$order = wc_get_order( $order_id );
		if ( ! $order || (int) $order->get_user_id() !== get_current_user_id() ) {
			wc_add_notice( __( 'Invalid order for return.', 'vefri-connect' ), 'error' );
			return;
		}

		if ( empty( $item_ids ) ) {
			wc_add_notice( __( 'Select at least one item to return.', 'vefri-connect' ), 'error' );
			return;
		}

		$items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! in_array( (int) $item_id, $item_ids, true ) ) {
				continue;
			}
			$items[] = array(
				'item_id'    => (int) $item_id,
				'product_id' => (int) $item->get_product_id(),
				'name'       => $item->get_name(),
				'quantity'   => (int) $item->get_quantity(),
			);
		}

		if ( empty( $items ) ) {
			wc_add_notice( __( 'Selected items were not found on this order.', 'vefri-connect' ), 'error' );
			return;
		}

		$id = self::create_request(
			$order_id,
			get_current_user_id(),
			$items,
			$reason
		);

		if ( ! $id ) {
			wc_add_notice( __( 'Could not save return request.', 'vefri-connect' ), 'error' );
			return;
		}

		$push = self::push_to_vefri( $id, 'return.created', true );
		wc_add_notice( __( 'Return request submitted.', 'vefri-connect' ), 'success' );
		if ( empty( $push['success'] ) ) {
			wc_add_notice(
				__( 'Your return was saved, but it could not be synced to Vefri yet. The store admin can check the Vefri Connect connection.', 'vefri-connect' ),
				'notice'
			);
		}
		wp_safe_redirect( wc_get_account_endpoint_url( 'vefri-returns' ) );
		exit;
	}

	/**
	 * My Account returns page.
	 */
	public function render_account_page() {
		$user_id = get_current_user_id();
		$preselect = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orders  = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'status'      => array( 'wc-completed', 'wc-processing', 'wc-on-hold' ),
				'limit'       => 20,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
		$requests = self::get_for_customer( $user_id );

		echo '<h2>' . esc_html__( 'Request a return', 'vefri-connect' ) . '</h2>';

		if ( empty( $orders ) ) {
			echo '<p>' . esc_html__( 'You have no eligible orders for returns.', 'vefri-connect' ) . '</p>';
		} else {
			?>
			<form method="post" class="vefri-return-form">
				<?php wp_nonce_field( 'vefri_return_request', 'vefri_return_nonce' ); ?>
				<p>
					<label for="vefri_return_order_id"><strong><?php echo esc_html__( 'Order', 'vefri-connect' ); ?></strong></label><br />
					<select name="vefri_return_order_id" id="vefri_return_order_id" required>
						<option value=""><?php echo esc_html__( 'Select order…', 'vefri-connect' ); ?></option>
						<?php foreach ( $orders as $order ) : ?>
							<option value="<?php echo esc_attr( $order->get_id() ); ?>" <?php selected( $preselect, $order->get_id() ); ?>>
								<?php
								echo esc_html(
									sprintf(
										'#%1$s — %2$s (%3$s)',
										$order->get_order_number(),
										wc_format_datetime( $order->get_date_created() ),
										wc_get_order_status_name( $order->get_status() )
									)
								);
								?>
							</option>
						<?php endforeach; ?>
					</select>
				</p>
				<?php foreach ( $orders as $order ) : ?>
					<div class="vefri-return-items" data-order="<?php echo esc_attr( $order->get_id() ); ?>" style="display:none;margin:1em 0;">
						<strong><?php echo esc_html__( 'Items', 'vefri-connect' ); ?></strong>
						<ul style="list-style:none;padding-left:0;">
							<?php foreach ( $order->get_items() as $item_id => $item ) : ?>
								<li>
									<label>
										<input type="checkbox" name="vefri_return_items[]" value="<?php echo esc_attr( $item_id ); ?>" disabled />
										<?php echo esc_html( $item->get_name() . ' × ' . $item->get_quantity() ); ?>
									</label>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endforeach; ?>
				<p>
					<label for="vefri_return_reason"><strong><?php echo esc_html__( 'Reason', 'vefri-connect' ); ?></strong></label><br />
					<textarea name="vefri_return_reason" id="vefri_return_reason" rows="3" class="input-text" style="width:100%;max-width:480px;"></textarea>
				</p>
				<p>
					<button type="submit" class="woocommerce-Button button"><?php echo esc_html__( 'Submit return request', 'vefri-connect' ); ?></button>
				</p>
			</form>
			<?php
		}

		echo '<h2 style="margin-top:2em;">' . esc_html__( 'Your return requests', 'vefri-connect' ) . '</h2>';
		if ( empty( $requests ) ) {
			echo '<p>' . esc_html__( 'No return requests yet.', 'vefri-connect' ) . '</p>';
			return;
		}
		echo '<table class="shop_table shop_table_responsive"><thead><tr>';
		echo '<th>' . esc_html__( 'ID', 'vefri-connect' ) . '</th>';
		echo '<th>' . esc_html__( 'Order', 'vefri-connect' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'vefri-connect' ) . '</th>';
		echo '<th>' . esc_html__( 'Date', 'vefri-connect' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $requests as $row ) {
			echo '<tr>';
			echo '<td>' . esc_html( (string) $row['id'] ) . '</td>';
			echo '<td>#' . esc_html( (string) $row['order_id'] ) . '</td>';
			echo '<td>' . esc_html( self::status_label( (string) $row['status'] ) ) . '</td>';
			echo '<td>' . esc_html( $row['created_at'] ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Admin submenu for return requests.
	 */
	public function register_admin_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Vefri Returns', 'vefri-connect' ),
			__( 'Vefri Returns', 'vefri-connect' ),
			'manage_woocommerce',
			'vefri-returns',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Handle admin status update and auto-push to Vefri.
	 */
	public function handle_admin_status() {
		if ( empty( $_POST['vefri_return_admin_nonce'] ) || empty( $_POST['vefri_return_id'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['vefri_return_admin_nonce'] ) ), 'vefri_return_admin' ) ) {
			return;
		}

		$id     = absint( $_POST['vefri_return_id'] );
		$status = isset( $_POST['vefri_return_status'] ) ? sanitize_text_field( wp_unslash( $_POST['vefri_return_status'] ) ) : '';
		$status = self::normalize_status( $status );

		if ( '' === $status ) {
			return;
		}

		self::update_status( $id, $status, array( 'source' => 'admin' ) );
		$push  = self::push_to_vefri( $id, 'return.updated', true );
		$query = array(
			'page'    => 'vefri-returns',
			'updated' => '1',
		);
		if ( ! empty( $push['success'] ) ) {
			$query['synced'] = '1';
		} else {
			$query['push_failed'] = '1';
		}

		$paged = isset( $_POST['vefri_return_paged'] ) ? absint( $_POST['vefri_return_paged'] ) : 0;
		if ( $paged > 1 ) {
			$query['paged'] = $paged;
		}

		$search = isset( $_POST['vefri_return_q'] ) ? sanitize_text_field( wp_unslash( $_POST['vefri_return_q'] ) ) : '';
		if ( '' !== $search ) {
			$query['vefri_q'] = $search;
		}

		$filter_status = isset( $_POST['vefri_return_filter_status'] ) ? sanitize_key( wp_unslash( $_POST['vefri_return_filter_status'] ) ) : '';
		$filter_status = self::normalize_status( $filter_status );
		if ( '' !== $filter_status ) {
			$query['vefri_status'] = $filter_status;
		}

		wp_safe_redirect( add_query_arg( $query, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Parsed admin list filters from GET.
	 *
	 * @return array{q:string,status:string,paged:int,per_page:int}
	 */
	public static function get_admin_list_args() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$q = '';
		if ( isset( $_GET['vefri_q'] ) ) {
			$q = sanitize_text_field( wp_unslash( $_GET['vefri_q'] ) );
		} elseif ( isset( $_GET['s'] ) ) {
			$q = sanitize_text_field( wp_unslash( $_GET['s'] ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['vefri_status'] ) ? sanitize_key( wp_unslash( $_GET['vefri_status'] ) ) : '';
		$status = self::normalize_status( $status );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['vefri_return_paged'] ) ) {
			$paged = absint( $_GET['vefri_return_paged'] );
		} elseif ( isset( $_GET['paged'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$paged = absint( $_GET['paged'] );
		} else {
			$paged = 1;
		}

		return array(
			'q'        => $q,
			'status'   => $status,
			'paged'    => max( 1, $paged ),
			'per_page' => self::PER_PAGE,
		);
	}

	/**
	 * Current admin list page number (1-based).
	 *
	 * @return int
	 */
	public static function get_admin_page_number() {
		$args = self::get_admin_list_args();
		return $args['paged'];
	}

	/**
	 * Status values stored in DB that match a filter chip.
	 *
	 * @param string $status Normalized filter (pending|approved|rejected).
	 * @return array<int,string>
	 */
	private static function status_filter_values( $status ) {
		$status = self::normalize_status( $status );
		if ( 'approved' === $status ) {
			return array( 'approved', 'completed', 'received' );
		}
		if ( 'rejected' === $status ) {
			return array( 'rejected' );
		}
		if ( 'pending' === $status ) {
			return array( 'pending' );
		}
		return array();
	}

	/**
	 * Resolve order IDs matching search (billing name/email/phone / order number).
	 *
	 * @param string $q Search string.
	 * @return array<int,int>
	 */
	private static function search_order_ids( $q ) {
		$q = trim( (string) $q );
		if ( '' === $q || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$ids = array();
		$digits = preg_replace( '/\D+/', '', $q );
		if ( $digits !== '' && ctype_digit( $digits ) ) {
			$ids[] = (int) $digits;
		}

		// WC search covers order number + billing fields (works with classic + HPOS).
		$found_s = wc_get_orders(
			array(
				'limit'  => 100,
				'return' => 'ids',
				'type'   => 'shop_order',
				's'      => $q,
				'status' => array_keys( wc_get_order_statuses() ),
			)
		);
		if ( is_array( $found_s ) ) {
			foreach ( $found_s as $oid ) {
				$ids[] = (int) $oid;
			}
		}

		// Extra billing phone LIKE for stores where free-text search misses phone.
		$found_phone = wc_get_orders(
			array(
				'limit'      => 50,
				'return'     => 'ids',
				'type'       => 'shop_order',
				'status'     => array_keys( wc_get_order_statuses() ),
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_billing_phone',
						'value'   => $q,
						'compare' => 'LIKE',
					),
				),
			)
		);
		if ( is_array( $found_phone ) ) {
			foreach ( $found_phone as $oid ) {
				$ids[] = (int) $oid;
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Resolve customer user IDs matching search (email / name / billing_phone).
	 *
	 * @param string $q Search string.
	 * @return array<int,int>
	 */
	private static function search_customer_ids( $q ) {
		global $wpdb;

		$q = trim( (string) $q );
		if ( '' === $q ) {
			return array();
		}

		$like = '%' . $wpdb->esc_like( $q ) . '%';
		$ids  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT u.ID FROM {$wpdb->users} u
				LEFT JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key = 'billing_phone'
				WHERE u.user_email LIKE %s
					OR u.display_name LIKE %s
					OR u.user_login LIKE %s
					OR um.meta_value LIKE %s
				LIMIT 100",
				$like,
				$like,
				$like,
				$like
			)
		);

		if ( ! is_array( $ids ) ) {
			return array();
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Count + page rows for admin list with search/status filters.
	 *
	 * @param array{q?:string,status?:string,paged?:int,per_page?:int} $args Filters.
	 * @return array{rows:array<int,array<string,mixed>>,total:int,paged:int,per_page:int}
	 */
	public static function query_admin_list( $args = array() ) {
		global $wpdb;

		$q        = isset( $args['q'] ) ? trim( (string) $args['q'] ) : '';
		$status   = isset( $args['status'] ) ? self::normalize_status( (string) $args['status'] ) : '';
		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : self::PER_PAGE;
		$paged    = isset( $args['paged'] ) ? max( 1, (int) $args['paged'] ) : 1;

		$where  = array( '1=1' );
		$params = array( self::table() );

		$status_values = self::status_filter_values( $status );
		if ( ! empty( $status_values ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $status_values ), '%s' ) );
			$where[]      = "status IN ({$placeholders})";
			foreach ( $status_values as $sv ) {
				$params[] = $sv;
			}
		}

		if ( '' !== $q ) {
			$search_parts = array( 'reason LIKE %s' );
			$params[]     = '%' . $wpdb->esc_like( $q ) . '%';

			$digits = preg_replace( '/\D+/', '', $q );
			if ( $digits !== '' && ctype_digit( $digits ) ) {
				$search_parts[] = 'order_id = %d';
				$params[]       = (int) $digits;
			}

			$order_ids = self::search_order_ids( $q );
			if ( ! empty( $order_ids ) ) {
				$ph             = implode( ', ', array_fill( 0, count( $order_ids ), '%d' ) );
				$search_parts[] = "order_id IN ({$ph})";
				foreach ( $order_ids as $oid ) {
					$params[] = $oid;
				}
			}

			$customer_ids = self::search_customer_ids( $q );
			if ( ! empty( $customer_ids ) ) {
				$ph             = implode( ', ', array_fill( 0, count( $customer_ids ), '%d' ) );
				$search_parts[] = "customer_id IN ({$ph})";
				foreach ( $customer_ids as $cid ) {
					$params[] = $cid;
				}
			}

			$where[] = '(' . implode( ' OR ', $search_parts ) . ')';
		}

		$where_sql = implode( ' AND ', $where );
		$count_sql = 'SELECT COUNT(*) FROM %i WHERE ' . $where_sql;

		// Placeholders in $where_sql are built from fixed fragments + %d/%s only.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- dynamic IN() lists; values bound via $params.
		$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...$params ) );

		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		$paged       = min( $paged, $total_pages );
		$offset      = ( $paged - 1 ) * $per_page;

		$list_sql    = 'SELECT * FROM %i WHERE ' . $where_sql . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d';
		$list_params = array_merge( $params, array( $per_page, $offset ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- dynamic IN() lists; values bound via $list_params.
		$rows = $wpdb->get_results( $wpdb->prepare( $list_sql, ...$list_params ), ARRAY_A );
		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		return array(
			'rows'     => $rows,
			'total'    => $total,
			'paged'    => $paged,
			'per_page' => $per_page,
		);
	}

	/**
	 * Base admin URL preserving search/status filters (and optional paged).
	 *
	 * @param array{q?:string,status?:string,paged?:int} $args Filters.
	 * @param bool                                       $include_paged Include paged when > 1.
	 * @return string
	 */
	private static function admin_list_url( $args, $include_paged = true ) {
		$query = array( 'page' => 'vefri-returns' );
		if ( ! empty( $args['q'] ) ) {
			$query['vefri_q'] = (string) $args['q'];
		}
		if ( ! empty( $args['status'] ) ) {
			$query['vefri_status'] = (string) $args['status'];
		}
		if ( $include_paged && ! empty( $args['paged'] ) && (int) $args['paged'] > 1 ) {
			$query['paged'] = (int) $args['paged'];
		}
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/**
	 * Render WP-style tablenav pagination for the returns list.
	 *
	 * @param string                                    $which top|bottom.
	 * @param int                                       $total Total rows.
	 * @param int                                       $page  Current page (1-based).
	 * @param int                                       $per   Rows per page.
	 * @param array{q?:string,status?:string,paged?:int} $args  Active filters for link base.
	 */
	private function render_admin_pagination( $which, $total, $page, $per, $args = array() ) {
		$total_pages = (int) max( 1, (int) ceil( $total / $per ) );
		$from        = $total > 0 ? ( ( $page - 1 ) * $per ) + 1 : 0;
		$to          = min( $total, $page * $per );

		echo '<div class="tablenav ' . esc_attr( $which ) . ' vefri-returns-tablenav">';
		echo '<div class="tablenav-pages">';

		echo '<span class="displaying-num vefri-returns-count-chip">';
		if ( $total > 0 ) {
			echo esc_html(
				sprintf(
					/* translators: 1: first item, 2: last item, 3: total items */
					__( 'Showing %1$d–%2$d of %3$d', 'vefri-connect' ),
					$from,
					$to,
					$total
				)
			);
		} else {
			echo esc_html__( '0 items', 'vefri-connect' );
		}
		echo '</span>';

		if ( $total_pages > 1 ) {
			$base_args = array(
				'q'      => isset( $args['q'] ) ? (string) $args['q'] : '',
				'status' => isset( $args['status'] ) ? (string) $args['status'] : '',
			);
			$base = self::admin_list_url( $base_args, false );
			$pagination = paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%', $base ),
					'format'    => '',
					'prev_text' => '&laquo;',
					'next_text' => '&raquo;',
					'total'     => $total_pages,
					'current'   => $page,
					'type'      => 'plain',
				)
			);
			if ( $pagination ) {
				echo '<span class="pagination-links">' . wp_kses_post( $pagination ) . '</span>';
			}
		}

		echo '</div></div>';
	}

	/**
	 * Toolbar: search + status filter + row count.
	 *
	 * @param array{q:string,status:string,paged:int,per_page:int} $args   Filters.
	 * @param int                                                  $total  Filtered total.
	 * @param int                                                  $page   Current page.
	 * @param int                                                  $per    Per page.
	 */
	private function render_admin_toolbar( $args, $total, $page, $per ) {
		$from = $total > 0 ? ( ( $page - 1 ) * $per ) + 1 : 0;
		$to   = min( $total, $page * $per );
		$has_filters = ( '' !== $args['q'] || '' !== $args['status'] );

		echo '<form method="get" class="vefri-returns-toolbar" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="vefri-returns" />';

		echo '<div class="vefri-returns-toolbar-left">';
		echo '<label class="screen-reader-text" for="vefri_q">' . esc_html__( 'Search returns', 'vefri-connect' ) . '</label>';
		echo '<span class="vefri-returns-search">';
		echo '<span class="dashicons dashicons-search" aria-hidden="true"></span>';
		echo '<input type="search" id="vefri_q" name="vefri_q" value="' . esc_attr( $args['q'] ) . '" placeholder="' . esc_attr__( 'Search order, name, email, phone, reason…', 'vefri-connect' ) . '" />';
		echo '</span>';

		echo '<label class="screen-reader-text" for="vefri_status">' . esc_html__( 'Filter by status', 'vefri-connect' ) . '</label>';
		echo '<span class="vefri-returns-filter">';
		echo '<span class="dashicons dashicons-filter" aria-hidden="true"></span>';
		echo '<select id="vefri_status" name="vefri_status">';
		printf( '<option value="" %s>%s</option>', selected( $args['status'], '', false ), esc_html__( 'All statuses', 'vefri-connect' ) );
		foreach ( self::STATUSES as $st ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $st ),
				selected( $args['status'], $st, false ),
				esc_html( self::status_label( $st ) )
			);
		}
		echo '</select>';
		echo '</span>';

		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'vefri-connect' ) . '</button>';
		if ( $has_filters ) {
			echo '<a class="button button-link" href="' . esc_url( admin_url( 'admin.php?page=vefri-returns' ) ) . '">' . esc_html__( 'Clear', 'vefri-connect' ) . '</a>';
		}
		echo '</div>';

		echo '<div class="vefri-returns-toolbar-right">';
		echo '<span class="vefri-returns-count-chip">';
		if ( $total > 0 ) {
			echo esc_html(
				sprintf(
					/* translators: 1: first item, 2: last item, 3: total items */
					__( 'Showing %1$d–%2$d of %3$d', 'vefri-connect' ),
					$from,
					$to,
					$total
				)
			);
		} else {
			echo esc_html__( '0 items', 'vefri-connect' );
		}
		echo '</span>';
		echo '</div>';

		echo '</form>';
	}

	/**
	 * Admin list UI.
	 */
	public function render_admin_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'vefri-connect' ) );
		}

		$args        = self::get_admin_list_args();
		$result      = self::query_admin_list( $args );
		$rows        = $result['rows'];
		$total       = $result['total'];
		$page        = $result['paged'];
		$per_page    = $result['per_page'];
		$synced      = Vefri_Plugin::is_handshake_synced();
		$last_err    = (string) get_option( 'vefri_last_error', '' );
		$handshake   = (string) get_option( 'vefri_handshake_status', '' );
		$all_total   = self::count_all();
		$has_filters = ( '' !== $args['q'] || '' !== $args['status'] );
		$repeat_maps = self::get_repeat_maps();

		echo '<div class="wrap vefri-returns-wrap">';

		if ( ! $synced ) {
			echo '<div class="notice notice-warning"><p>';
			echo esc_html__(
				'Vefri handshake is not synced. Status changes still save in WordPress, but they will not sync to Vefri until Connect shows “handshake synced”. Open WooCommerce → Vefri Connect, fix the API URL / pairing token, and reconnect.',
				'vefri-connect'
			);
			if ( $handshake ) {
				echo ' ';
				echo esc_html(
					sprintf(
						/* translators: %s: handshake status */
						__( 'Current status: %s.', 'vefri-connect' ),
						$handshake
					)
				);
			}
			echo '</p></div>';
		}

		if ( $last_err ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Last sync error:', 'vefri-connect' ) . '</strong> ' . esc_html( $last_err ) . '</p></div>';
		}

		if ( ! empty( $_GET['updated'] ) && ! empty( $_GET['synced'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Return status updated and synced to Vefri.', 'vefri-connect' ) . '</p></div>';
		} elseif ( ! empty( $_GET['updated'] ) && ! empty( $_GET['push_failed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Return status saved in WordPress, but sync to Vefri failed. Check Last sync error above or reconnect under WooCommerce → Vefri Connect.', 'vefri-connect' ) . '</p></div>';
		} elseif ( ! empty( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Return status updated.', 'vefri-connect' ) . '</p></div>';
		}

		echo '<div class="vefri-returns-header">';
		echo '<div class="vefri-returns-header-text">';
		echo '<h1>' . esc_html__( 'Vefri Returns', 'vefri-connect' ) . '</h1>';
		echo '<p>';
		echo esc_html(
			sprintf(
				/* translators: %d: number of return requests */
				_n( '%d return request', '%d return requests', $all_total, 'vefri-connect' ),
				$all_total
			)
		);
		if ( $synced ) {
			echo ' · ' . esc_html__( 'Status changes sync to Vefri automatically.', 'vefri-connect' );
		}
		echo '</p>';
		echo '</div>';
		echo '</div>';

		if ( 0 === $all_total ) {
			echo '<div class="vefri-returns-card"><p class="vefri-returns-empty">' . esc_html__( 'No return requests yet.', 'vefri-connect' ) . '</p></div></div>';
			return;
		}

		$this->render_admin_toolbar( $args, $total, $page, $per_page );

		echo '<div class="vefri-returns-card">';
		echo '<div class="vefri-returns-table-scroll">';
		echo '<table class="vefri-returns-table">';
		echo '<colgroup>';
		echo '<col class="vefri-col-order" />';
		echo '<col class="vefri-col-customer" />';
		echo '<col class="vefri-col-phone" />';
		echo '<col class="vefri-col-email" />';
		echo '<col class="vefri-col-reason" />';
		echo '<col class="vefri-col-status" />';
		echo '<col class="vefri-col-created" />';
		echo '<col class="vefri-col-update" />';
		echo '</colgroup>';
		echo '<thead><tr>';
		$headers = array(
			'order'    => array( 'dashicons-cart', __( 'Order', 'vefri-connect' ) ),
			'customer' => array( 'dashicons-admin-users', __( 'Customer', 'vefri-connect' ) ),
			'phone'    => array( 'dashicons-phone', __( 'Phone', 'vefri-connect' ) ),
			'email'    => array( 'dashicons-email', __( 'Email', 'vefri-connect' ) ),
			'reason'   => array( 'dashicons-text', __( 'Reason', 'vefri-connect' ) ),
			'status'   => array( 'dashicons-flag', __( 'Status', 'vefri-connect' ) ),
			'created'  => array( 'dashicons-calendar-alt', __( 'Created', 'vefri-connect' ) ),
			'update'   => array( 'dashicons-update', __( 'Update', 'vefri-connect' ) ),
		);
		foreach ( $headers as $key => $header ) {
			printf(
				'<th scope="col" class="vefri-returns-th vefri-returns-th-%1$s"><span class="vefri-returns-th-inner"><span class="dashicons %2$s" aria-hidden="true"></span><span class="vefri-returns-th-label">%3$s</span></span></th>',
				esc_attr( $key ),
				esc_attr( $header[0] ),
				esc_html( $header[1] )
			);
		}
		echo '</tr></thead><tbody>';

		if ( empty( $rows ) ) {
			echo '<tr class="vefri-returns-empty-row"><td colspan="8">';
			echo '<p class="vefri-returns-empty">';
			echo esc_html__( 'No returns match your search or filters.', 'vefri-connect' );
			if ( $has_filters ) {
				echo ' <a href="' . esc_url( admin_url( 'admin.php?page=vefri-returns' ) ) . '">' . esc_html__( 'Clear filters', 'vefri-connect' ) . '</a>';
			}
			echo '</p></td></tr>';
		}

		foreach ( $rows as $row ) {
			$raw_status = sanitize_key( (string) $row['status'] );
			$status     = self::normalize_status( $raw_status );
			if ( '' === $status ) {
				$status = 'pending';
			}
			$customer  = self::get_customer_display( (int) $row['customer_id'], (int) $row['order_id'] );
			$order_url = admin_url( 'post.php?post=' . (int) $row['order_id'] . '&action=edit' );
			$order_num = '#' . (string) $row['order_id'];
			$order     = wc_get_order( (int) $row['order_id'] );
			if ( $order ) {
				$order_num = '#' . $order->get_order_number();
			}
			$is_repeated = self::is_repeated_return( $row, $repeat_maps );

			echo '<tr>';
			echo '<td class="vefri-returns-order" data-label="' . esc_attr__( 'Order', 'vefri-connect' ) . '">';
			echo '<a href="' . esc_url( $order_url ) . '">' . esc_html( $order_num ) . '</a>';
			if ( $is_repeated ) {
				echo ' <span class="vefri-returns-repeated" title="' . esc_attr__( 'This customer or order has more than one return request', 'vefri-connect' ) . '">' . esc_html__( 'Repeated', 'vefri-connect' ) . '</span>';
			}
			echo '</td>';

			echo '<td class="vefri-returns-customer" data-label="' . esc_attr__( 'Customer', 'vefri-connect' ) . '">';
			echo '<span class="vefri-returns-customer-name">' . esc_html( $customer['name'] ) . '</span>';
			echo '</td>';

			echo '<td class="vefri-returns-phone" data-label="' . esc_attr__( 'Phone', 'vefri-connect' ) . '">';
			if ( ! empty( $customer['phone'] ) ) {
				$tel = preg_replace( '/[^\d+]/', '', (string) $customer['phone'] );
				if ( $tel ) {
					echo '<a href="tel:' . esc_attr( $tel ) . '">' . esc_html( $customer['phone'] ) . '</a>';
				} else {
					echo esc_html( $customer['phone'] );
				}
			} else {
				echo '<span class="vefri-returns-muted">' . esc_html__( 'Not Provided', 'vefri-connect' ) . '</span>';
			}
			echo '</td>';

			echo '<td class="vefri-returns-email" data-label="' . esc_attr__( 'Email', 'vefri-connect' ) . '">';
			if ( ! empty( $customer['email'] ) ) {
				echo '<a href="mailto:' . esc_attr( $customer['email'] ) . '">' . esc_html( $customer['email'] ) . '</a>';
			} else {
				echo '<span class="vefri-returns-muted">—</span>';
			}
			echo '</td>';

			echo '<td class="vefri-returns-reason" data-label="' . esc_attr__( 'Reason', 'vefri-connect' ) . '">';
			echo esc_html( wp_trim_words( (string) $row['reason'], 14 ) );
			echo '</td>';

			echo '<td data-label="' . esc_attr__( 'Status', 'vefri-connect' ) . '">';
			echo '<span class="vefri-status vefri-status--' . esc_attr( $status ) . '">' . esc_html( self::status_label( $raw_status ) ) . '</span>';
			echo '</td>';

			echo '<td class="vefri-returns-date" data-label="' . esc_attr__( 'Created', 'vefri-connect' ) . '">';
			echo esc_html( self::format_admin_date( (string) $row['created_at'] ) );
			echo '</td>';

			echo '<td class="vefri-returns-update" data-label="' . esc_attr__( 'Update', 'vefri-connect' ) . '">';
			echo '<form method="post" action="" class="vefri-returns-actions-form">';
			wp_nonce_field( 'vefri_return_admin', 'vefri_return_admin_nonce' );
			echo '<input type="hidden" name="vefri_return_id" value="' . esc_attr( (string) $row['id'] ) . '" />';
			echo '<input type="hidden" name="vefri_return_paged" value="' . esc_attr( (string) $page ) . '" />';
			echo '<input type="hidden" name="vefri_return_q" value="' . esc_attr( $args['q'] ) . '" />';
			echo '<input type="hidden" name="vefri_return_filter_status" value="' . esc_attr( $args['status'] ) . '" />';
			echo '<input type="hidden" name="vefri_return_status" class="vefri-returns-status-value" value="' . esc_attr( $status ) . '" />';

			echo '<div class="vefri-returns-dd">';
			echo '<button type="button" class="vefri-returns-dd-toggle" aria-haspopup="listbox" aria-expanded="false" aria-label="' . esc_attr__( 'Update return status', 'vefri-connect' ) . '">';
			echo '<span class="vefri-returns-dd-label">' . esc_html( self::admin_option_label( $status ) ) . '</span>';
			echo '<span class="vefri-returns-dd-caret" aria-hidden="true"></span>';
			echo '</button>';
			echo '<ul class="vefri-returns-dd-menu" role="listbox" hidden>';
			foreach ( self::STATUSES as $st ) {
				$selected = ( $status === $st );
				printf(
					'<li role="option" class="vefri-returns-dd-option%1$s" data-value="%2$s" aria-selected="%3$s" tabindex="-1">%4$s</li>',
					$selected ? ' is-selected' : '',
					esc_attr( $st ),
					$selected ? 'true' : 'false',
					esc_html( self::admin_option_label( $st ) )
				);
			}
			echo '</ul>';
			echo '</div>';

			echo '<span class="vefri-returns-saving" data-label="' . esc_attr__( 'Saving…', 'vefri-connect' ) . '" hidden></span>';
			echo '</form>';
			echo '</td></tr>';
		}

		echo '</tbody></table></div></div>';
		$this->render_admin_pagination( 'bottom', $total, $page, $per_page, $args );
		echo '</div>';
	}

	/**
	 * Insert a return request row.
	 *
	 * @param int                  $order_id    Order ID.
	 * @param int                  $customer_id Customer user ID.
	 * @param array<int,array>     $items       Selected line items.
	 * @param string               $reason      Reason text.
	 * @return int Insert ID or 0.
	 */
	public static function create_request( $order_id, $customer_id, array $items, $reason ) {
		global $wpdb;

		$now = current_time( 'mysql' );
		$ok  = $wpdb->insert(
			self::table(),
			array(
				'order_id'    => (int) $order_id,
				'customer_id' => (int) $customer_id,
				'items'       => wp_json_encode( $items ),
				'reason'      => $reason,
				'status'      => 'pending',
				'created_at'  => $now,
				'updated_at'  => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update status.
	 *
	 * @param int                  $id      Request ID.
	 * @param string               $status  New status.
	 * @param array<string,mixed>  $options Optional. `source` = admin|vefri|customer (default admin).
	 *                                      When source is `vefri`, callers must not re-push to Vefri.
	 * @return bool
	 */
	public static function update_status( $id, $status, $options = array() ) {
		global $wpdb;

		$status = self::normalize_status( $status );
		if ( '' === $status ) {
			return false;
		}

		$ok = false !== $wpdb->update(
			self::table(),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( $ok ) {
			$source = isset( $options['source'] ) ? sanitize_key( (string) $options['source'] ) : 'admin';
			/**
			 * Fires after a return request status is persisted.
			 *
			 * @param int    $id     Request ID.
			 * @param string $status New status.
			 * @param string $source Update source (admin|vefri|…).
			 */
			do_action( 'vefri_return_status_updated', (int) $id, $status, $source );
		}

		return $ok;
	}

	/**
	 * Latest open (pending) return for an order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array<string,mixed>|null
	 */
	public static function get_latest_open_for_order( $order_id ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE order_id = %d AND status = %s ORDER BY id DESC LIMIT 1',
				self::table(),
				(int) $order_id,
				'pending'
			),
			ARRAY_A
		);
		return $row ? $row : null;
	}

	/**
	 * Latest return for an order (any status).
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array<string,mixed>|null
	 */
	public static function get_latest_for_order( $order_id ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT 1',
				self::table(),
				(int) $order_id
			),
			ARRAY_A
		);
		return $row ? $row : null;
	}

	/**
	 * Fetch one row.
	 *
	 * @param int $id Request ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				self::table(),
				(int) $id
			),
			ARRAY_A
		);
		return $row ? $row : null;
	}

	/**
	 * Customer requests.
	 *
	 * @param int $customer_id User ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_for_customer( $customer_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE customer_id = %d ORDER BY id DESC LIMIT 50',
				self::table(),
				(int) $customer_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Total return request rows.
	 *
	 * @return int
	 */
	public static function count_all() {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() )
		);
	}

	/**
	 * Maps of order_id / customer_id that appear on more than one return (full table).
	 * Guest customer_id 0 is ignored for customer repeats (use order_id only).
	 *
	 * @return array{orders:array<int,int>,customers:array<int,int>}
	 */
	public static function get_repeat_maps() {
		global $wpdb;

		$orders    = array();
		$customers = array();

		$order_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT order_id, COUNT(*) AS cnt FROM %i GROUP BY order_id HAVING cnt > 1',
				self::table()
			),
			ARRAY_A
		);
		if ( is_array( $order_rows ) ) {
			foreach ( $order_rows as $r ) {
				$orders[ (int) $r['order_id'] ] = (int) $r['cnt'];
			}
		}

		$customer_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT customer_id, COUNT(*) AS cnt FROM %i WHERE customer_id > 0 GROUP BY customer_id HAVING cnt > 1',
				self::table()
			),
			ARRAY_A
		);
		if ( is_array( $customer_rows ) ) {
			foreach ( $customer_rows as $r ) {
				$customers[ (int) $r['customer_id'] ] = (int) $r['cnt'];
			}
		}

		return array(
			'orders'    => $orders,
			'customers' => $customers,
		);
	}

	/**
	 * Whether this return row is a repeat (same order or same registered customer).
	 *
	 * @param array<string,mixed>                   $row  Return row.
	 * @param array{orders:array<int,int>,customers:array<int,int>} $maps Repeat maps.
	 * @return bool
	 */
	public static function is_repeated_return( $row, $maps ) {
		$order_id    = isset( $row['order_id'] ) ? (int) $row['order_id'] : 0;
		$customer_id = isset( $row['customer_id'] ) ? (int) $row['customer_id'] : 0;

		if ( $order_id > 0 && isset( $maps['orders'][ $order_id ] ) && $maps['orders'][ $order_id ] > 1 ) {
			return true;
		}
		if ( $customer_id > 0 && isset( $maps['customers'][ $customer_id ] ) && $maps['customers'][ $customer_id ] > 1 ) {
			return true;
		}
		return false;
	}

	/**
	 * Paginated admin list rows (newest first).
	 *
	 * @param int $page     1-based page.
	 * @param int $per_page Rows per page.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_page( $page = 1, $per_page = self::PER_PAGE ) {
		global $wpdb;

		$page     = max( 1, (int) $page );
		$per_page = max( 1, (int) $per_page );
		$offset   = ( $page - 1 ) * $per_page;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
				self::table(),
				$per_page,
				$offset
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * All recent requests (legacy helper; prefer get_page for admin).
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_all( $limit = 100 ) {
		return self::get_page( 1, (int) $limit );
	}

	/**
	 * Push return payload to Vefri when handshake is synced.
	 *
	 * @param int    $id             Request ID.
	 * @param string $event          Event name.
	 * @param bool   $return_result  When true, return the API client result array.
	 * @return array{success:bool,code?:int,body?:string,message:string}|null
	 */
	public static function push_to_vefri( $id, $event = 'return.updated', $return_result = false ) {
		if ( ! Vefri_Plugin::can_push() ) {
			$message = Vefri_Plugin::is_connected()
				? __( 'Return push skipped: handshake not synced with Vefri. Reconnect from Vefri Connect settings.', 'vefri-connect' )
				: __( 'Return push skipped: store not connected to Vefri.', 'vefri-connect' );
			update_option( 'vefri_last_error', $message );
			$result = array(
				'success' => false,
				'code'    => 0,
				'body'    => '',
				'message' => $message,
			);
			return $return_result ? $result : null;
		}

		$row = self::get( $id );
		if ( ! $row ) {
			$result = array(
				'success' => false,
				'code'    => 0,
				'body'    => '',
				'message' => __( 'Return request not found.', 'vefri-connect' ),
			);
			return $return_result ? $result : null;
		}

		$items = json_decode( (string) $row['items'], true );
		if ( ! is_array( $items ) ) {
			$items = array();
		}

		$payload = array(
			'event'       => $event,
			'id'          => (int) $row['id'],
			'order_id'    => (int) $row['order_id'],
			'customer_id' => (int) $row['customer_id'],
			'items'       => $items,
			'reason'      => (string) $row['reason'],
			'status'      => (string) $row['status'],
			'created_at'  => (string) $row['created_at'],
			'updated_at'  => (string) $row['updated_at'],
			'store_url'   => home_url( '/' ),
		);

		$result = Vefri_Api_Client::push_return( $payload );
		if ( ! $result['success'] ) {
			update_option( 'vefri_last_error', 'Return push: ' . $result['message'] );
		} else {
			// Clear stale push errors on success.
			$prev = (string) get_option( 'vefri_last_error', '' );
			if ( 0 === strpos( $prev, 'Return push' ) || false !== strpos( $prev, 'handshake not synced' ) ) {
				update_option( 'vefri_last_error', '' );
			}
		}

		return $return_result ? $result : null;
	}
}
