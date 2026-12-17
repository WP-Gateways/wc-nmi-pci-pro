<?php
namespace WCNMI\Tests;

use Brain\Monkey\Functions;
use WC_Gateway_NMI;
use WC_NMI_PCI_Duplicate_Sale;
use WCNMI\Tests\Fakes\FakeOrder;
use WP_Error;

/**
 * A sale that timed out on our side may still have gone through at NMI. NMI refuses a second sale with the same card,
 * amount and order ID (HTTP 400, E_DUPLICATE "Duplicate order"), and v5 has no search, so the order is looked up by
 * order ID in the Classic Query API (query.php). An approved, matching sale completes the order as if the sale had
 * just been made; otherwise the customer is told the payment may already have gone through.
 *
 * Response shapes are the ones NMI's sandbox returned on 2026-12-14.
 */
class DuplicateSaleTest extends TestCase {

	private const ORDER_NUMBER = '20091';

	/**
	 * Arguments wc_get_orders() was called with.
	 *
	 * @var array
	 */
	private $order_lookups = array();

	/**
	 * Order IDs wc_get_orders() answers with: orders that already record the transaction.
	 *
	 * @var array
	 */
	private $orders_with_transaction = array();

	protected function setUp(): void {
		parent::setUp();
		$this->order_lookups           = array();
		$this->orders_with_transaction = array();
		Functions\when( 'wc_get_orders' )->alias( function ( $args ) {
			$this->order_lookups[] = $args;
			return $this->orders_with_transaction;
		} );
	}

	private function duplicate(): WP_Error {
		return new WP_Error( 400, 'E_DUPLICATE - Duplicate order', array( 'type' => 'inputError', 'error_code' => 'E_DUPLICATE', 'message' => 'Duplicate order', 'ref_id' => '407320556' ) );
	}

	private function card_gateway( array $properties = array() ): WC_Gateway_NMI {
		return $this->gateway( WC_Gateway_NMI::class, array_merge( array( 'id' => 'nmi', 'testmode' => true, 'private_key' => 'key', 'debugging' => false ), $properties ) );
	}

	private function order(): FakeOrder {
		$order               = new FakeOrder();
		$order->order_number = self::ORDER_NUMBER;
		$order->currency     = 'USD';
		return $order;
	}

	/**
	 * A query.php transaction, as XML. Actions are [ type, success, amount ] (plus a response code).
	 */
	private function transaction( array $fields = array(), array $actions = array( array( 'sale', '1', '10.00' ) ) ): string {
		$fields = array_merge( array(
			'transaction_id'     => '12933150822',
			'transaction_type'   => 'cc',
			'condition'          => 'pendingsettlement',
			'order_id'           => self::ORDER_NUMBER,
			'authorization_code' => '123456',
			'customerid'         => '1145840404',
			'cc_number'          => '4xxxxxxxxxxx1111',
			'cc_exp'             => '1230',
			'avs_response'       => 'Z',
			'csc_response'       => 'M',
			'currency'           => 'USD',
			'cc_bin'             => '411111',
			'cc_type'            => 'Visa',
			'check_account'      => '',
			'sec_code'           => '',
		), $fields );

		$xml = '<transaction>';
		foreach ( $fields as $name => $value ) {
			$xml .= "<$name>" . htmlspecialchars( $value ) . "</$name>";
		}
		foreach ( $actions as $action ) {
			list( $type, $success, $amount ) = $action;
			$code = $action[3] ?? ( '1' === $success ? '100' : '200' );
			$xml .= "<action><amount>$amount</amount><action_type>$type</action_type><date>20261215044950</date><success>$success</success>"
				. '<response_text>' . ( '1' === $success ? 'SUCCESS' : 'DECLINE' ) . "</response_text><response_code>$code</response_code></action>";
		}
		return $xml . '</transaction>';
	}

	private function query_response( string ...$transactions ): array {
		return array( 200, '<?xml version="1.0" encoding="UTF-8"?><nm_response>' . implode( '', $transactions ) . '</nm_response>' );
	}

	private function recover( $gateway, $response, FakeOrder $order, string $trans_type = 'sale', $amount = '10.00', array $request = array() ) {
		return WC_NMI_PCI_Duplicate_Sale::recover( $gateway, $response, $order, $trans_type, array( 'amount' => $amount ) + $request );
	}

	// -----------------------------------------------------------------------
	// Only a duplicate-order refusal is looked up.
	// -----------------------------------------------------------------------

	public function test_other_responses_are_returned_as_they_are(): void {
		$this->fake_nmi();
		$declined = new WP_Error( 'decline_response', 'Your card has been declined.', $this->nmi_transaction( array( 'response' => '2' ) ) );
		$approved = $this->nmi_transaction();

		$this->assertSame( $declined, $this->recover( $this->card_gateway(), $declined, $this->order() ) );
		$this->assertSame( $approved, $this->recover( $this->card_gateway(), $approved, $this->order() ) );
		$this->assertSame( array(), $this->nmi_requests );
	}

	public function test_the_order_number_is_looked_up_in_the_query_api(): void {
		$this->fake_nmi( $this->query_response() );

		$this->recover( $this->card_gateway(), $this->duplicate(), $this->order() );

		$this->assertSame( 'https://sandbox.nmi.com/api/query.php', $this->nmi_requests[0]['url'] );
		$this->assertSame( 'POST', $this->nmi_requests[0]['method'] );
		$body = $this->nmi_requests[0]['body'];
		$this->assertSame( array( 'security_key', 'order_id', 'start_date' ), array_keys( $body ) );
		$this->assertSame( 'key', $body['security_key'] );
		$this->assertSame( self::ORDER_NUMBER, $body['order_id'] );
	}

	public function test_only_the_last_two_days_are_looked_up(): void {
		$this->fake_nmi( $this->query_response() );

		$this->recover( $this->card_gateway(), $this->duplicate(), $this->order() );

		// Another store on the same NMI account, or a reset order number, can have an old sale with this order ID.
		$start = \DateTime::createFromFormat( 'YmdHis', $this->nmi_requests[0]['body']['start_date'], new \DateTimeZone( 'UTC' ) );
		$this->assertEqualsWithDelta( time() - 2 * 86400, $start->getTimestamp(), 60 );
	}

	public function test_a_sale_already_recorded_on_another_order_is_not_used(): void {
		$this->fake_nmi( $this->query_response( $this->transaction() ) );
		$this->orders_with_transaction = array( 58 );
		$order = $this->order();

		$response = $this->recover( $this->card_gateway(), $this->duplicate(), $order );

		$this->assert_may_have_gone_through( $response, $order );
		$this->assertSame( '12933150822', $this->order_lookups[0]['transaction_id'] );
		$this->assertSame( array( $order->get_id() ), $this->order_lookups[0]['exclude'] );
	}

	public function test_live_mode_looks_up_on_the_live_host(): void {
		$this->fake_nmi( $this->query_response() );

		$this->recover( $this->card_gateway( array( 'testmode' => false ) ), $this->duplicate(), $this->order() );

		$this->assertSame( 'https://secure.nmi.com/api/query.php', $this->nmi_requests[0]['url'] );
	}

	// -----------------------------------------------------------------------
	// An approved, matching sale is used.
	// -----------------------------------------------------------------------

	public function test_an_approved_matching_sale_is_returned_as_a_v5_transaction(): void {
		$this->fake_nmi( $this->query_response( $this->transaction() ) );
		$order = $this->order();

		$response = $this->recover( $this->card_gateway(), $this->duplicate(), $order );

		$this->assertIsArray( $response );
		$this->assertSame( 'transaction', $response['object'] );
		$this->assertSame( '12933150822', $response['id'] );
		$this->assertSame( '1', $response['response'] );
		$this->assertSame( '100', $response['response_code'] );
		$this->assertSame( '123456', $response['auth_code'] );
		$this->assertSame( 'Z', $response['avs_response'] );
		$this->assertSame( 'M', $response['cvv_response'] );
		$this->assertSame( '10.00', $response['amount'] );
		// The card details the gateway stores on the order.
		$this->assertSame( array( 'last4' => '1111', 'type' => 'visa' ), $this->card_gateway()->get_card_details_from_response( $response ) );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( '12933150822', $order->notes[0] );
	}

	public function test_an_authorization_is_matched_for_an_auth_request(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array(), array( array( 'auth', '1', '10.00' ) ) ) ) );

		$response = $this->recover( $this->card_gateway(), $this->duplicate(), $this->order(), 'auth' );

		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_amounts_are_compared_as_money(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array(), array( array( 'sale', '1', '10.00' ) ) ) ) );

		$response = $this->recover( $this->card_gateway(), $this->duplicate(), $this->order(), 'sale', 10 );

		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_a_declined_attempt_before_the_approved_sale_is_skipped(): void {
		$this->fake_nmi( $this->query_response(
			$this->transaction( array( 'transaction_id' => '111', 'condition' => 'failed' ), array( array( 'sale', '0', '10.00' ) ) ),
			$this->transaction()
		) );

		$response = $this->recover( $this->card_gateway(), $this->duplicate(), $this->order() );

		$this->assertSame( '12933150822', $response['id'] );
	}

	// -----------------------------------------------------------------------
	// Anything else isn't used: the customer is told the payment may have gone through.
	// -----------------------------------------------------------------------

	public function no_match_provider(): array {
		return array(
			'no transaction'           => array( array() ),
			'declined'                 => array( array( array( array(), array( array( 'sale', '0', '10.00' ) ) ) ) ),
			'another amount'           => array( array( array( array(), array( array( 'sale', '1', '12.00' ) ) ) ) ),
			'another currency'         => array( array( array( array( 'currency' => 'CAD' ), array( array( 'sale', '1', '10.00' ) ) ) ) ),
			'another order'            => array( array( array( array( 'order_id' => '20092' ), array( array( 'sale', '1', '10.00' ) ) ) ) ),
			'an auth for a sale'       => array( array( array( array(), array( array( 'auth', '1', '10.00' ) ) ) ) ),
			'voided'                   => array( array( array( array( 'condition' => 'canceled' ), array( array( 'sale', '1', '10.00' ), array( 'void', '1', '10.00' ) ) ) ) ),
			'refunded'                 => array( array( array( array(), array( array( 'sale', '1', '10.00' ), array( 'refund', '1', '10.00' ) ) ) ) ),
			'two approved sales'       => array( array( array( array(), array( array( 'sale', '1', '10.00' ) ) ), array( array( 'transaction_id' => '222' ), array( array( 'sale', '1', '10.00' ) ) ) ) ),
		);
	}

	/**
	 * @dataProvider no_match_provider
	 */
	public function test_without_one_approved_matching_sale_the_customer_is_told_it_may_have_gone_through( array $transactions ): void {
		$xml = array();
		foreach ( $transactions as $transaction ) {
			$xml[] = $this->transaction( ...$transaction );
		}
		$this->fake_nmi( $this->query_response( ...$xml ) );
		$order = $this->order();

		$response = $this->recover( $this->card_gateway(), $this->duplicate(), $order );

		$this->assert_may_have_gone_through( $response, $order );
	}

	public function test_a_query_transport_error_falls_back_to_the_message(): void {
		$this->fake_nmi( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$order = $this->order();

		$this->assert_may_have_gone_through( $this->recover( $this->card_gateway(), $this->duplicate(), $order ), $order );
	}

	public function test_a_query_api_error_falls_back_to_the_message(): void {
		// A bad key is still HTTP 200, with a plain-text error instead of XML.
		$this->fake_nmi( array( 200, "\n\n\tSpecified API key not found REFID:407316787" ) );
		$order = $this->order();

		$this->assert_may_have_gone_through( $this->recover( $this->card_gateway(), $this->duplicate(), $order ), $order );
	}

	private function assert_may_have_gone_through( $response, FakeOrder $order ): void {
		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'duplicate_order', $response->get_error_code() );
		$this->assertStringContainsString( 'may already have gone through', $response->get_error_message() );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( self::ORDER_NUMBER, $order->notes[0], 'The merchant is told which order number to look up in NMI.' );
	}

	// -----------------------------------------------------------------------
	// A charge with no clear answer flags the order; the next charge for it looks the order up first.
	// -----------------------------------------------------------------------

	public function unclear_outcome_provider(): array {
		return array(
			'timeout'              => array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ),
			'server error'         => array( new WP_Error( 502, '502 - There was an error with the gateway response.' ) ),
			'unreadable reply'     => array( new WP_Error( 'invalid_response', 'There was an error with the gateway response.' ) ),
			'processor comms'      => array( new WP_Error( 'error_response', 'Communication error', array( 'response' => '3', 'response_code' => '420' ) ) ),
			'processor duplicate'  => array( new WP_Error( 'error_response', 'Duplicate transaction at processor', array( 'response' => '3', 'response_code' => '430' ) ) ),
			'HTTP request timeout' => array( new WP_Error( 408, '408 - There was an error with the gateway response.' ) ),
			'HTTP conflict'        => array( new WP_Error( 409, '409 - There was an error with the gateway response.' ) ),
		);
	}

	/**
	 * @dataProvider unclear_outcome_provider
	 */
	public function test_a_charge_without_a_clear_answer_flags_the_order( WP_Error $error ): void {
		$this->fake_nmi();
		$order = $this->order();

		$this->recover( $this->card_gateway(), $error, $order );

		$this->assertNotEmpty( $order->saved_meta['_nmi_unconfirmed_charge'] ?? '' );
	}

	public function test_an_unconfirmed_duplicate_flags_the_order(): void {
		$this->fake_nmi( $this->query_response() );
		$order = $this->order();

		$this->recover( $this->card_gateway(), $this->duplicate(), $order );

		$this->assertNotEmpty( $order->saved_meta['_nmi_unconfirmed_charge'] ?? '' );
	}

	public function clear_outcome_provider(): array {
		return array(
			'decline'            => array( new WP_Error( 'decline_response', 'Your card has been declined.', array( 'response' => '2', 'response_code' => '200' ) ) ),
			'gateway reject'     => array( new WP_Error( 'error_response', 'Rejected', array( 'response' => '3', 'response_code' => '300' ) ) ),
			'invalid data'       => array( new WP_Error( 'error_response', 'Invalid transaction information', array( 'response' => '3', 'response_code' => '441' ) ) ),
			'rejected request'   => array( new WP_Error( 400, 'E_INVALID - Invalid customer vault' ) ),
		);
	}

	/**
	 * @dataProvider clear_outcome_provider
	 */
	public function test_a_clear_answer_clears_the_flag( $response ): void {
		$this->fake_nmi();
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$this->recover( $this->card_gateway(), $response, $order );

		$this->assertArrayNotHasKey( '_nmi_unconfirmed_charge', $order->saved_meta );
	}

	public function test_an_unflagged_order_is_charged_without_a_lookup_and_flagged_before_the_charge(): void {
		$this->fake_nmi();
		$order = $this->order();

		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) ) );
		$this->assertSame( array(), $this->nmi_requests );
		// Saved before the sale is sent: a request cut off before its reply (a killed PHP worker) stays flagged.
		$this->assertNotEmpty( $order->saved_meta['_nmi_unconfirmed_charge'] ?? '' );
	}

	public function test_a_paid_charge_unflags_the_order_when_the_payment_is_saved(): void {
		$this->fake_nmi();
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time();
		$order->saved_meta['_nmi_unconfirmed_charge'] = $order->meta['_nmi_unconfirmed_charge'];

		$this->recover( $this->card_gateway(), $this->nmi_transaction(), $order );

		$this->assertSame( '', (string) $order->get_meta( '_nmi_unconfirmed_charge' ) );
		$this->assertArrayHasKey( '_nmi_unconfirmed_charge', $order->saved_meta, 'Saved together with the charge ID by the caller, not before.' );
	}

	public function unusable_success_provider(): array {
		return array(
			'no ID'               => array( array( 'object' => 'transaction', 'response' => '1' ) ),
			'not a transaction'   => array( array( 'object' => 'customer', 'id' => '5' ) ),
			'not approved'        => array( array( 'object' => 'transaction', 'id' => '5', 'response' => '0' ) ),
		);
	}

	/**
	 * @dataProvider unusable_success_provider
	 */
	public function test_a_success_reply_that_cannot_be_used_keeps_the_order_flagged( array $response ): void {
		$this->fake_nmi();
		$order = $this->order();

		$this->recover( $this->card_gateway(), $response, $order );

		$this->assertNotEmpty( $order->saved_meta['_nmi_unconfirmed_charge'] ?? '' );
	}

	public function test_a_flagged_order_uses_the_earlier_approved_sale_instead_of_charging(): void {
		$this->fake_nmi( $this->query_response( $this->transaction() ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 12 * 3600;

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( '12933150822', $response['id'] );
		$this->assertArrayNotHasKey( '_nmi_unconfirmed_charge', $order->saved_meta );
		$this->assertStringContainsString( '12933150822', end( $order->notes ) );
	}

	public function test_a_flagged_order_is_looked_up_from_a_day_before_the_unclear_attempt(): void {
		$this->fake_nmi( $this->query_response() );
		$order   = $this->order();
		$flagged = time() - 5 * 86400;
		$order->meta['_nmi_unconfirmed_charge'] = $flagged;

		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$start = \DateTime::createFromFormat( 'YmdHis', $this->nmi_requests[0]['body']['start_date'], new \DateTimeZone( 'UTC' ) );
		$this->assertEqualsWithDelta( $flagged - 86400, $start->getTimestamp(), 60 );
	}

	public function test_a_flagged_order_with_no_earlier_sale_is_charged_and_stays_flagged_until_paid(): void {
		$this->fake_nmi( $this->query_response() );
		$order   = $this->order();
		$flagged = time() - 3600;
		$order->meta['_nmi_unconfirmed_charge'] = $flagged;

		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) ) );
		$this->assertSame( $flagged, $order->get_meta( '_nmi_unconfirmed_charge' ), 'The first unclear attempt keeps setting the lookup window.' );
	}

	public function test_a_flagged_order_whose_earlier_sale_was_voided_is_charged(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array(), array( array( 'sale', '1', '10.00' ), array( 'void', '1', '10.00' ) ) ) ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) ) );
	}

	/**
	 * An earlier sale still standing that isn't an exact match: the customer may already have paid.
	 */
	public function standing_other_sale_provider(): array {
		return array(
			'another amount'   => array( array(), array( array( 'sale', '1', '12.00' ) ), array() ),
			'an auth'          => array( array(), array( array( 'auth', '1', '10.00' ) ), array() ),
			'another currency' => array( array( 'currency' => 'CAD' ), array( array( 'sale', '1', '10.00' ) ), array() ),
		);
	}

	/**
	 * @dataProvider standing_other_sale_provider
	 */
	public function test_a_flagged_order_with_another_standing_sale_is_not_charged( array $fields, array $actions, array $request ): void {
		$this->fake_nmi( $this->query_response( $this->transaction( $fields, $actions ) ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) + $request );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'unconfirmed_charge', $response->get_error_code() );
	}

	public function test_a_flagged_order_with_an_exact_and_another_standing_sale_is_not_charged(): void {
		$this->fake_nmi( $this->query_response( $this->transaction(), $this->transaction( array( 'transaction_id' => '222' ), array( array( 'sale', '1', '12.00' ) ) ) ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( 'unconfirmed_charge', $response->get_error_code() );
	}

	public function test_a_sale_for_another_customers_email_is_ignored(): void {
		// Another store on the same NMI account can use the same order number.
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'email' => 'someone@else.test' ) ) ) );
		$order = $this->order();
		$order->address['billing_email'] = 'buyer@example.test';
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) ) );
	}

	public function test_a_duplicate_is_not_recovered_from_another_customers_sale(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'email' => 'someone@else.test' ) ) ) );
		$order = $this->order();
		$order->address['billing_email'] = 'buyer@example.test';

		$this->assert_may_have_gone_through( $this->recover( $this->card_gateway(), $this->duplicate(), $order ), $order );
	}

	public function test_a_sale_with_the_same_email_in_another_case_is_used(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'email' => 'Buyer@Example.test' ) ) ) );
		$order = $this->order();
		$order->address['billing_email'] = 'buyer@example.test';

		$this->assertSame( '12933150822', $this->recover( $this->card_gateway(), $this->duplicate(), $order )['id'] );
	}

	public function test_a_partly_refunded_earlier_sale_blocks_another_charge(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array(), array( array( 'sale', '1', '100.00' ), array( 'refund', '1', '40.00' ) ) ) ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '100.00' ) );

		$this->assertSame( 'unconfirmed_charge', $response->get_error_code(), 'Part of the first payment is still held.' );
	}

	public function test_a_fully_refunded_earlier_sale_lets_the_charge_go_ahead(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array(), array( array( 'sale', '1', '100.00' ), array( 'refund', '1', '60.00' ), array( 'refund', '1', '40.00' ) ) ) ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '100.00' ) ) );
	}

	public function test_a_partly_refunded_sale_is_not_used_to_recover_a_duplicate(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array(), array( array( 'sale', '1', '10.00' ), array( 'refund', '1', '4.00' ) ) ) ) );
		$order = $this->order();

		$this->assert_may_have_gone_through( $this->recover( $this->card_gateway(), $this->duplicate(), $order ), $order );
	}

	public function test_an_earlier_echeck_sale_is_not_used_for_a_card_payment(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'transaction_type' => 'ck', 'cc_number' => '', 'check_account' => 'xxxxxx5' ) ) ) );
		$order = $this->order();

		$this->assert_may_have_gone_through( $this->recover( $this->card_gateway(), $this->duplicate(), $order ), $order );
	}

	public function test_the_email_of_the_unclear_attempt_is_kept_for_the_lookup(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'email' => 'old@example.test' ) ) ) );
		$order = $this->order();
		$order->address['billing_email'] = 'old@example.test';
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );
		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->timed_out(), $order, 'sale', array( 'amount' => '10.00' ) );

		// The merchant corrects the billing email before the retry.
		$order->address['billing_email'] = 'new@example.test';
		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( '12933150822', $response['id'], "The earlier sale was made with the attempt's email, so it is still this order's." );
	}

	public function test_every_email_a_charge_was_sent_with_is_kept_for_the_lookup(): void {
		$order = $this->order();
		$order->address['billing_email'] = 'first@example.test';
		$this->fake_nmi();
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );
		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->timed_out(), $order, 'sale', array( 'amount' => '10.00' ) );

		// The first attempt went nowhere; the order is charged again with a corrected email, and that attempt is unclear too.
		$order->address['billing_email'] = 'second@example.test';
		$this->fake_nmi( $this->query_response() );
		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) ) );
		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->timed_out(), $order, 'sale', array( 'amount' => '10.00' ) );

		// The email is edited again before the next try: the second attempt's sale is still this order's.
		$order->address['billing_email'] = 'third@example.test';
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'email' => 'second@example.test' ) ) ) );
		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_a_flagged_order_whose_lookup_fails_is_not_charged(): void {
		$this->fake_nmi( array( 200, 'Specified API key not found' ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'unconfirmed_charge', $response->get_error_code() );
		$this->assertNotEmpty( $order->get_meta( '_nmi_unconfirmed_charge' ), 'The order stays flagged.' );
		$this->assertStringContainsString( self::ORDER_NUMBER, end( $order->notes ) );
	}

	// -----------------------------------------------------------------------
	// Checkout end to end.
	// -----------------------------------------------------------------------

	private function checkout( array $responses, int $flagged = 0 ): array {
		$order               = $this->order();
		if ( $flagged ) {
			$order->meta['_nmi_unconfirmed_charge'] = $flagged;
		}
		$order->total        = '10.00';
		$order->address      = array( 'billing_first_name' => 'Jane', 'billing_last_name' => 'Buyer', 'billing_email' => 'jane@example.com' );
		$notices             = array();
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Shop' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
		Functions\when( 'wc_price' )->returnArg();
		Functions\when( 'wc_reduce_stock_levels' )->justReturn( null );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'wc_add_notice' )->alias( function ( $message ) use ( &$notices ) {
			$notices[] = $message;
		} );
		Functions\when( 'WC' )->justReturn( (object) array( 'cart' => new class() {
			public function empty_cart() {}
		} ) );
		$_POST['nmi_js_response'] = json_encode( array( 'token' => 'tok_123', 'card' => array( 'number' => '411111******1111', 'type' => 'visa' ) ) );
		$this->fake_nmi( ...$responses );

		$gateway = $this->card_gateway( array( 'legacy_auth' => false, 'capture' => true, 'line_items' => false, 'customer_receipt' => true, 'allowed_card_types' => array( 'visa' ) ) );
		$result  = $gateway->process_payment( $order->get_id() );

		return array( $result, $order, $notices );
	}

	public function test_checkout_refused_as_a_duplicate_is_completed_from_the_approved_sale(): void {
		list( $result, $order ) = $this->checkout( array(
			array( 400, array( 'type' => 'inputError', 'error_code' => 'E_DUPLICATE', 'message' => 'Duplicate order' ) ),
			$this->query_response( $this->transaction( array( 'email' => 'jane@example.com' ) ) ),
		) );

		$this->assertSame( 'success', $result['result'] );
		$this->assertTrue( $order->paid );
		$this->assertSame( '12933150822', $order->saved_meta['_nmi_charge_id'] );
		$this->assertSame( 'https://sandbox.nmi.com/api/query.php', $this->nmi_requests[1]['url'] );
	}

	public function test_checkout_refused_as_a_duplicate_without_a_match_stays_unpaid(): void {
		list( $result, $order, $notices ) = $this->checkout( array(
			array( 400, array( 'type' => 'inputError', 'error_code' => 'E_DUPLICATE', 'message' => 'Duplicate order' ) ),
			$this->query_response(),
		) );

		$this->assertSame( 'fail', $result['result'] );
		$this->assertFalse( $order->paid );
		$this->assertStringContainsString( 'may already have gone through', $notices[0] );
	}

	public function test_a_flagged_checkout_with_an_earlier_approved_sale_is_completed_without_charging_again(): void {
		list( $result, $order ) = $this->checkout( array( $this->query_response( $this->transaction( array( 'email' => 'jane@example.com' ) ) ) ), time() - 3600 );

		$this->assertSame( 'success', $result['result'] );
		$this->assertTrue( $order->paid );
		$this->assertSame( '12933150822', $order->saved_meta['_nmi_charge_id'] );
		$this->assertCount( 1, $this->nmi_requests, 'Only the lookup: no second sale.' );
		$this->assertSame( 'https://sandbox.nmi.com/api/query.php', $this->nmi_requests[0]['url'] );
		$this->assertArrayNotHasKey( '_nmi_unconfirmed_charge', $order->saved_meta );
	}

	public function test_a_flagged_checkout_whose_lookup_fails_is_not_charged(): void {
		list( $result, $order, $notices ) = $this->checkout( array( array( 200, 'Specified API key not found' ) ), time() - 3600 );

		$this->assertSame( 'fail', $result['result'] );
		$this->assertFalse( $order->paid );
		$this->assertCount( 1, $this->nmi_requests, 'Only the lookup: no sale.' );
		$this->assertStringContainsString( 'may already have gone through', $notices[0] );
	}

	public function test_a_checkout_is_flagged_before_the_sale_and_unflagged_when_paid(): void {
		list( $result, $order ) = $this->checkout( array( array( 200, $this->nmi_transaction() ) ) );

		$this->assertSame( 'success', $result['result'] );
		$this->assertArrayNotHasKey( '_nmi_unconfirmed_charge', $order->saved_meta );
	}

	// -----------------------------------------------------------------------
	// Every sale request goes through the lookup.
	// -----------------------------------------------------------------------

	public function test_every_sale_request_is_followed_by_the_duplicate_lookup(): void {
		$file   = 'includes/class-wc-gateway-nmi.php';
		$source = file_get_contents( WC_NMI_PCI_PLUGIN_PATH . '/' . $file );
		preg_match_all( '/\$response = \$this->nmi_request\( "POST:(?:\{\$trans_type\}|sale)", \$(\w+) \);\n(?:\s*\/\/.*\n)?\s*(.*)\n/', $source, $matches, PREG_SET_ORDER );
		$this->assertNotEmpty( $matches, "$file makes a sale request." );
		foreach ( $matches as $match ) {
			$this->assertStringContainsString( 'WC_NMI_PCI_Duplicate_Sale::recover( $this, $response, ', $match[2], "Every sale request in $file is followed by the duplicate lookup." );
			$before = substr( $source, 0, strpos( $source, $match[0] ) );
			$this->assertMatchesRegularExpression( '/WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt\( \$this, \$order, [^;]+;\n\s*if \( null === \$response \) \{\n\s*$/', $before, "Every sale request in $file is preceded by the earlier-attempt check." );
		}
	}

	// -----------------------------------------------------------------------
	// The order ID sent to NMI is the one looked up, also when a filter changed it.
	// -----------------------------------------------------------------------

	public function test_a_duplicate_is_looked_up_by_the_order_id_sent_to_nmi(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'order_id' => 'WEB-' . self::ORDER_NUMBER ) ) ) );

		$response = $this->recover( $this->card_gateway(), $this->duplicate(), $this->order(), 'sale', '10.00', array( 'order_details' => array( 'id' => 'WEB-' . self::ORDER_NUMBER ) ) );

		$this->assertSame( 'WEB-' . self::ORDER_NUMBER, $this->nmi_requests[0]['body']['order_id'] );
		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_a_flagged_order_is_looked_up_by_the_order_id_sent_to_nmi(): void {
		$this->fake_nmi( $this->query_response(), $this->query_response( $this->transaction( array( 'order_id' => 'WEB-' . self::ORDER_NUMBER ) ) ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00', 'order_details' => array( 'id' => 'WEB-' . self::ORDER_NUMBER ) ) );

		// No attempt order IDs saved: the order number is looked up too.
		$this->assertSame( array( self::ORDER_NUMBER, 'WEB-' . self::ORDER_NUMBER ), array_map( function ( $request ) {
			return $request['body']['order_id'];
		}, $this->nmi_requests ) );
		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_a_gateway_rejection_as_a_duplicate_keeps_the_order_flagged(): void {
		// NMI's catch-all 300 also reports an identical earlier sale ("Duplicate transaction REFID:..."), which went through.
		$this->fake_nmi();
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;
		$order->saved_meta['_nmi_unconfirmed_charge'] = $order->meta['_nmi_unconfirmed_charge'];

		$this->recover( $this->card_gateway(), new WP_Error( 'error_response', 'Duplicate transaction REFID:3154123', array( 'response' => '3', 'response_code' => '300', 'response_text' => 'Duplicate transaction REFID:3154123' ) ), $order );

		$this->assertNotEmpty( $order->saved_meta['_nmi_unconfirmed_charge'] ?? '' );
	}

	// -----------------------------------------------------------------------
	// Greptile round 1: sent values, overlapping requests, erased emails, errorCode.
	// -----------------------------------------------------------------------

	private function timed_out(): WP_Error {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}

	public function test_the_email_sent_with_the_charge_is_kept_for_the_lookup(): void {
		$order = $this->order();
		$order->address['billing_email'] = 'buyer@example.test';
		$request = array( 'amount' => '10.00', 'billing_address' => array( 'email' => 'filtered@example.test' ) );
		$this->fake_nmi();
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', $request );
		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->timed_out(), $order, 'sale', $request );

		$this->fake_nmi( $this->query_response( $this->transaction( array( 'email' => 'filtered@example.test' ) ) ) );
		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', $request );

		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_every_order_id_a_charge_was_sent_with_is_looked_up(): void {
		$order = $this->order();
		$first = array( 'amount' => '10.00', 'order_details' => array( 'id' => 'A-' . self::ORDER_NUMBER ) );
		$this->fake_nmi();
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', $first );
		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->timed_out(), $order, 'sale', $first );

		// The retry is sent with another order ID: the first attempt's sale is still found.
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'order_id' => 'A-' . self::ORDER_NUMBER ) ) ), $this->query_response() );
		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00', 'order_details' => array( 'id' => 'B-' . self::ORDER_NUMBER ) ) );

		$this->assertSame( array( 'A-' . self::ORDER_NUMBER, 'B-' . self::ORDER_NUMBER ), array_map( function ( $request ) {
			return $request['body']['order_id'];
		}, $this->nmi_requests ) );
		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_a_charge_still_waiting_for_nmi_blocks_another(): void {
		$this->fake_nmi();
		$order = $this->order();
		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) ) );

		// A reload while the first charge is still on its way to NMI.
		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'charge_in_progress', $response->get_error_code() );
		$this->assertSame( array(), $this->nmi_requests, 'Not even a lookup: the first charge may not have reached NMI yet.' );
	}

	public function test_a_charge_that_got_its_answer_no_longer_blocks(): void {
		$order = $this->order();
		$this->fake_nmi();
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );
		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->timed_out(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->fake_nmi( $this->query_response() );
		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) ) );
		$this->assertCount( 1, $this->nmi_requests, 'Looked up.' );
	}

	public function test_a_charge_cut_off_long_ago_no_longer_blocks(): void {
		$this->fake_nmi( $this->query_response() );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;
		// Left by a request cut off before its answer.
		$this->wpdb->rows[ 'wc_nmi_charge_lock_' . $order->get_id() ] = (string) ( time() - 600 );

		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) ) );
	}

	public function test_a_flagged_order_whose_attempt_emails_were_erased_is_not_charged(): void {
		$this->fake_nmi();
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge']        = time() - 3600;
		$order->meta['_nmi_unconfirmed_charge_erased'] = 1;

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( 'unconfirmed_charge', $response->get_error_code() );
		$this->assertSame( array(), $this->nmi_requests );
	}

	public function test_a_duplicate_reported_as_errorCode_is_recovered(): void {
		$this->fake_nmi( $this->query_response( $this->transaction() ) );

		$response = $this->recover( $this->card_gateway(), new WP_Error( 400, 'E_DUPLICATE - Duplicate order', array( 'errorCode' => 'E_DUPLICATE', 'message' => 'Duplicate order' ) ), $this->order() );

		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_the_lock_is_released_when_a_flagged_order_is_not_charged(): void {
		$this->fake_nmi( array( 200, 'Specified API key not found' ), array( 200, 'Specified API key not found' ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( 'unconfirmed_charge', $response->get_error_code() );
		$this->assertSame( array(), $this->wpdb->rows );
	}

	public function test_the_lock_is_released_at_the_end_of_the_request_when_the_earlier_sale_is_used(): void {
		$this->fake_nmi( $this->query_response( $this->transaction() ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		// Used as this request's payment: held until the caller has saved it.
		$this->assertArrayHasKey( 'wc_nmi_charge_lock_' . $order->get_id(), $this->wpdb->rows );
		WC_NMI_PCI_Duplicate_Sale::release_held();
		$this->assertSame( array(), $this->wpdb->rows );
	}

	public function test_the_lock_is_held_from_the_check_until_an_unclear_charge_has_its_answer(): void {
		$this->fake_nmi();
		$order = $this->order();

		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );
		$this->assertArrayHasKey( 'wc_nmi_charge_lock_' . $order->get_id(), $this->wpdb->rows );

		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->timed_out(), $order, 'sale', array( 'amount' => '10.00' ) );
		$this->assertSame( array(), $this->wpdb->rows );
	}

	public function test_after_a_payment_the_lock_is_held_until_the_request_ends(): void {
		$this->fake_nmi();
		$order = $this->order();
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->nmi_transaction(), $order, 'sale', array( 'amount' => '10.00' ) );

		// The caller saves the charge ID after recover(): until then another request must not charge.
		$this->assertArrayHasKey( 'wc_nmi_charge_lock_' . $order->get_id(), $this->wpdb->rows );
		$this->assertNotFalse( has_action( 'shutdown', array( WC_NMI_PCI_Duplicate_Sale::class, 'release_held' ) ) );

		WC_NMI_PCI_Duplicate_Sale::release_held();
		$this->assertSame( array(), $this->wpdb->rows );
	}

	public function test_an_order_paid_by_another_request_since_it_was_loaded_is_not_charged(): void {
		$this->fake_nmi();
		$stale                  = $this->order();
		$current                = clone $stale;
		$current->transaction_id = '12933150822';
		$current->status         = 'processing';
		Functions\when( 'wc_get_order' )->justReturn( $current );

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $stale, 'sale', array( 'amount' => '10.00' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertTrue( WC_NMI_PCI_Duplicate_Sale::is_other_request( $response ) );
		$this->assertSame( array(), $this->nmi_requests );
		$this->assertSame( array(), $this->wpdb->rows );
	}

	public function test_a_flag_another_request_saved_since_the_order_was_loaded_is_looked_up(): void {
		$this->fake_nmi( $this->query_response( $this->transaction() ) );
		$stale   = $this->order();
		$current = clone $stale;
		$current->meta['_nmi_unconfirmed_charge']          = time() - 10;
		$current->meta['_nmi_unconfirmed_charge_email']    = array( '' );
		$current->meta['_nmi_unconfirmed_charge_order_id'] = array( self::ORDER_NUMBER );
		Functions\when( 'wc_get_order' )->justReturn( $current );

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $stale, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( '12933150822', $response['id'], 'The other request\'s sale is used, not charged again.' );
	}

	public function test_an_older_request_does_not_release_a_newer_requests_lock(): void {
		$this->fake_nmi();
		$order = $this->order();
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );
		// This request ran past LOCK_SECONDS and another took the lock over.
		$this->wpdb->rows[ 'wc_nmi_charge_lock_' . $order->get_id() ] = time() . ':newer';

		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->timed_out(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( time() . ':newer', $this->wpdb->rows[ 'wc_nmi_charge_lock_' . $order->get_id() ] );
	}

	private function record_lock_at_each_save( FakeOrder $order, array &$held ): void {
		$order->on_save = function () use ( &$held, $order ) {
			$held[] = array_key_exists( 'wc_nmi_charge_lock_' . $order->get_id(), $this->wpdb->rows );
		};
	}

	public function test_attempt_details_another_request_saved_are_used_when_both_copies_are_flagged(): void {
		$this->fake_nmi( $this->query_response(), $this->query_response( $this->transaction( array( 'order_id' => 'B-' . self::ORDER_NUMBER ) ) ) );
		$stale = $this->order();
		$stale->meta['_nmi_unconfirmed_charge']          = time() - 3600;
		$stale->meta['_nmi_unconfirmed_charge_order_id'] = array( 'A-' . self::ORDER_NUMBER );
		$current = clone $stale;
		// Another request charged under another reference since, and timed out.
		$current->meta['_nmi_unconfirmed_charge_order_id'] = array( 'A-' . self::ORDER_NUMBER, 'B-' . self::ORDER_NUMBER );
		Functions\when( 'wc_get_order' )->justReturn( $current );

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $stale, 'sale', array( 'amount' => '10.00', 'order_details' => array( 'id' => 'A-' . self::ORDER_NUMBER ) ) );

		$this->assertSame( array( 'A-' . self::ORDER_NUMBER, 'B-' . self::ORDER_NUMBER ), array_map( function ( $request ) {
			return $request['body']['order_id'];
		}, $this->nmi_requests ) );
		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_an_erased_marker_another_request_saved_is_used(): void {
		$this->fake_nmi();
		$stale = $this->order();
		$stale->meta['_nmi_unconfirmed_charge'] = time() - 3600;
		$current = clone $stale;
		$current->meta['_nmi_unconfirmed_charge_erased'] = 1;
		Functions\when( 'wc_get_order' )->justReturn( $current );

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $stale, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( 'unconfirmed_charge', $response->get_error_code() );
		$this->assertSame( array(), $this->nmi_requests );
	}

	public function test_a_refusal_is_saved_before_the_lock_is_released(): void {
		$this->fake_nmi();
		$order = $this->order();
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );
		$held = array();
		$this->record_lock_at_each_save( $order, $held );

		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), new WP_Error( 'decline_response', 'Declined' ), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( array( true ), $held );
		$this->assertSame( array(), $this->wpdb->rows );
	}

	public function test_an_unclear_answer_is_saved_before_the_lock_is_released(): void {
		$this->fake_nmi();
		$order = $this->order();
		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );
		$held = array();
		$this->record_lock_at_each_save( $order, $held );

		WC_NMI_PCI_Duplicate_Sale::recover( $this->card_gateway(), $this->timed_out(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( array( true ), $held );
		$this->assertSame( array(), $this->wpdb->rows );
	}

	public function test_an_order_flagged_before_attempt_order_ids_were_kept_is_looked_up_by_its_number_too(): void {
		$this->fake_nmi( $this->query_response( $this->transaction() ), $this->query_response() );
		$order = $this->order();
		// Flagged by 4.0.0, which kept no order IDs; a filter now sends another reference.
		$order->meta['_nmi_unconfirmed_charge'] = time() - 3600;

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00', 'order_details' => array( 'id' => 'X-' . self::ORDER_NUMBER ) ) );

		$this->assertContains( self::ORDER_NUMBER, array_map( function ( $request ) {
			return $request['body']['order_id'];
		}, $this->nmi_requests ) );
		$this->assertSame( '12933150822', $response['id'] );
	}

	public function test_the_first_charge_counts_one_attempt(): void {
		$this->fake_nmi();
		$order = $this->order();

		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( 1, $order->saved_meta['_nmi_unconfirmed_charge_attempts'] );
	}

	public function test_a_charge_sent_on_a_flagged_order_counts_another_attempt(): void {
		$this->fake_nmi( $this->query_response() );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge']          = time() - 3600;
		$order->meta['_nmi_unconfirmed_charge_order_id'] = array( self::ORDER_NUMBER );
		$order->meta['_nmi_unconfirmed_charge_attempts'] = 2;

		$this->assertNull( WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) ) );

		$this->assertSame( 3, $order->saved_meta['_nmi_unconfirmed_charge_attempts'] );
	}

	public function test_a_sale_without_an_email_blocks_but_does_not_pay_an_order_whose_emails_are_known(): void {
		// Another store on the account may send sales without an email.
		$this->fake_nmi( $this->query_response( $this->transaction() ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge']       = time() - 3600;
		$order->meta['_nmi_unconfirmed_charge_email'] = array( 'buyer@example.com' );

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'unconfirmed_charge', $response->get_error_code() );
	}

	public function test_a_sale_with_the_orders_email_is_still_used(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'email' => 'buyer@example.com' ) ) ) );
		$order = $this->order();
		$order->meta['_nmi_unconfirmed_charge']       = time() - 3600;
		$order->meta['_nmi_unconfirmed_charge_email'] = array( 'buyer@example.com' );

		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $this->card_gateway(), $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertSame( '12933150822', $response['id'] );
	}
}
