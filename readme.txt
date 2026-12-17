=== Secure PCI Gateway for NMI and WooCommerce ===
Contributors: mohsinoffline
Donate link: https://wpgateways.com/support/send-payment/
Tags: nmi, payment gateway, credit card, woocommerce, payments
Requires at least: 4.7
Tested up to: 7.2
Requires PHP: 7.0
Stable tag: 2.0.1
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Accept credit cards in WooCommerce with your NMI account. Collect.js sends card data straight to NMI. Classic and block checkout, refunds, capture.

== Description ==

Accept credit and debit card payments in your WooCommerce store through your [NMI](https://www.nmi.com/) (Network Merchants) merchant account. With a Public Tokenization Key set, card details are entered in NMI's secure Collect.js fields and sent straight to NMI, so card numbers never reach your server. The plugin works on both the classic checkout and the WooCommerce Cart and Checkout blocks.

#### Free Version Features
* **Classic and Block Checkout**: Works with the classic checkout page and the WooCommerce Checkout block.
* **Secure Credit Card Processing**: Uses NMI's [Collect.js](https://secure.nmi.com/merchants/resources/integration/download.php?document=collectjs) tokenization library to send card data directly to NMI, which keeps your PCI compliance scope small.
* **Refund via Dashboard**: Process full or partial refunds directly from your WordPress dashboard. No need to look up the order in your NMI account.
* **Authorize Now, Capture Later**: Optionally only authorize transactions, and capture them later, from the order screen or when the order status changes.
* **Restrict Card Types**: Choose which card types you accept. The plugin hides the other icons and shows a clear error at checkout.
* **Gateway Receipts**: Optionally send receipts from your NMI merchant account.
* **Apple Pay and Google Pay**: Available with our [Apple Pay and Google Pay for WooCommerce](https://pledgedplugins.com/products/apple-pay-google-pay-woocommerce/) extension, sold separately, charged through your NMI account.
* **Easy Setup**: Enter your NMI keys and you are ready to accept credit cards.
* **Logging**: Enable logging to debug any issues that arise.

> #### Pro Version Features
> * Everything that is in the Free version plus...
> * **Embedded Checkout:** Use NMI's Payment Component in place of the Collect.js card fields.
> * **Shipping Fields:**  Pass shipping address to NMI.
> * **AVS and CVV Responses:**  Store AVS and CVV responses in order notes.
> * **Payment Amounts:**  Display the payment amounts in order notes.
> * **Dynamic Descriptors:**  Pass dynamic descriptor to NMI that will appear on a credit card or bank statement of the customer.
>
> #### Enterprise Version Features
> * Everything that is in the Free and Pro versions plus...
> * **Process Subscriptions:**  Use with  [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/)  extension to **create and manage products with recurring payments**  — payments that will give you residual revenue you can track and count on.
> * **Setup Pre-Orders:**  Use with  [WooCommerce Pre-Orders](https://woocommerce.com/products/woocommerce-pre-orders/)  extension so customers can order products before they’re available by submitting their card details. The card is then automatically charged when the pre-order is available.
> * **3D Secure 2 Card Verification:**  Optionally, enable 3D Secure 2 card verification and make your site Strong Customer Authentication (SCA) compliant.
> * **ACH Payments:**  Fully supports eCheck payments via ACH network.
> * **Pay via Saved Cards:** Enable option to use saved card details on the gateway servers for quicker checkout. No sensitive card data is stored on the website!
> * **One Click Upsells:** Compatible with  [FunnelKit (formerly WooFunnels) One Click Upsells](https://funnelkit.com/woocommerce-one-click-upsells-upstroke/).
>
> [Compare the Pro and Enterprise editions and their pricing](https://pledgedplugins.com/products/nmi-payment-gateway-woocommerce/).

#### Documentation
Setup steps, every setting and troubleshooting: [docs.pledgedplugins.com/nmi](https://docs.pledgedplugins.com/nmi/).

#### Requirements
* Active  [NMI](https://www.nmi.com/)  account.
* [**WooCommerce**](https://woocommerce.com/)  version 3.3 or later.
* A valid SSL certificate is required to ensure your customer credit card details are safe and make your site PCI DSS compliant. This plugin does not store the customer credit card numbers or sensitive information on your website.

#### Extend, Contribute, Integrate
Contributors are welcome to send pull requests via [GitHub repository](https://github.com/WP-Gateways/wc-nmi-pci-pro).

For custom payment gateway integration with your WordPress website, please [contact us here](https://wpgateways.com/support/custom-payment-gateway-integration/).

#### Disclaimer
This plugin is not affiliated with or supported by NMI, WooCommerce.com or Automattic. All logos and trademarks are the property of their respective owners.

== Installation ==

1. In WordPress, go to Plugins > Add New Plugin and search for "Secure PCI Gateway for NMI and WooCommerce". Click Install Now, then Activate. (Or upload the `wp-nmi-gateway-pci-woocommerce` folder to the `/wp-content/plugins/` directory and activate it under Plugins.)
2. Go to the WooCommerce settings page (WordPress -> WooCommerce -> Settings) and select the Payments tab.
3. Under the Payments tab, you will find all the available payment methods. Find the 'NMI' link in the list and click it.
4. On this page you will find all of the configuration options for this payment gateway.
5. Enable the method by using the checkbox.
6. Enter the NMI API keys (Private Key and Public Tokenization Key). Create them in your NMI account under Settings > Security Keys.

That's it! You are ready to accept credit cards with your NMI merchant account now connected to WooCommerce.

== Frequently Asked Questions ==

= Does it work with the WooCommerce Checkout block? =
Yes. NMI shows on both the classic checkout and the Checkout block. The Checkout block needs a Public Tokenization Key; without one, NMI is only offered on the classic checkout.

= Do card numbers pass through my server? =
Not when a Public Tokenization Key is set: Collect.js sends the card details straight to NMI and your store only receives a payment token. Without the key, the plugin falls back to its own card fields (Direct Post), the card number is posted through your server, and an admin notice warns you about it.

= Which cards can I accept? =
Visa, Mastercard, Discover, American Express, Diners Club, JCB and Maestro, as your NMI account allows. Pick the ones you accept under Allowed Card Types.

= How do I test payments? =
Use an NMI sandbox account. If you sign in to NMI at `sandbox.nmi.com`, turn on Sandbox Mode in the plugin settings; if you sign in at `secure.nmi.com`, leave it off, even for a test account. See [Getting your API credentials](https://docs.pledgedplugins.com/nmi/getting-api-credentials/).

= Does it support subscriptions or saved cards? =
Not in this free version. WooCommerce Subscriptions, pre-orders, saved cards, eCheck and 3D Secure are in the [Enterprise edition](https://pledgedplugins.com/products/nmi-payment-gateway-woocommerce/).

= Does it support Apple Pay and Google Pay? =
Yes, with our [Apple Pay and Google Pay for WooCommerce](https://pledgedplugins.com/products/apple-pay-google-pay-woocommerce/) extension, sold separately. The wallets are charged through your NMI account, for one-time payments. How it works: https://docs.pledgedplugins.com/nmi/apple-pay-google-pay/

= Is SSL Required to use this plugin? =
A valid SSL certificate is required to ensure your customer credit card details are safe and make your site PCI DSS compliant. This plugin does not store the customer credit card numbers or sensitive information on your website.

== Screenshots ==

1. NMI card fields on the WooCommerce Checkout block.
2. NMI card fields on the classic checkout.
3. The NMI settings page.

== Changelog ==

= 2.0.1 =
* Fixed the "Could not create PaymentRequestAbstraction" message Collect.js logged in the browser console at checkout
* Fixed checkout failing with "The value must contain fewer than 255 characters" when line items made the order description longer than NMI allows
* Fixed checkout failing with "E_INVALID_SUBMISSION - The provided data is invalid" ("The value must contain more than 1 characters") when the order had an empty name, address, city or ZIP field, for example in a store that removes the address fields or a country without a postcode, or when WooCommerce could not read the customer's IP address; empty fields are now left out of the request
* Changed the order note for a cancelled, uncaptured payment to say the charge was voided rather than refunded
* Added recovery of a payment that NMI refuses as a duplicate: when an earlier attempt for the same order went through (for example, after a timeout), the order is completed with that payment instead of being left unpaid
* Added a check before charging an order whose earlier payment attempt got no clear answer from NMI (for example, a timeout): the earlier payment is used if it went through, and the order is not charged again while that can't be checked or a different earlier payment for it still stands; a second payment for the order also waits while the first is still on its way to NMI
* Added an "Allow NMI to charge this order again" order action, for an order that can't be charged again because its earlier payment attempt couldn't be checked (for example, when NMI's Query API refuses the Private Key)
* Fixed the privacy eraser's order retention check, which treated every order as past the retention period
* Fixed an authorized order not being captured on a status change after a privacy erasure request had removed its NMI charge details
* Changed the duplicate recovery to use only a payment from the last two days, for the same customer, that is not already recorded on another order and still holds the customer's money
* Fixed a checkout whose reply from NMI timed out marking the order Failed after a second attempt had already paid it with that charge
* Updated "WC tested up to" header to 11.4
* Updated "Tested up to" header to 7.2

= 2.0.0 =
* Upgrade notice: the plugin now uses NMI's v5 Payments API. Username/password authentication (the API Keys option) is removed and a Private Key is required. Sites still using username/password are switched off at checkout, with an admin notice, until a Private Key is saved.
* Upgrade notice: if you have custom code on the `wc_nmi_request_args` filter, move it to `wc_nmi_v5_request_args( $args, $order, $endpoint )`, which uses the nested v5 fields (endpoint: sale, auth, capture, void, refund). An admin notice is shown while code still hooks the old filter.
* Switched from transact.php to the NMI v5 Payments API
* Removed username/password authentication
* Replaced the `wc_nmi_request_args` filter with `wc_nmi_v5_request_args`
* Added the endpoint as a second argument to the `wc_nmi_request_url` filter; a filtered transact.php URL is moved to /api/v5/payments/ on the same host
* Hook data in `woocommerce_nmi_error_message` and `wc_gateway_nmi_process_payment` now uses v5 response keys (id, auth_code, response_text)
* Integrated with the processor contract of the WooCommerce Apple Pay and Google Pay extension
* Fixed Apple Pay and Google Pay not taking priority over a leftover card token
* Orders now store the card last 4 digits and type, taken from NMI's response
* Collect.js card types are now checked on the server; a payment NMI approves for a card type that isn't accepted is voided, or the order is held for review if the void fails
* An empty phone number is no longer sent to NMI
* Fixed an empty gateway response marking an order as paid or captured
* Fixed admin notices showing twice and the gateway being rebuilt for capture and void
* Added a warning when no Public Tokenization Key is set, as card numbers then post through your server (Direct Post)
* The checkout no longer stays blocked when Collect.js fails to load; an error is shown instead
* Collect.js is no longer loaded on the cart page, the order received page or block checkout pages
* Block checkout: Collect.js timeout handling, card fields kept inside their border, wider expiry field, no stray "0" without card icons
* The Public Tokenization Key is escaped in the Collect.js script tag
* Debug log now masks the card number and CVV
* Updated compatibility info to WordPress 7.1
* Updated "WC tested up to" header to 11.3
* Requires PHP 7.0 or higher and WordPress 4.7 or higher (the minimum for WooCommerce 3.3)
* Added links to the documentation on the Plugins screen, the settings page and in the readme

= 1.2.11 =
* Changed wording for Test Mode to Sandbox Mode
* Used sandbox.nmi.com domain for newer sandbox accounts
* Updated compatibility info to WordPress 6.9
* Updated "WC tested up to" header to 10.6

= 1.2.10 =
* Removed jquery-payment script handle
* Fixed state being passed as NA when the address fields are empty

= 1.2.9 =
* Made compatible with Theme high multi step checkout
* Added backward compatibility for refunds
* Updated "WC tested up to" header to 10.3

= 1.2.8 =
* Made compatible with Avada multi step checkout
* Updated "WC tested up to" header to 10.1

= 1.2.7 =
* Updated "WC tested up to" header to 10.0

= 1.2.6 =
* Added better error handling for card fields validation
* Fixed issues with WC version < 8.4.0
* Fixed gateway log URL
* Updated "WC tested up to" header to 9.9

= 1.2.5 =
* Added filter for capturing on order status change
* Fixed PHP notice on loading translation
* Fixed issue with data erasure
* Updated compatibility info to WordPress 6.8

= 1.2.4 =
* Added card validation error to order notes when collect.js is disabled
* Updated "WC tested up to" header to 9.8

= 1.2.3 =
* Added block checkout styling improvements
* Updated compatibility info to WordPress 6.7
* Updated "WC tested up to" header to 9.5

= 1.2.2 =
* Set order status to Failed only once on unsuccessful capture from Edit Order screen
* Added "Capture authorized transaction on status change" option
* Prevent blocking the billing details area for distraction free checkout
* Updated "WC tested up to" header to 9.4

= 1.2.1 =
* Fixed error message not showing on block checkout
* Fixed issue with collect.js being enqueued everywhere
* Updated compatibility info to WordPress 6.6
* Updated "WC tested up to" header to 9.2

= 1.2.0 =
* Added checkout block payments support
* Updated “WC tested up to” header to 9.0

= 1.1.7 =
* Fixed CSS issue with FunnelKit plugin
* Updated "WC tested up to" header to 8.7
* Updated compatibility info to WordPress 6.5

= 1.1.6 =
* Updated "WC tested up to" header to 8.3
* Updated compatibility info to WordPress 6.4
* Declared incompatibility with cart and checkout blocks

= 1.1.5 =
* Updated "WC tested up to" header to 8.2

= 1.1.4 =
* Updated "WC tested up to" header to 8.0
* Updated compatibility info to WordPress 6.3

= 1.1.3 =
* Made compatible with LaForat theme
* Updated "WC tested up to" header to 7.7

= 1.1.2 =
* Made compatible with WooCommerce HPOS
* Fixed captured payments being voided on cancelling orders
* Updated compatibility info to WordPress 6.2
* Updated "WC tested up to" header to 7.5

= 1.1.1 =
* Made compatible with Avada Checkout
* Made compatible with Woolentor plugin
* Added minor improvements in code base
* Updated "WC tested up to" header to 7.0
* Updated compatibility info to WordPress 6.1
* Fixed PHP notices

= 1.1.0 =
* Capture or void payment if the order is authorized regardless of whether it was changed from on-hold or not
* Saved "authcode" from transaction response to order meta
* Made compatible with CheckoutWC plugin
* Updated "WC tested up to" header to 6.6
* Updated compatibility info to WordPress 6.0
* General code clean up

= 1.0.4 =
* Updated "WC tested up to" header to 6.0
* Updated compatibility info to WordPress 5.8
* Updated minimum WC version to 3.3
* Added filter on error message displayed at checkout
* Added error code alongside the failed transaction response reason in order notes

= 1.0.3 =
* Updated "WC tested up to" header to 4.8
* Compatible to WordPress 5.6

= 1.0.2 =
* Print failed transaction response reason in order notes
* Updated min WC version to 3.3 and "WC tested up to" header to 4.3
* Fixed order line items

= 1.0.1 =
* Updated “WC tested up to” header to 4.2

= 1.0.0 =
* Initial release version

== Upgrade Notice ==

= 2.0.0 =
Now uses NMI's v5 Payments API. Username/password login is removed: save a Private Key (NMI: Settings > Security Keys) or NMI is switched off at checkout. Code on wc_nmi_request_args must move to wc_nmi_v5_request_args.
