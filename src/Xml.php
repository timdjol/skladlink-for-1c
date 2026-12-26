<?php

namespace Skladlink;

use DOMElement;

defined( 'ABSPATH' ) || exit;

/**
 * Reads CommerceML elements by local name, whatever the namespace of the file.
 */
final class Xml {
	/**
	 * @return DOMElement[]
	 */
	public static function children( ?DOMElement $element, string $name ): array {
		$found = array();
		foreach ( $element ? $element->childNodes : array() as $child ) {
			if ( $child instanceof DOMElement && $child->localName === $name ) {
				$found[] = $child;
			}
		}

		return $found;
	}

	public static function child( ?DOMElement $element, string $name ): ?DOMElement {
		return self::children( $element, $name )[0] ?? null;
	}

	public static function text( ?DOMElement $element, string $name ): string {
		$child = self::child( $element, $name );

		return $child ? trim( $child->textContent ) : '';
	}
}
