<?php
/**
 * Plugin Name:          Skladlink for 1C
 * Description:          Exchanges WooCommerce data with 1C over CommerceML: categories, products, variations, photos, prices, stock and orders.
 * Version:              1.0.0
 * Author:               Tim Djol
 * Author URI:           https://timdjol.com
 * Requires at least:    6.9
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC tested up to:      11.4
 * Text Domain:          skladlink-for-1c
 * Domain Path:          /languages
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Skladlink
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $name ): void {
		if ( str_starts_with( $name, 'Skladlink\\' ) ) {
			$path = __DIR__ . '/src/' . substr( $name, 10 ) . '.php';
			if ( is_file( $path ) ) {
				require_once $path;
			}
		}
	}
);

add_action(
	'before_woocommerce_init',
	static function (): void {
		Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__ );
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		$clients = new Skladlink\Clients();
		$queue   = new Skladlink\OrderQueue( $clients );
		$queue->register();
		( new Skladlink\Endpoint( new Skladlink\Orders( $queue, $clients ), $queue ) )->register();
		( new Skladlink\SettingsPage( plugin_basename( __FILE__ ) ) )->register();
	}
);
