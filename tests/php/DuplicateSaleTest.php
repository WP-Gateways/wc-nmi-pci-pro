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

	private function recover( $gateway, $response, FakeOrder $order, string $trans_type = 'sale', $amount = '10.00' ) {
		return WC_NMI_PCI_Duplicate_Sale::recover( $gateway, $response, $order, $trans_type, $amount );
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
		$this->assertSame( array( 'security_key' => 'key', 'order_id' => self::ORDER_NUMBER ), $this->nmi_requests[0]['body'] );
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
		$this->assertSame( '1145840404', $response['customer_vault_id'], 'A card saved with the sale is kept for renewals.' );
		$this->assertSame( '10.00', $response['amount'] );
		// The card details the gateway stores on the order.
		$this->assertSame( array( 'last4' => '1111', 'type' => 'visa' ), $this->card_gateway()->get_card_details_from_response( $response ) );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( '12933150822', $order->notes[0] );
	}

	public function test_a_sale_without_a_saved_card_has_no_vault_id(): void {
		$this->fake_nmi( $this->query_response( $this->transaction( array( 'customerid' => '' ) ) ) );

		$response = $this->recover( $this->card_gateway(), $this->duplicate(), $this->order() );

		$this->assertArrayNotHasKey( 'customer_vault_id', $response );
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
	// Checkout end to end.
	// -----------------------------------------------------------------------

	private function checkout( array $responses ): array {
		$order               = $this->order();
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
			$this->query_response( $this->transaction() ),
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

	// -----------------------------------------------------------------------
	// Every sale request goes through the lookup.
	// -----------------------------------------------------------------------

	public function test_every_sale_request_is_followed_by_the_duplicate_lookup(): void {
		$files = array( 'includes/class-wc-gateway-nmi.php' );
		foreach ( $files as $file ) {
			// add_customer()'s $1 account check is voided straight away and has no order number to look up.
			$source = preg_replace( '/function add_customer\(.*?\n\t}\n/s', '', file_get_contents( WC_NMI_PCI_PLUGIN_PATH . '/' . $file ) );
			preg_match_all( '/\$response = \$this->nmi_request\( "POST:(?:\{\$trans_type\}|sale)", \$(\w+) \);\n(?:\s*\/\/.*\n)?\s*(.*)\n/', $source, $matches, PREG_SET_ORDER );
			$this->assertNotEmpty( $matches, "$file makes a sale request." );
			foreach ( $matches as $match ) {
				$this->assertStringContainsString( 'WC_NMI_PCI_Duplicate_Sale::recover( $this, $response, ', $match[2], "Every sale request in $file is followed by the duplicate lookup." );
			}
		}
	}
}
