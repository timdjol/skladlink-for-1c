<?php

namespace Skladlink;

defined( 'ABSPATH' ) || exit;

/**
 * Settings of the exchange.
 */
final class Settings {
	public const OPTION             = 'skladlink_settings';
	public const PRICE_TYPES_OPTION = 'skladlink_price_types';

	public const ORDERS_OFF       = 'off';
	public const ORDERS_ALL       = 'all';
	public const ORDERS_COMPANIES = 'companies';
	public const ORDERS_MANUAL    = 'manual';

	private const DEFAULTS = array(
		'username'        => '',
		'password_hash'   => '',
		'product_status'  => 'publish',
		'update'          => array( 'name', 'description', 'categories', 'images' ),
		'match'           => array( 'sku' ),
		'deleted'         => 'nothing',
		'price_type'      => '',
		'stock'           => true,
		'orders'          => self::ORDERS_OFF,
		'order_statuses'  => array( 'pending', 'processing', 'on-hold', 'completed' ),
		'orders_as_new'   => false,
	);

	/**
	 * @return mixed
	 */
	public static function get( string $name ) {
		return ( (array) get_option( self::OPTION, array() ) + self::DEFAULTS )[ $name ];
	}

	/** Whether a list setting has the value. */
	public static function has( string $name, string $value ): bool {
		return in_array( $value, (array) self::get( $name ), true );
	}

	public static function save( array $settings ): void {
		update_option( self::OPTION, $settings + (array) get_option( self::OPTION, array() ) );
	}

	/**
	 * Price types received from 1C.
	 *
	 * @return array<string, string> Name by code.
	 */
	public static function price_types(): array {
		return array_map( 'strval', (array) get_option( self::PRICE_TYPES_OPTION, array() ) );
	}

	public static function remember_price_types( array $types ): void {
		$known = self::price_types();
		if ( array_diff_assoc( $types, $known ) ) {
			update_option( self::PRICE_TYPES_OPTION, $types + $known, false );
		}
	}
}
