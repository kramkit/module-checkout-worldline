# KramKit Checkout for Worldline Direct

This optional module connects KramKit Checkout to the official Worldline Direct Hosted Checkout extension. Worldline collects payment on its hosted page and handles the order, payment result and eligible cart recovery through its Magento extension. The adapter sends the shopper to Worldline after KramKit verifies the order review, payment availability, checkout agreements and checkout protection checks.

The adapter uses the official Worldline Magento services. It adds no storefront scripts or payment fields, and starts the hosted session only when the shopper submits the order.

## Install with Composer

This release candidate is for staging and provider sandbox testing. From your staging Magento project root, install the exact candidate with Composer.

```sh
composer require 'kramkit/module-checkout-worldline:0.1.0-rc.1'
```

## Requirements and installation

Use Magento 2.4.7 or later within the 2.4 release line, PHP 8.2 or later within the 8.x release line, and KramKit Checkout 0.6.2 or a later 0.6 release. The official extension contract was checked against Hosted Checkout 1.63.0 and Payment Core 2.62.0. Optional single buttons were checked against Redirect Payment 1.62.0.

1. Install the official Worldline packages through Adobe Commerce Marketplace or the GitHub repositories listed in the [Worldline Magento guide](https://docs.direct.worldline-solutions.com/en/integration/how-to-integrate/plugins/magento). The Composer packages are `worldline/module-magento-payment-hosted-checkout` and its dependency `worldline/module-magento-payment-core`. Install `worldline/module-magento-payment-redirect-payment` for the supported individual redirect methods.
2. Install `kramkit/module-checkout-worldline` or extract the module to `app/code/KramKit/CheckoutWorldline`. Enable `KramKit_CheckoutWorldline` alongside the official Worldline modules, then run the Magento setup and deployment steps for your environment.
3. Configure the Worldline merchant connection and webhooks for the relevant store scope. Enable Hosted Checkout in Worldline, turn off its Vault option, and allow **Worldline hosted checkout** in the KramKit Checkout payment settings.
4. To offer individual methods, enable Worldline Redirect Payment and the individual buttons, with its Vault option off. Add the supported methods to the KramKit Checkout allowed payments for that store view.

## Payment methods

The generic Worldline hosted page lets the shopper select an enabled payment method on Worldline. The optional individual buttons include Alipay+, Bancontact, bank transfer, Bizum, EPS, iDEAL | Wero, Intersolve, Klarna Pay Now, Klarna Pay Later, Klarna Financing, MB Way, Multibanco, PayPal, PostFinance Pay, Przelewy24, TWINT, WeChat Pay and Wero. Magento and Worldline determine the resulting availability for the cart.

Use standard checkout for Worldline inline card collection, merchant checkout wallet buttons, stored methods and other individual buttons. Worldline creates the Magento order later in this flow, so carts with required KramKit order questions use other payment methods or standard checkout.

## Store validation

Use Worldline Test mode first. Verify guest and signed-in redirects, accepted payments, cancellation, webhook processing, and cart recovery with your configured store and payment methods. The handoff accepts official Worldline hosted page destinations for the selected environment.

## Third-party software

KramKit develops this extension independently. Product names identify compatible services and software. The trademarks belong to their respective owners. References to these products do not imply sponsorship or endorsement. The [MIT license](LICENSE) covers KramKit code. Each external package or service retains its own terms.
