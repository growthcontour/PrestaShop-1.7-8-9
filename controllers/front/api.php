<?php
/**
 * API модуля для системи Growth Contour: index.php?fc=module&module=growthcontour&controller=api
 * Доступ — ключ "Authorization: Bearer <ключ доступу модуля>" (поточний або попередній), підпис X-GC-Signature (HMAC, вікно 5 хв).
 *   { action: "ping" }                         — версія й можливості модуля
 *   { action: "products.sync" | "categories.sync" | … , data } — обмін каталогу (див. $routes), формат той самий, що в модулів OpenCart
 *   { action: "carts.run" }                    — обмін покинутими кошиками (якщо увімкнено в модулі)
 *   { event: "status_change", external_id, data: { id_status, comment } } — статус замовлення із системи
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GrowthcontourApiModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $auth = false;
    public $ajax = true;

    /** Дія → [розділ, клас, метод]. Розділ вимкнено в налаштуваннях модуля — відповідь 403, система робить паузу */
    private static $routes = array(
        'catalog.list' => array('products', 'GcProducts', 'listing'),
        'products.update' => array('products', 'GcProducts', 'update'),
        'products.sync' => array('products', 'GcProducts', 'sync'),
        'products.state' => array('products', 'GcProducts', 'state'),
        // Дерево сайту потрібне й тоді, коли категорії система не передає (режим "Дерево сайту")
        'categories.list' => array('products', 'GcCategories', 'listing'),
        'categories.sync' => array('categories', 'GcCategories', 'sync'),
        'attributes.list' => array('attributes', 'GcFeatures', 'listing'),
        'attributes.update' => array('attributes', 'GcFeatures', 'update'),
        'attributes.sync' => array('attributes', 'GcFeatures', 'sync'),
        'reviews.list' => array('reviews', 'GcReviews', 'listing'),
        'reviews.update' => array('reviews', 'GcReviews', 'update'),
        'reviews.sync' => array('reviews', 'GcReviews', 'sync'),
        'customers.sync' => array('customers', 'GcCustomers', 'sync'),
        // Імпорт товарів сайту в систему: лише читання, від перемикачів обміну не залежить
        'export.meta' => array('export', 'GcExport', 'meta'),
        'export.categories' => array('export', 'GcExport', 'categories'),
        'export.manufacturers' => array('export', 'GcExport', 'manufacturers'),
        'export.products' => array('export', 'GcExport', 'products'),
        'export.link' => array('export', 'GcExport', 'link'),
        'export.unlink' => array('export', 'GcExport', 'unlink'),
        'sync.begin' => array('', 'GcSync', 'begin'),
        'sync.end' => array('', 'GcSync', 'finish'),
    );

    public function initContent()
    {
        // Без HTML-сторінки: лише JSON
    }

    /** Обмін працює й у режимі обслуговування магазину */
    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }

    public function postProcess()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->out(405, array('ok' => false, 'error' => 'method not allowed'));
        }
        $token = $this->inboundToken();
        if ($token === '') {
            $why = $this->bearer() === '' ? 'no token in request (header stripped by server)' : 'token mismatch: system key differs from module access key';
            $this->out(401, array('ok' => false, 'error' => 'unauthorized: ' . $why));
        }
        $raw = (string) file_get_contents('php://input');
        $sig = isset($_SERVER['HTTP_X_GC_SIGNATURE']) ? trim((string) $_SERVER['HTTP_X_GC_SIGNATURE']) : '';
        if ($sig !== '') {
            $ts = isset($_SERVER['HTTP_X_GC_TIMESTAMP']) ? (int) $_SERVER['HTTP_X_GC_TIMESTAMP'] : 0;
            if (!$ts || abs(time() - $ts) > 300 || !hash_equals('sha256=' . hash_hmac('sha256', $ts . '.' . $raw, $token), $sig)) {
                $this->out(401, array('ok' => false, 'error' => 'bad signature'));
            }
        }
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $this->out(422, array('ok' => false, 'error' => 'bad payload'));
        }

        // Система на зв'язку — після відповіді повторити замовлення, що чекають у черзі
        GcOrders::later('outbox', function () {
            GcOrders::processOutbox(200, 25);
            GcOrders::exportStep(25);
        });

        if (!empty($body['action'])) {
            $action = (string) $body['action'];
            if ($action === 'ping') {
                $this->out(200, array(
                    'ok' => true,
                    'platform' => 'prestashop',
                    'version' => _PS_VERSION_,
                    'module_version' => Growthcontour::VERSION,
                    'features' => array('orders', 'statuses', 'utm', 'carts', 'partial', 'state', 'max_prune', 'site_categories', 'export', 'variants', 'order_ids'),
                    'shop' => (string) Configuration::get('PS_SHOP_NAME'),
                    'sync' => array(
                        'products' => GcSync::enabled('products'),
                        'categories' => GcSync::enabled('categories'),
                        'attributes' => GcSync::enabled('attributes'),
                        'reviews' => GcSync::enabled('reviews') && GcReviews::available(),
                        'customers' => GcSync::enabled('customers'),
                    ),
                ));
            }
            // Звірка: які замовлення є на сайті; передати ті, яких немає в системі
            if ($action === 'orders.ids' || $action === 'orders.send') {
                $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : array();
                if (!GcSync::cfg('GC_STATUS') || !GcSync::cfg('GC_ORDERS')) {
                    $this->out(403, array('ok' => false, 'error' => 'sending of orders is disabled in the shop module'));
                }
                if ($action === 'orders.ids') {
                    $this->out(200, array('ok' => true) + GcOrders::ids(isset($data['after']) ? $data['after'] : 0, isset($data['limit']) ? $data['limit'] : 5000));
                }
                $queued = GcOrders::enqueueMany(isset($data['ids']) ? $data['ids'] : array());
                GcOrders::later('outbox', function () {
                    GcOrders::processOutbox(500, 50);
                });
                $this->out(200, array('ok' => true, 'queued' => $queued));
            }
            if ($action === 'carts.run') {
                $on = GcSync::cfg('GC_STATUS') && GcSync::cfg('GC_CARTS');
                $out = array('ok' => true, 'summary' => $on ? GcCarts::run() : array('sent' => 0, 'closed' => 0, 'recovered' => 0, 'failed' => 0));
                if (!$on) {
                    $out['disabled'] = true;
                }
                // Система викликає це кожні 10 хв — нагода довантажити фото товарів
                if (GcImages::waiting()) {
                    GcSync::boot();
                    GcImages::work(15);
                }
                $this->out(200, $out);
            }
            if (isset(self::$routes[$action])) {
                $this->catalog($action, isset($body['data']) && is_array($body['data']) ? $body['data'] : array());
            }
            $this->out(422, array('ok' => false, 'error' => 'unknown action: ' . $action . ' (not supported by module ' . Growthcontour::VERSION . ')'));
        }

        if (isset($body['event']) && $body['event'] === 'status_change') {
            $r = GcOrders::applyStatusChange($body);
            GcClient::write(array('ts' => date('c'), 'event' => 'status_in', 'order_id' => isset($body['external_id']) ? (int) preg_replace('/\D/', '', (string) $body['external_id']) : 0, 'http_code' => !empty($r['ok']) ? 200 : (isset($r['code']) ? $r['code'] : 500), 'result' => !empty($r['ok']) ? 'success' : 'error', 'message' => $r['message'], 'url' => 'api', 'origin' => '', 'duration_ms' => 0));
            $this->out(!empty($r['ok']) ? 200 : (isset($r['code']) ? $r['code'] : 500), array('ok' => !empty($r['ok']), 'status' => !empty($r['ok']) ? 'success' : 'error', 'message' => $r['message']));
        }
        if (isset($body['event']) && $body['event'] === 'order_updated') {
            $r = GcOrderInfo::apply($body);
            $code = $r['ok'] ? 200 : $r['code'];
            GcClient::write(array('ts' => date('c'), 'event' => 'order_info', 'order_id' => (int) preg_replace('/\D/', '', isset($body['external_id']) ? (string) $body['external_id'] : ''), 'http_code' => $code, 'result' => $r['ok'] ? 'success' : 'error', 'message' => $r['message'], 'url' => 'api', 'origin' => '', 'duration_ms' => 0));
            $this->out($code, array('ok' => $r['ok'], 'message' => $r['message']));
        }
        $this->out(422, array('ok' => false, 'error' => 'unknown event'));
    }

    /** Обмін каталогу: перевірка розділу, виконання, прогрес завдання, запис у журнал */
    private function catalog($action, $data)
    {
        list($entity, $class, $method) = self::$routes[$action];
        if ($entity === '') {
            $entity = isset($data['entity']) ? (string) $data['entity'] : '';
            if (!isset(GcSync::$entities[$entity])) {
                $this->out(422, array('ok' => false, 'error' => 'unknown entity'));
            }
        }
        GcSync::boot();
        $error = '';
        if (!GcSync::cfg('GC_STATUS')) {
            $error = 'module is disabled';
        } elseif ($entity !== 'export' && !GcSync::enabled($entity)) {
            $error = $entity . ' sync is disabled in the shop module (enable it and press Save)';
        }
        if ($error !== '') {
            if ($entity !== 'export') {
                GcSync::jobFail($entity, $error);
            }
            $this->out(403, array('ok' => false, 'error' => $error));
        }

        $t = microtime(true);
        try {
            $out = call_user_func(array($class, $method), $data);
            if (!empty($data['job']) && isset($out['results'])) {
                $out['cancel'] = GcSync::progress($entity, (string) $data['job'], $out['results'], isset($data['items']) ? $data['items'] : array());
            }
        } catch (Throwable $e) {
            if ($action === 'sync.begin' || $action === 'sync.end') {
                GcSync::jobFail($entity, GcSync::message($e));
            }
            $this->journal($action, 500, GcSync::message($e), $t);
            $this->out(500, array('ok' => false, 'error' => GcSync::message($e)));
        }

        $bad = array();
        foreach (isset($out['results']) ? $out['results'] : array() as $r) {
            if (empty($r['ok'])) {
                $bad[] = '#' . (isset($r['ref']) ? $r['ref'] : '?') . ': ' . (isset($r['error']) ? $r['error'] : 'error');
            }
        }
        // У журнал — лише зміни й помилки: читання системою (списки, стан, експорт) його б засмічувало
        if ($bad) {
            $this->journal($action, 200, count($bad) . ' error(s): ' . implode('; ', array_slice($bad, 0, 3)), $t);
        } elseif (isset($out['results']) || $action === 'sync.end') {
            $this->journal($action, 200, '', $t, isset($out['results']) ? count($out['results']) . ' item(s)' : 'finished: ' . $out['status']);
        }
        $this->out(200, array('ok' => true) + $out);
    }

    private function journal($event, $code, $error, $t, $ok = '')
    {
        GcClient::write(array(
            'ts' => date('c'),
            'event' => $event,
            'order_id' => 0,
            'http_code' => $code,
            'result' => $error === '' ? 'success' : 'error',
            'message' => Tools::substr($error === '' ? $ok : $error, 0, 500),
            'url' => 'api',
            'origin' => '',
            'duration_ms' => (int) round((microtime(true) - $t) * 1000),
        ));
    }

    private function bearer()
    {
        $h = '';
        foreach (array('HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION') as $k) {
            if (!empty($_SERVER[$k])) {
                $h = $_SERVER[$k];
                break;
            }
        }
        if ($h === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strcasecmp($k, 'Authorization') === 0) {
                    $h = $v;
                }
            }
        }
        if ($h === '' && !empty($_SERVER['HTTP_X_GC_TOKEN'])) {
            return trim((string) $_SERVER['HTTP_X_GC_TOKEN']);
        }
        return preg_match('/^Bearer\s+(.+)$/i', trim((string) $h), $m) ? trim($m[1]) : '';
    }

    private function inboundToken()
    {
        $got = $this->bearer();
        if ($got === '') {
            return '';
        }
        foreach (array('GC_INBOUND_TOKEN', 'GC_INBOUND_TOKEN_OLD') as $k) {
            $t = trim((string) Configuration::get($k));
            if ($t !== '' && hash_equals($t, $got)) {
                return $t;
            }
        }
        return '';
    }

    private function out($code, $data)
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : JSON_PARTIAL_OUTPUT_ON_ERROR));
        echo $json === false ? '{"ok":false,"error":"response encoding failed"}' : $json;
        exit;
    }
}
