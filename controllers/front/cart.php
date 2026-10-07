<?php
/**
 * Ovebot AI - AI Chatbot, Live Chat & AI Sales Agent
 *
 * @author    AWeb Design SRL
 * @copyright 2026 AWeb Design SRL
 * @license   https://opensource.org/licenses/MIT MIT License
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

use Ovebotai\Config\Settings;
use Ovebotai\Http\JsonResponder;
use Ovebotai\Storefront\CartSnapshot;

/**
 * The visitor's current cart, fetched by views/js/front/cart.js after every
 * cart change and forwarded to the widget as ovebot_ai.push(['cart', ...]).
 *
 * POST index.php?fc=module&module=ovebotai&controller=cart
 * Response: {"count": 3, "items": [{ref, sku?, name, price, currency, quantity}, ..]}
 *
 * Same gates as the widget itself: a disabled chat / switched-off "Add to
 * cart" answers 403 and exposes nothing.
 */
class OvebotaiCartModuleFrontController extends ModuleFrontController
{
    public function __construct()
    {
        parent::__construct();
        $this->ajax = true;
    }

    protected function displayRestrictedCountryPage()
    {
    }

    public function displayAjax()
    {
        $settings = new Settings((int) $this->context->shop->id);

        if (!$settings->getFlag(Settings::CHAT_STATUS, false)
            || $settings->get(Settings::SETUP_COMPLETE) !== '1'
            || !$settings->getFlag(Settings::ADD_TO_CART, true)) {
            JsonResponder::send(403, ['error' => 'Forbidden']);

            return;
        }

        JsonResponder::send(200, (new CartSnapshot($this->context))->build());
    }
}
