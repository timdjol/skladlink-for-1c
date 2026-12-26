<?php

namespace Skladlink;

use DOMDocument;
use DOMElement;
use Generator;
use RuntimeException;
use XMLReader;

defined( 'ABSPATH' ) || exit;

/**
 * Streams the files of 1C, keeping one element in memory at a time.
 */
final class Feed {
	public const GROUPS      = 'groups';
	public const PRICE_TYPES = 'price_types';
	public const PRODUCT     = 'product';
	public const OFFER       = 'offer';

	/** Element name and depth in the file => kind. */
	private const ELEMENTS = array(
		'Группы/2'      => self::GROUPS,
		'ТипыЦен/2'     => self::PRICE_TYPES,
		'Товар/3'       => self::PRODUCT,
		'Предложение/3' => self::OFFER,
	);

	public function __construct( private string $path ) {}

	/**
	 * @param int $skip Products or offers already processed by the previous requests.
	 *
	 * @return Generator<int, array{string, DOMElement}>
	 */
	public function read( int $skip = 0 ): Generator {
		if ( ! is_file( $this->path ) ) {
			/* translators: %s: file name */
			throw new RuntimeException( esc_html( sprintf( __( 'The file %s has not been received.', 'skladlink-for-1c' ), basename( $this->path ) ) ) );
		}

		$previous = libxml_use_internal_errors( true );
		libxml_clear_errors();

		$reader = new XMLReader();
		$reader->open( $this->path, null, LIBXML_NONET | LIBXML_COMPACT );

		try {
			$more = $reader->read();
			while ( $more ) {
				$kind = XMLReader::ELEMENT === $reader->nodeType
					? self::ELEMENTS[ $reader->localName . '/' . $reader->depth ] ?? null
					: null;
				if ( null === $kind ) {
					$more = $reader->read();
					continue;
				}

				$is_item = self::PRODUCT === $kind || self::OFFER === $kind;
				if ( $is_item && $skip > 0 ) {
					--$skip;
				} else {
					$node = @$reader->expand( new DOMDocument() ); // The error is reported below.
					if ( $node instanceof DOMElement ) {
						yield array( $kind, $node );
					}
				}
				$more = $reader->next();
			}

			// A truncated file must not look like a finished one.
			$error = libxml_get_last_error();
			if ( $error && $error->level >= LIBXML_ERR_ERROR ) {
				/* translators: 1: file name, 2: line number, 3: error */
				$message = __( 'The file %1$s is damaged, line %2$d: %3$s', 'skladlink-for-1c' );
				throw new RuntimeException( esc_html( sprintf( $message, basename( $this->path ), $error->line, trim( $error->message ) ) ) );
			}
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}
}
