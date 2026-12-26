<?php

namespace Skladlink;

use DOMElement;
use RuntimeException;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps product categories the same as the groups in 1C.
 */
final class Categories {
	/** Group code in 1C => category ID. */
	private const MAP_OPTION = 'skladlink_categories';

	/** @var array<string, int> */
	private array $map;

	private bool $map_changed = false;

	/** @var array<int, WP_Term> */
	private array $terms = array();

	public function __construct() {
		$this->map = array_map( 'intval', (array) get_option( self::MAP_OPTION, array() ) );
	}

	/**
	 * @param string[] $guids
	 *
	 * @return int[]
	 */
	public function ids( array $guids ): array {
		$ids = array();
		foreach ( $guids as $guid ) {
			if ( isset( $this->map[ $guid ] ) ) {
				$ids[] = $this->map[ $guid ];
			}
		}

		return array_values( array_unique( $ids ) );
	}

	public function sync( DOMElement $groups ): void {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		if ( is_wp_error( $terms ) ) {
			throw new RuntimeException( esc_html( $terms->get_error_message() ) );
		}
		$this->terms = array_column( $terms, null, 'term_id' );

		foreach ( Xml::children( $groups, 'Группа' ) as $position => $group ) {
			try {
				$this->sync_group( $group, 0, $position );
			} catch ( RuntimeException $e ) {
				Report::error( $e->getMessage() );
			}
		}

		$this->save_map();
	}

	/**
	 * @return int|null Category ID, null when the group is deleted in 1C.
	 */
	private function sync_group( DOMElement $group, int $parent, int $position = 0 ): ?int {
		$guid     = Xml::text( $group, 'Ид' );
		$name     = wc_clean( Xml::text( $group, 'Наименование' ) );
		$children = Xml::children( Xml::child( $group, 'Группы' ), 'Группа' );
		$id       = $this->map[ $guid ] ?? 0;

		if ( '' === $guid || '' === $name ) {
			/* translators: %s: code and name of the group */
			throw new RuntimeException( esc_html( sprintf( __( 'A group without a code or a name: %s', 'skladlink-for-1c' ), "$guid $name" ) ) );
		}

		if ( in_array( strtolower( Xml::text( $group, 'ПометкаУдаления' ) ), array( 'true', '1', 'yes' ), true ) ) {
			// Subgroups that are still used move up before their parent goes.
			foreach ( $children as $child ) {
				$this->sync_group( $child, $parent );
			}
			if ( isset( $this->terms[ $id ] ) ) {
				$this->delete( $id, $parent );
			}
			unset( $this->map[ $guid ] );
			$this->map_changed = true;

			return null;
		}

		if ( isset( $this->terms[ $id ] ) ) {
			$this->update( $id, $name, $parent );
		} else {
			$id                 = $this->find_unlinked( $name, $parent ) ?: $this->create( $name, $parent, $position );
			$this->map[ $guid ] = $id;
			$this->map_changed  = true;
			$this->save_map();
		}

		$order = self::order( $group );
		if ( $order ) {
			update_term_meta( $id, 'order', $order );
		}
		foreach ( $children as $child_position => $child ) {
			$this->sync_group( $child, $id, $child_position );
		}

		return $id;
	}

	/** A category made by hand with the same name in the same place. */
	private function find_unlinked( string $name, int $parent ): int {
		$name = self::plain( $name );
		foreach ( $this->terms as $id => $term ) {
			if ( (int) $term->parent === $parent && self::plain( $term->name ) === $name && ! in_array( $id, $this->map, true ) ) {
				return $id;
			}
		}

		return 0;
	}

	private static function plain( string $name ): string {
		return mb_strtolower( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) );
	}

	private function create( string $name, int $parent, int $position ): int {
		$result = wp_insert_term( wp_slash( $name ), 'product_cat', array( 'parent' => $parent ) );
		if ( is_wp_error( $result ) ) {
			/* translators: 1: category name, 2: error */
			throw new RuntimeException( esc_html( sprintf( __( 'The category "%1$s" has not been created: %2$s', 'skladlink-for-1c' ), $name, $result->get_error_message() ) ) );
		}
		// The sequence of the file; later it can be changed on the site.
		update_term_meta( $result['term_id'], 'order', $position );
		$this->terms[ $result['term_id'] ] = get_term( $result['term_id'], 'product_cat' );

		return (int) $result['term_id'];
	}

	private function update( int $id, string $name, int $parent ): void {
		$term    = $this->terms[ $id ];
		$changes = array();
		if ( html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) !== html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ) {
			$changes['name'] = wp_slash( $name );
		}
		if ( (int) $term->parent !== $parent ) {
			$changes['parent'] = $parent;
		}
		if ( ! $changes ) {
			return;
		}

		$result = wp_update_term( $id, 'product_cat', $changes );
		if ( is_wp_error( $result ) ) {
			/* translators: 1: category name, 2: error */
			throw new RuntimeException( esc_html( sprintf( __( 'The category "%1$s" has not been updated: %2$s', 'skladlink-for-1c' ), $name, $result->get_error_message() ) ) );
		}
		$this->terms[ $id ] = get_term( $id, 'product_cat' );
	}

	/** Products and subcategories of a deleted category move to its parent. */
	private function delete( int $id, int $parent ): void {
		foreach ( $this->terms as $term ) {
			if ( (int) $term->parent === $id ) {
				$this->update( $term->term_id, $term->name, $parent );
			}
		}

		foreach ( (array) get_objects_in_term( $id, 'product_cat' ) as $product_id ) {
			if ( $parent > 0 ) {
				wp_add_object_terms( (int) $product_id, $parent, 'product_cat' );
			}
		}

		$result = wp_delete_term( $id, 'product_cat' );
		if ( is_wp_error( $result ) ) {
			/* translators: 1: category ID, 2: error */
			throw new RuntimeException( esc_html( sprintf( __( 'The category %1$d has not been deleted: %2$s', 'skladlink-for-1c' ), $id, $result->get_error_message() ) ) );
		}
		unset( $this->terms[ $id ] );
		$this->map = array_filter( $this->map, static fn( int $term_id ): bool => $term_id !== $id );
	}

	/** «Порядок» from the 1C group card, 0 when it is not set. */
	private static function order( DOMElement $group ): int {
		// 1C separates thousands with spaces, including non-breaking ones.
		$order = (string) preg_replace( '/[\s\x{00A0}\x{202F}]+/u', '', Xml::text( $group, 'Порядок' ) );

		return ctype_digit( $order ) ? (int) $order : 0;
	}

	private function save_map(): void {
		if ( $this->map_changed ) {
			update_option( self::MAP_OPTION, $this->map, false );
			$this->map_changed = false;
		}
	}
}
