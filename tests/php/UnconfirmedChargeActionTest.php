<?php
namespace WCNMI\Tests;

use Brain\Monkey\Functions;
use WC_NMI_PCI_Duplicate_Sale;
use WCNMI\Tests\Fakes\FakeOrder;

/**
 * An order whose earlier charge got no clear answer from NMI is flagged, and a flagged order is charged again only
 * after its order number is looked up in the Query API. When that lookup can't run (NMI's Query API refuses the
 * key) the order stays flagged, so the merchant can clear the flag from the order's actions once they have
 * checked in NMI that no payment went through.
 */
class UnconfirmedChargeActionTest extends TestCase {

	private function flagged_order(): FakeOrder {
		$order = new FakeOrder();
		$order->meta['_nmi_unconfirmed_charge']       = 1765800000;
		$order->meta['_nmi_unconfirmed_charge_email'] = array( 'buyer@example.com' );
		$order->meta['_nmi_unconfirmed_charge_order_id'] = array( '20091' );
		$order->meta['_nmi_unconfirmed_charge_erased']   = 1;
		$order->meta['_nmi_unconfirmed_charge_attempts'] = 2;
		$order->saved_meta = $order->meta;
		// The order page the merchant submitted showed these attempts.
		$_POST['wc_nmi_charge_attempts'] = '1765800000:2';
		return $order;
	}

	public function test_the_order_action_is_hooked(): void {
		WC_NMI_PCI_Duplicate_Sale::init();

		$this->assertNotFalse( has_filter( 'woocommerce_order_actions', array( WC_NMI_PCI_Duplicate_Sale::class, 'add_order_action' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_order_action_wc_nmi_allow_charge', array( WC_NMI_PCI_Duplicate_Sale::class, 'allow_charge' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_order_actions_end', array( WC_NMI_PCI_Duplicate_Sale::class, 'render_attempts_field' ) ) );
	}

	public function test_a_flagged_order_offers_the_action(): void {
		$actions = WC_NMI_PCI_Duplicate_Sale::add_order_action( array( 'send_order_details' => 'Send' ), $this->flagged_order() );

		$this->assertArrayHasKey( 'wc_nmi_allow_charge', $actions );
		$this->assertArrayHasKey( 'send_order_details', $actions );
	}

	public function test_an_order_that_is_not_flagged_does_not_offer_the_action(): void {
		$actions = WC_NMI_PCI_Duplicate_Sale::add_order_action( array( 'send_order_details' => 'Send' ), new FakeOrder() );

		$this->assertSame( array( 'send_order_details' => 'Send' ), $actions );
	}

	public function test_without_an_order_the_actions_are_left_alone(): void {
		$this->assertSame( array( 'a' => 'A' ), WC_NMI_PCI_Duplicate_Sale::add_order_action( array( 'a' => 'A' ) ) );
	}

	public function test_the_action_clears_the_flag_and_notes_it(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$order = $this->flagged_order();
		$this->wpdb->rows[ 'wc_nmi_charge_lock_' . $order->get_id() ] = (string) ( time() - 600 );

		WC_NMI_PCI_Duplicate_Sale::allow_charge( $order );

		$this->assertSame( array(), $this->wpdb->rows, 'A charge lock left behind goes too.' );
		$this->assertArrayNotHasKey( '_nmi_unconfirmed_charge', $order->saved_meta );
		$this->assertArrayNotHasKey( '_nmi_unconfirmed_charge_email', $order->saved_meta );
		$this->assertArrayNotHasKey( '_nmi_unconfirmed_charge_erased', $order->saved_meta );
		$this->assertArrayNotHasKey( '_nmi_unconfirmed_charge_order_id', $order->saved_meta );
		$this->assertCount( 1, $order->notes );
	}

	public function test_the_action_waits_while_a_charge_is_on_its_way_to_nmi(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$order = $this->flagged_order();
		$this->wpdb->rows[ 'wc_nmi_charge_lock_' . $order->get_id() ] = (string) time();

		WC_NMI_PCI_Duplicate_Sale::allow_charge( $order );

		$this->assertNotEmpty( $order->get_meta( '_nmi_unconfirmed_charge' ) );
		$this->assertArrayHasKey( 'wc_nmi_charge_lock_' . $order->get_id(), $this->wpdb->rows );
		$this->assertStringContainsString( 'being processed', implode( ' ', $order->notes ) );
	}

	public function test_the_action_holds_the_charge_lock_while_it_clears_the_flag(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$order = $this->flagged_order();
		$held  = array();
		$order->on_save = function () use ( &$held, $order ) {
			$held[] = array_key_exists( 'wc_nmi_charge_lock_' . $order->get_id(), $this->wpdb->rows );
		};

		WC_NMI_PCI_Duplicate_Sale::allow_charge( $order );

		$this->assertSame( array( true ), $held, 'No charge can start between the check and the save.' );
		$this->assertSame( array(), $this->wpdb->rows );
	}

	public function test_the_order_page_carries_the_attempts_the_merchant_sees(): void {
		$order = $this->flagged_order();
		Functions\when( 'wc_get_order' )->justReturn( $order );

		ob_start();
		WC_NMI_PCI_Duplicate_Sale::render_attempts_field( $order->get_id() );

		$this->assertSame( '<input type="hidden" name="wc_nmi_charge_attempts" value="1765800000:2" />', trim( ob_get_clean() ) );
	}

	public function test_an_order_that_is_not_flagged_carries_no_attempts(): void {
		Functions\when( 'wc_get_order' )->justReturn( new FakeOrder() );

		ob_start();
		WC_NMI_PCI_Duplicate_Sale::render_attempts_field( 1 );

		$this->assertSame( '', ob_get_clean() );
	}

	public function test_the_action_refuses_when_an_attempt_was_made_after_the_page_was_shown(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$order   = $this->flagged_order();
		$current = clone $order;
		// The customer tried again (and it timed out) while the merchant was checking NMI.
		$current->meta['_nmi_unconfirmed_charge_attempts'] = 3;
		Functions\when( 'wc_get_order' )->justReturn( $current );

		WC_NMI_PCI_Duplicate_Sale::allow_charge( $order );

		$this->assertNotEmpty( $order->get_meta( '_nmi_unconfirmed_charge' ) );
		$this->assertSame( 0, $order->save_count );
		$this->assertStringContainsString( 'another payment attempt', implode( ' ', $order->notes ) );
		$this->assertSame( array(), $this->wpdb->rows );
	}

	public function test_the_action_refuses_when_the_order_was_flagged_again_after_the_page_was_shown(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$order   = $this->flagged_order();
		$current = clone $order;
		// A decline cleared the flag, and a new attempt that timed out flagged the order again: its count is back at 1.
		$current->meta['_nmi_unconfirmed_charge']          = 1765800900;
		$current->meta['_nmi_unconfirmed_charge_attempts'] = 2;
		Functions\when( 'wc_get_order' )->justReturn( $current );

		WC_NMI_PCI_Duplicate_Sale::allow_charge( $order );

		$this->assertNotEmpty( $order->get_meta( '_nmi_unconfirmed_charge' ) );
		$this->assertSame( 0, $order->save_count );
	}

	public function test_the_action_refuses_without_the_attempts_the_merchant_saw(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$order = $this->flagged_order();
		unset( $_POST['wc_nmi_charge_attempts'] );

		WC_NMI_PCI_Duplicate_Sale::allow_charge( $order );

		$this->assertNotEmpty( $order->get_meta( '_nmi_unconfirmed_charge' ) );
		$this->assertSame( 0, $order->save_count );
	}

	public function test_a_user_who_cannot_edit_orders_cannot_clear_the_flag(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$order = $this->flagged_order();

		WC_NMI_PCI_Duplicate_Sale::allow_charge( $order );

		$this->assertNotEmpty( $order->get_meta( '_nmi_unconfirmed_charge' ) );
		$this->assertSame( array(), $order->notes );
	}

	public function test_a_cleared_order_is_charged_without_a_lookup(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$order = $this->flagged_order();
		WC_NMI_PCI_Duplicate_Sale::allow_charge( $order );

		$gateway  = $this->gateway( \WC_Gateway_NMI::class, array( 'id' => 'nmi', 'testmode' => true, 'private_key' => 'key', 'debugging' => false ) );
		$response = WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $gateway, $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertNull( $response );
		$this->assertSame( array(), $this->nmi_requests, 'No Query API lookup.' );
	}

	public function test_the_blocked_charge_note_points_to_the_action(): void {
		$this->fake_nmi( array( 200, 'Specified API key not found' ) );
		$order = $this->flagged_order();
		$order->order_number = '20091';
		$order->currency     = 'USD';
		$gateway = $this->gateway( \WC_Gateway_NMI::class, array( 'id' => 'nmi', 'testmode' => true, 'private_key' => 'key', 'debugging' => false ) );

		WC_NMI_PCI_Duplicate_Sale::check_earlier_attempt( $gateway, $order, 'sale', array( 'amount' => '10.00' ) );

		$this->assertStringContainsString( 'Allow NMI to charge this order again', end( $order->notes ) );
	}
}
