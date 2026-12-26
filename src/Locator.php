<?php

namespace Skladlink;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the products on the site that correspond to the products in 1C.
 */
final class Locator {
	/** Code of the product in 1C; «product#characteristic» for a variation. */
	public const GUID_META = '_skladlink_guid';

	/** @var array<string, int> */
	private array $ids = array();

	/**
	 * Find a batch with one query and load everything needed to compare the products.
	 *
	 * @param string[] $guids
	 */
	public function prime( array $guids ): void {
		global $wpdb;

		$this->ids = array();
		$guids     = array_values( array_unique( array_filter( $guids, 'strlen' ) ) );
		if ( ! $guids ) {
			return;
		}

		$places = implode( ',', array_fill( 0, count( $guids ), '%s' ) );
		// The last row wins: a published product in stock is the best of duplicates.
		// phpcs:disable WordPress.DB -- one query for the whole batch, only placeholders are put into it.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_value AS guid, p.ID
				FROM {$wpdb->postmeta} m
				JOIN {$wpdb->posts} p ON p.ID = m.post_id
				LEFT JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID
				WHERE m.meta_key = %s AND m.meta_value IN ($places)
					AND p.post_type IN ('product', 'product_variation') AND p.post_status <> 'auto-draft'
				ORDER BY p.post_status <> 'trash', p.post_status = 'publish', l.stock_status = 'instock', l.stock_quantity, p.ID DESC",
				self::GUID_META,
				...$guids
			)
		);
		// phpcs:enable

		foreach ( $rows as $row ) {
			$this->ids[ $row->guid ] = (int) $row->ID;
		}
		_prime_post_caches( array_values( $this->ids ) );
	}

	/** Product or variation ID, 0 when 1C has not sent it yet. */
	public function linked( string $guid ): int {
		return $this->ids[ $guid ] ?? 0;
	}

	/** Product ID, 0 when there is none. Products made by hand can be recognised by SKU or name. */
	public function find( string $guid, string $sku, string $name ): int {
		if ( isset( $this->ids[ $guid ] ) ) {
			return $this->ids[ $guid ];
		}

		foreach ( array( 'sku' => $sku, 'name' => $name ) as $source => $value ) {
			$id = '' !== $value && Settings::has( 'match', $source ) ? $this->find_unlinked( $source, $value ) : 0;
			if ( $id ) {
				update_post_meta( $id, self::GUID_META, $guid );
				$this->remember( $guid, $id );

				return $id;
			}
		}

		return 0;
	}

	public function remember( string $guid, int $id ): void {
		$this->ids[ $guid ] = $id;
	}

	/** Only products that are not linked to another product of 1C. */
	private function find_unlinked( string $source, string $value ): int {
		global $wpdb;

		if ( 'name' === $source ) {
			$value = Products::stored_title( $value );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- WooCommerce finds a product by SKU, but not the ones without a code of 1C.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = 'product' AND p.post_status NOT IN ('trash', 'auto-draft')
					AND ( m.meta_value IS NULL OR m.meta_value = '' )
					AND ( ( %s = 'sku' AND l.sku = %s ) OR ( %s = 'name' AND p.post_status = 'publish' AND p.post_title = %s ) )
				ORDER BY p.post_status = 'publish' DESC, l.stock_status = 'instock' DESC, p.ID
				LIMIT 1",
				self::GUID_META,
				$source,
				$value,
				$source,
				$value
			)
		);
		// phpcs:enable
	}
}
