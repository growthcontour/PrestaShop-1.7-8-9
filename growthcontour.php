<?php
/**
 * Growth Contour — PrestaShop 1.7.7+, 8, 9
 *
 * Зв'язок магазину з системою Growth Contour:
 *  - замовлення: нове замовлення й кожна зміна статусу передаються в систему (POST /api/orders/receive/);
 *  - статуси: система змінює статус замовлення на сайті (event status_change) за мапою статусів;
 *  - джерело замовлення: UTM / gclid / fbclid з будь-якої сторінки (cookie на 30 днів) → у замовленні для наскрізної аналітики;
 *  - покинуті кошики: система запускає обмін (carts.run), відновлення кошика за посиланням (controller=restore);
 *  - каталог: система передає категорії, характеристики, товари (комбінації, фото, залишки), відгуки й клієнтів;
 *    товари магазину можна імпортувати в систему (export.*);
 *  - API для системи: index.php?fc=module&module=growthcontour&controller=api (ключ доступу, підпис HMAC).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

foreach (array('GcClient', 'GcOrders', 'GcOrderInfo', 'GcCarts', 'GcSync', 'GcImages', 'GcCategories', 'GcFeatures', 'GcVariants', 'GcProducts', 'GcReviews', 'GcCustomers', 'GcExport', 'GcAdmin') as $gcClass) {
    require_once __DIR__ . '/classes/' . $gcClass . '.php';
}
unset($gcClass);

class Growthcontour extends Module
{
    const VERSION = '2.6.0';

    /** Налаштування модуля (Configuration) і значення за замовчуванням */
    public static $defaults = array(
        'GC_STATUS' => 0,
        'GC_ORDERS' => 0,
        'GC_CARTS' => 0,
        'GC_DOMAIN' => '',
        'GC_TOKEN' => '',
        'GC_INTEGRATION_ID' => 0,
        'GC_INBOUND_TOKEN' => '',
        'GC_INBOUND_TOKEN_OLD' => '',
        'GC_PAID_STATUSES' => '[]',
        'GC_SHOW_INFO' => '[]',
        'GC_STATUS_MAP_IN' => '{}',
        'GC_CRM_STATUSES' => '[]',
        'GC_SYNC_BATCH' => 50,
        'GC_SYNC_PRODUCTS_SKU' => 'reference',
        'GC_SYNC_PRODUCTS_FIELDS' => '[]',
        'GC_SYNC_PRICE_TAX' => 0,
        'GC_SYNC_TAX_GROUP' => 0,
        'GC_SYNC_REVIEWS_MODERATION' => 1,
    );

    /** Розділи каталогу: варіанти зіставлення (перший — за замовчуванням) і політики "Відсутні в системі" */
    public static $sections = array(
        'categories' => array('match' => array('name', 'map', 'id'), 'missing' => array('keep', 'disable', 'delete')),
        'attributes' => array('match' => array('name', 'map', 'id'), 'missing' => array('keep', 'delete')),
        'products' => array('match' => array('sku', 'map', 'id'), 'missing' => array('keep', 'out_of_stock', 'disable', 'delete')),
        'reviews' => array('match' => array('map', 'id'), 'missing' => array('keep', 'disable', 'delete')),
        'customers' => array('match' => array('email', 'map', 'id'), 'missing' => array('keep', 'disable', 'delete')),
    );

    public static $productFields = array('price', 'quantity', 'status', 'content', 'categories', 'attributes', 'options');

    public static $intervals = array(0, 5, 15, 30, 60, 180, 360, 720, 1440);

    /** Усі ключі налаштувань зі значеннями за замовчуванням */
    public static function allDefaults()
    {
        $out = self::$defaults;
        foreach (self::$sections as $e => $s) {
            $k = 'GC_SYNC_' . strtoupper($e);
            $out += array($k => 0, $k . '_AUTO' => 0, $k . '_MATCH' => $s['match'][0], $k . '_CREATE' => 0, $k . '_UPDATE' => 0, $k . '_MISSING' => 'keep');
        }
        return $out;
    }

    public function __construct()
    {
        $this->name = 'growthcontour';
        $this->tab = 'administration';
        $this->version = self::VERSION;
        $this->author = 'Growth Contour';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = array('min' => '1.7.7.0', 'max' => '9.99.99');
        parent::__construct();
        $this->displayName = $this->l('Growth Contour');
        $this->description = $this->l('Connects the shop to Growth Contour: orders, statuses, abandoned carts, order source (UTM), catalog, reviews and customers.');
        $this->confirmUninstall = $this->l('Remove the module? Settings and the exchange log will be deleted.');
    }

    public function install()
    {
        if (!parent::install()) {
            return false;
        }
        self::installSettings();
        if (!Configuration::get('GC_INBOUND_TOKEN')) {
            Configuration::updateValue('GC_INBOUND_TOKEN', self::randomToken());
        }
        return $this->registerHook('actionValidateOrder')
            && $this->registerHook('actionOrderStatusPostUpdate')
            && $this->registerHook('displayHeader')
            && $this->registerHook('displayOrderDetail')
            && $this->registerHook('displayAdminOrderMain')
            && GcOrderInfo::installTables()
            && GcOrders::installTables()
            && GcCarts::installTables()
            && GcSync::installTables();
    }

    /** Налаштування, яких ще немає (установка й оновлення модуля) */
    public static function installSettings()
    {
        foreach (self::allDefaults() as $k => $v) {
            if (Configuration::get($k) === false) {
                Configuration::updateValue($k, $v);
            }
        }
    }

    public function uninstall()
    {
        foreach (array_keys(self::allDefaults()) as $k) {
            Configuration::deleteByName($k);
        }
        return GcSync::dropTables() && parent::uninstall();
    }

    public static function randomToken()
    {
        return bin2hex(random_bytes(24));
    }

    /* ─── Хуки ─── */

    /** Будь-яка сторінка: запам'ятати джерело переходу (UTM / gclid / fbclid) */
    public function hookDisplayHeader($params)
    {
        GcOrders::captureUtm($this->context);
        return '';
    }

    /** Нове замовлення: прив'язати джерело й передати в систему */
    public function hookActionValidateOrder($params)
    {
        if (empty($params['order']) || !Validate::isLoadedObject($params['order'])) {
            return;
        }
        $id = (int) $params['order']->id;
        GcOrders::saveOrderUtm($id, $this->context);
        if ($this->ordersEnabled()) {
            GcOrders::queue($id);
        }
        // Кошик, переданий у систему як покинутий, став замовленням
        if (Configuration::get('GC_STATUS') && Configuration::get('GC_CARTS') && Db::getInstance()->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . "growthcontour_cart` WHERE status = 'sent' AND id_cart = " . (int) $params['order']->id_cart)) {
            GcOrders::later('cart' . $id, function () use ($id) {
                GcCarts::recover($id, 3, 10);
            });
        }
    }

    /** Зміна статусу на сайті: актуальний стан замовлення в систему */
    public function hookActionOrderStatusPostUpdate($params)
    {
        if (!$this->ordersEnabled() || empty($params['id_order']) || GcOrders::$applyingFromCrm) {
            return;
        }
        GcOrders::queue((int) $params['id_order']);
    }

    /** Кабінет покупця, сторінка замовлення: те, що дозволено в налаштуваннях */
    public function hookDisplayOrderDetail($params)
    {
        $html = !empty($params['order']) ? $this->orderInfo((int) $params['order']->id, self::jsonList('GC_SHOW_INFO')) : '';
        return $html === '' ? '' : '<section class="box"><h3>' . htmlspecialchars($this->l('Payment and delivery', 'orderinfo'), ENT_QUOTES, 'UTF-8') . '</h3>' . $html . '</section>';
    }

    /** Адмінка, сторінка замовлення: усе, що передала система */
    public function hookDisplayAdminOrderMain($params)
    {
        $html = !empty($params['id_order']) ? $this->orderInfo((int) $params['id_order'], array('payment', 'shipments', 'serials')) : '';
        return $html === '' ? '' : '<div class="card mt-2"><div class="card-header"><h3 class="card-header-title">Growth Contour: ' . htmlspecialchars($this->l('Payment and delivery', 'orderinfo'), ENT_QUOTES, 'UTF-8') . '</h3></div><div class="card-body">' . $html . '</div></div>';
    }

    private function orderInfo($idOrder, $show)
    {
        if (!Configuration::get('GC_STATUS') || !$idOrder || !$show) {
            return '';
        }
        $info = GcOrderInfo::get($idOrder);
        if (!$info) {
            return '';
        }
        $t = array(
            'info_payment' => $this->l('Payment', 'orderinfo'),
            'info_pay_pending' => $this->l('Not paid', 'orderinfo'),
            'info_pay_partial' => $this->l('Partially paid', 'orderinfo'),
            'info_pay_paid' => $this->l('Paid', 'orderinfo'),
            'info_pay_partially_refunded' => $this->l('Partially refunded', 'orderinfo'),
            'info_pay_refunded' => $this->l('Refunded', 'orderinfo'),
            'info_amount' => $this->l('%s of %s', 'orderinfo'),
            'info_ship_created' => $this->l('Parcel is being prepared', 'orderinfo'),
            'info_ship_in_transit' => $this->l('In transit', 'orderinfo'),
            'info_ship_delivered' => $this->l('Delivered', 'orderinfo'),
            'info_ship_returned' => $this->l('Returned to the sender', 'orderinfo'),
            'info_track' => $this->l('Track the parcel', 'orderinfo'),
            'info_serials' => $this->l('Serial numbers', 'orderinfo'),
        );
        return GcOrderInfo::html($info, $t, $show, function ($v, $cur) {
            return trim(number_format($v, 2, '.', ' ') . ' ' . $cur);
        });
    }

    public function ordersEnabled()
    {
        return Configuration::get('GC_STATUS') && Configuration::get('GC_ORDERS') && Configuration::get('GC_DOMAIN') && Configuration::get('GC_TOKEN');
    }

    /* ─── Сторінка налаштувань ─── */

    public function getContent()
    {
        if (Tools::getValue('gc_ajax')) {
            header('Content-Type: application/json; charset=utf-8');
            exit(json_encode(GcAdmin::handle((string) Tools::getValue('gc_ajax'), $this), JSON_UNESCAPED_UNICODE | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : JSON_PARTIAL_OUTPUT_ON_ERROR)));
        }
        $msg = '';
        if (Tools::isSubmit('gc_save')) {
            $msg = $this->saveSettings();
        } elseif (Tools::isSubmit('gc_regenerate')) {
            Configuration::updateValue('GC_INBOUND_TOKEN_OLD', Configuration::get('GC_INBOUND_TOKEN'));
            Configuration::updateValue('GC_INBOUND_TOKEN', self::randomToken());
            $msg = $this->displayConfirmation($this->l('New access key created. The previous key keeps working until you revoke it.'));
        } elseif (Tools::isSubmit('gc_revoke_old')) {
            Configuration::updateValue('GC_INBOUND_TOKEN_OLD', '');
            $msg = $this->displayConfirmation($this->l('Previous access key revoked.'));
        } elseif (Tools::isSubmit('gc_pull')) {
            $msg = $this->pullStatuses();
        } elseif (Tools::isSubmit('gc_check')) {
            $msg = $this->checkConnection();
        } elseif (Tools::isSubmit('gc_send_one')) {
            $id = (int) Tools::getValue('gc_order_id');
            $r = $id ? GcOrders::send($id) : null;
            $msg = $r && $r['http_code'] >= 200 && $r['http_code'] < 300
                ? $this->displayConfirmation(sprintf($this->l('Order #%d sent.'), $id))
                : $this->displayError(sprintf($this->l('Order #%d was not sent: %s'), $id, $r ? GcClient::describe($r) : $this->l('order not found')));
        } elseif (Tools::isSubmit('gc_send_all')) {
            if (!$this->ordersEnabled()) {
                $msg = $this->displayError($this->l('Turn on the module and the sending of orders first, then save.'));
            } else {
                // Усі — в чергу; частина передається одразу, решта — сама, без обмеження часу сторінки
                foreach (Db::getInstance()->executeS('SELECT id_order FROM `' . _DB_PREFIX_ . 'orders` ORDER BY id_order DESC LIMIT 500') as $o) {
                    GcOrders::enqueue((int) $o['id_order']);
                }
                $q = GcOrders::processOutbox(500, 20);
                $msg = $this->displayConfirmation(sprintf($this->l('Orders sent: %1$d. Waiting in the queue: %2$d, they are sent automatically.'), $q['sent'], $q['waiting']));
            }
        } elseif (Tools::isSubmit('gc_clear_log')) {
            GcClient::clearLog();
            $msg = $this->displayConfirmation($this->l('Log cleared.'));
        }

        $lang = (int) $this->context->language->id;
        $this->context->smarty->assign(array(
            'gc' => array(
                'action' => $this->context->link->getAdminLink('AdminModules', true) . '&configure=' . $this->name,
                'version' => self::VERSION,
                'status' => (int) Configuration::get('GC_STATUS'),
                'orders' => (int) Configuration::get('GC_ORDERS'),
                'carts' => (int) Configuration::get('GC_CARTS'),
                'domain' => Configuration::get('GC_DOMAIN'),
                'token' => Configuration::get('GC_TOKEN'),
                'integration_id' => (int) Configuration::get('GC_INTEGRATION_ID'),
                'inbound' => Configuration::get('GC_INBOUND_TOKEN'),
                'inbound_old' => Configuration::get('GC_INBOUND_TOKEN_OLD'),
                'api_url' => $this->context->link->getModuleLink($this->name, 'api', array(), true),
                'paid' => self::jsonList('GC_PAID_STATUSES'),
                'show_info' => self::jsonList('GC_SHOW_INFO'),
                'map_in' => self::jsonMap('GC_STATUS_MAP_IN'),
                'crm_statuses' => self::jsonList('GC_CRM_STATUSES'),
                'ps_statuses' => OrderState::getOrderStates($lang),
                'logs' => GcClient::readLog(100),
                'queue' => GcOrders::outboxState(),
                'cron_url' => $this->context->link->getModuleLink($this->name, 'cron', array('token' => Configuration::get('GC_INBOUND_TOKEN')), true),
                'sections' => $this->sectionSettings(),
                'labels' => $this->catalogLabels(),
                'texts' => json_encode($this->scriptTexts(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
                'product_fields' => self::$productFields,
                'fields_on' => array_keys(GcSync::allowedFields()),
                'sku' => GcProducts::skuField(),
                'batch' => GcSync::batchSize(),
                'price_tax' => (int) Configuration::get('GC_SYNC_PRICE_TAX'),
                'tax_group' => (int) Configuration::get('GC_SYNC_TAX_GROUP'),
                'tax_groups' => TaxRulesGroup::getTaxRulesGroups(true),
                'moderation' => (int) GcSync::opt('reviews', 'moderation', 1),
                'reviews_ready' => GcReviews::available(),
                'intervals' => self::$intervals,
                'js' => $this->_path . 'views/js/admin.js?v=' . self::VERSION,
                'tab' => preg_match('/^gc-[a-z]+$/', (string) Tools::getValue('gc_tab')) ? Tools::getValue('gc_tab') : 'gc-settings',
            ),
        ));
        return $msg . $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }

    private function sectionSettings()
    {
        $out = array();
        foreach (self::$sections as $e => $s) {
            $out[$e] = $s + array(
                'key' => 'GC_SYNC_' . strtoupper($e),
                'on' => (int) GcSync::opt($e, '', 0),
                'auto' => (int) GcSync::opt($e, 'auto', 0),
                'match_now' => (string) GcSync::opt($e, 'match', $s['match'][0]),
                'create' => (int) GcSync::opt($e, 'create', 0),
                'update' => (int) GcSync::opt($e, 'update', 0),
                'missing_now' => (string) GcSync::opt($e, 'missing', 'keep'),
            );
        }
        return $out;
    }

    private function catalogLabels()
    {
        return array(
            'section' => array(
                'categories' => $this->l('Categories'),
                'attributes' => $this->l('Features'),
                'products' => $this->l('Products'),
                'reviews' => $this->l('Reviews'),
                'customers' => $this->l('Customers'),
            ),
            'match' => array(
                'map' => $this->l('Saved links only'),
                'sku' => $this->l('By SKU'),
                'name' => $this->l('By name'),
                'email' => $this->l('By email'),
                'id' => $this->l('By system ID (shop ID = system ID)'),
            ),
            'missing' => array(
                'keep' => $this->l('Leave unchanged'),
                'disable' => $this->l('Disable in the shop'),
                'out_of_stock' => $this->l('Out of stock (quantity 0)'),
                'delete' => $this->l('Delete from the shop'),
            ),
            'field' => array(
                'price' => $this->l('Price'),
                'quantity' => $this->l('Stock quantity'),
                'status' => $this->l('Status (enabled / disabled)'),
                'content' => $this->l('Name, descriptions, SEO, images, brand, SKU, EAN, weight'),
                'categories' => $this->l('Product categories'),
                'attributes' => $this->l('Product features'),
                'options' => $this->l('Combinations and customization fields'),
            ),
            'interval' => array(
                0 => $this->l('Off'),
                5 => $this->l('Every 5 minutes'),
                15 => $this->l('Every 15 minutes'),
                30 => $this->l('Every 30 minutes'),
                60 => $this->l('Every hour'),
                180 => $this->l('Every 3 hours'),
                360 => $this->l('Every 6 hours'),
                720 => $this->l('Every 12 hours'),
                1440 => $this->l('Once a day'),
            ),
        );
    }

    /** Тексти для views/js/admin.js */
    private function scriptTexts()
    {
        return array(
            'queued' => $this->l('Queued'),
            'running' => $this->l('Running'),
            'done' => $this->l('Completed'),
            'cancelled' => $this->l('Cancelled'),
            'error' => $this->l('Error'),
            'stalled' => $this->l('Stopped — click Resume'),
            'never' => $this->l('Not started yet'),
            'created' => $this->l('created'),
            'updated' => $this->l('updated'),
            'unchanged' => $this->l('unchanged'),
            'skipped' => $this->l('skipped'),
            'errors' => $this->l('errors'),
            'pruned' => $this->l('removed or disabled'),
            'images' => $this->l('Images waiting for download:'),
            'wipe' => $this->l('ALL records of this section will be deleted from the shop, including those added manually. This cannot be undone. Type DELETE to confirm.'),
            'wiping' => $this->l('Deleting, records left:'),
            'wiped' => $this->l('Section cleared'),
            'network' => $this->l('The shop did not respond. Refresh the page and try again.'),
        );
    }

    /** Вкладка "Каталог": приймаємо лише відомі значення */
    private function saveCatalog()
    {
        foreach (self::$sections as $e => $s) {
            $k = 'GC_SYNC_' . strtoupper($e);
            $pick = function ($name, $allowed) use ($k) {
                $v = (string) Tools::getValue($k . $name);
                Configuration::updateValue($k . $name, in_array($v, $allowed, true) ? $v : $allowed[0]);
            };
            Configuration::updateValue($k, (int) (bool) Tools::getValue($k));
            Configuration::updateValue($k . '_CREATE', (int) (bool) Tools::getValue($k . '_CREATE'));
            Configuration::updateValue($k . '_UPDATE', (int) (bool) Tools::getValue($k . '_UPDATE'));
            $pick('_MATCH', $s['match']);
            $pick('_MISSING', $s['missing']);
            $pick('_AUTO', array_map('strval', self::$intervals));
        }
        $sku = (string) Tools::getValue('GC_SYNC_PRODUCTS_SKU');
        Configuration::updateValue('GC_SYNC_PRODUCTS_SKU', in_array($sku, array('reference', 'supplier_reference', 'mpn'), true) ? $sku : 'reference');
        Configuration::updateValue('GC_SYNC_PRODUCTS_FIELDS', json_encode(array_values(array_intersect(self::$productFields, (array) Tools::getValue('GC_SYNC_PRODUCTS_FIELDS', array())))));
        Configuration::updateValue('GC_SYNC_BATCH', max(10, min(500, (int) Tools::getValue('GC_SYNC_BATCH', 50))));
        Configuration::updateValue('GC_SYNC_PRICE_TAX', (int) (bool) Tools::getValue('GC_SYNC_PRICE_TAX'));
        Configuration::updateValue('GC_SYNC_TAX_GROUP', max(0, (int) Tools::getValue('GC_SYNC_TAX_GROUP')));
        Configuration::updateValue('GC_SYNC_REVIEWS_MODERATION', (int) (bool) Tools::getValue('GC_SYNC_REVIEWS_MODERATION'));
    }

    private function saveSettings()
    {
        $domain = rtrim(trim((string) Tools::getValue('GC_DOMAIN')), '/');
        if ($domain !== '' && !preg_match('~^https?://[^/\s]+~i', $domain)) {
            return $this->displayError($this->l('System address must start with https://'));
        }
        Configuration::updateValue('GC_STATUS', (int) Tools::getValue('GC_STATUS'));
        Configuration::updateValue('GC_ORDERS', (int) Tools::getValue('GC_ORDERS'));
        Configuration::updateValue('GC_CARTS', (int) Tools::getValue('GC_CARTS'));
        Configuration::updateValue('GC_DOMAIN', $domain);
        Configuration::updateValue('GC_TOKEN', trim((string) Tools::getValue('GC_TOKEN')));
        Configuration::updateValue('GC_INTEGRATION_ID', (int) Tools::getValue('GC_INTEGRATION_ID'));
        $paid = array_values(array_filter(array_map('intval', (array) Tools::getValue('GC_PAID_STATUSES', array()))));
        Configuration::updateValue('GC_PAID_STATUSES', json_encode($paid));
        Configuration::updateValue('GC_SHOW_INFO', json_encode(array_values(array_intersect(array('payment', 'shipments', 'serials'), (array) Tools::getValue('GC_SHOW_INFO', array())))));
        $map = array();
        foreach ((array) Tools::getValue('GC_STATUS_MAP_IN', array()) as $crm => $ps) {
            if ((int) $crm > 0 && (int) $ps > 0) {
                $map[(int) $crm] = (int) $ps;
            }
        }
        Configuration::updateValue('GC_STATUS_MAP_IN', json_encode($map));
        $this->saveCatalog();
        return $this->displayConfirmation($this->l('Settings saved.'));
    }

    private function pullStatuses()
    {
        $r = GcClient::post('/api/orders/statuses/pull/', array('id_lang' => 0), 'pull');
        if ($r['http_code'] >= 200 && $r['http_code'] < 300 && isset($r['data']['statuses'])) {
            $list = array();
            foreach ($r['data']['statuses'] as $s) {
                $list[] = array('id' => (int) $s['id'], 'name' => isset($s['name']) ? (string) $s['name'] : '#' . (int) $s['id']);
            }
            Configuration::updateValue('GC_CRM_STATUSES', json_encode($list));
            return $this->displayConfirmation(sprintf($this->l('Statuses loaded from the system: %d.'), count($list)));
        }
        return $this->displayError(sprintf($this->l('Could not load statuses: %s'), GcClient::describe($r)));
    }

    private function checkConnection()
    {
        if (!Configuration::get('GC_DOMAIN') || !Configuration::get('GC_TOKEN')) {
            return $this->displayError($this->l('Fill in the system address and the API key, then save.'));
        }
        $t = microtime(true);
        $r = GcClient::post('/api/orders/statuses/pull/', array('id_lang' => 0), 'check');
        $ms = (int) round((microtime(true) - $t) * 1000);
        if ($r['http_code'] >= 200 && $r['http_code'] < 300) {
            return $this->displayConfirmation(sprintf($this->l('Connection OK (%d ms).'), $ms));
        }
        return $this->displayError(sprintf($this->l('No connection: %s'), GcClient::describe($r)));
    }

    public static function jsonList($key)
    {
        $v = json_decode((string) Configuration::get($key), true);
        return is_array($v) ? $v : array();
    }

    public static function jsonMap($key)
    {
        $v = json_decode((string) Configuration::get($key), true);
        return is_array($v) ? $v : array();
    }
}
