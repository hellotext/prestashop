# Changelog

## 1.1.0

- Products and combinations report the units left to sell, which Hellotext reads for Low-Stock Pouncer.

## 1.0.0

- Connect a shop to Hellotext from the module's page, without sharing passwords or pasting keys.
- A new connection syncs right away and runs on the storefront once the business approves it in Hellotext.
- Hellotext.js on every storefront page: page and product views, cart changes, signed-in customers. The homepage,
  category and product pages report their section.
- Push notifications set up automatically: the module serves its own service worker.
- Signed notices to Hellotext when orders, products, stock and customers change, and when a known shopper reaches the checkout.
- Signed read endpoint for customers, products, orders and checkout carts, used for imports and reconciliation.
- Cart links from Hellotext rebuild the cart and open the checkout.
- Diagnostics, connection test and disconnect in the back office.
