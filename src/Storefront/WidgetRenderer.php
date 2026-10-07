<?php
/**
 * Ovebot AI - AI Chatbot, Live Chat & AI Sales Agent
 *
 * @author    AWeb Design SRL
 * @copyright 2026 AWeb Design SRL
 * @license   https://opensource.org/licenses/MIT MIT License
 */

namespace Ovebotai\Storefront;

use Configuration;
use Context;
use Currency;
use Db;
use FrontController;
use Media;
use Ovebotai\Config\Settings;
use Ovebotai\Config\WidgetSettings;
use Ovebotai\Service\Text;
use Tab;
use Tools;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Storefront side: the chat widget on every page, the "Add to cart" bridge
 * (views/js/front/cart.js) and the purchase event on the order confirmation
 * page (hook actionFrontControllerSetMedia).
 *
 * Output goes through Media::addJsDef + registerJavascript (theme-independent,
 * Addons-compliant): `var ovebot_ai = [["chat",{...}],["purchase",{...}]]` is
 * the same queue chat-loader.js / event.js consume on the other platforms.
 */
class WidgetRenderer
{
    const ADMIN_CONTROLLER = 'AdminOvebotai';
    const COOKIE_TRACKED = 'ovebotai_tracked';
    const COOKIE_MAX_IDS = 10;

    /** Cache-buster for views/js/front/cart.js - bump when that file changes. */
    const CART_SCRIPT_VERSION = '1.1.0';

    /** @var Context */
    private $context;

    public function __construct(Context $context)
    {
        $this->context = $context;
    }

    public function register()
    {
        $controller = $this->context->controller;
        // Only real pages: the module's own JSON endpoints (and any other ajax
        // controller) never render a layout, so there is nothing to inject.
        if (!$controller instanceof FrontController || !empty($controller->ajax)) {
            return;
        }

        $settings = new Settings((int) $this->context->shop->id);
        $workspace = $settings->get(Settings::WORKSPACE);

        // Same master switch for widget and purchase event: no chat, no
        // Ovebot scripts at all. The workspace goes into a script-src host, so
        // it is re-validated here too.
        if (!$settings->getFlag(Settings::CHAT_STATUS, false)
            || $settings->get(Settings::SETUP_COMPLETE) !== '1'
            || !preg_match('/^[a-z0-9-]+$/i', $workspace)) {
            return;
        }

        $options = $this->chatOptions($settings);

        // "Add to cart" from chat: the widget calls window.ovebotaiAddToCart
        // (defined by cart.js, which also re-sends the cart after every
        // change) and gets the current cart with the page. chat-loader only
        // reads the FIRST 'chat' push, so the cart keys ride along with the
        // appearance ones.
        $addToCart = $settings->getFlag(Settings::ADD_TO_CART, true);
        if ($addToCart) {
            $options = array_merge($options, $this->cartOptions());
        }

        $queue = [['chat', (object) $options]];
        $purchases = $this->purchases($controller);
        foreach ($purchases as $purchase) {
            // The agent the conversion belongs to, named explicitly as the
            // tracking docs ask (event.js would otherwise fall back to the
            // agent of the 'chat' push, or to the default agent). Same rule
            // as the chat options: the default agent has no public_id.
            if (isset($options['agent'])) {
                $purchase = array_merge(['agent' => $options['agent']], $purchase);
            }
            $queue[] = ['purchase', (object) $purchase];
        }

        Media::addJsDef(['ovebot_ai' => $queue]);

        if ($addToCart) {
            Media::addJsDef(['ovebotaiCart' => $this->cartConfig($controller)]);
            $controller->registerJavascript('ovebotai-cart', 'modules/ovebotai/views/js/front/cart.js', [
                'position' => 'bottom',
                'priority' => 199,
                'version' => self::CART_SCRIPT_VERSION,
            ]);
        }

        $base = 'https://' . $workspace . '.ovebot.ai/widget/';
        $controller->registerJavascript('ovebotai-chat-loader', $base . 'chat-loader.js', [
            'server' => 'remote',
            'position' => 'bottom',
            'priority' => 200,
            'attributes' => 'async',
        ]);
        if ($purchases) {
            $controller->registerJavascript('ovebotai-event', $base . 'event.js', [
                'server' => 'remote',
                'position' => 'bottom',
                'priority' => 201,
            ]);
        }
    }

    /**
     * Only the parameters the settings form collects are forwarded; empty
     * values are left to chat-loader's own defaults.
     *
     * @param Settings $settings
     *
     * @return array
     */
    private function chatOptions(Settings $settings)
    {
        $widget = $settings->getArray(Settings::WIDGET);
        $options = [];

        foreach (WidgetSettings::STRING_KEYS as $key) {
            if (isset($widget[$key]) && is_scalar($widget[$key]) && (string) $widget[$key] !== '') {
                $options[$key] = (string) $widget[$key];
            }
        }
        foreach (WidgetSettings::INT_KEYS as $key) {
            if (isset($widget[$key]) && is_scalar($widget[$key]) && (string) $widget[$key] !== '' && is_numeric($widget[$key])) {
                $options[$key] = (int) $widget[$key];
            }
        }

        // Only the workspace's default agent has no public_id: nothing to send
        // there, chat-loader falls back to the default agent on its own.
        $agent = $settings->get(Settings::AGENT);
        if ($agent !== '' && $agent !== 'default') {
            $options['agent'] = $agent;
        }

        if ($this->isAdminPreview()) {
            $options['auto_open'] = 'true';
        }

        return $options;
    }

    /**
     * The cart-related keys of the 'chat' push: the add-to-cart callback, the
     * cart / checkout pages and the cart as rendered with this page.
     *
     * @return array
     */
    private function cartOptions()
    {
        $link = $this->context->link;
        $cart = (new CartSnapshot($this->context))->build();

        return [
            'add_to_cart' => 'ovebotaiAddToCart',
            'cart_url' => $link->getPageLink('cart', null, null, ['action' => 'show']),
            'checkout_url' => $link->getPageLink('order', true),
            'cart_count' => $cart['count'],
            'cart_items' => $cart['items'],
        ];
    }

    /**
     * What cart.js needs from the server: the native cart controller URL and
     * its token (the same POST the theme's add-to-cart button sends), our
     * cart endpoint, whether this is a checkout page (reloaded after a
     * successful add; cart.js also checks the address bar for "checkout") and
     * the translated "required customization fields" error, which is the one
     * case the widget is told to redirect to the product page for.
     *
     * @param FrontController $controller
     *
     * @return array
     */
    private function cartConfig(FrontController $controller)
    {
        $link = $this->context->link;
        $phpSelf = isset($controller->php_self) ? (string) $controller->php_self : '';

        return [
            'add_url' => $link->getPageLink('cart'),
            'sync_url' => $link->getModuleLink('ovebotai', 'cart', [], null, null, (int) $this->context->shop->id),
            'token' => Tools::getToken(false),
            'checkout' => in_array($phpSelf, ['order', 'order-opc'], true),
            'customization_error' => $this->context->getTranslator()->trans(
                'Please fill in all of the required fields, and then save your customizations.',
                [],
                'Shop.Notifications.Error'
            ),
        ];
    }

    /**
     * "Chat with the AI agent" from the back office opens the storefront with
     * ?ovebotai_preview=1&id_employee=..&adtoken=... The token is validated the
     * same way PrestaShop validates the preview of an inactive product, so a
     * guessed query string can't force-open the widget for public visitors.
     *
     * @return bool
     */
    private function isAdminPreview()
    {
        if ((string) Tools::getValue('ovebotai_preview') !== '1') {
            return false;
        }
        $idEmployee = (int) Tools::getValue('id_employee');
        $adtoken = (string) Tools::getValue('adtoken');
        if ($idEmployee <= 0 || $adtoken === '') {
            return false;
        }

        // PrestaShop 9: admin tokens are Symfony CSRF tokens, validated by a
        // dedicated service that also understands the legacy hash.
        $validatorClass = 'PrestaShopBundle\\Security\\Admin\\LegacyAdminTokenValidator';
        if (class_exists($validatorClass)) {
            try {
                $controller = $this->context->controller;
                $container = method_exists($controller, 'getContainer') ? $controller->getContainer() : null;
                if ($container && $container->has($validatorClass)) {
                    return (bool) $container->get($validatorClass)->isTokenValid($idEmployee, $adtoken);
                }
            } catch (\Throwable $e) {
                // fall through to the legacy comparison
            }
        }

        $expected = Tools::getAdminToken(self::ADMIN_CONTROLLER . (int) Tab::getIdFromClassName(self::ADMIN_CONTROLLER) . $idEmployee);

        return is_string($expected) && $expected !== '' && hash_equals($expected, $adtoken);
    }

    /**
     * Purchase events for the order-confirmation page: every order created
     * from the cart (multi-carrier carts produce several), validated against
     * the cart's secure key and the logged-in customer, and sent once per
     * browser (a refresh must not double-count). Amounts are the order's own
     * (PrestaShop stores them in the order currency already), one item per
     * order line with item_id = the feed's `ref`.
     *
     * @param FrontController $controller
     *
     * @return array
     */
    private function purchases(FrontController $controller)
    {
        if (!isset($controller->php_self) || $controller->php_self !== 'order-confirmation') {
            return [];
        }

        $idCart = (int) Tools::getValue('id_cart');
        $key = (string) Tools::getValue('key');
        $idCustomer = isset($this->context->customer->id) ? (int) $this->context->customer->id : 0;
        if ($idCart <= 0 || $key === '' || $idCustomer <= 0) {
            return [];
        }

        $rows = Db::getInstance()->executeS(
            'SELECT o.id_order, o.total_paid_tax_incl, o.id_currency, o.secure_key, o.id_customer
             FROM `' . _DB_PREFIX_ . 'orders` o
             WHERE o.id_cart = ' . (int) $idCart . ' AND o.id_shop = ' . (int) $this->context->shop->id . '
             ORDER BY o.id_order ASC'
        );
        if (!$rows) {
            return [];
        }

        $tracked = $this->trackedIds();
        $purchases = [];
        $newIds = [];

        foreach ($rows as $row) {
            if ((int) $row['id_customer'] !== $idCustomer || !hash_equals((string) $row['secure_key'], $key)) {
                continue;
            }
            $idOrder = (int) $row['id_order'];
            if (in_array($idOrder, $tracked, true)) {
                continue;
            }
            $currency = new Currency((int) $row['id_currency']);
            $purchases[] = [
                'transaction_id' => $idOrder,
                'total' => round((float) $row['total_paid_tax_incl'], 2),
                'currency' => (string) $currency->iso_code,
                'items' => $this->orderItems($idOrder),
            ];
            $newIds[] = $idOrder;
        }

        if ($newIds) {
            $this->rememberTracked(array_merge($tracked, $newIds));
        }

        return $purchases;
    }

    /**
     * The order lines as event.js items: item_id is the product id, or
     * "id-ipa" for a combination, exactly the `ref` the feed ships; the unit
     * price follows the shop's tax display like the feed does (PS_TAX off =
     * tax excluded) and is already in the order's currency.
     *
     * @param int $idOrder
     *
     * @return array
     */
    private function orderItems($idOrder)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT od.product_id, od.product_attribute_id, od.product_name, od.product_quantity,
                    od.unit_price_tax_incl, od.unit_price_tax_excl
             FROM `' . _DB_PREFIX_ . 'order_detail` od
             WHERE od.id_order = ' . (int) $idOrder . '
             ORDER BY od.id_order_detail ASC'
        );
        if (!$rows) {
            return [];
        }

        $priceColumn = Configuration::get('PS_TAX') ? 'unit_price_tax_incl' : 'unit_price_tax_excl';
        $items = [];

        foreach ($rows as $row) {
            $idProduct = (int) $row['product_id'];
            $ipa = (int) $row['product_attribute_id'];
            $items[] = [
                'item_id' => $ipa > 0 ? $idProduct . '-' . $ipa : (string) $idProduct,
                'item_name' => Text::line($row['product_name']),
                'price' => round((float) $row[$priceColumn], 2),
                'quantity' => (int) $row['product_quantity'],
            ];
        }

        return $items;
    }

    /**
     * @return int[]
     */
    private function trackedIds()
    {
        $cookie = $this->context->cookie;
        $raw = isset($cookie->{self::COOKIE_TRACKED}) ? (string) $cookie->{self::COOKIE_TRACKED} : '';

        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    /**
     * @param int[] $ids
     */
    private function rememberTracked(array $ids)
    {
        $ids = array_slice(array_values(array_unique($ids)), -self::COOKIE_MAX_IDS);
        try {
            $this->context->cookie->{self::COOKIE_TRACKED} = implode(',', $ids);
        } catch (\Exception $e) {
            // cookie write failures must not affect the page
        }
    }
}
