# KramKit Checkout Adyen

Use the installed Adyen Magento extension for one-time card payments and three redirect methods. The extension determines which methods are eligible for the cart, sends the payment request, processes the return and handles notifications.

| Magento method | Shopper experience |
| --- | --- |
| `adyen_cc` | Adyen Web card fields on a separate payment step. Order placement uses encrypted card fields. A redirect can follow for 3D Secure. |
| `adyen_ideal` | iDEAL or Wero through Adyen's hosted selection and redirect. |
| `adyen_trustly` | Trustly redirect. |
| `adyen_twint` | TWINT redirect. |

## Install with Composer

This release candidate is for staging and provider sandbox testing. From your staging Magento project root, install the exact candidate with Composer.

```sh
composer require 'kramkit/module-checkout-adyen:0.1.0-rc.1'
```

## Install and configure

1. Install KramKit Checkout 0.6.2 or a later 0.6 release and `adyen/module-payment` 11.5.0 with their dependencies. Deploy this adapter under `app/code/KramKit/CheckoutAdyen` or through your Composer repository. Enable `Adyen_Payment` and `KramKit_CheckoutAdyen`, run the Magento upgrade and include the module in compilation and storefront static content deployment.
2. Use HTTPS, synchronous order placement and the standard Adyen return URL. Set the merchant account, environment, keys and client key allowed origins in the official extension. Configure the standard webhook at the secure store URL followed by `/adyen/webhook`. The adapter checks for a webhook username, password and HMAC key for the active environment before offering a payment method. Configure the live endpoint prefix before using live mode. Keep the provider's Content Security Policy settings.
3. Enable payment methods in the Adyen configuration. For cards, set **3D Secure 2 authentication flow** to **Redirect 3D Secure 2**. Cardholder name settings come from Adyen. The adapter does not change the merchant's authentication policy.
4. Choose the supported entries for the store view under **Sales → KramKit Checkout**. Run `php bin/magento kramkit:checkout:status --store=default --payments --check` with that view's code. Review the saved selection and any setup messages.
5. Serve the original `Adyen_Payment/js/adyen.js` and `Adyen_Payment/css/adyen.css` files from the installed extension without minification, bundling or CDN rewriting. A cross-origin static asset host must allow anonymous CORS. The loader checks both files against the Adyen Web 6.48.1 integrity hashes for this extension version. Retest the integration and its hashes before changing versions.

## Scope and testing

Only the card step loads Adyen Web. A bank method must be returned for the quote without an outstanding issuer list or form fields. Use standard checkout for native in-page 3D Secure, saved cards, installments, Click to Pay, Brazilian real card payments in Brazil, custom PWA origins, partial payments and methods requiring extra fields or QR actions.

After Magento places an order, the adapter reads its payment status using a single-use session reference valid for five minutes. It accepts a final Authorised or Received result or a GET redirect to a supported Adyen endpoint in the configured environment. For cards, it also handles Adyen-hosted 3D Secure POST actions containing exactly `MD` and `PaReq`. The single-use verification page posts these fields directly to the approved Adyen challenge URL. No challenge values are placed in the address bar. For other outcomes, check the existing order and payment status before retrying. Follow the extension's notification and fulfillment rules.

Test a new card with and without a challenge, a refusal, a cancelled redirect and each configured bank method with eligible accounts and currencies. Verify the Magento order amount, transaction reference, webhooks and final payment state in the Adyen test environment. Repeat for a guest and a signed-in shopper.

Use the Customer Area to test a standard webhook. Confirm both the 202 response and a corresponding notification in Magento. Check the notification processor, the order payment state and the transaction reference after authorization and capture. A repeated event should not add another payment. The local configuration check cannot confirm credential validity or external delivery.

See [webhook setup](https://docs.adyen.com/plugins/adobe-commerce/set-up-adyen-customer-area?tab=manual_2), [redirect 3D Secure](https://docs.adyen.com/online-payments/3d-secure/redirect-3ds2/web-component), [Adyen's Adobe Commerce integration](https://docs.adyen.com/plugins/adobe-commerce/headless-integration) and [Adyen Web Card Component](https://docs.adyen.com/payment-methods/cards/web-component/).

## Third-party software

KramKit develops this extension independently. Product names identify compatible services and software. The trademarks belong to their respective owners. References to these products do not imply sponsorship or endorsement. The [MIT license](LICENSE) covers KramKit code. Each external package or service retains its own terms.
