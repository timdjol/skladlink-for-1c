<?php

namespace Skladlink;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Which orders 1C gets at the next exchange. An order leaves the queue when 1C confirms it.
 */
final class OrderQueue {
	private const CHANGED_META = '_skladlink_changed';
	private const SENT_META    = '_skladlink_sent';
	private const MANUAL_META  = '_skladlink_manual';
	private const SENT_OPTION  = 'skladlink_sent_orders';

	private const ACTION  = 'skladlink_send';
	private const NOTICE  = 'skladlink_queued_';
	private const SCREENS = array( 'woocommerce_page_wc-orders', 'edit-shop_order' );

	private bool $is_own_save = false;

	/** @var array<int, true> Orders to be marked after WooCommerce has saved them itself. */
	private array $pending = array();

	public function __construct( private Clients $clients ) {}

	public function register(): void {
		if ( ! self::is_enabled() ) {
			return;
		}
		add_action( 'woocommerce_before_order_object_save', array( $this, 'mark_changed' ) );

		if ( ! is_admin() ) {
			return;
		}
		add_filter( 'woocommerce_order_actions', array( $this, 'add_action' ) );
		add_action( 'woocommerce_order_action_' . self::ACTION, array( $this, 'send_one' ) );
		foreach ( self::SCREENS as $screen ) {
			add_filter( "bulk_actions-$screen", array( $this, 'add_action' ) );
			add_filter( "handle_bulk_actions-$screen", array( $this, 'send_many' ), 10, 3 );
		}
		add_action( 'admin_notices', array( $this, 'show_notice' ) );
	}

	public static function is_enabled(): bool {
		return Settings::ORDERS_OFF !== Settings::get( 'orders' );
	}

	/** Every change of an order sends it to 1C, unless it is the exchange itself that saves it. */
	public function mark_changed( $order ): void {
		if ( ! $this->is_own_save && $order instanceof WC_Order ) {
			$order->update_meta_data( self::CHANGED_META, uniqid( '', true ) );
		}
	}

	/**
	 * @return int[]
	 */
	public function waiting(): array {
		return array_map(
			'intval',
			wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => array_keys( wc_get_order_statuses() ),
					'return'       => 'ids',
					'limit'        => -1,
					'orderby'      => 'ID',
					'order'        => 'ASC',
					'meta_key'     => self::CHANGED_META, // phpcs:ignore WordPress.DB.SlowDBQuery -- only the queue is read.
					'meta_compare' => 'EXISTS',
				)
			)
		);
	}

	public function is_for_1c( WC_Order $order ): bool {
		// 1C has to know what has become of an order it already has.
		if ( $order->get_meta( self::SENT_META ) || $order->get_meta( self::MANUAL_META ) ) {
			return true;
		}
		if ( ! Settings::has( 'order_statuses', $order->get_status() ) ) {
			return false;
		}

		return match ( Settings::get( 'orders' ) ) {
			Settings::ORDERS_ALL       => true,
			Settings::ORDERS_COMPANIES => $this->clients->is_company( $order ),
			default                    => false,
		};
	}

	/** Not for 1C, as long as the order is not changed. */
	public function skip( WC_Order $order ): void {
		$order->delete_meta_data( self::CHANGED_META );
		$this->save( $order );
	}

	/** The orders are in the answer, 1C has yet to confirm that it has read them. */
	public function sent( array $orders ): void {
		$marks = array();
		foreach ( $orders as $order ) {
			$marks[ $order->get_id() ] = (string) $order->get_meta( self::CHANGED_META );
			$this->save( $order );
		}
		update_option( self::SENT_OPTION, $marks, false );
	}

	/**
	 * @return int[] Confirmed orders.
	 */
	public function confirm(): array {
		$marks = (array) get_option( self::SENT_OPTION, array() );
		delete_option( self::SENT_OPTION );
		foreach ( $marks as $id => $mark ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order ) {
				unset( $marks[ $id ] );
				continue;
			}
			// Changed after it was sent: the new state goes with the next exchange.
			if ( $mark === (string) $order->get_meta( self::CHANGED_META ) ) {
				$order->delete_meta_data( self::CHANGED_META );
			}
			$order->update_meta_data( self::SENT_META, (string) time() );
			$this->save( $order );
		}

		return array_keys( $marks );
	}

	private function save( WC_Order $order ): void {
		$this->is_own_save = true;
		try {
			$order->save();
		} finally {
			$this->is_own_save = false;
		}
	}

	public function add_action( array $actions ): array {
		if ( current_user_can( 'edit_shop_orders' ) ) {
			$actions[ self::ACTION ] = __( 'Send to 1C', 'skladlink-for-1c' );
		}

		return $actions;
	}

	public function send_one( $order ): void {
		if ( $order instanceof WC_Order ) {
			$this->send( array( $order->get_id() ) );
		}
	}

	public function send_many( $redirect, $action, $ids ) {
		if ( self::ACTION === $action ) {
			$this->send( (array) $ids );
		}

		return $redirect;
	}

	/** WooCommerce may save its own copy of the order after the action, so the marks are set last. */
	private function send( array $ids ): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		if ( ! $this->pending ) {
			add_action( 'shutdown', array( $this, 'mark_pending' ), 5 );
		}
		$this->pending += array_fill_keys( array_map( 'intval', $ids ), true );
		set_transient( self::NOTICE . get_current_user_id(), count( $this->pending ), 5 * MINUTE_IN_SECONDS );
	}

	public function mark_pending(): void {
		foreach ( array_keys( $this->pending ) as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
				continue;
			}
			$order->update_meta_data( self::MANUAL_META, '1' );
			$order->save();
			$order->add_order_note( __( 'The order has been queued for 1C by hand. It will go with the next exchange.', 'skladlink-for-1c' ) );
		}
		$this->pending = array();
	}

	public function show_notice(): void {
		$key   = self::NOTICE . get_current_user_id();
		$count = (int) get_transient( $key );
		if ( $count > 0 ) {
			delete_transient( $key );
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				/* translators: %d: number of orders */
				esc_html( sprintf( __( 'Orders queued for 1C: %d. They will go with the next exchange.', 'skladlink-for-1c' ), $count ) )
			);
		}
	}
}
