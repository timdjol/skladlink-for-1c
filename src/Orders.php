<?php

namespace Skladlink;

use Throwable;
use WC_Order;
use XMLWriter;

defined( 'ABSPATH' ) || exit;

/**
 * Orders for 1C in CommerceML.
 */
final class Orders {
	private const CURRENCIES     = array( 'KGS' => 'сом', 'RUB' => 'руб', 'UAH' => 'грн' );
	private const FINAL_STATUSES = array( 'cancelled', 'refunded', 'failed' );

	public function __construct( private OrderQueue $queue, private Clients $clients ) {}

	public function export(): string {
		$documents = '';
		$sent      = array();
		foreach ( OrderQueue::is_enabled() ? $this->queue->waiting() : array() as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order || ! $order->get_date_created() ) {
				continue;
			}

			try {
				if ( $this->queue->is_for_1c( $order ) ) {
					$documents .= $this->document( $order );
					$sent[]     = $order;
				} else {
					$this->queue->skip( $order );
				}
			} catch ( Throwable $e ) {
				// The order stays in the queue, the others are not held up by it.
				/* translators: 1: order ID, 2: error */
				Report::error( sprintf( __( 'The order %1$d has not been sent to 1C: %2$s', 'skladlink-for-1c' ), $id, $e->getMessage() ) );
			}
		}
		$this->queue->sent( $sent );

		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<КоммерческаяИнформация ВерсияСхемы="2.05" ДатаФормирования="' . wp_date( 'Y-m-d\TH:i:s' ) . '">'
			. $documents . '</КоммерческаяИнформация>';
	}

	private function document( WC_Order $order ): string {
		$as_new  = Settings::get( 'orders_as_new' );
		$date    = $order->get_date_created();
		// The old storage of orders keeps the note with HTML entities.
		$note    = trim( html_entity_decode( $order->get_customer_note(), ENT_QUOTES, 'UTF-8' ) );
		/* translators: %s: order status */
		$status  = sprintf( __( 'Status on the site: %s', 'skladlink-for-1c' ), wc_get_order_status_name( $order->get_status() ) );
		$is_over = $order->has_status( self::FINAL_STATUSES ) ? 'true' : 'false';
		$client  = $this->clients->describe( $order );

		$document = array(
			'Ид'           => $order->get_id(),
			'Номер'        => $order->get_order_number(),
			'Дата'         => $date->date( 'Y-m-d' ),
			'Время'        => $date->date( 'H:i:s' ),
			'ХозОперация'  => 'Заказ товара',
			'Роль'         => 'Продавец',
			'Валюта'       => self::CURRENCIES[ $order->get_currency() ] ?? $order->get_currency(),
			'Сумма'        => $order->get_total(),
			'Комментарий'  => '' !== $note ? "$note\n$status" : $status,
			'Контрагенты'  => array( 'Контрагент' => self::client( $client ) ),
			'Товары'       => array( 'Товар' => array_merge( self::products( $order ), self::services( $order ) ) ),
			'ЗначенияРеквизитов' => self::properties(
				array(
					// With «as new»: some configurations of 1C create a document only for such an order.
					'Заказ оплачен'          => ! $as_new && $order->is_paid() ? 'true' : 'false',
					'Доставка разрешена'     => (float) $order->get_shipping_total() ? 'true' : 'false',
					'Отменен'                => $is_over,
					'Финальный статус'       => $is_over,
					'Статус заказа'          => $as_new ? 'pending' : $order->get_status(),
					'Дата изменения статуса' => (string) $order->get_date_modified(),
					'Метод оплаты'           => $order->get_payment_method_title(),
				)
			),
		);

		/**
		 * The document of an order for 1C: element name => value, a list repeats the element.
		 *
		 * @param array    $document
		 * @param WC_Order $order
		 */
		$document = apply_filters( 'skladlink_order_document', $document, $order );

		$xml = new XMLWriter();
		$xml->openMemory();
		self::write( $xml, 'Документ', $document );

		return $xml->outputMemory();
	}

	private static function client( array $client ): array {
		return array(
			'Ид'                      => $client['id'],
			'Роль'                    => 'Покупатель',
			'Наименование'            => $client['name'],
			'ОфициальноеНаименование' => $client['name'],
			'Имя'                     => $client['first_name'],
			'Фамилия'                 => $client['last_name'],
			'АдресРегистрации'        => array(
				'Представление' => $client['address'],
				'АдресноеПоле'  => array( 'Тип' => 'Улица', 'Значение' => $client['address'] ),
			),
			'Контакты'                => array(
				'Контакт' => array(
					array( 'Тип' => 'Почта', 'Значение' => $client['email'] ),
					array( 'Тип' => 'ТелефонРабочий', 'Значение' => $client['phone'] ),
				),
			),
		);
	}

	private static function products( WC_Order $order ): array {
		$products = array();
		foreach ( $order->get_items() as $item ) {
			// Prices for 1C include taxes, like the total of the order.
			$quantity   = $item->get_quantity();
			$product    = $item->get_product();
			$id         = $item->get_variation_id() ?: $item->get_product_id();
			$products[] = array(
				'Ид'                 => (string) get_post_meta( $id, Locator::GUID_META, true ) ?: "site-$id",
				'Артикул'            => $product ? $product->get_sku() : '',
				'Наименование'       => $item->get_name(),
				'БазоваяЕдиница'     => array( '@Код' => '796', '@НаименованиеПолное' => 'Штука', '@МеждународноеСокращение' => 'PCE', '#' => 'шт' ),
				'Единица'            => 'шт',
				'ЦенаЗаЕдиницу'      => $quantity ? round( ( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() ) / $quantity, 4 ) : 0,
				'Количество'         => $quantity,
				'Сумма'              => self::with_tax( $item ),
				'ЗначенияРеквизитов' => self::properties( array( 'ТипНоменклатуры' => 'Товар' ) ),
			);
		}

		return $products;
	}

	/** Fees and delivery. */
	private static function services( WC_Order $order ): array {
		$services = array();
		foreach ( $order->get_fees() as $fee ) {
			$services[] = self::service( 'ORDER_FEE', $fee->get_name(), self::with_tax( $fee ) );
		}
		foreach ( $order->get_shipping_methods() as $shipping ) {
			$services[] = self::service( 'ORDER_DELIVERY', $shipping->get_method_title(), self::with_tax( $shipping ) );
		}

		return $services;
	}

	private static function service( string $id, string $name, float $total ): array {
		return array(
			'Ид'                 => $id,
			'Артикул'            => '',
			'Наименование'       => $name,
			'БазоваяЕдиница'     => array( '@Код' => '796', '@НаименованиеПолное' => 'Штука', '@МеждународноеСокращение' => 'PCE', '#' => 'шт' ),
			'ЦенаЗаЕдиницу'      => $total,
			'Количество'         => 1,
			'Сумма'              => $total,
			'Единица'            => 'шт',
			'Коэффициент'        => 1,
			'ЗначенияРеквизитов' => self::properties( array( 'ВидНоменклатуры' => 'Услуга', 'ТипНоменклатуры' => 'Услуга' ) ),
		);
	}

	private static function with_tax( $item ): float {
		return round( (float) $item->get_total() + (float) $item->get_total_tax(), wc_get_price_decimals() );
	}

	private static function properties( array $values ): array {
		$properties = array();
		foreach ( $values as $name => $value ) {
			$properties[] = array( 'Наименование' => $name, 'Значение' => $value );
		}

		return array( 'ЗначениеРеквизита' => $properties );
	}

	/**
	 * A list repeats the element, «@» keys are attributes and «#» is the text beside them.
	 *
	 * @param array|scalar $value
	 */
	private static function write( XMLWriter $xml, string $name, $value ): void {
		if ( is_array( $value ) && array_is_list( $value ) ) {
			foreach ( $value as $item ) {
				self::write( $xml, $name, $item );
			}

			return;
		}

		$xml->startElement( $name );
		foreach ( is_array( $value ) ? $value : array( '#' => $value ) as $key => $item ) {
			if ( '#' === $key ) {
				$xml->text( self::clean( (string) $item ) );
			} elseif ( '@' === $key[0] ) {
				$xml->writeAttribute( substr( $key, 1 ), $item );
			} else {
				self::write( $xml, $key, $item );
			}
		}
		$xml->endElement();
	}

	/** One control character typed by a customer would make the whole file unreadable for 1C. */
	private static function clean( string $text ): string {
		return (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+/u', '', wp_check_invalid_utf8( $text, true ) );
	}
}
