<?php
/**
 * Відновлення покинутого кошика за посиланням: index.php?fc=module&module=growthcontour&controller=restore&token=<64 hex>
 * Склад кошика — із системи (/api/orders/abandoned-cart/recover-verify/), товари й комбінації додаються в новий кошик.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GrowthcontourRestoreModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function initContent()
    {
        parent::initContent();
        $cartUrl = $this->context->link->getPageLink('cart', true, null, array('action' => 'show'));
        $token = (string) Tools::getValue('token');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            Tools::redirect($cartUrl);
        }
        $r = GcClient::post('/api/orders/abandoned-cart/recover-verify/', array('token' => $token), 'cart_restore');
        $d = is_array($r['data']) ? $r['data'] : array();
        if ((int) $r['http_code'] !== 200) {
            $this->errors[] = $this->module->l('Could not restore the cart — please try again later.', 'restore');
            $this->redirectWithNotifications($cartUrl);
        }
        if (isset($d['status']) && $d['status'] === 'already_recovered') {
            $this->success[] = $this->module->l('Your order has already been placed. Thank you!', 'restore');
            $this->redirectWithNotifications($this->context->link->getPageLink('index', true));
        }
        if (empty($d['items']) || !is_array($d['items'])) {
            $this->errors[] = $this->module->l('Unfortunately the products from your cart are no longer available.', 'restore');
            $this->redirectWithNotifications($cartUrl);
        }

        $cart = $this->context->cart;
        if (!Validate::isLoadedObject($cart)) {
            $cart = new Cart();
            $cart->id_currency = (int) $this->context->currency->id;
            $cart->id_lang = (int) $this->context->language->id;
            $cart->id_shop = (int) $this->context->shop->id;
            $cart->id_shop_group = (int) $this->context->shop->id_shop_group;
            $cart->id_customer = (int) $this->context->customer->id;
            $cart->id_guest = (int) $this->context->cookie->id_guest;
            $cart->secure_key = $this->context->customer->id ? $this->context->customer->secure_key : '';
            $cart->add();
            $this->context->cookie->id_cart = (int) $cart->id;
            $this->context->cart = $cart;
        } else {
            foreach ($cart->getProducts() as $p) {
                $cart->deleteProduct((int) $p['id_product'], (int) $p['id_product_attribute']);
            }
        }

        $added = 0;
        $skipped = 0;
        foreach ($d['items'] as $it) {
            $pid = (int) (isset($it['product_id']) ? $it['product_id'] : 0);
            $ipa = (int) (isset($it['variant_id']) ? $it['variant_id'] : 0);
            $qty = (int) (isset($it['quantity']) ? $it['quantity'] : 0);
            $product = $pid ? new Product($pid, false, (int) $this->context->language->id) : null;
            if (!$product || !Validate::isLoadedObject($product) || !$product->active || $qty <= 0) {
                $skipped++;
                continue;
            }
            if (!$ipa && Product::getDefaultAttribute($pid)) {
                $ipa = (int) Product::getDefaultAttribute($pid);
            }
            $res = $cart->updateQty($qty, $pid, $ipa ?: null);
            ($res === true || $res > 0) ? $added++ : $skipped++;
        }

        if ($added) {
            $this->success[] = $skipped
                ? sprintf($this->module->l('Cart restored. Some products are no longer available: %d.', 'restore'), $skipped)
                : $this->module->l('Your cart has been restored.', 'restore');
        } else {
            $this->errors[] = $this->module->l('Unfortunately the products from your cart are no longer available.', 'restore');
        }
        $this->redirectWithNotifications($cartUrl);
    }
}
