<?php

namespace Skladlink;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → «Exchange with 1C»: the settings and what the exchange has done.
 */
final class SettingsPage {
	private const SLUG       = 'skladlink-for-1c';
	private const CAPABILITY = 'manage_woocommerce';

	public function __construct( private string $plugin ) {}

	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( $this, 'add_page' ), 60 );
		add_action( 'admin_post_' . self::SLUG, array( $this, 'save' ) );
		add_filter( 'plugin_action_links_' . $this->plugin, array( $this, 'add_link' ) );
	}

	public function add_page(): void {
		$title = __( 'Exchange with 1C', 'skladlink-for-1c' );
		add_submenu_page( 'woocommerce', $title, $title, self::CAPABILITY, self::SLUG, array( $this, 'render' ) );
	}

	public function add_link( array $links ): array {
		$link = sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'skladlink-for-1c' ) );

		return array( 'settings' => $link ) + $links;
	}

	private static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	public function save(): void {
		check_admin_referer( self::SLUG );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'skladlink-for-1c' ), '', array( 'response' => 403 ) );
		}

		$settings = array(
			'username'       => sanitize_text_field( wp_unslash( $_POST['username'] ?? '' ) ),
			'stock'          => isset( $_POST['stock'] ),
			'orders_as_new'  => isset( $_POST['orders_as_new'] ),
			'update'         => self::posted_list( 'update', self::update_fields() ),
			'match'          => self::posted_list( 'match', self::match_fields() ),
			'order_statuses' => self::posted_list( 'order_statuses', self::order_statuses() ),
			'product_status' => self::posted_choice( 'product_status', self::product_statuses() ),
			'deleted'        => self::posted_choice( 'deleted', self::deleted_choices() ),
			'price_type'     => self::posted_choice( 'price_type', self::price_types() ),
			'orders'         => self::posted_choice( 'orders', self::orders_choices() ),
		);
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a password is hashed as it is.
		$password = (string) wp_unslash( $_POST['password'] ?? '' );
		if ( '' !== $password ) {
			$settings['password_hash'] = wp_hash_password( $password );
		}
		Settings::save( $settings );

		wp_safe_redirect( add_query_arg( 'saved', '1', self::url() ) );
		exit;
	}

	/**
	 * @return string[]
	 */
	private static function posted_list( string $name, array $choices ): array {
		// phpcs:ignore WordPress.Security.NonceVerification -- checked in save().
		$values = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST[ $name ] ?? array() ) );

		return array_values( array_intersect( array_map( 'strval', array_keys( $choices ) ), $values ) );
	}

	private static function posted_choice( string $name, array $choices ): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- checked in save().
		$value = sanitize_text_field( wp_unslash( $_POST[ $name ] ?? '' ) );

		return isset( $choices[ $value ] ) ? $value : (string) array_key_first( $choices );
	}

	private static function update_fields(): array {
		return array(
			'name'        => __( 'Names', 'skladlink-for-1c' ),
			'description' => __( 'Descriptions', 'skladlink-for-1c' ),
			'categories'  => __( 'Categories', 'skladlink-for-1c' ),
			'images'      => __( 'Photos', 'skladlink-for-1c' ),
		);
	}

	private static function match_fields(): array {
		return array(
			'sku'  => __( 'By SKU', 'skladlink-for-1c' ),
			'name' => __( 'By exact name', 'skladlink-for-1c' ),
		);
	}

	private static function product_statuses(): array {
		return array(
			'publish' => __( 'Publish at once', 'skladlink-for-1c' ),
			'draft'   => __( 'Leave as drafts', 'skladlink-for-1c' ),
		);
	}

	private static function deleted_choices(): array {
		return array(
			'nothing' => __( 'Leave as they are', 'skladlink-for-1c' ),
			'draft'   => __( 'Turn into drafts', 'skladlink-for-1c' ),
		);
	}

	private static function price_types(): array {
		return array( '' => __( 'Automatically: retail, otherwise the highest', 'skladlink-for-1c' ) ) + Settings::price_types();
	}

	private static function orders_choices(): array {
		return array(
			Settings::ORDERS_OFF       => __( 'Do not send', 'skladlink-for-1c' ),
			Settings::ORDERS_ALL       => __( 'Send all', 'skladlink-for-1c' ),
			Settings::ORDERS_COMPANIES => __( 'Send orders of companies, others by hand', 'skladlink-for-1c' ),
			Settings::ORDERS_MANUAL    => __( 'Only by hand', 'skladlink-for-1c' ),
		);
	}

	private static function order_statuses(): array {
		$statuses = array();
		foreach ( wc_get_order_statuses() as $key => $name ) {
			$statuses[ preg_replace( '/^wc-/', '', $key ) ] = $name;
		}
		unset( $statuses['checkout-draft'] );

		return $statuses;
	}

	public function render(): void {
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Exchange with 1C', 'skladlink-for-1c' ); ?></h1>
			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Settings saved.', 'skladlink-for-1c' ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' === Settings::get( 'password_hash' ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Set a username and a password: until then 1C cannot connect.', 'skladlink-for-1c' ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SLUG ); ?>">
				<?php wp_nonce_field( self::SLUG ); ?>
				<?php $this->render_connection(); ?>
				<?php $this->render_products(); ?>
				<?php $this->render_orders(); ?>
				<?php submit_button(); ?>
			</form>
			<?php $this->render_report(); ?>
		</div>
		<?php
	}

	private function render_connection(): void {
		?>
		<h2><?php esc_html_e( 'Connection', 'skladlink-for-1c' ); ?></h2>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Address for 1C', 'skladlink-for-1c' ); ?></th>
				<td><code><?php echo esc_html( Endpoint::url() ); ?></code>
					<p class="description"><?php esc_html_e( 'Enter this address, the username and the password in the settings of the exchange with a site in 1C.', 'skladlink-for-1c' ); ?></p></td></tr>
			<tr><th><label for="exchange-username"><?php esc_html_e( 'Username', 'skladlink-for-1c' ); ?></label></th>
				<td><input id="exchange-username" name="username" class="regular-text" autocomplete="off" required value="<?php echo esc_attr( Settings::get( 'username' ) ); ?>"></td></tr>
			<tr><th><label for="exchange-password"><?php esc_html_e( 'New password', 'skladlink-for-1c' ); ?></label></th>
				<td><input id="exchange-password" name="password" type="password" class="regular-text" autocomplete="new-password">
					<p class="description"><?php esc_html_e( 'Use Latin letters and digits. Leave empty to keep the current password.', 'skladlink-for-1c' ); ?></p></td></tr>
		</table>
		<?php
	}

	private function render_products(): void {
		?>
		<h2><?php esc_html_e( 'Products', 'skladlink-for-1c' ); ?></h2>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'New products', 'skladlink-for-1c' ); ?></th>
				<td><?php self::render_select( 'product_status', self::product_statuses() ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Update in existing products', 'skladlink-for-1c' ); ?></th>
				<td><?php self::render_checkboxes( 'update', self::update_fields() ); ?>
					<p class="description"><?php esc_html_e( 'Untick what you edit on the site yourself.', 'skladlink-for-1c' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Link products made on the site', 'skladlink-for-1c' ); ?></th>
				<td><?php self::render_checkboxes( 'match', self::match_fields() ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Products deleted in 1C', 'skladlink-for-1c' ); ?></th>
				<td><?php self::render_select( 'deleted', self::deleted_choices() ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Price', 'skladlink-for-1c' ); ?></th>
				<td><?php self::render_select( 'price_type', self::price_types() ); ?>
					<p class="description"><?php esc_html_e( 'The price types of 1C appear here after the first exchange.', 'skladlink-for-1c' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Stock', 'skladlink-for-1c' ); ?></th>
				<td><label><input type="checkbox" name="stock" value="1" <?php checked( Settings::get( 'stock' ) ); ?>> <?php esc_html_e( 'Take stock from 1C', 'skladlink-for-1c' ); ?></label></td></tr>
		</table>
		<?php
	}

	private function render_orders(): void {
		?>
		<h2><?php esc_html_e( 'Orders', 'skladlink-for-1c' ); ?></h2>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Orders to 1C', 'skladlink-for-1c' ); ?></th>
				<td><?php self::render_select( 'orders', self::orders_choices() ); ?>
					<p class="description"><?php esc_html_e( 'Only orders placed or changed after switching this on are sent. To send any other, choose "Send to 1C" in the actions of the order or of the list of orders.', 'skladlink-for-1c' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'With statuses', 'skladlink-for-1c' ); ?></th>
				<td><?php self::render_checkboxes( 'order_statuses', self::order_statuses() ); ?>
					<p class="description"><?php esc_html_e( 'An order that 1C already has is sent again after any change.', 'skladlink-for-1c' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Compatibility', 'skladlink-for-1c' ); ?></th>
				<td><label><input type="checkbox" name="orders_as_new" value="1" <?php checked( Settings::get( 'orders_as_new' ) ); ?>> <?php esc_html_e( 'Send every order as new and not paid', 'skladlink-for-1c' ); ?></label>
					<p class="description"><?php esc_html_e( 'Tick if 1C receives orders but does not create documents. The real status is always in the comment.', 'skladlink-for-1c' ); ?></p></td></tr>
		</table>
		<?php
	}

	private function render_report(): void {
		?>
		<h2><?php esc_html_e( 'Last exchanges', 'skladlink-for-1c' ); ?></h2>
		<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=logs' ) ); ?>"><?php esc_html_e( 'Errors are in the WooCommerce logs, source "skladlink".', 'skladlink-for-1c' ); ?></a></p>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Time', 'skladlink-for-1c' ); ?></th>
				<th><?php esc_html_e( 'File', 'skladlink-for-1c' ); ?></th>
				<th><?php esc_html_e( 'Total', 'skladlink-for-1c' ); ?></th>
				<th><?php esc_html_e( 'Created', 'skladlink-for-1c' ); ?></th>
				<th><?php esc_html_e( 'Updated', 'skladlink-for-1c' ); ?></th>
				<th><?php esc_html_e( 'Unchanged', 'skladlink-for-1c' ); ?></th>
				<th><?php esc_html_e( 'Skipped', 'skladlink-for-1c' ); ?></th>
				<th><?php esc_html_e( 'New photos', 'skladlink-for-1c' ); ?></th>
				<th><?php esc_html_e( 'Errors', 'skladlink-for-1c' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( ! Report::rows() ) : ?>
				<tr><td colspan="9"><?php esc_html_e( 'There have been no exchanges yet.', 'skladlink-for-1c' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( Report::rows() as $row ) : ?>
				<tr>
					<td><?php echo esc_html( wp_date( 'd.m.Y H:i', $row['time'] ) ); ?></td>
					<td>
						<?php
						/* translators: %s: list of order IDs */
						echo esc_html( Report::ORDERS === $row['name'] ? sprintf( __( 'Orders to 1C: %s', 'skladlink-for-1c' ), $row['orders'] ) : $row['name'] );
						?>
					</td>
					<?php foreach ( Report::COUNTERS as $counter ) : ?>
						<td><?php echo esc_html( isset( $row[ $counter ] ) ? number_format_i18n( $row[ $counter ] ) : '' ); ?></td>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_select( string $name, array $choices ): void {
		printf( '<select name="%s">', esc_attr( $name ) );
		foreach ( $choices as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( Settings::get( $name ), (string) $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	private static function render_checkboxes( string $name, array $choices ): void {
		foreach ( $choices as $value => $label ) {
			printf(
				'<label><input type="checkbox" name="%s[]" value="%s" %s> %s</label><br>',
				esc_attr( $name ),
				esc_attr( $value ),
				checked( Settings::has( $name, (string) $value ), true, false ),
				esc_html( $label )
			);
		}
	}
}
