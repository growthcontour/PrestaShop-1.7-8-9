<?php
/**
 * Вкладка "Каталог" у налаштуваннях модуля: запуск, скасування, прогрес, очищення розділу, автообмін за розкладом.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcAdmin
{
    /** Порядок запуску: батьківські довідники раніше за товари, товари раніше за відгуки */
    public static function order()
    {
        return array_keys(GcSync::$entities);
    }

    /** Виклики сторінки налаштувань (gc_ajax=…) → масив для JSON */
    public static function handle($action, $module)
    {
        GcSync::boot();
        if (!Module::getPermissionStatic((int) $module->id, 'configure', Context::getContext()->employee)) {
            return array('error' => $module->l('You do not have permission to change this module.', 'gcadmin'));
        }
        if ($action === 'orders') {
            return self::orders((string) Tools::getValue('do'), $module);
        }
        $entity = (string) Tools::getValue('entity');
        if ($action !== 'stats' && $action !== 'images' && $entity !== 'all' && !isset(GcSync::$entities[$entity])) {
            return array('error' => 'bad entity');
        }
        try {
            switch ($action) {
                case 'stats':
                    return self::stats();
                case 'images':
                    return GcImages::work(12);
                case 'run':
                    return self::run($entity, (bool) Tools::getValue('force'), (bool) Tools::getValue('resume'), $module);
                case 'cancel':
                    return self::cancel($entity);
                case 'wipe':
                    if (Tools::getValue('confirm') !== 'DELETE' || $entity === 'all') {
                        return array('error' => $module->l('Type DELETE to confirm.', 'gcadmin'));
                    }
                    return self::wipe($entity, (int) Tools::getValue('after'));
            }
        } catch (Throwable $e) {
            return array('error' => GcSync::message($e));
        }
        return array('error' => 'bad action');
    }

    /** Вивантаження всіх замовлень: стан, старт, пауза, продовження, наступна частина */
    private static function orders($do, $module)
    {
        try {
            if ($do !== 'state' && $do !== 'stop' && !$module->ordersEnabled()) {
                return array('error' => $module->l('Turn on the module and the sending of orders first, then save.', 'gcadmin'));
            }
            if ($do === 'step') {
                return GcOrders::exportStep(10);
            }
            return $do === 'state' ? GcOrders::exportState() : GcOrders::exportControl($do);
        } catch (Throwable $e) {
            return array('error' => GcSync::message($e));
        }
    }

    private static function counts()
    {
        $p = _DB_PREFIX_;
        return array(
            'categories' => (int) GcSync::val("SELECT COUNT(*) FROM `{$p}category` WHERE id_parent > 0 AND is_root_category = 0"),
            'attributes' => (int) GcSync::val("SELECT COUNT(*) FROM `{$p}feature`"),
            'products' => (int) GcSync::val("SELECT COUNT(*) FROM `{$p}product` WHERE state = 1"),
            'reviews' => GcReviews::available() ? (int) GcSync::val("SELECT COUNT(*) FROM `{$p}product_comment` WHERE deleted = 0") : null,
            'customers' => (int) GcSync::val("SELECT COUNT(*) FROM `{$p}customer` WHERE deleted = 0"),
        );
    }

    private static function stats()
    {
        $jobs = array();
        foreach (GcSync::rows('SELECT * FROM `' . _DB_PREFIX_ . 'growthcontour_sync_job`') as $r) {
            $upd = $r['updated_at'] ? strtotime($r['updated_at']) : 0;
            $jobs[$r['entity']] = array(
                'status' => $r['status'],
                // Понад 5 хв без руху — обмін обірвався
                'stalled' => in_array($r['status'], array('queued', 'running'), true) && time() - $upd > 300,
                'total' => (int) $r['total'],
                'done' => (int) $r['done'],
                'created' => (int) $r['created'],
                'updated' => (int) $r['updated'],
                'unchanged' => (int) $r['unchanged'],
                'skipped' => (int) $r['skipped'],
                'errors' => (int) $r['errors'],
                'pruned' => (int) $r['pruned'],
                'last_error' => $r['last_error'],
                'resumable' => $r['job'] !== '' && in_array($r['status'], array('cancelled', 'error', 'running'), true) && (int) $r['last_crm_id'] > 0,
                'updated_at' => $r['updated_at'],
            );
        }
        return array('ok' => true, 'counts' => self::counts(), 'jobs' => $jobs, 'images' => GcImages::waiting());
    }

    /** Попросити систему запустити розділи — одним ланцюжком, довідники раніше за товари: { result: { розділ: { status } } } або { error } */
    public static function ask($entities)
    {
        $r = GcClient::post('/api/integrations/v1/sync/', array('entities' => array_values($entities)), 'sync');
        $d = is_array($r['data']) ? $r['data'] : array();
        if ($r['http_code'] >= 200 && $r['http_code'] < 300 && !empty($d['result'])) {
            return array('result' => $d['result']);
        }
        return array('error' => GcClient::describe($r));
    }

    private static function run($entity, $force, $resume, $module)
    {
        $list = array_values(array_filter($entity === 'all' ? self::order() : array($entity), array('GcSync', 'enabled')));
        if (!$list) {
            return array('error' => $module->l('This section is disabled. Enable it and save the settings.', 'gcadmin'));
        }
        $now = GcSync::q(GcSync::now());
        foreach ($list as $e) {
            $row = GcSync::jobRow($e);
            $keep = $resume && $row && $row['job'] !== '' && in_array($row['status'], array('cancelled', 'error', 'running'), true);
            GcSync::exec(
                'INSERT INTO `' . _DB_PREFIX_ . 'growthcontour_sync_job` (entity, status, force_all, resume, updated_at) VALUES (' . GcSync::q($e) . ", 'queued', " . (int) $force . ', ' . (int) $keep . ', ' . $now . ')
                 ON DUPLICATE KEY UPDATE status = VALUES(status), force_all = VALUES(force_all), resume = VALUES(resume), cancel = 0, updated_at = VALUES(updated_at)'
                . ($keep ? '' : ", job = ''")
            );
        }
        $out = self::ask($list);
        // Що не стартувало — не лишаємо "в черзі"
        foreach ($list as $e) {
            $st = isset($out['result'][$e]['status']) ? $out['result'][$e]['status'] : 'error';
            if ($st === 'busy') {
                GcSync::exec('UPDATE `' . _DB_PREFIX_ . "growthcontour_sync_job` SET status = 'running' WHERE status = 'queued' AND entity = " . GcSync::q($e));
            } elseif ($st !== 'started') {
                GcSync::jobFail($e, isset($out['error']) ? $out['error'] : $st);
            }
        }
        return isset($out['error']) ? $out : array('ok' => true) + $out;
    }

    private static function cancel($entity)
    {
        $where = $entity === 'all' ? '1 = 1' : 'entity = ' . GcSync::q($entity);
        $t = '`' . _DB_PREFIX_ . 'growthcontour_sync_job`';
        GcSync::exec("UPDATE {$t} SET status = 'cancelled', finished_at = " . GcSync::q(GcSync::now()) . " WHERE {$where} AND status = 'queued'");
        GcSync::exec("UPDATE {$t} SET cancel = 1 WHERE {$where} AND status = 'running'");
        return array('ok' => true);
    }

    /** Видалити всі записи розділу на сайті, порціями по 15 с: { after, left, done } */
    private static function wipe($entity, $after)
    {
        $p = _DB_PREFIX_;
        $src = array(
            'products' => array('product', 'id_product', '1 = 1'),
            'categories' => array('category', 'id_category', 'id_parent > 0 AND is_root_category = 0'),
            'attributes' => array('feature', 'id_feature', '1 = 1'),
            'reviews' => array('product_comment', 'id_product_comment', '1 = 1'),
            'customers' => array('customer', 'id_customer', 'deleted = 0'),
        );
        if ($entity === 'reviews' && !GcReviews::available()) {
            return array('ok' => true, 'after' => 0, 'left' => 0, 'done' => true);
        }
        list($table, $col, $where) = $src[$entity];
        $sql = "FROM `{$p}{$table}` WHERE {$where} AND {$col} > ";
        $done = false;
        while (GcSync::elapsed() < 15) {
            $rows = GcSync::rows("SELECT {$col} AS id {$sql}{$after} ORDER BY {$col} LIMIT 20");
            if (!$rows) {
                $done = true;
                break;
            }
            foreach ($rows as $r) {
                $after = (int) $r['id'];
                if ($entity === 'products') {
                    GcProducts::delete(new Product($after));
                } elseif ($entity === 'categories') {
                    GcCategories::missing($after, 'delete');
                } elseif ($entity === 'attributes') {
                    GcFeatures::missing($after, 'delete');
                } elseif ($entity === 'reviews') {
                    GcReviews::missing($after, 'delete');
                } else {
                    GcCustomers::missing($after, 'delete');
                }
                GcSync::mapDeleteSite(GcSync::$entities[$entity], $after);
            }
        }
        if ($done) {
            GcSync::exec("DELETE FROM `{$p}growthcontour_sync_job` WHERE entity IN (" . GcSync::q($entity) . ', ' . GcSync::q($entity . '_partial') . ')');
            if ($entity === 'categories') {
                GcCategories::rebuild(array());
            }
        }
        return array('ok' => true, 'after' => $after, 'left' => $done ? 0 : (int) GcSync::val("SELECT COUNT(*) {$sql}{$after}"), 'done' => $done);
    }

    /** Планувальник: запустити розділи, яким настав час, і доробити чергу фото */
    public static function cron()
    {
        $due = array();
        foreach (self::order() as $e) {
            $every = (int) GcSync::opt($e, 'auto', 0);
            if ($every <= 0 || !GcSync::enabled($e)) {
                continue;
            }
            $r = GcSync::jobRow($e);
            if ($r && $r['auto_at'] && strtotime($r['auto_at']) > time() - $every * 60) {
                continue;
            }
            $due[] = $e;
            GcSync::exec(
                'INSERT INTO `' . _DB_PREFIX_ . 'growthcontour_sync_job` (entity, status, auto_at) VALUES (' . GcSync::q($e) . ", 'done', " . GcSync::q(GcSync::now()) . ')
                 ON DUPLICATE KEY UPDATE auto_at = VALUES(auto_at)'
            );
        }
        return array('orders' => GcOrders::processOutbox(), 'orders_export' => GcOrders::exportStep(30), 'ran' => $due ? self::ask($due) : array(), 'images' => GcImages::work(20));
    }
}
