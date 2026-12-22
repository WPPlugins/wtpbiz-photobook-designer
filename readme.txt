=== WTPBiz Photobook Designer for WooCommerce ===
Contributors: wtpbizofficial
Tags: photobook, personalization, product designer, woocommerce, photo book
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let customers personalise photo books, calendars and other print products with an online design editor, right inside your WooCommerce store.

== Description ==

Photobook connects your WooCommerce store to the Photobook design service. Customers open a full-screen design editor from the product page, upload their photos, personalise the design and add it to the cart. Every order keeps the customer's design, and orders are sent to your Photobook account for production.

**Features**

* "Personalise Design" button on product pages, styled to match your theme's Add to cart button.
* Full-screen design editor on your own store domain.
* Works with simple and variable products — assign a different template to each variation.
* The customer's design (Project ID) is shown in the cart, at checkout, on the order and in order emails.
* Logged-in customers can reopen or re-order their saved designs from My Account → Saved designs.
* Photobook products can only be added to the cart with a design.
* Orders with designs are sent to your Photobook account automatically, with retries and order notes.
* `[photobook_button]` shortcode for page builders and custom layouts.
* Custom button texts for product and shop pages.
* Plan status and renewal reminders on the Photobook settings page.
* Works with block (Full Site Editing) themes and classic themes, cart/checkout blocks and High-Performance Order Storage (HPOS).

**Requirements**

* WooCommerce 8.0 or later.
* A Photobook account. Templates are created in the Photobook admin; a paid plan is required to let customers personalise products.

== Installation ==

1. Upload the `wtpbiz-photobook-designer` folder to `/wp-content/plugins/`, or install the plugin through the **Plugins → Add New** screen.
2. Activate the plugin. WooCommerce must be active.
3. Set your store name under **Settings → General → Site Title** — it is used as your shop name in Photobook.
4. Go to **Photobook** in the admin menu and click **Connect to Photobook**. Register (or log in) on Photobook in the tab that opens; this page then updates to "Connected" on its own. No API keys to copy.
5. Create a template in the Photobook admin and copy its SKU.
6. Edit a product, open the **Photobook** tab and paste the SKU into **Template SKU**. For variable products you can set a SKU per variation.

== Frequently Asked Questions ==

= Do I need a Photobook account? =

Yes. The design editor and templates are provided by the Photobook service. The plugin connects your store to your account.

= Where does the button appear? =

Next to the Add to cart button on product pages that have a Template SKU. You can turn the automatic button off and place `[photobook_button]` anywhere instead, for example `[photobook_button product_id="34" text="Design your book"]`.

= Can customers buy a photobook product without a design? =

No. While your store is connected, products with a Template SKU can only be added to the cart from the design editor.

= What happens if my plan expires? =

The Photobook settings page shows your plan status, with a reminder before it expires and a notice when it has expired.

= Where can I see whether an order was sent to Photobook? =

In the order notes. You can resend an order with **Order actions → Send order to Photobook**.

= What happens to my Template SKUs if I remove the plugin? =

Deactivating the plugin keeps everything. Deleting it permanently removes the Template SKUs on your products, the store connection and the settings, so every product must be set up again after reinstalling. Orders and their Project IDs are not removed.

== External services ==

This plugin connects to the Photobook service operated by WTPBIZ (https://photobook-woo.wtpbiz.com). The service provides the design editor and templates, stores customer designs and receives orders for production. The plugin does not work without it.

Data is sent in these cases:

* **Connecting your store** (when an administrator clicks "Connect to Photobook"): your shop name and site URL are sent to Photobook so it can register your store and return a store key, which is stored encrypted in your database and sent with every later request so Photobook knows the request comes from your store.
* **Plan status** (on Photobook admin pages, at most once an hour): your shop name is sent to read your plan and its expiry date.
* **Saved designs** (on the My Account → Saved designs page, for logged-in customers): the customer's email address and your shop name are sent to Photobook to list the designs that customer has saved, so they can reopen or re-order them.
* **Design editor** (when a customer clicks "Personalise Design"): the editor is loaded from the Photobook service with the product ID, product name, price, currency, template SKU, site language, shop name and — if the customer is logged in — the customer's email address. Photos and designs the customer creates are stored by the service.
* **Orders** (when an order containing a personalised product is marked Processing or Completed): the order ID and number, order date, currency, customer name, email address, phone number, billing and shipping address, ordered products, prices, shipping methods and the design (Project) IDs are sent so the order can be produced.

Terms of service: https://www.wtpbiz.com/terms-and-conditions
Privacy policy: https://www.wtpbiz.com/wtpbiz-photobook-designer-privacy-policy

== Screenshots ==

1. Settings: customise the button text for product and shop pages, or place it anywhere with the [photobook_button] shortcode.
2. Connect your WooCommerce store to your Photobook account from the plugin dashboard.
3. Create your Photobook account; your store is linked automatically during connection.
4. Once connected, the dashboard shows your plan status and renewal date.
5. Customers see a "Personalise Design" button on the product page.
6. The full-screen design editor: customers upload their own photos to fill the book.
7. Customers arrange pages, adjust images and apply filters, then add the design to the cart.
8. The personalised design is added to the cart with its Project ID and bought like any product.

== Changelog ==

= 1.0.1 =
* Dynamic design editor link per product (new Photobook server).
* Shop name taken from the Site Title.
* Orders with designs are sent to Photobook automatically.
* Plan status and renewal reminders on the Photobook page.
* Photobook products behave like normal products while the store is disconnected.
* Privacy policy text, WordPress.org review fixes.

= 1.0.0 =
* First release.
