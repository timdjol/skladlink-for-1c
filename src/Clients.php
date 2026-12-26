<?php

namespace Skladlink;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Who the client of an order is for 1C.
 */
final class Clients {
	private const ID_META = '_skladlink_client';

	/**
	 * @return array<string, string>
	 */
	public function describe( WC_Order $order ): array {
		$person  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$company = trim( $order->get_billing_company() );
		/* translators: %d: order ID */
		$name = $company ?: $person ?: $order->get_billing_email() ?: $order->get_billing_phone() ?: sprintf( __( 'Client of the order %d', 'skladlink-for-1c' ), $order->get_id() );

		$address = array(
			$order->get_billing_postcode(),
			WC()->countries->get_countries()[ $order->get_billing_country() ] ?? '',
			$order->get_billing_state(),
			$order->get_billing_city(),
			$order->get_billing_address_1(),
			$order->get_billing_address_2(),
		);

		return array(
			'id'         => 'WC-' . $this->code( $order ),
			'name'       => $name,
			'first_name' => $order->get_billing_first_name() ?: $name,
			'last_name'  => $order->get_billing_last_name(),
			'address'    => implode( ', ', array_filter( array_map( 'trim', $address ), 'strlen' ) ),
			'email'      => $order->get_billing_email(),
			'phone'      => $order->get_billing_phone(),
		);
	}

	public function is_company( WC_Order $order ): bool {
		/**
		 * Whether the client of the order is a company.
		 *
		 * @param bool     $is_company True when the company field is filled in.
		 * @param WC_Order $order
		 */
		return (bool) apply_filters( 'skladlink_is_company', '' !== trim( $order->get_billing_company() ), $order );
	}

	/**
	 * One client has one code: by the account, then by the email, then by the phone. It is kept
	 * in the order, so that a changed order stays with its client in 1C. The caller saves the order.
	 */
	private function code( WC_Order $order ): string {
		$code = (string) $order->get_meta( self::ID_META );
		if ( '' !== $code ) {
			return $code;
		}

		$email  = strtolower( trim( $order->get_billing_email() ) );
		$phone  = (string) preg_replace( '/\D+/', '', $order->get_billing_phone() );
		// A guest may have an account with the same email.
		$user   = $order->get_customer_id() ?: ( '' !== $email ? (int) email_exists( $email ) : 0 );
		$code   = 'o-' . $order->get_id();
		if ( $user ) {
			$code = (string) $user;
		} elseif ( '' !== $email || '' !== $phone ) {
			$code = 'g-' . md5( '' !== $email ? $email : $phone );
		}
		$order->update_meta_data( self::ID_META, $code );

		return $code;
	}
}
