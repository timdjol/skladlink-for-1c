=== Skladlink for 1C ===
Contributors: timdjol
Tags: 1c, commerceml, woocommerce, stock, import
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Exchange WooCommerce data with 1C over CommerceML: categories, products, variations, photos, prices, stock and orders.

== Description ==

The plugin connects a WooCommerce shop with 1C using the standard exchange with a website (CommerceML 2). Nothing has to be installed in 1C if its configuration can already exchange data with a website.

**From 1C to the site**

* Product groups become categories, with the same nesting.
* Products: name, SKU, description, categories, dimensions, weight and photos.
* Characteristics (size, colour) become variations.
* Prices, with a choice of the price type, and stock from all warehouses.

**From the site to 1C**

* New and changed orders with products, delivery, fees and the client.
* All orders, only orders of companies, or only orders chosen by hand.
* An order stays in the queue until 1C confirms that it has received it.

**Made for large catalogues**

* Only real changes are saved, so a repeated exchange takes little time.
* Long files are processed in parts, without exceeding the time limits of the server.
* A photo is uploaded again only when it has changed.
* The page of the plugin shows what each exchange has done.

**What the plugin does not do**

* It does not change orders on the site by documents from 1C.
* It does not import the additional properties of products as attributes.
* It does not send products from the site to 1C.

The plugin does not connect to any external services: 1C connects to the site itself.

This plugin is not affiliated with 1C Company. 1C is a trademark of its owner.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Open WooCommerce → Exchange with 1C, set a username and a password.
3. In 1C, open the settings of the exchange with a website and enter the address shown on that page, the username and the password.
4. Make a backup of the site and run the first exchange. A test copy of the site is the best place for it.
5. After the first exchange choose the price type, then switch on sending orders.

== Frequently Asked Questions ==

= Which versions of 1C are supported? =

Those that can exchange data with a website in the CommerceML 2 format. Configurations differ, so check the first exchange on a copy of the site.

= I already have products on the site. Will they be duplicated? =

Products with the same SKU are linked to the products of 1C. You can also turn on linking by the exact name. Products that match neither are created anew.

= 1C says that the username or password is wrong =

Check that the password has only Latin letters and digits. If it is right, the server may not pass the Authorization header to PHP: ask the hosting provider to turn this on.

= 1C receives orders but does not create documents =

Turn on "Send every order as new and not paid" in the settings. The real status of the order is in the comment.

= What happens when I delete the plugin? =

The settings and temporary files are removed. The products, categories and photos stay, and so do their links with 1C, so that the exchange can go on after installing the plugin again. The marks of the orders sent to 1C stay in the orders too.

= Which hooks are there for developers? =

* `skladlink_skip_product` and `skladlink_skip_offer`: leave a product or a price out.
* `skladlink_is_company`: decide whether an order is placed by a company.
* `skladlink_order_document`: change the document of an order for 1C.

== Changelog ==

= 1.0.0 =
* First release.
