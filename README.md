# Hellotext for PrestaShop

Connects a PrestaShop shop to [Hellotext](https://www.hellotext.com): customers, catalog, carts and orders flow
into Hellotext so the shop can run its playbooks (cart recovery, order updates, cross-sell, back in stock…).

Works with PrestaShop 1.7.7 to 9.x and PHP 7.2 or newer. The shop must be served over HTTPS.

## Install

1. Download `hellotext.zip` from the [latest release](https://github.com/hellotext/prestashop/releases/latest).
2. In the back office, go to **Modules → Module Manager → Upload a module** and choose the file.
3. Open the module and click **Connect to Hellotext**. Sign in, confirm the business, and you come back connected.
4. In Hellotext, open **Settings → Integrations → PrestaShop** and click **Approve shop**. Until then the shop
   syncs, but sends no messages and loads nothing on the storefront.

In a multistore installation, select one shop in the multistore menu and connect it; each shop connects separately.

## How it works

| Piece | What it does |
| --- | --- |
| `hellotext.php` | Install, configuration page, hooks that notice changes |
| `classes/HellotextStorefront.php`, `views/js/hellotext.js` | Loads Hellotext.js and reports page, product and cart activity |
| `views/js/hellotext-sw.js` | Push service worker, served from the shop's origin; its scope is the module's folder |
| `controllers/front/api.php` | Signed reads Hellotext uses: status, customers, products, orders |
| `controllers/front/cart.php` | Opens a signed cart link from Hellotext and goes to checkout |
| `controllers/front/cartstate.php` | The visitor's own cart, for the storefront script |
| `classes/HellotextHttp.php` | The connection code exchange and the signed webhooks |
| `classes/HellotextPayload.php` | Customer, product and order payloads |

**Connection.** The Connect button sends the merchant to Hellotext with the shop's URL and a random state.
After confirming, Hellotext sends the browser back here with a single-use code, which the module trades
server to server for the connection's settings: the business, an installation key and a shared secret.
No PrestaShop password, API key or webservice access is ever involved. The storefront script and its endpoints
stay off until Hellotext sends the signed `approve` call, after the business approves the shop.

**Signing.** Both directions are signed with the shared secret: hex HMAC-SHA256 of
`timestamp\nMETHOD\npath?query\nbody`, sent in `X-Hellotext-Timestamp` and `X-Hellotext-Signature`, valid for
five minutes.

**Orders come from the backend.** Order, refund and fulfilment changes are reported by the order hooks, never by
the browser. When an order is placed in the storefront the module stores the shopper's `hello_session` cookie
with it, so Hellotext attributes the order to the visit. Each checkout page whose cart has a buyer (a customer, or a
guest who gave their email) sends `checkout.started` with the cart and that session; Hellotext reads the cart
back and records the start once. A campaign link's `hello_session` in the URL wins over the cookie, as in
Hellotext.js, and cart links keep it on their way to the checkout. Webhooks only name what changed; Hellotext reads the
current state back. They are sent after the response with a 3-second timeout: Hellotext's reconciliation every
15 minutes catches anything lost while it was unreachable.

**Push.** The module ships its own service worker and passes it to Hellotext.js, so merchants upload nothing.
Push starts once the business has a Push channel, over HTTPS, and only asks visitors through Hellotext's own
prompts (the Smart Alert or a popup).

**Privacy.** Payloads carry only what Hellotext's features need: customer name, email, phone and newsletter
choice; product catalog data; order totals, lines, state history and shipping address. Uninstalling the module
tells Hellotext to forget the connection.

## Develop

```bash
php tests/run.php          # signatures and time zones
bin/build                  # hellotext.zip
```

`HELLOTEXT_APP_URL` (environment variable of the PHP process) points the module at a local Hellotext. Nothing in
the back office can change where the shop's data goes.

The Rails side lives in `hellotext/hellotext` (`app/integrations/prestashop`, `docs/integrations/prestashop.md`).
