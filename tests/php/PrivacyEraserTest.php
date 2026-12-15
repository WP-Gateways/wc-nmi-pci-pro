<?php
namespace WCNMI\Tests;

use Brain\Monkey\Functions;
use WCNMI\Tests\Fakes\FakeOrder;

/**
 * The order eraser removes the billing emails a flagged order's charges were sent with, and keeps the flag itself,
 * so an erased order still isn't charged twice.
 */
class PrivacyEraserTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WC_Abstract_Privacy' ) ) {
			// The class file makes an instance when it loads.
			eval( 'abstract class WC_Abstract_Privacy { public function __construct( $name = "" ) {} public function add_exporter( ...$args ) {} public function add_eraser( ...$args ) {} }' );
		}
		require_once WC_NMI_PCI_PLUGIN_PATH . '/includes/class-wc-nmi-privacy.php';
	}

	private function erase( FakeOrder $order ): array {
		$privacy = new class() extends \WC_NMI_Privacy {
			public function __construct() {}
			public function is_retention_expired( $created_date ) {
				return true;
			}
			public function erase( $order ) {
				return $this->maybe_handle_order( $order );
			}
		};
		return $privacy->erase( $order );
	}

	private function order( array $meta ): FakeOrder {
		$order = new class( $meta ) extends FakeOrder {
			public function get_date_created() {
				return new \DateTime( '-1 year' );
			}
		};
		$order->saved_meta = $meta;
		return $order;
	}

	public function test_a_flagged_orders_attempt_emails_are_erased_and_the_flag_kept(): void {
		$order = $this->order( array( '_nmi_unconfirmed_charge' => 1700000000, '_nmi_unconfirmed_charge_email' => array( 'buyer@example.com' ) ) );

		list( $removed ) = $this->erase( $order );

		$this->assertTrue( $removed );
		$this->assertArrayNotHasKey( '_nmi_unconfirmed_charge_email', $order->saved_meta );
		$this->assertSame( 1700000000, $order->saved_meta['_nmi_unconfirmed_charge'] );
		$this->assertSame( 1, $order->saved_meta['_nmi_unconfirmed_charge_erased'], 'The next charge waits for the merchant: the erased emails can no longer pick out its earlier sale.' );
	}

	public function test_a_paid_orders_charge_id_is_still_erased(): void {
		$order = $this->order( array( '_nmi_charge_id' => '123' ) );

		list( $removed ) = $this->erase( $order );

		$this->assertTrue( $removed );
		$this->assertArrayNotHasKey( '_nmi_charge_id', $order->saved_meta );
	}

	public function test_an_order_without_nmi_data_is_left_alone(): void {
		list( $removed ) = $this->erase( $this->order( array() ) );

		$this->assertFalse( $removed );
	}

	// -----------------------------------------------------------------------
	// Retention: maybe_handle_order() passes the order's creation timestamp.
	// -----------------------------------------------------------------------

	private function retention( string $number, string $unit ): \WC_NMI_Privacy {
		Functions\when( 'get_option' )->justReturn( array( 'number' => $number, 'unit' => $unit ) );
		Functions\when( 'wc_parse_relative_date_option' )->returnArg();
		return ( new \ReflectionClass( \WC_NMI_Privacy::class ) )->newInstanceWithoutConstructor();
	}

	public function test_an_order_inside_the_retention_period_is_not_expired(): void {
		$this->assertFalse( $this->retention( '30', 'days' )->is_retention_expired( time() - DAY_IN_SECONDS ) );
	}

	public function test_an_order_past_the_retention_period_is_expired(): void {
		$this->assertTrue( $this->retention( '30', 'days' )->is_retention_expired( time() - 31 * DAY_IN_SECONDS ) );
	}

	public function test_a_date_string_still_works(): void {
		$this->assertFalse( $this->retention( '30', 'days' )->is_retention_expired( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	}

	public function test_without_a_retention_period_nothing_is_expired(): void {
		$this->assertFalse( $this->retention( '', 'days' )->is_retention_expired( time() - 400 * DAY_IN_SECONDS ) );
	}
}
