<?php
/**
 * Замовлення: конверт для системи (той самий формат, що й у модулів OpenCart), джерело (UTM), статуси із системи.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcOrders
{
    /** Статус ставить система — не відправляти замовлення назад (без петлі) */
    public static $applyingFromCrm = false;

    public static function installTables()
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'growthcontour_order_utm` (
              `id_order` INT(11) UNSIGNED NOT NULL,
              `source` VARCHAR(100) DEFAULT NULL,
              `medium` VARCHAR(100) DEFAULT NULL,
              `campaign` VARCHAR(100) DEFAULT NULL,
              `term` VARCHAR(100) DEFAULT NULL,
              `content` VARCHAR(100) DEFAULT NULL,
              `date_add` DATETIME NOT NULL,
              PRIMARY KEY (`id_order`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        ) && self::installOutbox();
    }

    /* ─── Джерело замовлення ─── */

    /** UTM з адреси (останній перехід з мітками) → cookie gc_utm на 30 днів; gclid / fbclid без UTM — google / facebook (cpc) */
    public static function captureUtm($context)
    {
        $u = array();
        foreach (array('source', 'medium', 'campaign', 'term', 'content') as $k) {
            $v = Tools::getValue('utm_' . $k);
            if (is_string($v) && trim($v) !== '') {
                $u[$k] = Tools::substr(trim($v), 0, 100);
            }
        }
        if (empty($u['source'])) {
            if (Tools::getValue('gclid')) {
                $u = array('source' => 'google', 'medium' => 'cpc');
            } elseif (Tools::getValue('fbclid')) {
                $u = array('source' => 'facebook', 'medium' => 'cpc');
            } else {
                return;
            }
        }
        $json = json_encode($u);
        if (!headers_sent()) {
            setcookie('gc_utm', $json, time() + 30 * 86400, '/', '', Tools::usingSecureMode(), true);
        }
        $_COOKIE['gc_utm'] = $json;
    }

    public static function saveOrderUtm($idOrder, $context)
    {
        $u = isset($_COOKIE['gc_utm']) ? json_decode((string) $_COOKIE['gc_utm'], true) : null;
        if (!$idOrder || !is_array($u) || empty($u['source'])) {
            return;
        }
        self::installTables();
        $row = array('id_order' => (int) $idOrder, 'date_add' => date('Y-m-d H:i:s'));
        foreach (array('source', 'medium', 'campaign', 'term', 'content') as $k) {
            $row[$k] = isset($u[$k]) && $u[$k] !== '' ? pSQL(Tools::substr((string) $u[$k], 0, 100)) : null;
        }
        Db::getInstance()->insert('growthcontour_order_utm', $row, true, false, Db::INSERT_IGNORE);
    }

    private static function orderUtm($idOrder)
    {
        $r = Db::getInstance()->getRow('SELECT source, medium, campaign, term, content FROM `' . _DB_PREFIX_ . 'growthcontour_order_utm` WHERE id_order = ' . (int) $idOrder);
        if (!$r) {
            return null;
        }
        return array_filter($r, function ($x) {
            return $x !== null && $x !== '';
        });
    }

    /* ─── Відправка ─── */

    /**
     * Черга: замовлення спершу записується в неї, а передається після відповіді покупцю. Недоступна система
     * не затримує оформлення, і замовлення не губиться: невдалі спроби повторюються з паузою до 12 годин.
     */
    const OUTBOX_MAX = 40;

    private static $later = null;

    private static function installOutbox()
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'growthcontour_outbox` (
              `id_order` INT(11) UNSIGNED NOT NULL,
              `attempts` INT(11) UNSIGNED NOT NULL DEFAULT 0,
              `failed` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
              `last_error` VARCHAR(255) DEFAULT NULL,
              `next_at` DATETIME NOT NULL,
              `date_add` DATETIME NOT NULL,
              PRIMARY KEY (`id_order`),
              KEY `idx_next` (`failed`, `next_at`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
    }

    /** Виконати після того, як сторінку віддано (PHP-FPM закриває з'єднання, решта — після виводу) */
    public static function later($key, $fn)
    {
        if (self::$later === null) {
            self::$later = array();
            register_shutdown_function(function () {
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                foreach (self::$later as $k => $f) {
                    try {
                        $f();
                    } catch (Throwable $e) {
                        GcClient::write(array('ts' => date('c'), 'event' => $k, 'order_id' => 0, 'http_code' => 0, 'result' => 'error', 'message' => Tools::substr($e->getMessage(), 0, 500), 'url' => '', 'origin' => '', 'duration_ms' => 0));
                    }
                }
            });
        }
        self::$later[$key] = $fn;
    }

    /** Записати замовлення в чергу */
    public static function enqueue($idOrder, $minutes = 0)
    {
        self::installOutbox();
        return Db::getInstance()->execute(
            'INSERT INTO `' . _DB_PREFIX_ . 'growthcontour_outbox` (id_order, next_at, date_add)
             VALUES (' . (int) $idOrder . ', DATE_ADD(NOW(), INTERVAL ' . (int) $minutes . ' MINUTE), NOW())
             ON DUPLICATE KEY UPDATE attempts = 0, failed = 0, next_at = VALUES(next_at)'
        );
    }

    /** Замовлення створено або змінено: у чергу й передати після відповіді */
    public static function queue($idOrder)
    {
        $idOrder = (int) $idOrder;
        self::enqueue($idOrder, 2);
        self::later('order' . $idOrder, function () use ($idOrder) {
            $r = GcOrders::send($idOrder, 3, 10);
            // Система на зв'язку — заодно передати ті, що чекають
            if ($r && in_array((int) $r['http_code'], array(200, 201, 202, 409), true)) {
                GcOrders::processOutbox(5, 20);
            }
        });
    }

    /** Повторити невдалі передачі: планувальник, запити системи до сайту, нове замовлення */
    public static function processOutbox($limit = 20, $seconds = 40)
    {
        $db = Db::getInstance();
        $none = array('sent' => 0, 'waiting' => 0);
        if (!Configuration::get('GC_STATUS') || !Configuration::get('GC_ORDERS') || !Configuration::get('GC_DOMAIN') || !Configuration::get('GC_TOKEN')) {
            return $none;
        }
        self::installOutbox();
        $lock = pSQL(Tools::substr(md5(_DB_NAME_ . _DB_PREFIX_), 0, 16) . '_gc_outbox');
        if ((int) $db->getValue("SELECT GET_LOCK('" . $lock . "', 0)", false) !== 1) {
            return $none;
        }
        $end = time() + (int) $seconds;
        $sent = 0;
        try {
            foreach ($db->executeS('SELECT id_order FROM `' . _DB_PREFIX_ . 'growthcontour_outbox` WHERE failed = 0 AND next_at <= NOW() ORDER BY next_at, id_order LIMIT ' . (int) $limit, true, false) as $r) {
                if (time() >= $end) {
                    break;
                }
                $res = self::send((int) $r['id_order'], 5, 15);
                if ($res && in_array((int) $res['http_code'], array(200, 201, 202, 409), true)) {
                    $sent++;
                }
            }
        } finally {
            $db->execute("DO RELEASE_LOCK('" . $lock . "')");
        }
        return array('sent' => $sent, 'waiting' => (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'growthcontour_outbox` WHERE failed = 0', false));
    }

    /** Стан черги для сторінки модуля */
    public static function outboxState()
    {
        self::installOutbox();
        $db = Db::getInstance();
        $bad = array();
        foreach ($db->executeS('SELECT id_order FROM `' . _DB_PREFIX_ . 'growthcontour_outbox` WHERE failed = 1 ORDER BY id_order DESC LIMIT 20', true, false) as $r) {
            $bad[] = '#' . (int) $r['id_order'];
        }
        return array('waiting' => (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'growthcontour_outbox` WHERE failed = 0', false), 'rejected' => implode(', ', $bad));
    }

    /* ─── Вивантаження всіх замовлень ─── */

    /**
     * Замовлення, які є в списку замовлень PrestaShop: список показує лише ті, у яких є адреса доставки і країна.
     * Залишки незавершених і видалених напряму з бази замовлень у ньому не видно, тож і в систему вони не йдуть.
     */
    private static function visible()
    {
        $p = _DB_PREFIX_;
        return " FROM `{$p}orders` o
            JOIN `{$p}address` a ON a.id_address = o.id_address_delivery
            JOIN `{$p}country` c ON c.id_country = a.id_country
            WHERE o.id_shop IN (SELECT s.id_shop FROM `{$p}shop` s WHERE s.deleted = 0)";
    }

    /** ID замовлень після $after за зростанням — для звірки із системою */
    public static function ids($after, $limit)
    {
        $limit = max(1, min(5000, (int) $limit));
        $ids = array();
        foreach (Db::getInstance()->executeS('SELECT o.id_order' . self::visible() . ' AND o.id_order > ' . (int) $after . ' ORDER BY o.id_order LIMIT ' . $limit, true, false) ?: array() as $r) {
            $ids[] = (int) $r['id_order'];
        }
        return array('ids' => $ids, 'done' => count($ids) < $limit);
    }

    /** Поставити в чергу замовлення, яких не вистачає системі */
    public static function enqueueMany($ids)
    {
        $ids = array_slice(array_filter(array_map('intval', (array) $ids)), 0, 500);
        $n = 0;
        if ($ids) {
            foreach (Db::getInstance()->executeS('SELECT o.id_order' . self::visible() . ' AND o.id_order IN (' . implode(',', $ids) . ')', true, false) ?: array() as $r) {
                self::enqueue((int) $r['id_order']);
                $n++;
            }
        }
        return $n;
    }

    /** Стан вивантаження: зберігається, тож його можна продовжити після закриття сторінки чи збою */
    public static function exportState()
    {
        $s = json_decode((string) Db::getInstance()->getValue('SELECT value FROM `' . _DB_PREFIX_ . "configuration` WHERE name = 'GC_ORDERS_EXPORT' ORDER BY id_configuration LIMIT 1", false), true);
        return is_array($s) ? $s : array('state' => 'new', 'after' => 0, 'total' => 0, 'sent' => 0, 'rejected' => 0, 'error' => '', 'at' => null);
    }

    private static function exportSave($s)
    {
        $s['at'] = date('Y-m-d H:i:s');
        // Без Configuration::get: за один запит значення змінює і сторінка, і фонова передача
        Configuration::updateGlobalValue('GC_ORDERS_EXPORT', json_encode($s, JSON_UNESCAPED_UNICODE));
        return $s;
    }

    /** start — з початку, resume — далі, stop — пауза */
    public static function exportControl($what)
    {
        $s = self::exportState();
        if ($what === 'start') {
            $s = array('state' => 'running', 'after' => 0, 'total' => (int) Db::getInstance()->getValue('SELECT COUNT(*)' . self::visible(), false), 'sent' => 0, 'rejected' => 0, 'error' => '');
        } elseif ($what === 'resume' && in_array($s['state'], array('paused', 'error', 'running'), true)) {
            $s['state'] = 'running';
            $s['error'] = '';
        } elseif ($what === 'stop' && $s['state'] === 'running') {
            $s['state'] = 'paused';
        }
        return self::exportSave($s);
    }

    /**
     * Передати наступні замовлення, від найстаріших, не довше $seconds. Викликає сторінка модуля, а коли її закрито —
     * планувальник і запити системи. Система не відповідає або обмежує запити — зупинка з причиною, місце зберігається.
     */
    public static function exportStep($seconds = 12)
    {
        $s = self::exportState();
        // Система не відповідала — через 10 хвилин передача пробує далі сама
        if ($s['state'] === 'error' && $s['at'] && strtotime($s['at']) < time() - 600) {
            $s = self::exportControl('resume');
        }
        if ($s['state'] !== 'running') {
            return $s;
        }
        $db = Db::getInstance();
        $lock = pSQL(Tools::substr(md5(_DB_NAME_ . _DB_PREFIX_), 0, 16) . '_gc_export');
        if ((int) $db->getValue("SELECT GET_LOCK('" . $lock . "', 0)", false) !== 1) {
            return $s;
        }
        try {
            $s = self::exportState();
            $end = microtime(true) + (int) $seconds;
            while ($s['state'] === 'running' && microtime(true) < $end) {
                $page = self::ids($s['after'], 20);
                if (!$page['ids']) {
                    $s['state'] = 'done';
                    break;
                }
                foreach ($page['ids'] as $id) {
                    $r = self::send($id, 5, 20, true);
                    $code = $r ? (int) $r['http_code'] : 0;
                    if (in_array($code, array(200, 201, 202, 409), true)) {
                        $s['sent']++;
                    } elseif (in_array($code, array(400, 413, 422), true)) {
                        $s['rejected']++; // помилка в даних самого замовлення: причина в журналі
                    } elseif ($r) {
                        $s['state'] = 'error';
                        $s['error'] = GcClient::describe($r);
                        break;
                    }
                    $s['after'] = $id;
                    if (microtime(true) >= $end) {
                        break;
                    }
                }
                // Паузу могли натиснути, поки пачка йшла
                $now = self::exportState();
                if ($s['state'] === 'running' && $now['state'] === 'paused') {
                    $s['state'] = 'paused';
                }
                $s = self::exportSave($s);
            }
            $s = self::exportSave($s);
        } finally {
            $db->execute("DO RELEASE_LOCK('" . $lock . "')");
        }
        return $s;
    }

    /** Передати замовлення зараз; null — замовлення немає */
    public static function send($idOrder, $connect = 10, $timeout = 20, $history = false)
    {
        $idOrder = (int) $idOrder;
        $order = new Order($idOrder);
        if (!Validate::isLoadedObject($order)) {
            Db::getInstance()->delete('growthcontour_outbox', 'id_order = ' . $idOrder);
            return null;
        }
        $body = self::envelope($order);
        if ($history) {
            // Вивантаження всіх замовлень: про старі система нікого не сповіщає
            $body['source']['history'] = true;
        }
        $r = GcClient::post('/api/orders/receive/', $body, 'send', $idOrder, $connect, $timeout);
        self::outboxResult($idOrder, $r);
        return $r;
    }

    /** Наслідок передачі: прийнято — з черги; помилка даних — зупинити; решта — повторити пізніше */
    private static function outboxResult($idOrder, $r)
    {
        self::installOutbox();
        $db = Db::getInstance();
        $code = (int) $r['http_code'];
        if (in_array($code, array(200, 201, 202, 409), true)) {
            $db->delete('growthcontour_outbox', 'id_order = ' . (int) $idOrder);
            return;
        }
        $n = (int) $db->getValue('SELECT attempts FROM `' . _DB_PREFIX_ . 'growthcontour_outbox` WHERE id_order = ' . (int) $idOrder, false) + 1;
        $failed = (in_array($code, array(400, 413, 422), true) || $n >= self::OUTBOX_MAX) ? 1 : 0;
        $wait = (int) min(720, 5 * pow(2, min(8, $n - 1)));
        $db->execute(
            'INSERT INTO `' . _DB_PREFIX_ . 'growthcontour_outbox` (id_order, attempts, failed, last_error, next_at, date_add)
             VALUES (' . (int) $idOrder . ', ' . $n . ', ' . $failed . ", '" . pSQL(Tools::substr(GcClient::describe($r), 0, 255)) . "', DATE_ADD(NOW(), INTERVAL " . $wait . ' MINUTE), NOW())
             ON DUPLICATE KEY UPDATE attempts = VALUES(attempts), failed = VALUES(failed), last_error = VALUES(last_error), next_at = VALUES(next_at)'
        );
    }

    private static function iso($t)
    {
        return $t ? date('c', strtotime($t)) : null;
    }

    /** Рядок без пробілів по краях; порожній — null: модулі оформлення пишуть " " в обов'язкові поля адреси */
    private static function text($v)
    {
        $v = trim((string) $v);
        return $v === '' ? null : $v;
    }

    private static function address($type, $idAddress, $customer)
    {
        $a = new Address((int) $idAddress);
        if (!Validate::isLoadedObject($a)) {
            return null;
        }
        $state = $a->id_state ? new State((int) $a->id_state) : null;
        return array(
            'type' => $type,
            'firstname' => self::text($a->firstname),
            'lastname' => self::text($a->lastname),
            'company' => self::text($a->company),
            'phone' => self::text($a->phone_mobile) ?: self::text($a->phone),
            'email' => $customer ? $customer->email : null,
            'country' => Country::getIsoById((int) $a->id_country),
            'region' => $state && Validate::isLoadedObject($state) ? $state->name : null,
            'city' => self::text($a->city),
            'city_ref' => null,
            'address_1' => self::text($a->address1),
            'address_2' => self::text($a->address2),
            'warehouse' => null,
            'warehouse_ref' => null,
            'postcode' => self::text($a->postcode),
            'meta' => null,
        );
    }

    private static function envelope(Order $o)
    {
        $id = (int) $o->id;
        $customer = new Customer((int) $o->id_customer);
        $currency = new Currency((int) $o->id_currency);
        $state = new OrderState((int) $o->current_state);
        $paidList = array_map('intval', Growthcontour::jsonList('GC_PAID_STATUSES'));
        $isPaid = in_array((int) $o->current_state, $paidList, true) || (Validate::isLoadedObject($state) && $state->paid);
        $shipped = Validate::isLoadedObject($state) && ($state->shipped || $state->delivery);

        $items = array();
        foreach ($o->getProducts() as $p) {
            $excl = (float) $p['unit_price_tax_excl'];
            $incl = (float) $p['unit_price_tax_incl'];
            $items[] = array(
                'external_product_id' => (int) $p['product_id'],
                'sku' => $p['product_reference'] ?: null,
                'name' => $p['product_name'],
                'type' => 'product',
                'quantity' => (float) $p['product_quantity'],
                'unit_price' => $excl,
                'unit_price_wt' => $incl,
                'discount' => 0.0,
                'tax_rate' => $excl > 0 ? round(($incl - $excl) / $excl, 4) : 0.0,
                'total' => (float) $p['total_price_tax_incl'],
                'attributes' => !empty($p['product_attribute_id']) ? array('id_product_attribute' => (int) $p['product_attribute_id']) : null,
                'meta' => array('ean' => $p['product_ean13'] ?: null),
            );
        }

        $discount = (float) $o->total_discounts_tax_incl;
        $shipping = (float) $o->total_shipping_tax_incl;
        $wrapping = (float) $o->total_wrapping_tax_incl;
        $summary = array(
            'total_products' => (float) $o->total_products_wt,
            'total_discount' => $discount,
            'total_shipping' => $shipping,
            'total_wrapping' => $wrapping,
            'total_tax' => round((float) $o->total_paid_tax_incl - (float) $o->total_paid_tax_excl, 4),
            'total_tips' => 0.0,
            'total' => (float) $o->total_paid_tax_incl,
            'total_paid' => $isPaid ? (float) $o->total_paid_real : 0.0,
        );
        $totals = array(
            array('code' => 'sub_total', 'title' => 'Products', 'value' => (float) $o->total_products_wt, 'sort_order' => 1),
            array('code' => 'shipping', 'title' => 'Shipping', 'value' => $shipping, 'sort_order' => 2),
            array('code' => 'discount', 'title' => 'Discounts', 'value' => -$discount, 'sort_order' => 3),
            array('code' => 'total', 'title' => 'Total', 'value' => (float) $o->total_paid_tax_incl, 'sort_order' => 9),
        );
        $discounts = array();
        foreach ($o->getCartRules() as $r) {
            $discounts[] = array('code' => null, 'name' => $r['name'], 'type' => 'cart_rule', 'value' => round((float) $r['value'], 4));
        }
        $fees = $wrapping > 0 ? array(array('type' => 'wrapping', 'title' => 'Gift wrapping', 'amount' => $wrapping)) : array();
        $payments = array();
        if ($isPaid && (float) $o->total_paid_tax_incl > 0) {
            $payments[] = array('transaction_id' => null, 'amount' => round((float) $o->total_paid_real ?: (float) $o->total_paid_tax_incl, 4), 'currency_iso' => $currency->iso_code, 'status' => 'paid', 'paid_at' => self::iso($o->date_upd), 'raw' => array('module' => $o->module));
        }
        $carrier = new Carrier((int) $o->id_carrier);
        $addresses = array_values(array_filter(array(self::address('billing', $o->id_address_invoice, $customer), self::address('shipping', $o->id_address_delivery, $customer))));
        $delivery = null;
        $point = GcDelivery::block($o, $carrier);
        foreach ($addresses as $i => $a) {
            if ($a['type'] === 'shipping') {
                $delivery = $addresses[$i] = $point ? GcDelivery::apply($a, $point) : $a;
            }
        }
        $note = '';
        if (class_exists('Message')) {
            $messages = Message::getMessagesByOrderId($id, false);
            if ($messages) {
                $last = end($messages);
                $note = trim((string) $last['message']);
            }
        }

        return array(
            'source' => array(
                'id_integration' => (int) GcSync::cfg('GC_INTEGRATION_ID') ?: null,
                'channel' => 'web',
                'external_id' => 'PS-' . $id,
                'external_number' => (string) $o->reference,
                'external_cart_id' => (string) $o->id_cart,
                'secure_key' => $o->secure_key ?: null,
                'date_order' => self::iso($o->date_add),
            ),
            'currency' => array('iso' => $currency->iso_code, 'rate' => (float) $o->conversion_rate),
            'status' => array(
                'financial_status' => $isPaid ? 'paid' : 'pending',
                'fulfillment_status' => $shipped ? 'fulfilled' : 'unfulfilled',
                'external_status' => (string) $o->current_state,
                'external_updated_at' => date('c'),
            ),
            'client' => array(
                'firstname' => self::text($customer->firstname),
                'lastname' => self::text($customer->lastname),
                'email' => $customer->email,
                'phone' => $delivery ? $delivery['phone'] : null,
                'company' => $customer->company ?: null,
                'vat' => null,
                'external_client_id' => $o->id_customer ? 'PS-CUST-' . (int) $o->id_customer : null,
            ),
            'addresses' => $addresses,
            'items' => $items,
            'totals' => $totals,
            'summary' => $summary,
            'payment' => array('method_code' => $o->module, 'method_title' => $o->payment),
            'delivery' => array('method_code' => Validate::isLoadedObject($carrier) ? 'carrier_' . (int) $carrier->id_reference : null, 'method_title' => Validate::isLoadedObject($carrier) ? $carrier->name : null),
            'payments' => $payments,
            'fees' => $fees,
            'discounts' => $discounts,
            'note' => $note !== '' ? $note : null,
            'utm' => self::orderUtm($id),
            'is_gift' => (bool) $o->gift,
            'gift_message' => $o->gift_message ?: null,
            'custom_fields' => new stdClass(),
            'meta' => new stdClass(),
            'raw' => new stdClass(),
        );
    }

    /* ─── Статус із системи ─── */

    public static function applyStatusChange($body)
    {
        $ext = isset($body['external_id']) ? (string) $body['external_id'] : '';
        $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : array();
        $crm = isset($data['id_status']) ? (int) $data['id_status'] : 0;
        $idOrder = preg_match('/(\d+)$/', $ext, $m) ? (int) $m[1] : 0;
        if (!$idOrder || !$crm) {
            return array('ok' => false, 'code' => 422, 'message' => 'missing order or status');
        }
        $map = Growthcontour::jsonMap('GC_STATUS_MAP_IN');
        $target = isset($map[$crm]) ? (int) $map[$crm] : 0;
        if (!$target) {
            return array('ok' => true, 'message' => 'no mapping, skipped');
        }
        $order = new Order($idOrder);
        if (!Validate::isLoadedObject($order)) {
            return array('ok' => false, 'code' => 404, 'message' => 'order not found');
        }
        if ((int) $order->current_state === $target) {
            return array('ok' => true, 'message' => 'already in status');
        }
        self::$applyingFromCrm = true;
        try {
            $h = new OrderHistory();
            $h->id_order = $idOrder;
            $h->id_employee = 0;
            $h->changeIdOrderState($target, $order, true);
            $h->add();
        } finally {
            self::$applyingFromCrm = false;
        }
        return array('ok' => true, 'message' => 'status applied');
    }
}
