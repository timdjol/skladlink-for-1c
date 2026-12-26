<?php

namespace Skladlink;

use RuntimeException;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Variable;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * A characteristic of 1C (size, colour) is a variation on the site.
 */
final class Variations {
	public function __construct( private Locator $locator ) {}

	public static function product_guid( string $guid ): string {
		return explode( '#', $guid )[0];
	}

	/**
	 * @param array<string, mixed> $data Offer with the code «product#characteristic».
	 *
	 * @return WC_Product_Variation|null Null when the product is in the trash. A new variation is not saved yet.
	 */
	public function find_or_create( array $data ): ?WC_Product_Variation {
		$id        = $this->locator->linked( $data['guid'] );
		$variation = $id ? wc_get_product( $id ) : null;
		$features  = $data['features'];
		if ( $variation instanceof WC_Product_Variation ) {
			// Files with prices or stock only have no characteristics.
			if ( $features ) {
				$this->set_features( $variation, $this->parent( $variation->get_parent_id(), $features ), $features );
			}

			return $variation;
		}

		$parent_id = $this->locator->linked( self::product_guid( $data['guid'] ) );
		if ( ! $parent_id ) {
			/* translators: %s: name and code of the variation */
			throw new RuntimeException( esc_html( sprintf( __( 'There is no product for the variation: %s', 'skladlink-for-1c' ), "{$data['name']} ({$data['guid']})" ) ) );
		}
		if ( 'trash' === get_post_status( $parent_id ) ) {
			return null;
		}
		if ( ! $features ) {
			$features = array( __( 'Option', 'skladlink-for-1c' ) => $this->name_of( $data, $parent_id ) );
		}

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->update_meta_data( Locator::GUID_META, $data['guid'] );
		$variation->set_stock_status( Settings::get( 'stock' ) ? 'outofstock' : 'instock' );
		$this->set_features( $variation, $this->parent( $parent_id, $features ), $features );

		return $variation;
	}

	/** 1C names a variation «Product (characteristic)». */
	private function name_of( array $data, int $parent_id ): string {
		$name  = wc_clean( $data['name'] );
		$title = html_entity_decode( get_the_title( $parent_id ), ENT_QUOTES, 'UTF-8' );
		$rest  = str_starts_with( $name, $title ) ? trim( substr( $name, strlen( $title ) ), ' (),' ) : $name;
		if ( '' === $rest ) {
			/* translators: %s: name and code of the variation */
			throw new RuntimeException( esc_html( sprintf( __( 'A variation without characteristics: %s', 'skladlink-for-1c' ), "$name ({$data['guid']})" ) ) );
		}

		return $rest;
	}

	/** Make the product variable and add the new values to its attributes. */
	private function parent( int $id, array $features ): WC_Product {
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product ) {
			/* translators: %d: product ID */
			throw new RuntimeException( esc_html( sprintf( __( 'The product %d cannot be opened.', 'skladlink-for-1c' ), $id ) ) );
		}

		$changed = false;
		if ( ! $product->is_type( 'variable' ) ) {
			$product = new WC_Product_Variable( $id );
			$product->set_manage_stock( false );
			$changed = true;
		}

		$attributes = $product->get_attributes( 'edit' );
		foreach ( $features as $name => $value ) {
			$key       = sanitize_title( $name );
			$attribute = isset( $attributes[ $key ] ) ? clone $attributes[ $key ] : new WC_Product_Attribute();
			$options   = $attribute->get_options();
			if ( isset( $attributes[ $key ] ) && $attribute->get_variation() && in_array( $value, $options, true ) ) {
				continue;
			}
			if ( ! isset( $attributes[ $key ] ) ) {
				$attribute->set_name( $name );
				$attribute->set_visible( true );
				$attribute->set_position( count( $attributes ) );
			}
			$attribute->set_options( array_values( array_unique( array_merge( $options, array( $value ) ) ) ) );
			$attribute->set_variation( true );
			$attributes[ $key ] = $attribute;
			$changed            = true;
		}

		if ( $changed ) {
			$product->set_attributes( $attributes );
			$product->save();
		}

		return $product;
	}

	private function set_features( WC_Product_Variation $variation, WC_Product $product, array $features ): void {
		$values = array();
		foreach ( $features as $name => $value ) {
			$values[ sanitize_title( $name ) ] = $value;
		}
		if ( array_diff_assoc( $values, $variation->get_attributes( 'edit' ) ) ) {
			$variation->set_attributes( $values );
		}
	}
}
