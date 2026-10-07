# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- Purchase event: the connected agent is named explicitly (`agent`) in the `purchase` push, as the Ovebot.ai tracking snippet documents, instead of relying on event.js reading it off the `chat` push.

## [1.1.0] - 2026-10-06

### Added

- Product feed: `sku` (reference), `gtin` (EAN-13, else UPC) and `additional_image_link` (the other images, in position order) per item, present only when the product or combination has a value.
- Purchase event: the order lines are sent as `items` (`item_id` = the feed's `ref`, unit price per the shop's tax display, amounts in the order currency).
- "Add to cart button" switch in Settings > Product feed, synced to the account as `products.add_to_cart` (on by default, like "Recommend products").
- Storefront "Add to cart" from the chat (`window.ovebotaiAddToCart`), through the native cart controller and PrestaShop's own `updateCart` event so the mini-cart, modal and tracking modules react as for a normal click; the page is reloaded after a successful add on checkout pages.
- Cart sync: a new `cart` module front controller returns the visitor's cart (`{count, items}`), re-sent to the widget as `ovebot_ai.push(['cart', ...])` after every cart change.

### Changed

- The "Start Free" link no longer carries a plan parameter; only the shop domain is pre-filled.

## [1.0.0] - 2026-09-22

### Added

- Initial release: OAuth (PKCE) connection to Ovebot.ai, 4-step setup wizard, dashboard, settings (chat widget, product feed, order tracking API, appearance), knowledge base sync from CMS pages with automatic resync on edit/delete, live product feed, order lookup endpoint with HTTP Basic + rate limiting, courier tracking-number finders (native + Sameday, FAN Courier, Cargus, DPD, GLS, FedEx), storefront chat widget and purchase event, multistore support (one connection per shop), Romanian translation.
