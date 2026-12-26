<?php

namespace Skladlink;

use RuntimeException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Answers 1C at /1c-exchange.
 */
final class Endpoint {
	private const PATH  = '/1c-exchange';
	private const BATCH = 50;

	/** 1C repeats the request while the answer is «progress», so no request has to be long. */
	private const TIME_LIMIT = 20;

	private const LOCK_TIMEOUT = 20;
	private const MAX_CHUNK    = 20 * MB_IN_BYTES;

	private float $started;

	public function __construct( private Orders $orders, private OrderQueue $queue ) {}

	public static function url(): string {
		return home_url( self::PATH );
	}

	public function register(): void {
		$path = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), PHP_URL_PATH );
		if ( is_string( $path ) && untrailingslashit( $path ) === wp_parse_url( self::url(), PHP_URL_PATH ) ) {
			add_action( 'wp_loaded', array( $this, 'answer' ), PHP_INT_MAX );
		}
	}

	public function answer(): void {
		$this->started = microtime( true );
		ignore_user_abort( true );
		wc_set_time_limit( 0 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );

		try {
			$this->authorize();
			$message = 'sale' === self::parameter( 'type' )
				? $this->run_sale( self::parameter( 'mode' ) )
				: $this->run( self::parameter( 'mode' ), self::parameter( 'filename' ) );
		} catch ( Throwable $e ) {
			Report::error( $e->getMessage() );
			$message = "failure\n" . ( $e instanceof RuntimeException ? html_entity_decode( $e->getMessage(), ENT_QUOTES, 'UTF-8' ) : __( 'An internal error of the site, see the WooCommerce logs.', 'skladlink-for-1c' ) );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput -- not HTML: the content type is text/plain, or text/xml built with XMLWriter.
		exit( $message );
	}

	private function run( string $mode, string $name ): string {
		if ( 'checkauth' === $mode ) {
			return "success\n" . Session::COOKIE . "\n" . Session::generate_id();
		}

		$session = new Session( sanitize_key( wp_unslash( $_COOKIE[ Session::COOKIE ] ?? '' ) ) );

		switch ( $mode ) {
			case 'init':
				$session->start();

				return $this->limits();

			case 'file':
				$session->receive( $name );

				return 'success';

			case 'import':
				return $this->import( $session, $name ) ? 'success' : 'progress';
		}

		/* translators: %s: value of the parameter «mode» */
		throw new RuntimeException( esc_html( sprintf( __( 'Unknown command: %s', 'skladlink-for-1c' ), $mode ) ) );
	}

	/**
	 * Files with orders from 1C are accepted and not used: orders are changed on the site only.
	 */
	private function run_sale( string $mode ): string {
		switch ( $mode ) {
			case 'checkauth':
				return "success\n" . Session::COOKIE . "\n" . Session::generate_id();

			case 'init':
				return $this->limits();

			case 'query':
				// Two answers at once would give 1C the same orders twice.
				if ( ! $this->lock( 'skladlink_orders' ) ) {
					throw new RuntimeException( esc_html__( 'The orders are being sent to another request.', 'skladlink-for-1c' ) );
				}
				$answer = $this->orders->export();
				header( 'Content-Type: text/xml; charset=UTF-8' );

				return $answer;

			case 'success':
				$confirmed = $this->queue->confirm();
				if ( $confirmed ) {
					Report::add( Report::ORDERS, array( 'items' => count( $confirmed ), 'orders' => implode( ', ', $confirmed ) ) );
				}

				return 'success';

			case 'file':
			case 'import':
				return 'success';
		}

		/* translators: %s: value of the parameter «mode» */
		throw new RuntimeException( esc_html( sprintf( __( 'Unknown command: %s', 'skladlink-for-1c' ), $mode ) ) );
	}

	private function lock( string $name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- MySQL releases the lock when the request ends.
		return '0' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', DB_NAME . $wpdb->prefix . $name, self::LOCK_TIMEOUT ) );
	}

	/**
	 * @return bool False when 1C has to repeat the request.
	 */
	private function import( Session $session, string $name ): bool {
		$path = $session->document( $name );
		if ( ! preg_match( '/^(?:import|offers|prices|rests)/', $name ) ) {
			// 1C stops the whole exchange on a failure, so the file is accepted, but not silently.
			/* translators: %s: file name */
			Report::error( sprintf( __( '1C has sent the file %s, files of this kind are not imported.', 'skladlink-for-1c' ), $name ) );

			return true;
		}

		if ( ! $this->lock( 'skladlink_import' ) ) {
			return false;
		}

		wp_defer_term_counting( true );
		$progress = $session->progress( $name ) + array_fill_keys( Report::COUNTERS, 0 ) + array( 'seconds' => 0 );
		try {
			$session->unpack();
			$finished = $this->import_items( $session, $path, $progress );
		} finally {
			wp_defer_term_counting( false );
		}

		$progress['seconds'] += round( microtime( true ) - $this->started, 1 );
		$session->save_progress( $name, $finished ? null : $progress );

		if ( $finished ) {
			Report::add( $name, $progress );
		}

		return $finished;
	}

	/**
	 * @param array<string, int|float> $progress
	 */
	private function import_items( Session $session, string $path, array &$progress ): bool {
		$categories = new Categories();
		$images     = new Images( $session );
		$locator    = new Locator();
		$importers  = array(
			Feed::PRODUCT => new Products( $locator, $categories, $images ),
			Feed::OFFER   => new Offers( $locator, new Variations( $locator ) ),
		);
		$name  = basename( $path );
		$batch = array();
		$kind  = '';

		$flush = function () use ( &$batch, &$kind, &$progress, $importers, $images, $session, $name ): bool {
			$done = ! $batch || $this->import_batch( $importers[ $kind ], $batch, $progress );
			$progress['images'] += $images->uploaded;
			$images->uploaded    = 0;
			$batch               = array();
			$session->save_progress( $name, $progress );
			wp_cache_flush_runtime();

			return $done;
		};

		foreach ( ( new Feed( $path ) )->read( (int) $progress['items'] ) as list( $element_kind, $node ) ) {
			if ( Feed::GROUPS === $element_kind ) {
				if ( 0 === $progress['items'] ) {
					$categories->sync( $node );
				}
				continue;
			}
			if ( Feed::PRICE_TYPES === $element_kind ) {
				Offers::read_price_types( $node );
				continue;
			}

			$kind    = $element_kind;
			$batch[] = $importers[ $kind ]->parse( $node );
			if ( count( $batch ) >= self::BATCH && ( ! $flush() || $this->is_time_up() ) ) {
				return false;
			}
		}

		return $flush();
	}

	/**
	 * @param Products|Offers                  $importer
	 * @param array<int, array<string, mixed>> $batch
	 * @param array<string, int|float>         $progress
	 *
	 * @return bool False when the time is up before the end of the batch.
	 */
	private function import_batch( $importer, array $batch, array &$progress ): bool {
		$importer->prime( $batch );
		$left = count( $batch );
		foreach ( $batch as $data ) {
			try {
				++$progress[ $importer->import( $data ) ];
			} catch ( Throwable $e ) {
				++$progress['errors'];
				Report::error( "{$data['name']} ({$data['guid']}): " . $e->getMessage() );
			}
			++$progress['items'];

			if ( --$left && $this->is_time_up() ) {
				return false;
			}
		}

		return true;
	}

	private function is_time_up(): bool {
		return microtime( true ) - $this->started >= self::TIME_LIMIT;
	}

	private function authorize(): void {
		list( $username, $password ) = self::credentials();
		$hash = (string) Settings::get( 'password_hash' );
		if ( '' === $hash || ! hash_equals( (string) Settings::get( 'username' ), $username ) || ! wp_check_password( $password, $hash ) ) {
			throw new RuntimeException( esc_html__( 'Wrong username or password of the exchange.', 'skladlink-for-1c' ) );
		}
	}

	/**
	 * @return array{string, string}
	 */
	private static function credentials(): array {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- a password must be compared as it is.
		if ( isset( $_SERVER['PHP_AUTH_USER'] ) ) {
			return array( (string) wp_unslash( $_SERVER['PHP_AUTH_USER'] ), (string) wp_unslash( $_SERVER['PHP_AUTH_PW'] ?? '' ) );
		}

		// PHP running as CGI does not parse the header itself.
		$header = (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '' );
		// phpcs:enable
		$decoded = preg_match( '/^Basic\s+(\S+)\z/i', $header, $match ) ? (string) base64_decode( $match[1] ) : '';

		return array_pad( explode( ':', $decoded, 2 ), 2, '' );
	}

	private function limits(): string {
		// 0 means no limit in PHP.
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ) ?: self::MAX_CHUNK;

		return 'zip=' . ( class_exists( 'ZipArchive' ) ? 'yes' : 'no' ) . "\nfile_limit=" . (int) ( min( $limit, self::MAX_CHUNK ) * 0.9 );
	}

	private static function parameter( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- 1C authorizes with a password.
		return sanitize_text_field( wp_unslash( $_GET[ $name ] ?? '' ) );
	}
}
