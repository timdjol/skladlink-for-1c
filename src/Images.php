<?php

namespace Skladlink;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Turns image files from 1C into media library attachments, each file only once.
 */
final class Images {
	/** Md5 of the path in 1C => attachment ID. */
	private const MAP_OPTION = 'skladlink_images';
	private const HASH_META  = '_skladlink_image_hash';

	/** @var array<string, int> */
	private array $map;

	public int $uploaded = 0;

	public function __construct( private Session $session ) {
		$this->map = array_map( 'intval', (array) get_option( self::MAP_OPTION, array() ) );
	}

	/**
	 * @param string[] $names Paths from 1C.
	 */
	public function prime( array $names ): void {
		$ids = array();
		foreach ( $names as $name ) {
			$ids[] = $this->map[ md5( $name ) ] ?? 0;
		}
		_prime_post_caches( array_filter( $ids ), false );
	}

	/** Attachment ID; the image is uploaded when it is new or its content has changed. */
	public function attachment( string $name, string $title ): int {
		$key  = md5( $name );
		$id   = $this->map[ $key ] ?? 0;
		$path = $this->session->image( $name );

		if ( $id && 'attachment' !== get_post_type( $id ) ) {
			$id = 0; // Deleted from the media library.
		}
		if ( '' === $path ) {
			if ( ! $id ) {
				/* translators: %s: file name */
				throw new RuntimeException( esc_html( sprintf( __( '1C has not sent the photo %s.', 'skladlink-for-1c' ), $name ) ) );
			}

			return $id;
		}

		$hash = (string) md5_file( $path );
		if ( $id && get_post_meta( $id, self::HASH_META, true ) === $hash ) {
			return $id;
		}

		$id = $this->upload( $path, $title );
		update_post_meta( $id, self::HASH_META, $hash );
		$this->map[ $key ] = $id;
		update_option( self::MAP_OPTION, $this->map, false );
		++$this->uploaded;

		return $id;
	}

	private function upload( string $path, string $title ): int {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		// WordPress moves the file, but a repeated request may need it again.
		$copy = wp_tempnam( $path );
		copy( $path, $copy );

		$id = media_handle_sideload( array( 'name' => basename( $path ), 'tmp_name' => $copy ), 0, $title );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $copy );
			/* translators: 1: file name, 2: error */
			throw new RuntimeException( esc_html( sprintf( __( 'The photo %1$s has not been uploaded: %2$s', 'skladlink-for-1c' ), basename( $path ), $id->get_error_message() ) ) );
		}

		return $id;
	}
}
