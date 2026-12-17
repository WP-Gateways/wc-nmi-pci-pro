<?php
namespace WCNMI\Tests;

use Brain\Monkey\Functions;
use WC_Gateway_NMI;
use WC_NMI_PCI_Blocks_Support;

require_once dirname( __DIR__, 2 ) . '/tests/php/stubs/blocks.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-wc-nmi-blocks-support.php';

/**
 * The Collect.js script tag carries the country, currency and price.
 *
 * When Collect.js loads, it sets up its own Apple Pay button from these, whether or not the page shows one, and
 * logs "Could not create PaymentRequestAbstraction. Please verify the provided options are valid." when they're
 * missing (ticket #66579). The plugin doesn't use that button; valid values keep the console clean.
 */
class CollectJsAttributesTest extends TestCase {

	const TAG = "<script src='https://secure.nmi.com/token/Collect.js' id='nmi-collect-js-js'></script>";

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
		Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
		Functions\when( 'get_option' )->justReturn( array( 'public_key' => 'abcdef-ghijkl-mnopqr-stuvwx' ) );
		$this->store( 'gb', '42.5' );
	}

	/**
	 * @param string      $billing_country The customer's billing country.
	 * @param string|null $cart_total      The cart total, or null without a cart.
	 * @param string      $base_country    The store's country.
	 */
	private function store( $billing_country, $cart_total, $base_country = 'US' ) {
		Functions\when( 'WC' )->justReturn(
			(object) array(
				'customer'  => new class( $billing_country ) {
					private $country;

					public function __construct( $country ) {
						$this->country = $country;
					}

					public function get_billing_country() {
						return $this->country;
					}
				},
				'countries' => new class( $base_country ) {
					private $country;

					public function __construct( $country ) {
						$this->country = $country;
					}

					public function get_base_country() {
						return $this->country;
					}
				},
				'cart'      => null === $cart_total ? null : new class( $cart_total ) {
					private $total;

					public function __construct( $total ) {
						$this->total = $total;
					}

					public function get_total( $context = 'view' ) {
						return 'edit' === $context ? $this->total : '<span>' . $this->total . '</span>';
					}
				},
			)
		);
	}

	/**
	 * @return array Each filter that adds the tokenization key to the tag, as a callable.
	 */
	public function filter_provider() {
		return array(
			'card'   => array(
				function () {
					return array( $this->gateway( WC_Gateway_NMI::class, array( 'public_key' => 'abcdef-ghijkl-mnopqr-stuvwx' ) ), 'add_public_key_to_js' );
				},
			),
			'block'  => array(
				function () {
					return array( WC_NMI_PCI_Blocks_Support::class, 'add_tokenization_key_to_collect_js' );
				},
			),
		);
	}

	/**
	 * @dataProvider filter_provider
	 */
	public function test_the_tag_carries_the_country_currency_and_price( $filter ): void {
		$tag = call_user_func( $filter->call( $this ), self::TAG, 'nmi-collect-js' );

		$this->assertStringContainsString( 'data-tokenization-key="abcdef-ghijkl-mnopqr-stuvwx"', $tag );
		// Collect.js wants upper case codes and the price as a plain number.
		$this->assertStringContainsString( 'data-country="GB"', $tag );
		$this->assertStringContainsString( 'data-currency="USD"', $tag );
		$this->assertStringContainsString( 'data-price="42.50"', $tag );
		$this->assertStringEndsWith( "src='https://secure.nmi.com/token/Collect.js' id='nmi-collect-js-js'></script>", $tag );
	}

	/**
	 * @dataProvider filter_provider
	 */
	public function test_the_store_country_is_used_until_the_customer_has_one( $filter ): void {
		$this->store( '', '10' );

		$tag = call_user_func( $filter->call( $this ), self::TAG, 'nmi-collect-js' );

		$this->assertStringContainsString( 'data-country="US"', $tag );
	}

	/**
	 * The Add payment method page and admin requests may have no cart.
	 *
	 * @dataProvider filter_provider
	 */
	public function test_the_price_is_zero_without_a_cart( $filter ): void {
		$this->store( 'CA', null );

		$tag = call_user_func( $filter->call( $this ), self::TAG, 'nmi-collect-js' );

		$this->assertStringContainsString( 'data-price="0.00"', $tag );
	}

	/**
	 * @dataProvider filter_provider
	 */
	public function test_other_scripts_are_left_alone( $filter ): void {
		$tag = "<script src='https://example.com/other.js' id='other-js'></script>";

		$this->assertSame( $tag, call_user_func( $filter->call( $this ), $tag, 'other' ) );
	}
}
