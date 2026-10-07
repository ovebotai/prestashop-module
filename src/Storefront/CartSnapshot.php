<?php
/**
 * Ovebot AI - AI Chatbot, Live Chat & AI Sales Agent
 *
 * @author    AWeb Design SRL
 * @copyright 2026 AWeb Design SRL
 * @license   https://opensource.org/licenses/MIT MIT License
 */

namespace Ovebotai\Storefront;

use Context;
use Ovebotai\Service\Text;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The visitor's cart in the shape the widget expects for cart_count /
 * cart_items and for ovebot_ai.push(['cart', ...]): 'ref' is the feed's ref
 * (product id, or "id-ipa" for a combination), 'price' the unit price the way
 * the feed computes it (tax per PS_TAX, reductions applied) in the visitor's
 * currency, 'sku' only when the product (or combination) has a reference.
 */
class CartSnapshot
{
    /** @var Context */
    private $context;

    public function __construct(Context $context)
    {
        $this->context = $context;
    }

    /**
     * @return array ['count' => int, 'items' => array]
     */
    public function build()
    {
        $cart = $this->context->cart;
        if (!$cart || !$cart->id) {
            return ['count' => 0, 'items' => []];
        }

        $currency = isset($this->context->currency->iso_code) ? (string) $this->context->currency->iso_code : '';
        $products = $cart->getProducts();

        $count = 0;
        $items = [];

        foreach (is_array($products) ? $products : [] as $product) {
            $quantity = (int) $product['cart_quantity'];
            if ($quantity <= 0) {
                continue;
            }

            $idProduct = (int) $product['id_product'];
            $ipa = isset($product['id_product_attribute']) ? (int) $product['id_product_attribute'] : 0;

            $item = ['ref' => $ipa > 0 ? $idProduct . '-' . $ipa : (string) $idProduct];

            // Cart::getProducts() already resolves the combination's reference,
            // falling back to the product's.
            $sku = isset($product['reference']) ? trim((string) $product['reference']) : '';
            if ($sku !== '') {
                $item['sku'] = $sku;
            }

            // Same naming as the feed: "Product - Value, Value".
            $name = Text::line($product['name']);
            $attributes = isset($product['attributes_small']) ? Text::line($product['attributes_small']) : '';
            if ($attributes !== '') {
                $name .= ' - ' . $attributes;
            }

            // price_with_reduction = Product::getPriceStatic(usetax = true), which
            // itself drops the tax when PS_TAX is off - exactly the feed's price.
            $item['name'] = $name;
            $item['price'] = round((float) $product['price_with_reduction'], 2);
            $item['currency'] = $currency;
            $item['quantity'] = $quantity;

            $items[] = $item;
            $count += $quantity;
        }

        return ['count' => $count, 'items' => $items];
    }
}
