<?php

namespace Skladlink;

defined( 'ABSPATH' ) || exit;

/**
 * What the exchange has done: shown to the manager, details go to the WooCommerce logs.
 */
final class Report {
	public const OPTION   = 'skladlink_report';
	public const COUNTERS = array( 'items', 'created', 'updated', 'unchanged', 'skipped', 'images', 'errors' );
	public const ORDERS   = 'orders';

	private const KEEP = 60;

	public static function error( string $message ): void {
		// Messages of exceptions are escaped for HTML, the log is a plain text.
		wc_get_logger()->error( html_entity_decode( $message, ENT_QUOTES, 'UTF-8' ), array( 'source' => 'skladlink' ) );
	}

	/**
	 * @param string                   $name     File name, or ORDERS for orders given to 1C.
	 * @param array<string, int|float> $counters
	 */
	public static function add( string $name, array $counters ): void {
		$rows = self::rows();
		array_unshift( $rows, array( 'name' => $name, 'time' => time() ) + $counters );
		update_option( self::OPTION, array_slice( $rows, 0, self::KEEP ), false );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows(): array {
		return (array) get_option( self::OPTION, array() );
	}
}
