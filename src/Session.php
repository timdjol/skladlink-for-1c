<?php

namespace Skladlink;

use RuntimeException;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Files and progress of one exchange. 1C may run several at once, so each has its own directory.
 */
final class Session {
	public const COOKIE = 'skladlink';

	private const MAX_IDLE  = 2 * HOUR_IN_SECONDS;
	private const ARCHIVES  = '/^[\w-]+\.zip\z/';
	private const DOCUMENTS = '/^(?:import|offers|prices|rests|contragents|references|goods|units|storages|priceLists)[\w-]*\.xml\z/';
	private const IMAGES    = '~^import_files/(?:[\w-]+/)*[\w-][\w.-]*\.(?:jpe?g|png|gif|webp|bmp)\z~i';

	private string $directory;

	public function __construct( string $id ) {
		// A client without cookies works in one shared directory. Its name is secret too:
		// nginx ignores .htaccess.
		$id              = preg_match( '/^[a-f0-9]{32}\z/', $id ) ? $id : wp_hash( 'skladlink-shared' );
		$this->directory = Files::root() . '/' . $id;
	}

	public static function generate_id(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/** Start from an empty directory and drop the ones left by old exchanges. */
	public function start(): void {
		foreach ( glob( $this->directory . '/*.xml' ) ?: array() as $path ) {
			$this->save_progress( basename( $path ), null );
		}
		Files::delete( $this->directory );
		$this->create();

		foreach ( glob( Files::root() . '/*', GLOB_ONLYDIR ) ?: array() as $directory ) {
			if ( $directory !== $this->directory && (int) @filemtime( $directory ) < time() - self::MAX_IDLE ) {
				Files::delete( $directory );
			}
		}
	}

	/** 1C sends a big file in several requests, each one continues the file. */
	public function receive( string $name ): void {
		if ( preg_match( self::IMAGES, $name ) ) {
			wp_mkdir_p( dirname( "$this->directory/$name" ) );
		} elseif ( ! preg_match( self::ARCHIVES, $name ) && ! preg_match( self::DOCUMENTS, $name ) ) {
			throw new RuntimeException( esc_html( self::unexpected( $name ) ) );
		}

		$this->create();
		// phpcs:disable WordPress.WP.AlternativeFunctions -- WP_Filesystem cannot append a stream, and a file may not fit into the memory.
		$source = fopen( 'php://input', 'rb' );
		$target = fopen( "$this->directory/$name", 'ab' );
		if ( ! $source || ! $target || false === stream_copy_to_stream( $source, $target ) || ! fclose( $target ) ) {
			/* translators: %s: file name */
			throw new RuntimeException( esc_html( sprintf( __( 'Could not save the file %s.', 'skladlink-for-1c' ), $name ) ) );
		}
		// phpcs:enable
	}

	public function document( string $name ): string {
		if ( ! preg_match( self::DOCUMENTS, $name ) ) {
			throw new RuntimeException( esc_html( self::unexpected( $name ) ) );
		}

		return "$this->directory/$name";
	}

	/** Path of an image from 1C, or an empty string when it has not come. */
	public function image( string $name ): string {
		$path = "$this->directory/$name";

		return preg_match( self::IMAGES, $name ) && is_file( $path ) ? $path : '';
	}

	/** Unpack received archives. Only exchange documents and images are taken out of them. */
	public function unpack(): void {
		foreach ( glob( $this->directory . '/*.zip' ) ?: array() as $path ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				/* translators: %s: file name */
				throw new RuntimeException( esc_html( sprintf( __( 'The archive %s is damaged.', 'skladlink-for-1c' ), basename( $path ) ) ) );
			}

			$names = array();
			for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
				$name = (string) $zip->getNameIndex( $i );
				if ( preg_match( self::DOCUMENTS, $name ) || preg_match( self::IMAGES, $name ) ) {
					$names[] = $name;
				}
			}

			$extracted = ! $names || $zip->extractTo( $this->directory, $names );
			$zip->close();
			if ( ! $extracted ) {
				/* translators: %s: file name */
				throw new RuntimeException( esc_html( sprintf( __( 'Could not unpack the archive %s.', 'skladlink-for-1c' ), basename( $path ) ) ) );
			}
			wp_delete_file( $path );
		}
	}

	/**
	 * Progress of importing a file, kept between requests.
	 *
	 * @return array<string, int|float>
	 */
	public function progress( string $name ): array {
		return (array) ( get_transient( $this->progress_key( $name ) ) ?: array() );
	}

	public function save_progress( string $name, ?array $progress ): void {
		if ( null === $progress ) {
			delete_transient( $this->progress_key( $name ) );
		} else {
			set_transient( $this->progress_key( $name ), $progress, self::MAX_IDLE );
		}
	}

	private function progress_key( string $name ): string {
		return 'skladlink_' . md5( "$this->directory/$name" );
	}

	private function create(): void {
		if ( ! Files::create( $this->directory ) ) {
			throw new RuntimeException( esc_html__( 'Could not create the exchange directory in uploads.', 'skladlink-for-1c' ) );
		}
	}

	private static function unexpected( string $name ): string {
		/* translators: %s: file name */
		return sprintf( __( 'Unexpected file name: %s', 'skladlink-for-1c' ), $name );
	}
}
