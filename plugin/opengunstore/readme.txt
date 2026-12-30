=== OpenGunstore ===
Contributors: anji
Tags: woocommerce, ffl, firearms, checkout
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.6.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

FFL dealer search at checkout, split shipping for mixed carts, signed FFL copies and per-firearm serial numbers for WooCommerce.

== Description ==

OpenGunstore adds what a firearms dealer needs to a WooCommerce store: shoppers pick the FFL a firearm ships to at checkout, mixed carts ship firearms to the dealer and everything else home, customers upload their documents, and each firearm sold is recorded by serial number. It connects to the OpenGunstore POS when one is configured.

== Bundled data ==

* `data/ffl-list-2026-10.csv.gz`: ATF's public Listing of Federal Firearms Licensees for October 2026 (atf.gov). Checkout searches and verifies dealers against it when the data service is not configured or does not answer. Upload a newer monthly listing on the OpenGunstore Home page; keeping it current is the store's responsibility.
* `data/zip-centroids.csv.gz`: ZIP code centroids from the U.S. Census Bureau 2025 ZCTA Gazetteer, used to measure distance for ZIP searches.

Both are U.S. government public data.

== Changelog ==

= 1.6.4 =
* MAP pricing: the shop's price filter, sorting by price and price sliders use the advertised price of a product whose price is hidden. So does sorting by price in the Store API.

= 1.6.3 =
* MAP pricing: WooCommerce's AI shopping catalog (UCP) shows the advertised price of a product whose price is hidden, and its price filter compares that price. Its cart and checkout show the real price, as the store's do.
* MAP pricing: the Store API's price filter and price range use the advertised price too, and its product routes hide the price however the address is capitalised.

= 1.6.2 =
* Security: a WooCommerce REST key signs a request in only on the plugin's own POS routes.
* Checkout: an order whose card Payroc declines is marked failed at the block checkout too, and its stock is freed.
* Checkout: the dealer choice is cleared with the cart, and the page shows the dealer the server holds. The ship-home choice stays until the order is placed.
* Checkout: only firearms are sent to a dealer. The ammunition checkbox says what it does.
* Orders: a paid order waiting for stock shows as waiting, not as unpaid. A parcel is called insured with signature only when it holds a firearm.
* Email: a back-in-stock notice reaches the whole waiting list, 50 emails to a run. A review is asked for only while the order is still completed.

= 1.6.1 =
* Products: a post is listed as a "Buyer's guide" on a product page only when its title names that product's brand or model, not whenever it links to the product.
* SEO: WooCommerce's return-policy store data now refers to the same business as the rest of the site's structured data.

= 1.6.0 =
* POS: new route ffl-core/v1/digest-search, the pieces a featured products email could show (published, not sold out, not drop-ship), newest first, searchable by name or SKU; drop-ship listings too when asked (dropship=1, also on digest-cards).

= 1.5.0 =
* POS: a contact who unsubscribes, bounces or is marked as a complaint in FluentCRM is reported to the POS, whichever modules are switched on.
* POS: once FluentCRM is deactivated, the unsubscribe and manage-subscription links in email it already sent go to the POS's unsubscribe page; a mail client's one-click unsubscribe arrives there as one.
* POS: an event the POS does not know yet is sent again later, so the shop can be updated before the POS.
* POS: events reach the POS whenever the shop is connected to it, with or without FluentCRM.
* Marketing: without FluentCRM, a shop connected to the POS keeps its signup and model alert forms; what they collect goes to the POS, and the site sends no welcome email.
* Marketing: a model alert request is reported to the POS as a subscription too.
* Marketing: the welcome email (with the coupon reminder) and the new arrivals email can each be switched to the POS in Settings → Emails; the site then neither sends nor schedules them, and the signup forms no longer promise a coupon. The switches are offered, and count, only while the shop is connected to a POS.
* POS: new routes for the POS: ffl-core/v1/signup-coupon (a subscriber's signup coupon) and ffl-core/v1/digest-cards (new arrival cards); each new arrival is reported as a product.listed event.

= 1.4.0 =
* Web orders: a serial picked on the POS is written to the order, with a private order note. The customer gets no email.

= 1.3.2 =
* Security: the newsletter, back-in-stock and model-alert forms take a one-time token and a per-visitor limit, so they cannot be used to send mail to addresses that never asked. Clear the page cache after updating.
* Security: only an administrator can connect the store to a POS. Order tracking limits lookups per visitor and per email address. One signup coupon per mailbox, however the address is spelled.
* Security: documents uploaded at checkout that no order took are deleted after 7 days. Every public form's limit now holds when requests arrive at the same moment.
* Speed: redirects are one indexed lookup per page instead of reading the whole table; the 404 log skips missing files and drops entries older than 90 days; the checkout configuration is printed only on pages that use it; GA4 purchases are reported in the background.
* New Arrivals: two sends cannot run at once, and a send that stopped part-way picks up where it left off.

= 1.3.1 =
* Home: with the data service connected, the FFL list card shows when the data service last updated its ATF list, instead of the age of the backup list kept on this site.

= 1.3.0 =
* Orders: the FFL box is one card: status, dealer, signed copy, shipment split, and Change dealer with a More menu (C&R license, ATF eZ Check, Remove behind a confirmation). Serial numbers are typed on the order items and save once per line when you leave it; removing a saved serial needs Enter.
* Products: overwriting from or to the POS asks in a page dialog that says what is replaced.

= 1.2.0 =
* Checkout: the FFL selector is redesigned. One box takes a ZIP or a dealer's FFL number, Dealer / Pick up / C&R is a segmented choice, results are a selectable list and the chosen dealer shows as a card. Styling follows the theme; set `--ogs-accent` and `--ogs-radius` to adjust.

= 1.1.0 =
* New admin pages: Home (connection, FFL list and checkout status, orders that need attention, a first-run guide on new installs), Features (switch modules on and off) and Settings in five tabs.
* One place for the POS connection: Settings › Connection. The Dropship Settings page is gone; its address forwards there.
* The GA4 page opens while its measurement ID is still missing.
