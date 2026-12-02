<?php
/**
 * WooCommerce → LeoCore Connector admin screen.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

// Reads and writes the plugin's own tables (and locks in wp_options), which have no WordPress API; the values must
// be current on every request, so they are not cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class Admin {

	const SLUG = 'leocore-connector';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_leocore_connector_pair', array( __CLASS__, 'handle_pair' ) );
		add_action( 'admin_post_leocore_connector_cancel', array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_leocore_connector_revoke', array( __CLASS__, 'handle_revoke' ) );
		add_action( 'admin_post_leocore_connector_settings', array( __CLASS__, 'handle_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LEOCORE_CONNECTOR_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	/** Plugins screen: "Settings" beside Deactivate. */
	public static function action_links( $links ) {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'leocore-connector' ) . '</a>' );
		}
		return $links;
	}

	/** Plugins screen: "Get LeoCore Sync" and "Support" under the description. */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( LEOCORE_CONNECTOR_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( LEOCORE_CONNECTOR_APP_URL ) . '" target="_blank" rel="noopener"><strong>' . esc_html__( 'Get LeoCore Sync', 'leocore-connector' ) . '</strong></a>';
			$links[] = '<a href="' . esc_url( LEOCORE_CONNECTOR_SUPPORT_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Support', 'leocore-connector' ) . '</a>';
		}
		return $links;
	}

	/** The "get the app" box: large until a device is paired, a single line after. */
	private static function get_app( $paired ) {
		if ( $paired ) {
			echo '<p class="description">' . esc_html__( 'Need LeoCore Sync on another PC?', 'leocore-connector' ) . ' <a href="' . esc_url( LEOCORE_CONNECTOR_APP_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get LeoCore Sync', 'leocore-connector' ) . '</a></p>';
			return;
		}
		?>
		<div style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid #8b2231;border-radius:6px;padding:14px 20px;max-width:760px;margin:12px 0 4px;display:flex;gap:18px;align-items:center;flex-wrap:wrap">
			<div style="flex:1;min-width:260px">
				<p style="margin:0 0 4px;font-size:14px;font-weight:600"><?php esc_html_e( 'This plugin works with the LeoCore Sync app for Windows and Mac', 'leocore-connector' ); ?></p>
				<p style="margin:0"><?php esc_html_e( 'LeoCore Sync reads the stock file from your stock or accounting system, shows you every change before it goes live, and sends only the approved changes here. Free for one small store.', 'leocore-connector' ); ?></p>
			</div>
			<a class="button button-primary" style="background:#8b2231;border-color:#6d1927;color:#fff;text-decoration:none" href="<?php echo esc_url( LEOCORE_CONNECTOR_APP_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get LeoCore Sync', 'leocore-connector' ); ?></a>
		</div>
		<?php
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'LeoCore Connector', 'leocore-connector' ), __( 'LeoCore Connector', 'leocore-connector' ), 'manage_woocommerce', self::SLUG, array( __CLASS__, 'render' ) );
	}

	private static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'leocore-connector' ) );
		}
		check_admin_referer( $action );
	}

	public static function handle_pair() {
		self::guard( 'leocore_connector_pair' );
		$code = Pairing::create_code( get_current_user_id() );
		set_transient( 'leocore_connector_show_code_' . get_current_user_id(), $code, Pairing::TTL );
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function handle_cancel() {
		self::guard( 'leocore_connector_cancel' );
		Pairing::cancel_code();
		delete_transient( 'leocore_connector_show_code_' . get_current_user_id() );
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function handle_revoke() {
		self::guard( 'leocore_connector_revoke' );
		$id = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in self::guard().
		if ( preg_match( '/^c_[a-f0-9]{16}$/', $id ) ) {
			Pairing::revoke( $id );
		}
		wp_safe_redirect( self::url( array( 'revoked' => 1 ) ) );
		exit;
	}

	public static function handle_settings() {
		self::guard( 'leocore_connector_settings' );
		$days = isset( $_POST['retention_days'] ) ? max( 30, min( 3650, (int) $_POST['retention_days'] ) ) : 180; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in self::guard().
		update_option( 'leocore_connector_retention_days', $days, false );
		update_option( 'leocore_connector_link_meta', ! empty( $_POST['link_meta'] ) ? 'yes' : 'no', false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in self::guard().
		update_option( 'leocore_connector_delete_data', ! empty( $_POST['delete_data'] ) ? 'yes' : 'no', false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in self::guard().
		wp_safe_redirect( self::url( array( 'saved' => 1 ) ) );
		exit;
	}

	private static function health() {
		$checks   = array();
		$checks[] = array( __( 'WooCommerce', 'leocore-connector' ), defined( 'WC_VERSION' ), defined( 'WC_VERSION' ) ? WC_VERSION : '' );
		$checks[] = array( __( 'Secure connection (HTTPS)', 'leocore-connector' ), is_ssl() || 0 === strpos( home_url(), 'https://' ) || 'local' === wp_get_environment_type(), is_ssl() ? '' : __( 'Required for pairing outside a local test site.', 'leocore-connector' ) );
		$checks[] = array( __( 'Background jobs (Action Scheduler)', 'leocore-connector' ), function_exists( 'as_enqueue_async_action' ), '' );
		$checks[] = array( __( 'Ed25519 signatures (sodium)', 'leocore-connector' ), function_exists( 'sodium_crypto_sign_verify_detached' ), '' );
		$hpos     = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$checks[] = array( __( 'Order storage', 'leocore-connector' ), true, $hpos ? 'HPOS' : __( 'Posts table', 'leocore-connector' ) );
		return $checks;
	}

	public static function render() {
		global $wpdb;
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$code      = get_transient( 'leocore_connector_show_code_' . get_current_user_id() );
		$expires   = Pairing::active_code_expiry();
		$clients   = Pairing::clients();
		$runs      = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC LIMIT 20', Install::table( 'runs' ) ), ARRAY_A );
		$names     = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT client_id, device_name FROM %i', Install::table( 'clients' ) ), ARRAY_A ) as $c ) {
			$names[ $c['client_id'] ] = $c['device_name'];
		}
		$fmt = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="wrap">
			<h1 style="display:flex;align-items:center;gap:10px"><img src="<?php echo esc_url( plugins_url( 'assets/logo.png', LEOCORE_CONNECTOR_FILE ) ); ?>" width="32" height="32" alt="" style="flex:none"> <?php esc_html_e( 'LeoCore Connector', 'leocore-connector' ); ?></h1>
			<p><?php esc_html_e( 'Connects this store to LeoCore Sync. Only paired devices can send changes, every change is recorded, and any run can be undone from the app.', 'leocore-connector' ); ?></p>
			<?php self::get_app( ! empty( $clients ) ); ?>

			<?php if ( ! empty( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which notice to show. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'leocore-connector' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! empty( $_GET['revoked'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which notice to show. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Device removed. It can no longer send changes.', 'leocore-connector' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Pair a device', 'leocore-connector' ); ?></h2>
			<?php if ( $code && $expires ) : ?>
				<div style="background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:16px 20px;max-width:560px">
					<p style="margin:0 0 6px"><?php esc_html_e( 'In LeoCore Sync, enter this store address and code:', 'leocore-connector' ); ?></p>
					<p style="margin:0 0 4px"><code><?php echo esc_html( home_url() ); ?></code></p>
					<p style="font-size:32px;font-weight:600;letter-spacing:4px;margin:10px 0;font-family:Consolas,monospace"><?php echo esc_html( $code ); ?></p>
					<p class="description">
						<?php
						/* translators: %s: time */
						printf( esc_html__( 'Valid until %s. It works once.', 'leocore-connector' ), esc_html( wp_date( get_option( 'time_format' ), $expires ) ) );
						?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'leocore_connector_cancel' ); ?>
						<input type="hidden" name="action" value="leocore_connector_cancel">
						<?php submit_button( __( 'Cancel code', 'leocore-connector' ), 'secondary', 'submit', false ); ?>
					</form>
				</div>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'leocore_connector_pair' ); ?>
					<input type="hidden" name="action" value="leocore_connector_pair">
					<?php submit_button( __( 'Create pairing code', 'leocore-connector' ), 'primary', 'submit', false ); ?>
				</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Paired devices', 'leocore-connector' ); ?></h2>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr><th><?php esc_html_e( 'Device', 'leocore-connector' ); ?></th><th><?php esc_html_e( 'App', 'leocore-connector' ); ?></th><th><?php esc_html_e( 'Paired', 'leocore-connector' ); ?></th><th><?php esc_html_e( 'Last seen', 'leocore-connector' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $clients ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No devices paired yet.', 'leocore-connector' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $clients as $c ) : ?>
					<tr>
						<td><?php echo esc_html( $c['device_name'] ); ?></td>
						<td><?php echo esc_html( ( 'erp' === $c['client_kind'] ? 'LeoCore ERP ' : 'LeoCore Sync ' ) . $c['app_version'] ); ?></td>
						<td><?php echo esc_html( wp_date( $fmt, strtotime( $c['created_at'] . ' UTC' ) ) ); ?></td>
						<td><?php echo $c['last_seen_at'] ? esc_html( wp_date( $fmt, strtotime( $c['last_seen_at'] . ' UTC' ) ) ) : '—'; ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Remove this device? It will no longer be able to change the store.', 'leocore-connector' ) ); ?>');">
								<?php wp_nonce_field( 'leocore_connector_revoke' ); ?>
								<input type="hidden" name="action" value="leocore_connector_revoke">
								<input type="hidden" name="client_id" value="<?php echo esc_attr( $c['client_id'] ); ?>">
								<button class="button-link-delete button-link" type="submit"><?php esc_html_e( 'Remove', 'leocore-connector' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php
			$outcomes = array(
				'applied'  => __( 'applied', 'leocore-connector' ),
				'skipped'  => __( 'skipped', 'leocore-connector' ),
				'failed'   => __( 'failed', 'leocore-connector' ),
				'pending'  => __( 'waiting', 'leocore-connector' ),
				'applying' => __( 'being applied', 'leocore-connector' ),
			);
			?>
			<h2><?php esc_html_e( 'Recent runs', 'leocore-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Read-only. Use LeoCore Sync → History to see item details or undo a run.', 'leocore-connector' ); ?></p>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr><th><?php esc_html_e( 'When', 'leocore-connector' ); ?></th><th><?php esc_html_e( 'Type', 'leocore-connector' ); ?></th><th><?php esc_html_e( 'Device', 'leocore-connector' ); ?></th><th><?php esc_html_e( 'Status', 'leocore-connector' ); ?></th><th><?php esc_html_e( 'Items', 'leocore-connector' ); ?></th></tr></thead>
				<tbody>
				<?php if ( ! $runs ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No runs yet.', 'leocore-connector' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $runs as $run ) : ?>
					<?php
					$counts = $run['counts'] ? (array) json_decode( $run['counts'], true ) : Runs::counts( $run['run_id'] );
					// Item statuses carry a reason ("failed:interrupted"); this summary counts them by outcome. The reasons are in the app's History.
					$sum = array();
					foreach ( $counts as $s => $n ) {
						$base         = strtok( $s, ':' );
						$sum[ $base ] = ( isset( $sum[ $base ] ) ? $sum[ $base ] : 0 ) + (int) $n;
					}
					$parts = array();
					foreach ( $sum as $base => $n ) {
						$parts[] = $n . ' ' . ( isset( $outcomes[ $base ] ) ? $outcomes[ $base ] : str_replace( '_', ' ', $base ) );
					}
					?>
					<tr>
						<td><?php echo esc_html( wp_date( $fmt, strtotime( $run['created_at'] . ' UTC' ) ) ); ?></td>
						<td><?php echo esc_html( 'undo' === $run['type'] ? __( 'Undo', 'leocore-connector' ) : __( 'Sync', 'leocore-connector' ) ); ?></td>
						<td><?php echo esc_html( isset( $names[ $run['client_id'] ] ) ? $names[ $run['client_id'] ] : $run['client_id'] ); ?></td>
						<td><?php echo esc_html( str_replace( '_', ' ', $run['status'] ) ); ?></td>
						<td><?php echo esc_html( implode( ' · ', $parts ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Status', 'leocore-connector' ); ?></h2>
			<table class="widefat" style="max-width:900px">
				<tbody>
				<tr><td><?php esc_html_e( 'Store ID', 'leocore-connector' ); ?></td><td colspan="2"><code><?php echo esc_html( Keys::site_id() ); ?></code></td></tr>
				<tr><td><?php esc_html_e( 'Plugin version', 'leocore-connector' ); ?></td><td colspan="2"><?php echo esc_html( LEOCORE_CONNECTOR_VERSION ); ?></td></tr>
				<?php foreach ( self::health() as $h ) : ?>
					<tr><td><?php echo esc_html( $h[0] ); ?></td><td><?php echo $h[1] ? '<span style="color:#1a7f37">✔</span>' : '<span style="color:#b32d2e">✖</span>'; ?></td><td><?php echo esc_html( $h[2] ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Settings', 'leocore-connector' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'leocore_connector_settings' ); ?>
				<input type="hidden" name="action" value="leocore_connector_settings">
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="leocore-connector-ret"><?php esc_html_e( 'Keep run details for', 'leocore-connector' ); ?></label></th>
						<td><input id="leocore-connector-ret" type="number" min="30" max="3650" name="retention_days" value="<?php echo esc_attr( (int) get_option( 'leocore_connector_retention_days', 180 ) ); ?>" class="small-text"> <?php esc_html_e( 'days (runs older than this can no longer be undone)', 'leocore-connector' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Show link on product', 'leocore-connector' ); ?></th>
						<td><label><input type="checkbox" name="link_meta" value="1" <?php checked( 'yes', get_option( 'leocore_connector_link_meta', 'yes' ) ); ?>> <?php esc_html_e( 'Save the source product code on each linked product (custom field _leocore_source_code)', 'leocore-connector' ); ?></label></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'On uninstall', 'leocore-connector' ); ?></th>
						<td><label><input type="checkbox" name="delete_data" value="1" <?php checked( 'yes', get_option( 'leocore_connector_delete_data', 'no' ) ); ?>> <?php esc_html_e( 'Delete all LeoCore data (history, links, settings) when the plugin is deleted', 'leocore-connector' ); ?></label></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
