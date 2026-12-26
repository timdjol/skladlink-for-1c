<?php

namespace Skladlink;

use DOMElement;
use RuntimeException;
use WC_Data_Exception;
use WC_Product;
use WC_Product_Simple;

defined( 'ABSPATH' ) || exit;

/**
 * Products from import*.xml: name, description, categories, size and images.
 */
final class Products {
	private const SIZES = array(
		'Ширина' => 'width',
		'Длина'  => 'length',
		'Высота' => 'height',
		'Вес'    => 'weight',
	);

	public function __construct( private Locator $locator, private Categories $categories, private Images $images ) {}

	/** Text as WooCommerce stores it (backslashes are lost), to compare it with the product. */
	public static function stored_title( string $name ): string {
		return wp_unslash( (string) sanitize_post_field( 'post_title', $name, 0, 'db' ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function parse( DOMElement $node ): array {
		$sizes      = array();
		$properties = Xml::children( Xml::child( $node, 'ЗначенияРеквизитов' ), 'ЗначениеРеквизита' );
		foreach ( $properties as $property ) {
			$size  = self::SIZES[ Xml::text( $property, 'Наименование' ) ] ?? '';
			$value = (float) str_replace( ',', '.', Xml::text( $property, 'Значение' ) );
			if ( $size && $value > 0 ) {
				$sizes[ $size ] = $value;
			}
		}

		$text = static fn( DOMElement $element ): string => trim( $element->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName

		return array(
			// Before variations came with prices, some versions of 1C sent them here as separate products.
			'guid'        => explode( '#', Xml::text( $node, 'Ид' ) )[0],
			'sku'         => Xml::text( $node, 'Артикул' ),
			'name'        => Xml::text( $node, 'Наименование' ),
			'description' => Xml::text( $node, 'Описание' ),
			'groups'      => array_map( $text, Xml::children( Xml::child( $node, 'Группы' ), 'Ид' ) ),
			'images'      => array_values( array_filter( array_map( $text, Xml::children( $node, 'Картинка' ) ), 'strlen' ) ),
			'sizes'       => $sizes,
			'deleted'     => 'Удален' === $node->getAttribute( 'Статус' ) || 'Удален' === Xml::text( $node, 'Статус' ) || 'true' === Xml::text( $node, 'ПометкаУдаления' ),
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $batch
	 */
	public function prime( array $batch ): void {
		$this->locator->prime( array_column( $batch, 'guid' ) );
		$this->images->prime( array_merge( ...array_column( $batch, 'images' ) ) );
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return string Counter of the report to increase.
	 */
	public function import( array $data ): string {
		if ( '' === $data['guid'] || '' === $data['name'] ) {
			/* translators: %s: code and name of the product */
			throw new RuntimeException( esc_html( sprintf( __( 'A product without a code or a name: %s', 'skladlink-for-1c' ), "{$data['guid']} {$data['name']}" ) ) );
		}

		/**
		 * Return true to leave a product of 1C out.
		 *
		 * @param bool  $skip
		 * @param array $data Product from the file.
		 */
		if ( apply_filters( 'skladlink_skip_product', false, $data ) ) {
			return 'skipped';
		}

		$id = $data['deleted'] ? $this->locator->linked( $data['guid'] ) : $this->locator->find( $data['guid'], $data['sku'], $data['name'] );
		// The trash is the decision of the manager.
		if ( ( $data['deleted'] && ! $id ) || ( $id && 'trash' === get_post_status( $id ) ) ) {
			return 'skipped';
		}

		$product = $id ? wc_get_product( $id ) : new WC_Product_Simple();
		if ( ! $product instanceof WC_Product ) {
			/* translators: %d: product ID */
			throw new RuntimeException( esc_html( sprintf( __( 'The product %d cannot be opened.', 'skladlink-for-1c' ), $id ) ) );
		}

		if ( $data['deleted'] ) {
			if ( 'draft' !== Settings::get( 'deleted' ) || 'draft' === $product->get_status( 'edit' ) ) {
				return 'unchanged';
			}
			$product->set_status( 'draft' );
			$product->save();

			return 'updated';
		}

		$this->fill( $product, $data );

		if ( ! $id ) {
			$product->set_status( Settings::get( 'product_status' ) );
			// Not for sale until the stock comes.
			$product->set_stock_status( Settings::get( 'stock' ) ? 'outofstock' : 'instock' );
			$product->update_meta_data( Locator::GUID_META, $data['guid'] );
			$this->locator->remember( $data['guid'], $product->save() );

			return 'created';
		}

		if ( ! $product->get_changes() ) {
			return 'unchanged';
		}
		$product->save();

		return 'updated';
	}

	/**
	 * WooCommerce remembers which values differ from the saved ones,
	 * but the texts have to be compared the way WordPress stores them.
	 *
	 * @param array<string, mixed> $data
	 */
	private function fill( WC_Product $product, array $data ): void {
		$updates = static fn( string $field ): bool => ! $product->get_id() || Settings::has( 'update', $field );

		if ( $updates( 'name' ) && self::stored_title( $data['name'] ) !== $product->get_name( 'edit' ) ) {
			$product->set_name( $data['name'] );
		}

		if ( '' !== $data['description'] && $updates( 'description' ) ) {
			$stored = wp_unslash( (string) sanitize_post_field( 'post_content', $data['description'], 0, 'db' ) );
			if ( self::same_lines( $stored ) !== self::same_lines( $product->get_description( 'edit' ) ) ) {
				$product->set_description( $data['description'] );
			}
		}

		if ( '' !== $data['sku'] && $data['sku'] !== $product->get_sku( 'edit' ) ) {
			try {
				$product->set_sku( $data['sku'] );
			} catch ( WC_Data_Exception $e ) {
				Report::error( "{$data['name']}, {$data['sku']}: " . $e->getMessage() );
			}
		}

		foreach ( $data['sizes'] as $size => $value ) {
			$product->{"set_$size"}( $value );
		}

		$categories = $updates( 'categories' ) ? $this->categories->ids( $data['groups'] ) : array();
		$current    = $product->get_category_ids( 'edit' );
		if ( $categories && ( array_diff( $categories, $current ) || array_diff( $current, $categories ) ) ) {
			$product->set_category_ids( $categories );
		}

		if ( $updates( 'images' ) ) {
			$this->fill_images( $product, $data );
		}
	}

	private function fill_images( WC_Product $product, array $data ): void {
		$images = array();
		foreach ( $data['images'] as $image ) {
			try {
				$images[] = $this->images->attachment( $image, $data['name'] );
			} catch ( RuntimeException $e ) {
				Report::error( "{$data['name']}: " . $e->getMessage() );
			}
		}
		if ( ! $images ) {
			return;
		}

		// WooCommerce keeps this ID as a string and takes a number for a change.
		if ( (int) $product->get_image_id( 'edit' ) !== $images[0] ) {
			$product->set_image_id( $images[0] );
		}
		$product->set_gallery_image_ids( array_slice( $images, 1 ) );
	}

	/** XML has only \n at the end of lines, while the saved text may have \r\n. */
	private static function same_lines( string $text ): string {
		return trim( str_replace( "\r\n", "\n", $text ) );
	}
}
