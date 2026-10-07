/* Ovebot.ai - "Add to cart" from chat + cart sync.
 *
 * Registered by src/Storefront/WidgetRenderer.php only when the module's "Add
 * to cart button" setting is on. The chat options pushed with the page point
 * the widget at window.ovebotaiAddToCart and carry the cart as it was when the
 * page rendered (cart_count / cart_items); `ovebotaiCart` (addJsDef) carries
 * the URLs and token this script needs.
 */
(function (window) {
	'use strict';

	var config = window.ovebotaiCart || {};

	var ADD_URL  = config.add_url || '';
	var SYNC_URL = config.sync_url || '';
	var TOKEN    = config.token || '';

	// Checkout pages already show the cart, so after a successful add from chat
	// the page is reloaded. A checkout page is one the module flagged by
	// controller (order / order-opc) or whose URL contains "checkout".
	function onCheckoutPage() {
		if (config.checkout) {
			return true;
		}

		return /checkout/i.test(window.location.href);
	}

	function reloadIfCheckout(result) {
		if (result === true && onCheckoutPage()) {
			window.location.reload();
		}
	}

	function queue() {
		window.ovebot_ai = window.ovebot_ai || [];
		return window.ovebot_ai;
	}

	function parseJson(text) {
		try {
			return JSON.parse(text) || {};
		} catch (e) {
			return {};
		}
	}

	// Same-origin form POST without depending on the theme's jQuery. done(null) on HTTP errors.
	function post(url, body, done) {
		var xhr = new XMLHttpRequest();

		xhr.open('POST', url, true);
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
		xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
		xhr.onreadystatechange = function () {
			if (xhr.readyState === 4) {
				done(xhr.status >= 200 && xhr.status < 300 ? parseJson(xhr.responseText) : null);
			}
		};
		xhr.send(body || '');
	}

	// ── Cart sync ────────────────────────────────────────────────────────────

	// The cart the widget already knows about: the one rendered with the page
	// (the 'chat' options pushed before this script), then every one we send.
	var state = (function () {
		var q = queue();

		for (var i = (q.length || 0) - 1; i >= 0; i--) {
			if (q[i] && q[i][0] === 'chat' && q[i][1]) {
				return JSON.stringify({ count: q[i][1].cart_count || 0, items: q[i][1].cart_items || [] });
			}
		}

		return '';
	})();

	var syncTimer = null;

	function syncCart() {
		if (!SYNC_URL) {
			return;
		}

		post(SYNC_URL, '', function (json) {
			if (!json || typeof json.count === 'undefined') {
				return;
			}

			var next = JSON.stringify(json);

			if (next === state) {
				return;
			}

			state = next;
			queue().push(['cart', json]);
		});
	}

	// Several cart requests usually fire together (add + mini-cart refresh).
	function scheduleSync() {
		clearTimeout(syncTimer);
		syncTimer = setTimeout(syncCart, 300);
	}

	// PrestaShop's own cart events (core.js emits them after every add / edit
	// / remove, from product pages, the cart page and the checkout).
	function bindPrestashopEvents() {
		var ps = window.prestashop;

		if (!ps || typeof ps.on !== 'function') {
			return false;
		}

		ps.on('updateCart', scheduleSync);
		ps.on('updatedCart', scheduleSync);

		return true;
	}

	if (!bindPrestashopEvents()) {
		// `prestashop` is defined by the theme's core.js, which may load after us.
		document.addEventListener('DOMContentLoaded', bindPrestashopEvents);
	}

	// Any jQuery AJAX call that touches the cart controller (themes / modules
	// that bypass the events above) - except our own endpoint.
	if (window.jQuery) {
		window.jQuery(document).ajaxComplete(function (event, xhr, settings) {
			if (!settings || !settings.url || !/cart/i.test(settings.url) || settings.url === SYNC_URL) {
				return;
			}

			scheduleSync();
		});
	}

	// ── Add to cart ──────────────────────────────────────────────────────────

	// What the widget expects back: true, false, or { redirect: "..." } (a
	// product with required customization fields -> its product page).
	function outcome(json, product) {
		if (json && json.success && !json.hasError) {
			return true;
		}

		if (json && json.hasError && product.url && needsProductPage(json)) {
			return { redirect: String(product.url) };
		}

		return false;
	}

	function needsProductPage(json) {
		var errors = json.errors;

		if (typeof errors === 'string') {
			errors = [errors];
		}

		if (!config.customization_error || !Array.isArray(errors)) {
			return false;
		}

		for (var i = 0; i < errors.length; i++) {
			if (String(errors[i]) === String(config.customization_error)) {
				return true;
			}
		}

		return false;
	}

	// The cart controller's own JSON (success / hasError) goes through the
	// same events the theme's add-to-cart button emits, so the mini-cart,
	// the "added to cart" modal and any tracking module react exactly as for
	// a normal click.
	function emitNative(json) {
		var ps = window.prestashop;

		if (!ps || typeof ps.emit !== 'function' || !json) {
			return;
		}

		if (json.hasError) {
			ps.emit('handleError', { eventType: 'addProductToCart', resp: json });
			return;
		}

		ps.emit('updateCart', {
			reason: {
				idProduct: json.id_product,
				idProductAttribute: json.id_product_attribute,
				idCustomization: json.id_customization,
				linkAction: 'add-to-cart',
				cart: json.cart
			},
			resp: json
		});
	}

	// product = { ref, sku, quantity, name, url, price, currency }
	// ref is the feed's ref: the product id, or "id-ipa" for a combination.
	window.ovebotaiAddToCart = function (product) {
		return new Promise(function (resolve) {
			product = product || {};

			var parts    = String(product.ref || '').split('-');
			var id       = parseInt(parts[0], 10) || 0;
			var ipa      = parseInt(parts[1], 10) || 0;
			var quantity = parseInt(product.quantity, 10) || 1;

			if (!id || !ADD_URL) {
				resolve(false);
				return;
			}

			var body = 'ajax=1&action=update&add=1'
				+ '&id_product=' + id
				+ '&id_product_attribute=' + ipa
				+ '&qty=' + quantity
				+ '&token=' + encodeURIComponent(TOKEN);

			post(ADD_URL, body, function (json) {
				var value = outcome(json, product);

				emitNative(json);
				scheduleSync();
				resolve(value);
				reloadIfCheckout(value);
			});
		});
	};

}(window));
