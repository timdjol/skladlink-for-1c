<?php

namespace Skladlink;

use DOMElement;
use RuntimeException;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Prices and stock from offers*.xml, prices*.xml and rests*.xml.
 */
final class Offers {
	public function __construct( private Locator $locator, private Variations $variations ) {}

	public static function read_price_types( DOMElement $node ): void {
		$types = array();
		foreach ( Xml::children( $node, 'ТипЦены' ) as $type ) {
			$types[ Xml::text( $type, 'Ид' ) ] = Xml::text( $type, 'Наименование' );
		}
		Settings::remember_price_types( $types );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function parse( DOMElement $node ): array {
		$prices = array();
		foreach ( Xml::children( Xml::child( $node, 'Цены' ), 'Цена' ) as $price ) {
			$amount = self::number( Xml::text( $price, 'ЦенаЗаЕдиницу' ) );
			if ( null !== $amount ) {
				$prices[ Xml::text( $price, 'ИдТипаЦены' ) ] = $amount;
			}
		}

		$features = array();
		foreach ( Xml::children( Xml::child( $node, 'ХарактеристикиТовара' ), 'ХарактеристикаТовара' ) as $feature ) {
			$name  = wc_clean( Xml::text( $feature, 'Наименование' ) );
			$value = wc_clean( Xml::text( $feature, 'Значение' ) );
			if ( '' !== $name && '' !== $value ) {
				$features[ $name ] = $value;
			}
		}

		return array(
			'guid'     => Xml::text( $node, 'Ид' ),
			'sku'      => Xml::text( $node, 'Артикул' ),
			'name'     => Xml::text( $node, 'Наименование' ),
			'price'    => self::choose_price( $prices ),
			'stock'    => self::read_stock( $node ),
			'features' => $features,
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $batch
	 */
	public function prime( array $batch ): void {
		$guids = array_column( $batch, 'guid' );
		$this->locator->prime( array_merge( $guids, array_map( array( Variations::class, 'product_guid' ), $guids ) ) );
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return string Counter of the report to increase.
	 */
	public function import( array $data ): string {
		if ( '' === $data['guid'] ) {
			/* translators: %s: name of the offer */
			throw new RuntimeException( esc_html( sprintf( __( 'An offer without a code: %s', 'skladlink-for-1c' ), $data['name'] ) ) );
		}

		/**
		 * Return true to leave a price and stock from 1C out.
		 *
		 * @param bool  $skip
		 * @param array $data Offer from the file.
		 */
		if ( apply_filters( 'skladlink_skip_offer', false, $data ) ) {
			return 'skipped';
		}

		$is_variation = Variations::product_guid( $data['guid'] ) !== $data['guid'];
		$product      = $is_variation ? $this->variations->find_or_create( $data ) : $this->product( $data );
		if ( ! $product ) {
			return 'skipped';
		}

		$is_new = ! $product->get_id();
		$this->fill( $product, $data );
		if ( ! $is_new && ! $product->get_changes() ) {
			return 'unchanged';
		}
		$this->locator->remember( $data['guid'], $product->save() );

		return $is_new ? 'created' : 'updated';
	}

	private function product( array $data ): ?WC_Product {
		$id = $this->locator->find( $data['guid'], $data['sku'], $data['name'] );
		if ( $id && 'trash' === get_post_status( $id ) ) {
			return null;
		}

		$product = $id ? wc_get_product( $id ) : null;
		if ( ! $product ) {
			/* translators: %s: name and code of the product */
			throw new RuntimeException( esc_html( sprintf( __( 'There is no product for the price and stock: %s', 'skladlink-for-1c' ), "{$data['name']} ({$data['guid']})" ) ) );
		}

		// The price and stock of such a product are those of its variations.
		return $product->is_type( 'variable' ) ? null : $product;
	}

	private function fill( WC_Product $product, array $data ): void {
		if ( null !== $data['price'] ) {
			$product->set_regular_price( (string) $data['price'] );
			$sale = $product->get_sale_price( 'edit' );
			if ( '' !== $sale && (float) $sale >= $data['price'] ) {
				$product->set_sale_price( '' );
			}
		}

		if ( null !== $data['stock'] && Settings::get( 'stock' ) ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( $data['stock'] );
			$product->set_stock_status( self::stock_status( $product ) );
		}
	}

	/** The status WooCommerce itself gives to this quantity when saving. */
	private static function stock_status( WC_Product $product ): string {
		if ( $product->get_stock_quantity( 'edit' ) > (int) get_option( 'woocommerce_notify_no_stock_amount', 0 ) ) {
			return 'instock';
		}

		return 'no' === $product->get_backorders( 'edit' ) ? 'outofstock' : 'onbackorder';
	}

	/**
	 * @param array<string, float> $prices Price by the code of its type.
	 */
	private static function choose_price( array $prices ): ?float {
		$chosen = Settings::get( 'price_type' );
		if ( '' !== $chosen ) {
			return $prices[ $chosen ] ?? null;
		}

		$names = Settings::price_types();
		foreach ( $prices as $type => $price ) {
			if ( preg_match( '/рознич|розница|цена продажи|retail/iu', $names[ $type ] ?? '' ) ) {
				return $price;
			}
		}

		// The highest one, as purchase and wholesale prices are lower.
		return $prices ? max( $prices ) : null;
	}

	/** Total stock; versions of 1C write it in three ways. Null when there is none in the file. */
	private static function read_stock( DOMElement $node ): ?float {
		$total = self::number( Xml::text( $node, 'Количество' ) );
		if ( null !== $total ) {
			return $total;
		}

		$amounts = array();
		foreach ( Xml::children( Xml::child( $node, 'Остатки' ), 'Остаток' ) as $rest ) {
			foreach ( Xml::children( $rest, 'Склад' ) ?: array( $rest ) as $store ) {
				$amounts[] = self::number( Xml::text( $store, 'Количество' ) );
			}
		}
		foreach ( Xml::children( $node, 'Склад' ) as $store ) {
			$amounts[] = self::number( $store->getAttribute( 'КоличествоНаСкладе' ) );
		}
		$amounts = array_filter( $amounts, 'is_float' );

		return $amounts ? (float) array_sum( $amounts ) : null;
	}

	/** 1C may write «1 234,5», with a non-breaking space. Null when there is no number. */
	private static function number( string $text ): ?float {
		$text = str_replace( ',', '.', (string) preg_replace( '/[\s\x{00A0}\x{202F}]+/u', '', $text ) );

		return is_numeric( $text ) ? (float) $text : null;
	}
}
