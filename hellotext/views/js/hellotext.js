/**
 * Hellotext for PrestaShop: loads Hellotext.js and reports what the shopper does on the storefront.
 *
 * - page.viewed on every page, product.viewed on product pages (and when another combination is picked);
 * - cart.added, cart.removed and cart.viewed, by comparing the cart with what was last reported;
 * - the signed-in customer, with the shop's signature, so Hellotext links the visit to them.
 *
 * Orders are not reported from here: the shop's backend reports them. Every failure stays in the console;
 * nothing here can break the storefront or the checkout.
 *
 * @license Hellotext Module License (see LICENSE)
 */
(function () {
  'use strict';

  var element = document.getElementById('hellotext-config');
  if (!element || window.hellotextPrestashopStarted) {
    return;
  }
  window.hellotextPrestashopStarted = true;

  var config;
  try {
    config = JSON.parse(element.textContent);
  } catch (error) {
    return;
  }

  var referencePrefix = 'prestashop:' + config.installationKey + ':';
  var sdk;

  function warn(message) {
    if (window.console && console.warn) {
      console.warn('Hellotext PrestaShop: ' + message);
    }
  }

  function cookie(name) {
    var match = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
    try {
      return match ? decodeURIComponent(match[1]) : null;
    } catch (error) {
      return null;
    }
  }

  function storage() {
    try {
      return window.sessionStorage;
    } catch (error) {
      return null;
    }
  }

  function track(action, params) {
    return Promise.resolve(sdk.track(action, params)).then(function (response) {
      if (!response || response.failed) {
        throw new Error(action + ' was not accepted');
      }
      return response;
    });
  }

  function loadSdk() {
    if (window.Hellotext) {
      return Promise.resolve(window.Hellotext.default || window.Hellotext);
    }

    return new Promise(function (resolve, reject) {
      var script = document.createElement('script');
      script.src = config.sdkUrl;
      script.async = true;
      script.onload = function () {
        window.Hellotext ? resolve(window.Hellotext.default || window.Hellotext) : reject(new Error('SDK missing'));
      };
      script.onerror = function () {
        reject(new Error('Hellotext.js could not be loaded from ' + config.sdkUrl));
      };
      document.head.appendChild(script);
    });
  }

  // Identity --------------------------------------------------------------------------------------------------

  // The proof is requested for this visit's session, so it is never read from a cached page.
  function fetchIdentity() {
    // With friendly URLs the module link has no query string yet.
    var url = new URL(config.identityUrl, window.location.href);
    url.searchParams.set('session', sdk.session);

    return fetch(url.toString(), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      cache: 'no-store'
    }).then(function (response) {
      return response.ok ? response.json() : Promise.reject(new Error(response.status));
    }).then(function (data) {
      return data && data.identity ? data.identity : null;
    });
  }

  function identify() {
    var current = cookie('hello_user_id');

    return fetchIdentity().then(function (identity) {
      // The shopper signed out, or another customer signed in on this browser.
      if (current && cookie('hello_user_source') === 'prestashop' && (!identity || identity.id !== current)) {
        sdk.forget();
      }
      if (!identity) {
        return;
      }

      return Promise.resolve(sdk.identify(identity.id, {
        source: 'prestashop',
        prestashop: { timestamp: identity.timestamp, signature: identity.signature }
      }));
    }).catch(function () {
      warn('customer identification failed');
    });
  }

  // Products --------------------------------------------------------------------------------------------------

  var viewed = {};

  function trackProduct(idCombination) {
    var product = config.product;
    if (!product) {
      return;
    }

    var payload = (idCombination && product.combinations[String(idCombination)]) || product.parent;
    if (viewed[payload.reference]) {
      return;
    }
    viewed[payload.reference] = true;

    track('product.viewed', {
      url: window.location.origin + window.location.pathname,
      object_parameters: payload
    }).catch(function () {
      delete viewed[payload.reference];
      warn('product event failed');
    });
  }

  // Cart ------------------------------------------------------------------------------------------------------

  var cartKey = 'hellotext-prestashop-cart:' + config.businessId + ':' + config.installationKey;
  var cartQueue = Promise.resolve();
  var cartRefresh = null;

  function validItems(items) {
    return Array.isArray(items) && items.every(function (item) {
      return item && item.product && typeof item.product.reference === 'string' &&
        item.product.reference.indexOf(referencePrefix) === 0 && item.quantity > 0 && item.price;
    });
  }

  function byReference(items) {
    var result = {};
    items.forEach(function (item) {
      result[item.product.reference] = item;
    });
    return result;
  }

  function savedCart() {
    try {
      var saved = JSON.parse(storage().getItem(cartKey));
      return validItems(saved) ? saved : null;
    } catch (error) {
      return null;
    }
  }

  function saveCart(items) {
    try {
      storage().setItem(cartKey, JSON.stringify(items));
    } catch (error) {
      // Optional: without storage, each page compares with an empty baseline.
    }
  }

  /** Reports what changed since the last accepted report; CartService uses absolute quantities. */
  function reportCart(items) {
    cartQueue = cartQueue.then(function () {
      var previous = savedCart();
      var before = byReference(previous || []);
      var after = byReference(items);
      var events = [];

      if (previous === null) {
        if (items.length) {
          events.push(['cart.viewed', items]);
        }
      } else {
        events.push(['cart.removed', previous.filter(function (item) { return !after[item.product.reference]; })]);
        events.push(['cart.added', items.filter(function (item) {
          var old = before[item.product.reference];
          return !old || item.quantity > old.quantity;
        })]);
        events.push(['cart.viewed', items.filter(function (item) {
          var old = before[item.product.reference];
          return old && (item.quantity < old.quantity || Number(item.price.amount) !== Number(old.price.amount));
        })]);
      }

      return events.reduce(function (chain, event) {
        return event[1].length ? chain.then(function () {
          return track(event[0], { object_parameters: { source: 'prestashop', items: event[1] } });
        }) : chain;
      }, Promise.resolve()).then(function () {
        saveCart(items);
      });
    }).catch(function () {
      // The baseline is kept: the next refresh reports the pending changes again.
      warn('cart update failed');
    });

    return cartQueue;
  }

  function refreshCart() {
    if (cartRefresh) {
      return cartRefresh;
    }

    cartRefresh = fetch(config.cartUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' })
      .then(function (response) {
        return response.ok ? response.json() : Promise.reject(new Error(response.status));
      })
      .then(function (data) {
        if (data && validItems(data.items)) {
          return reportCart(data.items);
        }
      })
      .catch(function () {
        warn('cart unavailable');
      })
      .then(function () {
        cartRefresh = null;
      });

    return cartRefresh;
  }

  // Start -----------------------------------------------------------------------------------------------------

  function start(Hellotext) {
    sdk = Hellotext;

    return Promise.resolve(sdk.initialize(config.businessId, {
      apiRoot: config.apiRoot,
      // The module's own worker: Push starts once the business has a Push channel, and never prompts by itself.
      push: { serviceWorkerUrl: config.pushWorkerUrl }
    })).catch(function (error) {
      // A widget that fails to load (a popup or webchat) must not stop tracking and identification.
      warn('a widget did not load (' + (error && error.message ? error.message : 'unknown error') + ')');
    }).then(function () {
      // Initializing builds a new page: set its section, which every event of this page reports, Webchat
      // messages included.
      if (sdk.page) {
        sdk.page.section = config.pageSection;
      }
    }).then(identify).then(function () {
      track('page.viewed', { object_parameters: { source: 'prestashop' } }).catch(function () {
        warn('page event failed');
      });

      if (config.product) {
        trackProduct(config.product.selected);
      }
      // The identification above is already in flight; the product view and cart keep their own order.
      if (config.orderConfirmation) {
        saveCart([]);
      } else {
        refreshCart();
      }

      var prestashop = window.prestashop;
      if (prestashop && typeof prestashop.on === 'function') {
        prestashop.on('updateCart', function () {
          refreshCart();
        });
        prestashop.on('updatedProduct', function (event) {
          if (event && event.id_product_attribute) {
            trackProduct(event.id_product_attribute);
          }
        });
      }
    });
  }

  loadSdk().then(start).catch(function (error) {
    window.hellotextPrestashopStarted = false;
    warn('could not start (' + (error && error.message ? error.message : 'unknown error') + ')');
  });
})();
