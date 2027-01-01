<?php
/**
 * Обмін каталогу із системою: спільна основа для всіх розділів.
 *  - налаштування розділів (Configuration GC_SYNC_*);
 *  - мови: код системи ("uk", "uk-ua") → id_lang магазину;
 *  - growthcontour_map: відповідність id системи ↔ id сайту, відбиток даних, мітка обміну;
 *  - growthcontour_sync_job: прогрес, скасування, продовження, прибирання "відсутніх у системі".
 * Формат викликів той самий, що й у модулів OpenCart.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcSync
{
    /** Розділи обміну → ключ запису у growthcontour_map */
    public static $entities = array('categories' => 'category', 'attributes' => 'attribute', 'products' => 'product', 'reviews' => 'review', 'customers' => 'customer');

    private static $langs = null;
    private static $force = array();
    private static $tables = array();
    private static $started = 0;

    /* ─── База ─── */

    public static function db()
    {
        return Db::getInstance();
    }

    public static function rows($sql)
    {
        $r = self::db()->executeS($sql, true, false);
        return is_array($r) ? $r : array();
    }

    public static function row($sql)
    {
        $r = self::rows($sql . ' LIMIT 1');
        return $r ? $r[0] : null;
    }

    public static function val($sql)
    {
        $r = self::row($sql);
        return $r ? reset($r) : null;
    }

    /** Запит на зміну: помилка бази — виняток (запис не вважається переданим) */
    public static function exec($sql)
    {
        if (!self::db()->execute($sql, false)) {
            throw new Exception('Database: ' . Tools::substr((string) self::db()->getMsgError(), 0, 250));
        }
        return true;
    }

    public static function q($v)
    {
        return $v === null ? 'NULL' : "'" . self::db()->escape((string) $v, true) . "'";
    }

    public static function now()
    {
        return date('Y-m-d H:i:s');
    }

    public static function tableExists($table)
    {
        if (!isset(self::$tables[$table])) {
            self::$tables[$table] = (bool) self::rows("SHOW TABLES LIKE '" . pSQL(str_replace('_', '\\_', _DB_PREFIX_ . $table), true) . "'");
        }
        return self::$tables[$table];
    }

    public static function installTables()
    {
        $p = _DB_PREFIX_;
        $e = ' ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4';
        $ok = self::db()->execute("CREATE TABLE IF NOT EXISTS `{$p}growthcontour_map` (
              `entity` VARCHAR(16) NOT NULL,
              `crm_id` INT(11) UNSIGNED NOT NULL,
              `site_id` INT(11) UNSIGNED NOT NULL,
              `hash` CHAR(32) DEFAULT NULL,
              `job` CHAR(16) DEFAULT NULL,
              `extra` INT(11) DEFAULT NULL COMMENT 'category: sort order; product: 1 = stock is not tracked',
              `date_modified` DATETIME NOT NULL,
              PRIMARY KEY (`entity`, `crm_id`),
              KEY `idx_site` (`entity`, `site_id`),
              KEY `idx_job` (`entity`, `job`)
            )" . $e);
        $ok = $ok && self::db()->execute("CREATE TABLE IF NOT EXISTS `{$p}growthcontour_sync_job` (
              `entity` VARCHAR(32) NOT NULL,
              `job` CHAR(16) NOT NULL DEFAULT '',
              `status` VARCHAR(16) NOT NULL DEFAULT 'queued',
              `total` INT(11) NOT NULL DEFAULT 0,
              `done` INT(11) NOT NULL DEFAULT 0,
              `created` INT(11) NOT NULL DEFAULT 0,
              `updated` INT(11) NOT NULL DEFAULT 0,
              `unchanged` INT(11) NOT NULL DEFAULT 0,
              `skipped` INT(11) NOT NULL DEFAULT 0,
              `errors` INT(11) NOT NULL DEFAULT 0,
              `pruned` INT(11) NOT NULL DEFAULT 0,
              `last_error` VARCHAR(512) DEFAULT NULL,
              `last_crm_id` INT(11) UNSIGNED NOT NULL DEFAULT 0,
              `force_all` TINYINT(1) NOT NULL DEFAULT 0,
              `resume` TINYINT(1) NOT NULL DEFAULT 0,
              `cancel` TINYINT(1) NOT NULL DEFAULT 0,
              `auto_at` DATETIME DEFAULT NULL,
              `started_at` DATETIME DEFAULT NULL,
              `updated_at` DATETIME DEFAULT NULL,
              `finished_at` DATETIME DEFAULT NULL,
              PRIMARY KEY (`entity`)
            )" . $e);
        return $ok && self::db()->execute("CREATE TABLE IF NOT EXISTS `{$p}growthcontour_image` (
              `id_product` INT(11) UNSIGNED NOT NULL,
              `name` VARCHAR(128) NOT NULL COMMENT 'file name in the system = content hash',
              `url` VARCHAR(512) NOT NULL,
              `position` INT(11) NOT NULL DEFAULT 0,
              `id_image` INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = waiting for download',
              `tries` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
              `date_upd` DATETIME NOT NULL,
              PRIMARY KEY (`id_product`, `name`),
              KEY `idx_wait` (`id_image`, `tries`)
            )" . $e);
    }

    public static function dropTables()
    {
        $ok = true;
        foreach (array('growthcontour_map', 'growthcontour_sync_job', 'growthcontour_image', 'growthcontour_outbox', 'growthcontour_order_info') as $t) {
            $ok = self::db()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . $t . '`') && $ok;
        }
        return $ok;
    }

    /* ─── Середовище виклику ─── */

    /** Обмін працює з усіма магазинами мультимагазину одразу; час запиту рахуємо, щоб не впертись у ліміт */
    public static function boot()
    {
        self::$started = microtime(true);
        @set_time_limit(300);
        @ignore_user_abort(true);
        if (Shop::isFeatureActive()) {
            Shop::setContext(Shop::CONTEXT_ALL);
        }
    }

    public static function elapsed()
    {
        return self::$started ? microtime(true) - self::$started : 0;
    }

    /** Усі ввімкнені магазини мультимагазину */
    public static function shopIds()
    {
        return array_values(array_map('intval', Shop::getShops(true, null, true)));
    }

    /* ─── Налаштування ─── */

    /** Налаштування модуля для магазину, до якого прийшов виклик (обмін працює в режимі "усі магазини", де видно лише спільні значення) */
    public static function cfg($key)
    {
        $shop = Context::getContext()->shop;
        return Configuration::get($key, null, null, $shop && $shop->id ? (int) $shop->id : null);
    }

    public static function opt($entity, $name, $default = 0)
    {
        $v = self::cfg('GC_SYNC_' . strtoupper($entity) . ($name === '' ? '' : '_' . strtoupper($name)));
        return $v === false || $v === null || $v === '' ? $default : $v;
    }

    public static function enabled($entity)
    {
        return self::cfg('GC_STATUS') && (int) self::opt($entity, '', 0) === 1;
    }

    /** Поля наявних товарів, які дозволено оновлювати: [поле => true] */
    public static function allowedFields()
    {
        $v = json_decode((string) self::cfg('GC_SYNC_PRODUCTS_FIELDS'), true);
        return is_array($v) ? array_fill_keys(array_filter($v), true) : array();
    }

    public static function batchSize()
    {
        $b = (int) self::cfg('GC_SYNC_BATCH');
        return max(10, min(500, $b ?: 50));
    }

    /** Правила одного обміну */
    public static function rules($entity, $match, $d)
    {
        return array(
            'match' => (string) self::opt($entity, 'match', $match),
            'create' => (bool) self::opt($entity, 'create', 0),
            'update' => (bool) self::opt($entity, 'update', 0),
            'force' => self::jobForce($entity),
            'job' => isset($d['job']) ? (string) $d['job'] : '',
        );
    }

    public static function items($d, $max)
    {
        return isset($d['items']) && is_array($d['items']) ? array_slice($d['items'], 0, $max) : array();
    }

    /* ─── Мови ─── */

    /** id_lang => iso_code усіх мов магазину, мова за замовчуванням — перша */
    public static function languages()
    {
        if (self::$langs === null) {
            self::$langs = array();
            $def = (int) Configuration::get('PS_LANG_DEFAULT');
            foreach (self::rows('SELECT id_lang, iso_code FROM `' . _DB_PREFIX_ . 'lang` ORDER BY id_lang') as $l) {
                self::$langs[(int) $l['id_lang']] = self::isoToSystem($l['iso_code']);
            }
            if (isset(self::$langs[$def])) {
                self::$langs = array($def => self::$langs[$def]) + self::$langs;
            }
        }
        return self::$langs;
    }

    /** Старі збірки PrestaShop мають для української код "ua" */
    private static function isoToSystem($iso)
    {
        $iso = strtolower((string) $iso);
        return $iso === 'ua' ? 'uk' : $iso;
    }

    public static function langId($code)
    {
        $c = explode('-', str_replace('_', '-', strtolower(trim((string) $code))));
        $id = array_search(self::isoToSystem($c[0]), self::languages(), true);
        return $id === false ? 0 : (int) $id;
    }

    /** [{code, <поле>}] → [id_lang => значення], лише мови магазину й непорожні значення */
    public static function byLang($list, $field)
    {
        $out = array();
        foreach ((array) $list as $l) {
            $id = isset($l['code']) ? self::langId($l['code']) : 0;
            if ($id && isset($l[$field]) && trim((string) $l[$field]) !== '' && !isset($out[$id])) {
                $out[$id] = trim((string) $l[$field]);
            }
        }
        return $out;
    }

    /** Заповнити всі мови: відсутні беруть значення основної, а немає її — першої наявної */
    public static function fillLangs($byLang, $fallback = '')
    {
        $def = (int) Configuration::get('PS_LANG_DEFAULT');
        $base = isset($byLang[$def]) ? $byLang[$def] : ($byLang ? reset($byLang) : $fallback);
        $out = array();
        foreach (array_keys(self::languages()) as $id) {
            $out[$id] = isset($byLang[$id]) ? $byLang[$id] : $base;
        }
        return $out;
    }

    /* ─── Значення, які приймає PrestaShop ─── */

    /** Опис поля в класі (розмір, наявність): у версіях 1.7, 8 і 9 набір полів різний */
    public static function field($class, $field)
    {
        $def = ObjectModel::getDefinition($class);
        return isset($def['fields'][$field]) ? $def['fields'][$field] : null;
    }

    public static function size($class, $field, $default)
    {
        $f = self::field($class, $field);
        if (isset($f['size'])) {
            return is_array($f['size']) ? (int) $f['size']['max'] : (int) $f['size'];
        }
        return $default;
    }

    /** Назва без символів, які забороняє перевірка PrestaShop (<>;=#{}) */
    public static function name($v, $max = 128)
    {
        $v = html_entity_decode((string) $v, ENT_QUOTES, 'UTF-8');
        $v = strtr($v, array('<' => ' ', '>' => ' ', '{' => '(', '}' => ')', '=' => '-', ';' => ',', '#' => '№'));
        $v = trim(preg_replace('/\s+/u', ' ', $v));
        return trim(Tools::substr($v, 0, $max));
    }

    public static function text($v, $max)
    {
        $v = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) $v, ENT_QUOTES, 'UTF-8'))));
        return Tools::substr(strtr($v, array('<' => ' ', '>' => ' ', '{' => '(', '}' => ')', '=' => '-')), 0, $max);
    }

    /** Опис: скрипти й обробники подій прибираємо, інакше PrestaShop відхилить увесь запис */
    public static function html($v)
    {
        $v = (string) $v;
        $iframe = (int) Configuration::get('PS_ALLOW_HTML_IFRAME');
        if (Validate::isCleanHtml($v, $iframe)) {
            return $v;
        }
        $v = preg_replace('~<\s*(script|object|embed|form|style)\b[^>]*>.*?<\s*/\s*\1\s*>~is', '', $v);
        $v = preg_replace('~<\s*/?\s*(script|object|embed|form|input|button|select|textarea|style|link|meta)\b[^>]*>~i', '', $v);
        if (!$iframe) {
            $v = preg_replace('~<\s*iframe\b[^>]*>.*?<\s*/\s*iframe\s*>~is', '', $v);
            $v = preg_replace('~<\s*/?\s*iframe\b[^>]*>~i', '', $v);
        }
        $v = preg_replace('~\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $v);
        $v = preg_replace('~javascript\s*:~i', '', $v);
        return Validate::isCleanHtml($v, $iframe) ? $v : Tools::nl2br(htmlspecialchars(trim(strip_tags($v)), ENT_QUOTES, 'UTF-8'));
    }

    /** Частина адреси сторінки: із системи, інакше з назви */
    public static function slug($slug, $name, $fallback)
    {
        foreach (array($slug, $name) as $v) {
            $s = Tools::substr((string) Tools::str2url((string) $v), 0, 128);
            if ($s !== '' && Validate::isLinkRewrite($s)) {
                return $s;
            }
        }
        return $fallback;
    }

    public static function message($e)
    {
        return Tools::substr(strip_tags((string) $e->getMessage()), 0, 300);
    }

    /** Зберегти об'єкт PrestaShop; $fields — [поле => true або [id_lang => true]], null — усі поля */
    public static function save($obj, $fields = null)
    {
        $new = !$obj->id || $obj->force_id;
        if (!$new && $fields !== null) {
            $obj->setFieldsToUpdate($fields);
        }
        if (!($new ? $obj->add() : $obj->update())) {
            throw new Exception(get_class($obj) . ' was not saved: ' . Tools::substr((string) self::db()->getMsgError(), 0, 200));
        }
        $obj->force_id = false;
        return $obj;
    }

    /* ─── Відповідність id системи ↔ id сайту ─── */

    public static function mapRow($key, $crm)
    {
        return self::row('SELECT site_id, hash, extra FROM `' . _DB_PREFIX_ . 'growthcontour_map` WHERE entity = ' . self::q($key) . ' AND crm_id = ' . (int) $crm);
    }

    public static function mapGet($key, $crm)
    {
        $r = self::mapRow($key, $crm);
        return $r ? (int) $r['site_id'] : 0;
    }

    /** $job = null — мітку обміну не змінювати (запис оновлено побічно) */
    public static function mapSet($key, $crm, $site, $hash, $job, $extra = null)
    {
        self::exec(
            'INSERT INTO `' . _DB_PREFIX_ . 'growthcontour_map` (entity, crm_id, site_id, hash, job, extra, date_modified) VALUES ('
            . self::q($key) . ', ' . (int) $crm . ', ' . (int) $site . ', ' . self::q($hash) . ', ' . self::q($job) . ', '
            . ($extra === null ? 'NULL' : (int) $extra) . ', ' . self::q(self::now()) . ')
             ON DUPLICATE KEY UPDATE site_id = VALUES(site_id), hash = VALUES(hash), extra = VALUES(extra), date_modified = VALUES(date_modified)'
            . ($job === null ? '' : ', job = VALUES(job)')
        );
    }

    public static function mapTouch($key, $crm, $job)
    {
        self::exec('UPDATE `' . _DB_PREFIX_ . 'growthcontour_map` SET job = ' . self::q($job) . ' WHERE entity = ' . self::q($key) . ' AND crm_id = ' . (int) $crm);
    }

    public static function mapDelete($key, $crm)
    {
        self::exec('DELETE FROM `' . _DB_PREFIX_ . 'growthcontour_map` WHERE entity = ' . self::q($key) . ' AND crm_id = ' . (int) $crm);
    }

    public static function mapDeleteSite($key, $site)
    {
        self::exec('DELETE FROM `' . _DB_PREFIX_ . 'growthcontour_map` WHERE entity = ' . self::q($key) . ' AND site_id = ' . (int) $site);
    }

    /** Умова "запис сайту ще не зв'язаний із системою" */
    public static function notMapped($key, $col)
    {
        return ' NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'growthcontour_map` gm WHERE gm.entity = ' . self::q($key) . ' AND gm.site_id = ' . $col . ') ';
    }

    public static function exists($table, $id)
    {
        return (int) $id > 0 && (bool) self::val('SELECT 1 FROM `' . _DB_PREFIX_ . bqSQL($table) . '` WHERE `id_' . bqSQL($table) . '` = ' . (int) $id);
    }

    /* ─── Завдання обміну ─── */

    private static function jobSql($entity)
    {
        return ' `' . _DB_PREFIX_ . 'growthcontour_sync_job` ';
    }

    public static function jobRow($entity)
    {
        return self::row('SELECT * FROM' . self::jobSql($entity) . 'WHERE entity = ' . self::q($entity));
    }

    private static function jobForce($entity)
    {
        if (!isset(self::$force[$entity])) {
            $r = self::jobRow($entity);
            self::$force[$entity] = $r && (int) $r['force_all'] === 1;
        }
        return self::$force[$entity];
    }

    /** Обмін не стартував або обірвався — причина в таблиці прогресу */
    public static function jobFail($entity, $message)
    {
        self::exec(
            'UPDATE' . self::jobSql($entity) . "SET status = 'error', last_error = " . self::q(Tools::substr((string) $message, 0, 500)) . ',
             updated_at = ' . self::q(self::now()) . ', finished_at = ' . self::q(self::now()) . '
             WHERE entity = ' . self::q($entity) . " AND status IN ('queued', 'running')"
        );
    }

    private static function jobStart($entity, $job, $total, $force)
    {
        $now = self::q(self::now());
        $zero = 'done = 0, created = 0, updated = 0, unchanged = 0, skipped = 0, errors = 0, pruned = 0, last_error = NULL, last_crm_id = 0, resume = 0, cancel = 0, finished_at = NULL';
        self::exec(
            'INSERT INTO' . self::jobSql($entity) . '(entity, job, status, total, force_all, started_at, updated_at) VALUES ('
            . self::q($entity) . ', ' . self::q($job) . ", 'running', " . (int) $total . ', ' . (int) $force . ', ' . $now . ', ' . $now . ')
             ON DUPLICATE KEY UPDATE job = VALUES(job), status = VALUES(status), total = VALUES(total), force_all = VALUES(force_all),
             started_at = VALUES(started_at), updated_at = VALUES(updated_at), ' . $zero
        );
    }

    /** sync.begin { entity, total, partial } → { job, resume_after, batch_size } */
    public static function begin($d)
    {
        $entity = (string) $d['entity'];
        $total = isset($d['total']) ? (int) $d['total'] : 0;

        // Частковий обмін (лише змінені записи) — окремий рядок: повний обмін і його продовження не зачіпаються
        if (!empty($d['partial'])) {
            $job = bin2hex(random_bytes(8));
            self::jobStart($entity . '_partial', $job, $total, 0);
            return array('job' => $job, 'partial' => true, 'resume_after' => 0, 'batch_size' => self::batchSize());
        }

        $row = self::jobRow($entity);
        if ($row && (int) $row['resume'] === 1 && $row['job'] !== '') {
            self::exec(
                'UPDATE' . self::jobSql($entity) . "SET status = 'running', total = " . $total . ', resume = 0, cancel = 0, updated_at = ' . self::q(self::now()) . ', finished_at = NULL
                 WHERE entity = ' . self::q($entity)
            );
            return array('job' => $row['job'], 'resume_after' => (int) $row['last_crm_id'], 'batch_size' => self::batchSize());
        }
        $job = bin2hex(random_bytes(8));
        self::jobStart($entity, $job, $total, $row ? (int) $row['force_all'] : 0);
        return array('job' => $job, 'resume_after' => 0, 'batch_size' => self::batchSize());
    }

    /** Лічильники пакета. true — користувач натиснув "Скасувати" */
    public static function progress($entity, $job, $results, $items)
    {
        $c = array('created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => 0);
        $err = null;
        foreach ($results as $r) {
            if (!empty($r['ok'])) {
                $c[isset($r['action'], $c[$r['action']]) ? $r['action'] : 'updated']++;
            } else {
                $c['errors']++;
                $err = $err === null ? '#' . (isset($r['ref']) ? $r['ref'] : '?') . ': ' . (isset($r['error']) ? $r['error'] : 'error') : $err;
            }
        }
        $last = $items ? end($items) : array();
        $set = 'done = done + ' . count($results) . ', last_crm_id = ' . (isset($last['crm_id']) ? (int) $last['crm_id'] : 0);
        foreach ($c as $k => $n) {
            $set .= ', ' . $k . ' = ' . $k . ' + ' . (int) $n;
        }
        if ($err !== null) {
            $set .= ', last_error = ' . self::q(Tools::substr($err, 0, 500));
        }
        $where = ' WHERE entity IN (' . self::q($entity) . ', ' . self::q($entity . '_partial') . ') AND job = ' . self::q($job);
        self::exec('UPDATE' . self::jobSql($entity) . 'SET ' . $set . ', updated_at = ' . self::q(self::now()) . $where);
        return (int) self::val('SELECT cancel FROM' . self::jobSql($entity) . $where) === 1;
    }

    /** sync.end { entity, job, cancelled?, error?, partial?, gone?, max_prune? } */
    public static function finish($d)
    {
        $entity = (string) $d['entity'];
        $job = isset($d['job']) ? (string) $d['job'] : '';
        $partial = !empty($d['partial']);
        $name = $entity . ($partial ? '_partial' : '');
        $row = self::row('SELECT * FROM' . self::jobSql($entity) . 'WHERE entity = ' . self::q($name) . ' AND job = ' . self::q($job));
        if (!$row) {
            return array('status' => 'unknown job');
        }

        $status = !empty($d['error']) ? 'error' : (!empty($d['cancelled']) ? 'cancelled' : 'done');
        $error = !empty($d['error']) ? Tools::substr((string) $d['error'], 0, 500) : $row['last_error'];
        $pruned = 0;
        $blocked = 0;
        if ($status === 'done' && $partial) {
            // Частковий обмін прибирає лише записи, які система явно назвала
            $ids = isset($d['gone']) && is_array($d['gone']) ? array_slice(array_filter(array_map('intval', $d['gone'])), 0, 5000) : array();
            $pruned = $ids ? self::prune($entity, 'm.crm_id IN (' . implode(',', $ids) . ')') : 0;
        } elseif ($status === 'done' && (int) $row['total'] > 0 && (int) $row['errors'] === 0) {
            // Повний обмін — лише коли пройшов без помилок; система задає межу від масового зникнення
            $where = '(m.job IS NULL OR m.job <> ' . self::q($job) . ')';
            $max = isset($d['max_prune']) && $d['max_prune'] !== '' ? (int) $d['max_prune'] : -1;
            $would = $max >= 0 ? self::countMissing($entity, $where) : 0;
            if ($max >= 0 && $would > $max) {
                $blocked = $would;
                $error = 'prune blocked: ' . $would . ' > ' . $max;
            } else {
                $pruned = self::prune($entity, $where);
            }
        }

        self::exec(
            'UPDATE' . self::jobSql($entity) . 'SET status = ' . self::q($status) . ', pruned = ' . (int) $pruned . ', last_error = ' . self::q($error) . ',
             force_all = 0, resume = 0, updated_at = ' . self::q(self::now()) . ', finished_at = ' . self::q(self::now()) . ' WHERE entity = ' . self::q($name)
        );
        self::$force = array();
        $out = array('status' => $status, 'pruned' => $pruned);
        return $out + ($partial ? array('partial' => true) : array('prune_blocked' => $blocked));
    }

    /* ─── "Відсутні в системі" ─── */

    private static function countMissing($entity, $where)
    {
        if (self::opt($entity, 'missing', 'keep') === 'keep') {
            return 0;
        }
        return (int) self::val('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'growthcontour_map` m WHERE m.entity = ' . self::q(self::$entities[$entity]) . ' AND ' . $where);
    }

    /** Політика розділу для записів, що підпадають під $where: keep | disable | out_of_stock | delete */
    private static function prune($entity, $where)
    {
        $mode = (string) self::opt($entity, 'missing', 'keep');
        $key = self::$entities[$entity];
        if ($mode === 'keep') {
            return 0;
        }
        $n = 0;
        $after = 0;
        do {
            $rows = self::rows(
                'SELECT m.crm_id, m.site_id FROM `' . _DB_PREFIX_ . 'growthcontour_map` m
                  WHERE m.entity = ' . self::q($key) . ' AND m.crm_id > ' . $after . ' AND ' . $where . ' ORDER BY m.crm_id LIMIT 200'
            );
            foreach ($rows as $r) {
                $after = (int) $r['crm_id'];
                $id = (int) $r['site_id'];
                try {
                    if ($key === 'product') {
                        $done = GcProducts::missing($id, $mode);
                    } elseif ($key === 'category') {
                        $done = GcCategories::missing($id, $mode);
                    } elseif ($key === 'attribute') {
                        $done = GcFeatures::missing($id, $mode);
                    } elseif ($key === 'review') {
                        $done = GcReviews::missing($id, $mode);
                    } else {
                        $done = GcCustomers::missing($id, $mode);
                    }
                } catch (Throwable $e) {
                    // Один запис не вдалося прибрати — решту обробляємо, причина в журналі
                    GcClient::write(array('ts' => date('c'), 'event' => $entity . '.prune', 'order_id' => 0, 'http_code' => 0, 'result' => 'error', 'message' => '#' . $id . ': ' . self::message($e), 'url' => '', 'origin' => '', 'duration_ms' => 0));
                    continue;
                }
                $n += $done ? 1 : 0;
                if ($mode === 'delete' && !($key === 'customer' && self::exists('customer', $id))) {
                    self::mapDelete($key, $after);
                } elseif ($done) {
                    // Порожній відбиток: щойно запис повернеться в систему, обмін оновить його повністю
                    self::exec('UPDATE `' . _DB_PREFIX_ . 'growthcontour_map` SET hash = NULL WHERE entity = ' . self::q($key) . ' AND crm_id = ' . $after);
                }
            }
        } while (count($rows) === 200);
        if ($n && $key === 'category') {
            GcCategories::rebuild(array());
        }
        return $n;
    }
}
