<?php
namespace WCNMI\Tests;

use Brain\Monkey\Functions;
use WC_Gateway_NMI;
use WC_NMI_PCI;

/**
 * Links to the customer docs (the Plugins screen row, the top of the settings page and the readme), and the other
 * Plugins screen links and settings page text.
 */
class DocumentationLinksTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'plugin_basename' )->alias( function ( $file ) {
			return basename( dirname( $file ) ) . '/' . basename( $file );
		} );
		Functions\when( 'admin_url' )->alias( function ( $path ) {
			return 'https://shop.test/wp-admin/' . $path;
		} );
	}

	private function plugin(): WC_NMI_PCI {
		return ( new \ReflectionClass( WC_NMI_PCI::class ) )->newInstanceWithoutConstructor();
	}

	public function test_docs_url_points_at_the_nmi_docs(): void {
		$this->assertSame( 'https://docs.pledgedplugins.com/nmi/', WC_NMI_PCI::DOCS_URL );
	}

	public function test_plugin_row_gets_documentation_and_support_links(): void {
		$links = $this->plugin()->plugin_row_meta( array( 'Version 2.0.0' ), plugin_basename( WC_NMI_PCI_MAIN_FILE ) );

		$this->assertCount( 3, $links );
		$this->assertSame( 'Version 2.0.0', $links[0] );
		$this->assertStringContainsString( 'href="' . WC_NMI_PCI::DOCS_URL . '"', $links[1] );
		$this->assertStringContainsString( '>Documentation</a>', $links[1] );
		$this->assertStringContainsString( 'href="https://pledgedplugins.com/support/"', $links[2] );
		$this->assertStringContainsString( '>Support</a>', $links[2] );
	}

	public function test_settings_page_docs_link(): void {
		$html = WC_NMI_PCI::docs_link();

		$this->assertStringContainsString( 'href="' . WC_NMI_PCI::DOCS_URL . '"', $html );
		$this->assertStringContainsString( 'target="_blank"', $html );
	}

	public function test_readme_links_to_the_docs(): void {
		$this->assertStringContainsString( WC_NMI_PCI::DOCS_URL, file_get_contents( WC_NMI_PCI_PLUGIN_PATH . '/readme.txt' ) );
	}

	public function test_other_plugin_rows_are_left_alone(): void {
		$this->assertSame( array( 'Version 1.0' ), $this->plugin()->plugin_row_meta( array( 'Version 1.0' ), 'akismet/akismet.php' ) );
	}

	/**
	 * Under the plugin name: Settings only (on-site). Support is in the row meta.
	 */
	public function test_action_links_have_settings_but_not_support(): void {
		$links = $this->plugin()->plugin_action_links( array( 'deactivate' => 'Deactivate' ) );

		$this->assertCount( 2, $links );
		$this->assertStringContainsString( '>Settings</a>', $links[0] );
		$this->assertSame( 'Deactivate', $links['deactivate'] );
		$this->assertStringNotContainsString( 'Support', implode( '', $links ) );
	}

	public function test_row_meta_filter_is_registered(): void {
		$this->assertMatchesRegularExpression(
			"/add_filter\(\s*'plugin_row_meta',\s*array\(\s*\\\$this,\s*'plugin_row_meta'\s*\),\s*10,\s*2\s*\)/",
			file_get_contents( WC_NMI_PCI_MAIN_FILE )
		);
	}

	/**
	 * WooCommerce's Payments list shows the description as plain text, so it is a plain-text summary: the docs
	 * line and the upgrade pitch would run into it there.
	 */
	public function test_description_is_a_plain_text_summary(): void {
		$description = $this->gateway( WC_Gateway_NMI::class )->get_gateway_description();

		$this->assertStringContainsString( 'credit card', $description );
		$this->assertSame( strip_tags( $description ), $description );
		$this->assertStringNotContainsString( 'Upgrade', $description );
		$this->assertStringNotContainsString( 'documentation', $description );
		$this->assertMatchesRegularExpression(
			'/\$this->method_description\s*=\s*\$this->get_gateway_description\(\);/',
			file_get_contents( WC_NMI_PCI_PLUGIN_PATH . '/includes/class-wc-gateway-nmi.php' )
		);
	}

	/**
	 * The settings page shows the docs line and the wallet line (while the extension isn't active) above the
	 * description and the upgrade pitch below it, then leaves the description as it was.
	 */
	public function test_settings_page_adds_the_docs_line_wallet_line_and_upgrade_pitch(): void {
		$gateway                     = $this->gateway( WC_Gateway_NMI::class );
		$gateway->method_title       = 'NMI';
		$gateway->method_description = 'NMI description.';

		ob_start();
		$gateway->admin_options();
		$html = ob_get_clean();

		$this->assertStringContainsString( '<h2>NMI</h2>' . WC_NMI_PCI::docs_link() . WC_NMI_PCI::wallet_line() . 'NMI description.<h3>Upgrade to Enterprise</h3>', $html );
		$this->assertStringContainsString( 'https://pledgedplugins.com/products/nmi-payment-gateway-woocommerce/', $html );
		$this->assertSame( 'NMI description.', $gateway->get_method_description() );
	}

	public function test_wallet_line_links_to_the_wallet_extension(): void {
		$html = WC_NMI_PCI::wallet_line( 'WCAPGP_Not_Installed' );

		$this->assertStringContainsString( 'Apple Pay and Google Pay', $html );
		$this->assertStringContainsString( 'href="' . WC_NMI_PCI::WALLET_URL . '"', $html );
		$this->assertStringContainsString( 'href="' . WC_NMI_PCI::DOCS_URL . 'apple-pay-google-pay/"', $html );
		$this->assertStringContainsString( 'target="_blank"', $html );
	}

	public function test_wallet_line_is_empty_when_the_wallet_extension_is_active(): void {
		// Any loaded class stands in for the extension's WCAPGP class.
		$this->assertSame( '', WC_NMI_PCI::wallet_line( 'stdClass' ) );
	}

	public function test_wallet_line_checks_the_extension_main_class_by_default(): void {
		// The tests don't load the extension's WCAPGP main class.
		$this->assertSame( WC_NMI_PCI::wallet_line( 'WCAPGP_Not_Installed' ), WC_NMI_PCI::wallet_line() );
	}
}
