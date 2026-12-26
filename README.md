# Skladlink for 1C

A WordPress plugin that exchanges WooCommerce data with 1C over CommerceML 2: categories, products, variations, photos, prices, stock and orders.

Nothing has to be installed in 1C if its configuration can already exchange data with a website.

## Features

**From 1C to the site**

- Product groups become categories, with the same nesting.
- Products: name, SKU, description, categories, dimensions, weight and photos.
- Characteristics (size, colour) become variations.
- Prices, with a choice of the price type, and stock from all warehouses.

**From the site to 1C**

- New and changed orders with products, delivery, fees and the client.
- All orders, only orders of companies, or only orders chosen by hand.
- An order stays in the queue until 1C confirms that it has received it.

**Made for large catalogues**

- Only real changes are saved, so a repeated exchange takes little time.
- Long files are processed in parts, to stay within the time limits of the server.
- A photo is uploaded again only when it has changed.
- The page of the plugin shows what each exchange has done.

## What the plugin does not do

- It does not change orders on the site by documents from 1C.
- It does not import the additional properties of products as attributes.
- It does not send products from the site to 1C.

## Requirements

- WordPress 6.9 or later
- PHP 8.1 or later
- WooCommerce

## Installation

1. Install and activate WooCommerce, then this plugin.
2. Open **WooCommerce → Exchange with 1C** and set a username and a long password of Latin letters and digits.
3. In 1C, open the settings of the exchange with a website and enter the address shown on that page, the username and the password.
4. Make a backup of the site and run the first exchange, preferably on a test copy of the site.
5. After the first exchange choose the price type, then switch on sending orders.

## FAQ

**I already have products on the site. Will they be duplicated?**
Products with the same SKU are linked to the products of 1C. You can also turn on linking by the exact name. Products that match neither are created anew.

**1C says that the username or password is wrong.**
If they are right, the server may not pass the `Authorization` header to PHP. Ask the hosting provider to turn this on.

**1C receives orders but does not create documents.**
Turn on "Send every order as new and not paid" in the settings. The real status of the order is in the comment.

**What stays when I delete the plugin?**
The settings and temporary files are removed. The products, categories and photos stay, and so do their links with 1C and the marks of the orders sent to 1C.

## For developers

| Filter | Purpose |
| --- | --- |
| `skladlink_skip_product` | leave a product out |
| `skladlink_skip_offer` | leave a price and stock out |
| `skladlink_is_company` | decide whether an order is placed by a company |
| `skladlink_order_document` | change the document of an order for 1C |

```php
// Leave out products without a SKU.
add_filter(
	'skladlink_skip_product',
	fn( bool $skip, array $data ): bool => $skip || '' === $data['sku'],
	10,
	2
);
```

## License

[GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html). Author: [Tim Djol](https://timdjol.com).

This plugin is not affiliated with 1C Company. 1C is a trademark of its owner.
