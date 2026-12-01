<?php
/**
 * WooCommerce → Vefri Connect admin settings page.
 *
 * @package VefriConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI under WooCommerce menu.
 */
class Vefri_Admin {

	/**
	 * Singleton.
	 *
	 * @var Vefri_Admin|null
	 */
	private static $instance = null;

	/**
	 * @return Vefri_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire admin hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 60 );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_flash' ) );
	}

	/**
	 * Add submenu under WooCommerce.
	 */
	public function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Vefri Connect', 'vefri-connect' ),
			__( 'Vefri Connect', 'vefri-connect' ),
			'manage_woocommerce',
			'vefri-connect',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Process Connect / Disconnect form posts.
	 */
	public function handle_actions() {
		if ( ! is_admin() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( empty( $_POST['vefri_connect_action'] ) ) {
			return;
		}

		check_admin_referer( 'vefri_connect_admin' );

		$action = sanitize_text_field( wp_unslash( $_POST['vefri_connect_action'] ) );

		if ( 'connect' === $action ) {
			$url    = isset( $_POST['vefri_api_base_url'] ) ? sanitize_text_field( wp_unslash( $_POST['vefri_api_base_url'] ) ) : '';
			$token  = isset( $_POST['vefri_pairing_token'] ) ? sanitize_text_field( wp_unslash( $_POST['vefri_pairing_token'] ) ) : '';
			$result = Vefri_Handshake::connect( $url, $token );
			$this->set_flash( $result['success'] ? 'success' : 'error', $result['message'] );
		} elseif ( 'disconnect' === $action ) {
			$result = Vefri_Handshake::disconnect();
			$this->set_flash( 'success', $result['message'] );
		} elseif ( 'save' === $action ) {
			$url   = isset( $_POST['vefri_api_base_url'] ) ? untrailingslashit( esc_url_raw( wp_unslash( $_POST['vefri_api_base_url'] ) ) ) : '';
			$token = isset( $_POST['vefri_pairing_token'] ) ? sanitize_text_field( wp_unslash( $_POST['vefri_pairing_token'] ) ) : '';
			if ( '' !== $url && 0 !== stripos( $url, 'https://' ) ) {
				$this->set_flash( 'error', __( 'Vefri API URL must use HTTPS.', 'vefri-connect' ) );
			} else {
				update_option( 'vefri_api_base_url', $url );
				update_option( 'vefri_pairing_token', $token );
				$this->set_flash( 'success', __( 'Settings saved.', 'vefri-connect' ) );
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=vefri-connect' ) );
		exit;
	}

	/**
	 * Store a one-time admin notice.
	 *
	 * @param string $type    success|error.
	 * @param string $message Message text.
	 */
	private function set_flash( $type, $message ) {
		set_transient(
			'vefri_connect_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
	}

	/**
	 * Display flash notice after redirect.
	 */
	public function maybe_show_flash() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'vefri-connect' ) ) {
			return;
		}

		$flash = get_transient( 'vefri_connect_flash_' . get_current_user_id() );
		if ( ! $flash || empty( $flash['message'] ) ) {
			return;
		}
		delete_transient( 'vefri_connect_flash_' . get_current_user_id() );

		$class = ( 'success' === $flash['type'] ) ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $flash['message'] ) . '</p></div>';
	}

	/**
	 * Render settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'vefri-connect' ) );
		}

		$connected = Vefri_Plugin::is_connected();
		$api_url   = Vefri_Plugin::api_base_url();
		$token     = Vefri_Plugin::pairing_token();
		$status    = (string) get_option( 'vefri_handshake_status', '' );
		$last_err  = (string) get_option( 'vefri_last_error', '' );
		$connected_at = (string) get_option( 'vefri_connected_at', '' );
		$webhook_ids  = get_option( 'vefri_webhook_ids', array() );
		$key_id       = (int) get_option( 'vefri_api_key_id', 0 );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Vefri Connect', 'vefri-connect' ); ?></h1>
			<p><?php echo esc_html__( 'Connect this WooCommerce store to Vefri to sync orders, customers, and return requests.', 'vefri-connect' ); ?></p>

			<table class="widefat striped" style="max-width:720px;margin:1em 0;">
				<tbody>
					<tr>
						<th style="width:180px;"><?php echo esc_html__( 'Status', 'vefri-connect' ); ?></th>
						<td>
							<?php if ( $connected ) : ?>
								<span style="color:#008a20;font-weight:600;"><?php echo esc_html__( 'Connected', 'vefri-connect' ); ?></span>
								<?php if ( 'local_only' === $status ) : ?>
									<span class="description"> — <?php echo esc_html__( 'local only — dashboard sync blocked until handshake succeeds', 'vefri-connect' ); ?></span>
								<?php elseif ( 'synced' === $status ) : ?>
									<span class="description"> — <?php echo esc_html__( 'handshake synced', 'vefri-connect' ); ?></span>
								<?php elseif ( $status ) : ?>
									<span class="description"> (<?php echo esc_html( $status ); ?>)</span>
								<?php endif; ?>
							<?php else : ?>
								<span style="color:#b32d2e;font-weight:600;"><?php echo esc_html__( 'Not connected', 'vefri-connect' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( $connected_at ) : ?>
					<tr>
						<th><?php echo esc_html__( 'Connected at', 'vefri-connect' ); ?></th>
						<td><?php echo esc_html( $connected_at ); ?></td>
					</tr>
					<?php endif; ?>
					<tr>
						<th><?php echo esc_html__( 'API key', 'vefri-connect' ); ?></th>
						<td><?php
						if ( $key_id > 0 ) {
							echo esc_html(
								sprintf(
									/* translators: %d: WooCommerce REST API key ID */
									__( 'Key ID %d', 'vefri-connect' ),
									$key_id
								)
							);
						} else {
							echo esc_html__( 'None', 'vefri-connect' );
						}
						?></td>
					</tr>
					<tr>
						<th><?php echo esc_html__( 'Webhooks', 'vefri-connect' ); ?></th>
						<td>
							<?php
							$count = is_array( $webhook_ids ) ? count( $webhook_ids ) : 0;
							echo esc_html( sprintf(
								/* translators: %d: webhook count */
								_n( '%d registered', '%d registered', $count, 'vefri-connect' ),
								$count
							) );
							?>
						</td>
					</tr>
					<?php if ( $last_err ) : ?>
					<tr>
						<th><?php echo esc_html__( 'Last error', 'vefri-connect' ); ?></th>
						<td style="color:#b32d2e;"><?php echo esc_html( $last_err ); ?></td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>

			<form method="post" action="">
				<?php wp_nonce_field( 'vefri_connect_admin' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="vefri_api_base_url"><?php echo esc_html__( 'Vefri API URL', 'vefri-connect' ); ?></label>
						</th>
						<td>
							<input
								type="url"
								class="regular-text"
								id="vefri_api_base_url"
								name="vefri_api_base_url"
								value="<?php echo esc_attr( $api_url ); ?>"
								placeholder="https://api.vefri.io"
								<?php disabled( $connected ); ?>
								required
							/>
							<p class="description"><?php echo esc_html__( 'Base URL of the Vefri API (no trailing slash required).', 'vefri-connect' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="vefri_pairing_token"><?php echo esc_html__( 'Pairing token', 'vefri-connect' ); ?></label>
						</th>
						<td>
							<input
								type="text"
								class="regular-text"
								id="vefri_pairing_token"
								name="vefri_pairing_token"
								value="<?php echo esc_attr( $token ); ?>"
								autocomplete="off"
								<?php disabled( $connected ); ?>
							/>
							<p class="description"><?php echo esc_html__( 'Optional for local/dev. In production, generate this token in your Vefri dashboard under Integrations → WooCommerce.', 'vefri-connect' ); ?></p>
						</td>
					</tr>
				</table>

				<p class="submit">
					<?php if ( ! $connected ) : ?>
						<button type="submit" name="vefri_connect_action" value="save" class="button"><?php echo esc_html__( 'Save', 'vefri-connect' ); ?></button>
						<button type="submit" name="vefri_connect_action" value="connect" class="button button-primary"><?php echo esc_html__( 'Connect', 'vefri-connect' ); ?></button>
					<?php else : ?>
						<button type="submit" name="vefri_connect_action" value="disconnect" class="button button-secondary" onclick="return confirm('<?php echo esc_js( __( 'Disconnect from Vefri? API keys and webhooks will be removed.', 'vefri-connect' ) ); ?>');">
							<?php echo esc_html__( 'Disconnect', 'vefri-connect' ); ?>
						</button>
					<?php endif; ?>
				</p>
			</form>
		</div>
		<?php
	}
}
