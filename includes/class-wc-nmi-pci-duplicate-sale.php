<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recovers a sale that NMI refused as a duplicate of an earlier one.
 *
 * NMI refuses a second sale with the same card, amount and order ID (HTTP 400, E_DUPLICATE "Duplicate order"). That
 * happens when a sale timed out on our side but went through at NMI, and the customer (or WooCommerce Subscriptions)
 * tries again: the customer has been charged, but the order isn't paid. v5 can't search payments, so the order ID is
 * looked up in the Classic Query API (query.php), which takes the same private key. One approved sale (or auth) for
 * the order, with the same amount and currency and not voided or refunded, is returned as a v5 transaction, so the
 * gateway completes the order as if it had just been charged. Otherwise the customer is told the payment may already
 * have gone through, and the merchant is asked to check NMI.
 */
class WC_NMI_PCI_Duplicate_Sale {

	/**
	 * The sale's response, or the earlier approved sale when NMI refused it as a duplicate.
	 *
	 * @param WC_Gateway_NMI $gateway    The gateway that made the request.
	 * @param array|WP_Error $response   nmi_request() result.
	 * @param WC_Order       $order
	 * @param string         $trans_type sale or auth.
	 * @param string|float   $amount     The amount requested.
	 * @return array|WP_Error
	 */
	public static function recover( $gateway, $response, $order, $trans_type, $amount ) {
		if ( ! self::is_duplicate( $response ) ) {
			return $response;
		}

		$order_number = (string) $order->get_order_number();
		$transactions = self::query( $gateway, $order_number );

		if ( is_wp_error( $transactions ) ) {
			$gateway->log( sprintf( 'Error: NMI refused order %s as a duplicate, and the Query API lookup failed: %s', $order_number, $transactions->get_error_message() ) );
			$transactions = array();
		}

		$matches = array();
		foreach ( $transactions as $transaction ) {
			if ( $action = self::get_approved_action( $transaction, $order, $order_number, $trans_type, $amount ) ) {
				$matches[] = array( $transaction, $action );
			}
		}

		// More than one approved sale for the order can't be told apart: leave it to the merchant.
		if ( 1 !== count( $matches ) ) {
			$order->add_order_note( sprintf( __( 'NMI refused this payment as a duplicate of an earlier one for order number %s, and no single approved payment matching it was found. Check this order number in NMI before charging the customer again.', 'wc-nmi' ), $order_number ) );
			$gateway->log( sprintf( 'Info: NMI refused order %1$s as a duplicate; %2$d matching approved payment(s) found.', $order_number, count( $matches ) ) );

			return new WP_Error( 'duplicate_order', __( 'This payment may already have gone through. Please check with the store before trying again.', 'wc-nmi' ), $response->get_error_data() );
		}

		list( $transaction, $action ) = $matches[0];
		$order->add_order_note( sprintf( __( 'NMI refused this payment as a duplicate of an earlier one for this order. The earlier payment (Charge ID: %s) was approved, so it is used for this order.', 'wc-nmi' ), (string) $transaction->transaction_id ) );
		$gateway->log( sprintf( 'Info: NMI refused order %1$s as a duplicate; using the approved payment %2$s.', $order_number, (string) $transaction->transaction_id ) );

		return self::to_v5_transaction( $transaction, $action );
	}

	/**
	 * Whether NMI refused the request as a duplicate order.
	 *
	 * @param array|WP_Error $response
	 * @return bool
	 */
	public static function is_duplicate( $response ) {
		if ( ! is_wp_error( $response ) ) {
			return false;
		}
		$data = $response->get_error_data();
		return is_array( $data ) && 'E_DUPLICATE' === ( $data['error_code'] ?? '' );
	}

	/**
	 * The order's transactions from the Query API.
	 *
	 * @param WC_Gateway_NMI $gateway
	 * @param string         $order_number
	 * @return SimpleXMLElement[]|WP_Error
	 */
	protected static function query( $gateway, $order_number ) {
		$response = wp_remote_request( self::get_query_url( $gateway ), array(
			'method'  => 'POST',
			'timeout' => 45,
			'body'    => array(
				'security_key' => $gateway->private_key,
				'order_id'     => $order_number,
			),
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = trim( (string) wp_remote_retrieve_body( $response ) );

		// Errors such as a bad key come back as HTTP 200 with a plain-text message instead of XML.
		$previous = libxml_use_internal_errors( true );
		$xml      = 0 === strpos( $body, '<' ) ? simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET ) : false;
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( false === $xml || 'nm_response' !== $xml->getName() ) {
			return new WP_Error( 'query_error', substr( trim( strip_tags( $body ) ), 0, 200 ) );
		}

		$transactions = array();
		foreach ( $xml->transaction as $transaction ) {
			$transactions[] = $transaction;
		}
		return $transactions;
	}

	/**
	 * The Query API URL on the host the gateway sends payments to.
	 *
	 * @param WC_Gateway_NMI $gateway
	 * @return string
	 */
	protected static function get_query_url( $gateway ) {
		$payments_url = $gateway->testmode ? $gateway::NMI_REQUEST_URL_SANDBOX : $gateway::NMI_REQUEST_URL_LIVE;

		return apply_filters( 'wc_nmi_query_url', preg_replace( '#v5/payments/?$#', 'query.php', $payments_url ), $gateway );
	}

	/**
	 * The transaction's approved action matching the request, or null.
	 *
	 * @param SimpleXMLElement $transaction
	 * @param WC_Order         $order
	 * @param string           $order_number
	 * @param string           $trans_type
	 * @param string|float     $amount
	 * @return SimpleXMLElement|null
	 */
	protected static function get_approved_action( $transaction, $order, $order_number, $trans_type, $amount ) {
		if ( (string) $transaction->order_id !== $order_number || strtoupper( (string) $transaction->currency ) !== strtoupper( $order->get_currency() ) ) {
			return null;
		}

		$approved = null;
		foreach ( $transaction->action as $action ) {
			if ( '1' !== (string) $action->success ) {
				continue;
			}
			$type = (string) $action->action_type;

			// The money went back to the customer: the order is still unpaid.
			if ( in_array( $type, array( 'void', 'refund' ), true ) ) {
				return null;
			}

			if ( $type === $trans_type && self::money( $action->amount ) === self::money( $amount ) ) {
				$approved = $action;
			}
		}

		return $approved;
	}

	/**
	 * A Query API transaction as the v5 transaction body the gateways read.
	 *
	 * @param SimpleXMLElement $transaction
	 * @param SimpleXMLElement $action
	 * @return array
	 */
	protected static function to_v5_transaction( $transaction, $action ) {
		$payment_details = array_filter( array(
			'card_number'   => (string) $transaction->cc_number,
			'card_exp'      => (string) $transaction->cc_exp,
			'card_type'     => (string) $transaction->cc_type,
			'card_bin'      => (string) $transaction->cc_bin,
			'check_account' => (string) $transaction->check_account,
			'sec_code'      => (string) $transaction->sec_code,
		), 'strlen' );

		return array_filter( array(
			'object'            => 'transaction',
			'id'                => (string) $transaction->transaction_id,
			'type'              => (string) $transaction->transaction_type,
			'amount'            => (string) $action->amount,
			'currency'          => (string) $transaction->currency,
			'auth_code'         => (string) $transaction->authorization_code,
			'avs_response'      => (string) $transaction->avs_response,
			'cvv_response'      => (string) $transaction->csc_response,
			'customer_vault_id' => (string) $transaction->customerid,
			'response'          => '1',
			'response_text'     => (string) $action->response_text,
			'response_code'     => (string) $action->response_code,
			'payment_details'   => $payment_details,
		), function ( $value ) {
			return is_array( $value ) || '' !== $value;
		} ) + array(
			// Read by the gateways' order notes, so always present.
			'auth_code'    => '',
			'avs_response' => '',
			'cvv_response' => '',
		);
	}

	/**
	 * An amount with two decimals, for comparing.
	 *
	 * @param mixed $amount
	 * @return string
	 */
	protected static function money( $amount ) {
		return number_format( (float) (string) $amount, 2, '.', '' );
	}
}
