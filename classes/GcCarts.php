<?php
/**
 * Покинуті кошики: обмін із системою (система викликає carts.run кожні 10 хв — cron на сайті не потрібен).
 *  - кошики покупців (зареєстрованих і гостей з email), неактивні 15+ хв за останні 7 днів, без замовлення → /api/orders/abandoned-cart/receive/
 *    (повторно — лише коли склад змінився);
 *  - кошик став замовленням → /recover/; кошик очищено → /close/;
 *  - відновлення за посиланням із листа / повідомлення: controller=restore&token=… → склад із системи (/recover-verify/).
 * Ідентифікатор кошика для системи: session_id = "ps-cart-<id_cart>".
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcCarts
{
    const IDLE_MIN = 15;
    const WINDOW_DAYS = 7;
    const BATCH = 200;

    public static function installTables()
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'growthcontour_cart` (
              `id_cart` INT(11) UNSIGNED NOT NULL,
              `id_shop` INT(11) UNSIGNED NOT NULL DEFAULT 1,
              `status` VARCHAR(16) NOT NULL DEFAULT \'sent\' COMMENT \'sent, recovered, closed\',
              `hash` CHAR(32) NOT NULL,
              `date_sent` DATETIME NOT NULL,
              PRIMARY KEY (`id_cart`),
              KEY `idx_status` (`status`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
    }

    public static function sessionId($idCart)
    {
        return 'ps-cart-' . (int) $idCart;
    }

    /** Обмін: { sent, closed, recovered, failed } */
    public static function run()
    {
        self::installTables();
        $db = Db::getInstance();
        $p = _DB_PREFIX_;
        $sum = array('sent' => 0, 'closed' => 0, 'recovered' => 0, 'failed' => 0);

        // 1) Кошики, що стали замовленнями
        foreach ($db->executeS("SELECT g.id_cart, o.id_order FROM `{$p}growthcontour_cart` g JOIN `{$p}orders` o ON o.id_cart = g.id_cart WHERE g.status = 'sent' LIMIT 500") as $r) {
            self::recover((int) $r['id_order']) ? $sum['recovered']++ : $sum['failed']++;
        }

        // 2) Очищені кошики (товарів немає) — закрити
        foreach ($db->executeS("SELECT g.id_cart, g.id_shop FROM `{$p}growthcontour_cart` g WHERE g.status = 'sent' AND NOT EXISTS (SELECT 1 FROM `{$p}cart_product` cp WHERE cp.id_cart = g.id_cart) LIMIT 500") as $r) {
            $cart = new Cart((int) $r['id_cart']);
            $email = null;
            if (Validate::isLoadedObject($cart) && $cart->id_customer) {
                $c = new Customer((int) $cart->id_customer);
                $email = $c->email;
            }
            $res = GcClient::post('/api/orders/abandoned-cart/close/', array(
                'source' => array('id_integration' => self::integration(), 'store_id' => (int) $r['id_shop'], 'session_id' => self::sessionId($r['id_cart'])),
                'reason' => 'cleared',
                'customer' => array('customer_id' => Validate::isLoadedObject($cart) && $cart->id_customer ? (int) $cart->id_customer : null, 'email' => $email),
            ), 'cart_close');
            if (in_array((int) $res['http_code'], array(200, 202), true)) {
                $db->update('growthcontour_cart', array('status' => 'closed'), 'id_cart = ' . (int) $r['id_cart']);
                $sum['closed']++;
            } else {
                $sum['failed']++;
            }
        }

        // 3) Нові / змінені покинуті кошики
        $rows = $db->executeS(
            "SELECT c.id_cart FROM `{$p}cart` c
              WHERE c.id_customer > 0
                AND c.date_upd > DATE_SUB(NOW(), INTERVAL " . self::WINDOW_DAYS . " DAY)
                AND c.date_upd < DATE_SUB(NOW(), INTERVAL " . self::IDLE_MIN . " MINUTE)
                AND NOT EXISTS (SELECT 1 FROM `{$p}orders` o WHERE o.id_cart = c.id_cart)
                AND EXISTS (SELECT 1 FROM `{$p}cart_product` cp WHERE cp.id_cart = c.id_cart)
                AND NOT EXISTS (SELECT 1 FROM `{$p}growthcontour_cart` g WHERE g.id_cart = c.id_cart AND g.status IN ('recovered','closed'))
              ORDER BY c.date_upd DESC LIMIT " . self::BATCH
        );
        foreach ($rows as $r) {
            $payload = self::payload((int) $r['id_cart']);
            if (!$payload) {
                continue;
            }
            $hash = md5(json_encode(array($payload['customer'], $payload['items'])));
            $prev = $db->getValue("SELECT hash FROM `{$p}growthcontour_cart` WHERE id_cart = " . (int) $r['id_cart']);
            if ($prev === $hash) {
                continue;
            }
            $res = GcClient::post('/api/orders/abandoned-cart/receive/', $payload, 'cart');
            if (in_array((int) $res['http_code'], array(200, 202), true)) {
                $db->execute(
                    "INSERT INTO `{$p}growthcontour_cart` (id_cart, id_shop, status, hash, date_sent)
                     VALUES (" . (int) $r['id_cart'] . ", " . (int) $payload['source']['store_id'] . ", 'sent', '" . pSQL($hash) . "', NOW())
                     ON DUPLICATE KEY UPDATE status = 'sent', hash = VALUES(hash), date_sent = NOW()"
                );
                $sum['sent']++;
            } else {
                $sum['failed']++;
            }
        }
        return $sum;
    }

    private static function integration()
    {
        return (int) GcSync::cfg('GC_INTEGRATION_ID') ?: null;
    }

    /** Конверт кошика (формат /abandoned-cart/receive/, як у модулів OpenCart) */
    public static function payload($idCart)
    {
        $cart = new Cart((int) $idCart);
        if (!Validate::isLoadedObject($cart) || !$cart->id_customer) {
            return null;
        }
        $customer = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($customer) || !$customer->email) {
            return null;
        }
        $context = Context::getContext();
        $link = $context->link ?: new Link();
        $idLang = (int) $cart->id_lang ?: (int) Configuration::get('PS_LANG_DEFAULT');
        $currency = new Currency((int) $cart->id_currency);
        $items = array();
        $total = 0.0;
        $count = 0;
        foreach ($cart->getProducts(false, false, null, false) as $p) {
            $qty = (int) $p['cart_quantity'];
            if ($qty <= 0) {
                continue;
            }
            $price = (float) $p['price_wt'];
            $line = isset($p['total_wt']) ? (float) $p['total_wt'] : $price * $qty;
            $ipa = (int) $p['id_product_attribute'];
            $image = null;
            if (!empty($p['id_image'])) {
                $parts = explode('-', (string) $p['id_image']);
                $image = $link->getImageLink($p['link_rewrite'], end($parts), 'home_default');
            }
            $items[] = array(
                'product_id' => (string) $p['id_product'],
                'variant_id' => $ipa ? (string) $ipa : null,
                'sku' => $p['reference'] ?: null,
                'name' => $p['name'],
                'quantity' => $qty,
                'price' => round($price, 4),
                'total' => round($line, 4),
                'options' => !empty($p['attributes_small']) ? array('combination' => $p['attributes_small']) : new stdClass(),
                'image_url' => $image,
                'product_url' => $link->getProductLink((int) $p['id_product'], null, null, null, $idLang, null, $ipa),
            );
            $total += $line;
            $count += $qty;
        }
        if (!$items) {
            return null;
        }
        $phone = null;
        if ($cart->id_address_delivery) {
            $a = new Address((int) $cart->id_address_delivery);
            $phone = Validate::isLoadedObject($a) ? ($a->phone_mobile ?: $a->phone) : null;
        }
        return array(
            'source' => array('id_integration' => self::integration(), 'store_id' => (int) $cart->id_shop, 'session_id' => self::sessionId($cart->id), 'external_cart_id' => (string) $cart->id, 'channel' => 'prestashop'),
            'customer' => array(
                'customer_id' => (int) $customer->id,
                'firstname' => $customer->firstname,
                'lastname' => $customer->lastname,
                'email' => $customer->email,
                'telephone' => $phone ?: null,
                'consent' => (int) $customer->newsletter ? 1 : 0,
            ),
            'currency' => $currency->iso_code,
            'items' => $items,
            'totals' => array('total_amount' => round($total, 4), 'items_count' => $count),
            'utm' => array('source' => null, 'medium' => null, 'campaign' => null),
            'context' => array('last_activity_at' => date('c', strtotime($cart->date_upd))),
        );
    }

    /** Кошик став замовленням: закрити як відновлений у системі */
    public static function recover($idOrder, $connect = 10, $timeout = 20)
    {
        $o = new Order((int) $idOrder);
        if (!Validate::isLoadedObject($o)) {
            return false;
        }
        self::installTables();
        $c = new Customer((int) $o->id_customer);
        $res = GcClient::post('/api/orders/abandoned-cart/recover/', array(
            'source' => array('id_integration' => self::integration(), 'store_id' => (int) $o->id_shop, 'session_id' => self::sessionId($o->id_cart)),
            'order' => array('external_id' => 'PS-' . (int) $o->id, 'customer_id' => (int) $o->id_customer ?: null, 'email' => Validate::isLoadedObject($c) ? $c->email : null),
        ), 'cart_recover', (int) $o->id, $connect, $timeout);
        $ok = in_array((int) $res['http_code'], array(200, 202, 404), true);
        if ($ok) {
            Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "growthcontour_cart` SET status = 'recovered' WHERE id_cart = " . (int) $o->id_cart);
        }
        return $ok;
    }
}
