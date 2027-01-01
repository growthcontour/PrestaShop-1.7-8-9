<?php
/**
 * Growth contour — доставка Новою поштою: область, місто, відділення або поштомат замовлення.
 *
 * PrestaShop не має таких полів, тож кожен модуль доставки зберігає їх по-своєму. Цей клас від модуля не залежить:
 *  1. таблиці, у назві яких є "novaposhta", з рядком цього замовлення, кошика або адреси; значення впізнаються за назвами полів,
 *     а коди (ref, id) доповнюються назвами з довідників того самого модуля;
 *  2. якщо міста чи відділення там не знайдено — блок, який модуль доставки сам показує на сторінці замовлення
 *     ("Область: …", "Місто: …", "Відділення або поштомат: …").
 * Нічого не записує. Невідомі коди йдуть у candidates: система звіряє їх зі своїм довідником Нової пошти.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcDelivery
{
    const TABLES = '/nova_?po(sh|ch)ta|nova_?post|(^|_)np_/i';
    const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** Назва поля або підпис → що це */
    private static $kinds = array(
        'point' => '/warehouse|department|branch|otdel|viddil|po(sh|ch)tomat|postomat|parcel|відділення|поштомат|отделение|почтомат|постамат/u',
        'street' => '/street|вулиц|улиц/u',
        'building' => '/building|(?<!ware)house|будин|дом(?!о)/u',
        'flat' => '/flat|apartment|квартир/u',
        'city' => '/city|citi|settlement|town|місто|город|населен/u',
        'area' => '/area|region|oblast|область/u',
    );

    private static $columns = null;

    /** Блок доставки для замовлення; null — це не Нова пошта або даних немає */
    public static function block(Order $o, $carrier)
    {
        if (!self::isNovaPoshta($carrier)) {
            return null;
        }
        $d = self::blank();
        try {
            self::fromTables($d, $o);
        } catch (Throwable $e) {
            $d['error'] = $e->getMessage();
        }
        if (!self::has($d, 'city') || (!self::has($d, 'point') && !self::has($d, 'street'))) {
            try {
                self::fromPage($d, $o);
            } catch (Throwable $e) {
                $d['error'] = $e->getMessage();
            }
        }
        $out = self::result($d);
        if (!$out) {
            self::report($o, $d);
        }
        return $out;
    }

    /** Адреса доставки з полями Нової пошти; те, що покупець вписав сам, лишається */
    public static function apply($address, $block)
    {
        $p = $block['point'];
        $address['city'] = $address['city'] ?: $p['city']['name'];
        $address['region'] = $address['region'] ?: $p['area']['name'];
        $address['city_ref'] = $p['city']['ref'];
        $address['warehouse'] = $p['warehouse']['name'] ? Tools::substr($p['warehouse']['name'], 0, 255) : null;
        $address['warehouse_ref'] = $p['warehouse']['ref'];
        if ($block['service'] === 'address') {
            $address['address_1'] = $address['address_1'] ?: $block['address']['street'];
            $address['address_2'] = $address['address_2'] ?: (trim($block['address']['building'] . ' ' . $block['address']['flat']) ?: null);
        }
        $address['meta'] = array('delivery' => $block);
        return $address;
    }

    /** Рядки в таблицях можуть лишитися і від способу доставки, який покупець потім змінив, тож спершу — перевізник */
    public static function isNovaPoshta($carrier)
    {
        if (!Validate::isLoadedObject($carrier)) {
            return false;
        }
        if (preg_match(self::TABLES, (string) $carrier->external_module_name)) {
            return true;
        }
        $name = Tools::strtolower((string) $carrier->name);
        if (preg_match('/укр|ukr|meest|міст експрес|justin|rozetka|розетка/u', $name)) {
            return false;
        }
        return (bool) preg_match('/нов(а|ої|ою|ая|ой)\s*по[шч]т|nova\s*po(sh|ch)ta|nova\s*post|поштомат|почтомат/u', $name);
    }

    /* ─── Таблиці модуля доставки ─── */

    private static function fromTables(array &$d, Order $o)
    {
        $keys = array(
            'idorder' => (int) $o->id, 'orderid' => (int) $o->id,
            'idcart' => (int) $o->id_cart, 'cartid' => (int) $o->id_cart,
            'idaddress' => (int) $o->id_address_delivery, 'idaddressdelivery' => (int) $o->id_address_delivery,
        );
        // Спершу рядок замовлення, далі кошика, далі адреси
        foreach ($keys as $key => $id) {
            if (!$id) {
                continue;
            }
            foreach (self::tables() as $table => $cols) {
                foreach ($cols as $col) {
                    if (str_replace('_', '', Tools::strtolower($col)) !== $key) {
                        continue;
                    }
                    $row = self::row('SELECT * FROM `' . bqSQL($table) . '` WHERE `' . bqSQL($col) . '` = ' . $id . ' ORDER BY 1 DESC');
                    if ($row) {
                        self::take($d, $row, null);
                        $d['how'][] = $table;
                    }
                }
            }
        }
        // Відділення знає своє місто, місто — свою область
        foreach (array('point', 'city', 'area') as $kind) {
            self::lookup($d, $kind);
        }
    }

    /** Таблиці Нової пошти цього магазину: назва => поля */
    private static function tables()
    {
        if (self::$columns === null) {
            self::$columns = array();
            $rows = Db::getInstance()->executeS(
                "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND (TABLE_NAME LIKE '%nova%' OR TABLE_NAME LIKE '%np%') ORDER BY TABLE_NAME, ORDINAL_POSITION"
            );
            foreach ($rows ?: array() as $r) {
                if (strpos($r['t'], _DB_PREFIX_) === 0 && preg_match(self::TABLES, Tools::substr($r['t'], Tools::strlen(_DB_PREFIX_)))) {
                    self::$columns[$r['t']][] = $r['c'];
                }
            }
        }
        return self::$columns;
    }

    /** getRow сам додає LIMIT 1 */
    private static function row($sql)
    {
        $r = Db::getInstance()->getRow($sql, false);
        return is_array($r) ? $r : null;
    }

    private static function kind($name)
    {
        $name = preg_replace('/skyneuron|nova_?po(sh|ch)ta|nova_?post/i', '', Tools::strtolower($name));
        // Головне слово — останнє: "city_warehouse" це відділення, "warehouse_city" — місто, "settlement_area" — область
        $found = null;
        $at = -1;
        foreach (self::$kinds as $kind => $re) {
            if (preg_match_all($re, $name, $m, PREG_OFFSET_CAPTURE)) {
                $last = end($m[0]);
                if ($last[1] > $at) {
                    $at = $last[1];
                    $found = $kind;
                }
            }
        }
        return $found;
    }

    /** Розкласти рядок за змістом полів. $own — чий це довідник: його поля "ref", "description", "number" без уточнення */
    private static function take(array &$d, array $row, $own)
    {
        foreach ($row as $key => $v) {
            $key = Tools::strtolower((string) $key);
            if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
                $v = json_decode($v, true);
            }
            if (is_array($v)) {
                $nested = array();
                foreach ($v as $k => $x) {
                    $nested[$key . '_' . $k] = $x;
                }
                self::take($d, $nested, $own);
                continue;
            }
            $v = trim((string) $v);
            // Дані відправника, накладна, гроші, дати — не про місце доставки
            if ($v === '' || $v === '0' || preg_match('/sender|capacity|settlement_?region|ttn|intdoc|tracking|cost|price|weight|date|status|phone|email|(first|last|middle)_?name|latitude|longitude|schedule/', $key)) {
                continue;
            }
            $kind = self::kind($key);
            if ($kind === null && $own !== null && preg_match('/^(ref|name|title|description|number)(_?(ua|uk|ru))?$|^description/', $key)) {
                $kind = $own;
            }
            $uuid = (bool) preg_match(self::UUID, $v);
            if ($kind === null) {
                if ($uuid && $own === null) {
                    $d['candidates'][] = $v;
                }
                continue;
            }
            // Тип відділення — довідник типів, а не саме відділення
            if (strpos($key, 'type') !== false) {
                if ($kind === 'point' && preg_match('/po(sh|ch)tomat|postomat|поштомат|почтомат/iu', $v)) {
                    $d['postomat'] = true;
                }
                continue;
            }
            if ($uuid) {
                $field = 'ref';
            } elseif ($kind === 'point' && ctype_digit($v) && preg_match('/num/', $key)) {
                $field = 'number';
            } elseif (preg_match('/\p{L}/u', $v)) {
                $field = 'name';
            } elseif ($kind === 'building' || $kind === 'flat') {
                $field = 'name';
            } elseif (ctype_digit($v) && $own === null) {
                $field = 'id';
                $d[$kind]['key'] = isset($d[$kind]['key']) ? $d[$kind]['key'] : $key;
            } else {
                continue;
            }
            // Російська назва — лише коли іншої немає
            $ru = $field === 'name' && preg_match('/_?ru$/', $key);
            if (!isset($d[$kind][$field]) || ($field === 'name' && !empty($d[$kind]['ru']) && !$ru)) {
                $d[$kind][$field] = $v;
                if ($field === 'name') {
                    $d[$kind]['ru'] = $ru;
                }
            }
        }
    }

    /** Доповнити назву й ref із довідника модуля доставки */
    private static function lookup(array &$d, $kind)
    {
        $x = $d[$kind];
        if (isset($x['name']) && (isset($x['ref']) || !isset($x['id']))) {
            return;
        }
        foreach (self::tables() as $table => $cols) {
            if (self::kind(Tools::substr($table, Tools::strlen(_DB_PREFIX_))) !== $kind) {
                continue;
            }
            $low = array();
            foreach ($cols as $c) {
                $low[str_replace('_', '', Tools::strtolower($c))] = $c;
            }
            if (array_intersect(array('idorder', 'orderid', 'idcart', 'cartid'), array_keys($low))) {
                continue;
            }
            $where = null;
            if (isset($x['ref'], $low['ref'])) {
                $where = '`' . bqSQL($low['ref']) . "` = '" . pSQL($x['ref']) . "'";
            } elseif (isset($x['id'])) {
                $key = str_replace('_', '', $x['key']);
                $word = preg_replace('/^id|id$/', '', $key);
                foreach (array($key, 'id' . $word, $word . 'id', 'id') as $k) {
                    if (isset($low[$k])) {
                        $where = '`' . bqSQL($low[$k]) . '` = ' . (int) $x['id'];
                        break;
                    }
                }
            }
            $row = $where ? self::row('SELECT * FROM `' . bqSQL($table) . '` WHERE ' . $where) : null;
            if ($row) {
                self::take($d, $row, $kind);
                $d['how'][] = $table;
                return;
            }
        }
    }

    /* ─── Блок модуля доставки на сторінці замовлення ─── */

    private static function fromPage(array &$d, Order $o)
    {
        $modules = Db::getInstance()->executeS('SELECT name FROM `' . _DB_PREFIX_ . "module` WHERE active = 1 AND name LIKE '%nova%'");
        // Модуль доставки не має побачити форму оформлення замовлення: лише показати дані
        $input = array($_GET, $_POST, $_REQUEST);
        foreach ($modules ?: array() as $r) {
            if (!preg_match(self::TABLES, $r['name'])) {
                continue;
            }
            $module = Module::getInstanceByName($r['name']);
            if (!$module) {
                continue;
            }
            foreach (array('hookDisplayAdminOrderTabContent', 'hookDisplayAdminOrderMain', 'hookDisplayAdminOrderSide', 'hookDisplayOrderDetail') as $hook) {
                if (!method_exists($module, $hook)) {
                    continue;
                }
                $level = ob_get_level();
                $html = '';
                $_GET = $_POST = $_REQUEST = array();
                ob_start();
                try {
                    $html = $module->$hook(array('id_order' => (int) $o->id, 'order' => $o));
                } catch (Throwable $e) {
                    $d['error'] = $r['name'] . ': ' . $e->getMessage();
                } finally {
                    while (ob_get_level() > $level) {
                        ob_end_clean();
                    }
                    list($_GET, $_POST, $_REQUEST) = $input;
                }
                self::parse($d, is_string($html) ? $html : '');
                if (self::has($d, 'city')) {
                    $d['how'][] = $r['name'] . ':' . Tools::substr($hook, 4);
                    return;
                }
            }
        }
    }

    /** "<b>Місто:</b> Дніпро" → місто. Підпис і значення */
    public static function parse(array &$d, $html)
    {
        if (!preg_match_all('~<(b|strong|dt|th|label|span)\b[^>]*>\s*([^<]{2,80}?)\s*:?\s*</\1>\s*:?\s*(?:<(?:dd|td|span)\b[^>]*>\s*)?([^<]+)~u', $html, $m, PREG_SET_ORDER)) {
            return;
        }
        foreach ($m as $x) {
            $label = Tools::strtolower(html_entity_decode($x[2], ENT_QUOTES, 'UTF-8'));
            $value = trim(html_entity_decode($x[3], ENT_QUOTES, 'UTF-8'));
            $kind = preg_match('/відправник|отправител|sender/u', $label) ? null : self::kind($label);
            if ($kind !== null && $value !== '' && !isset($d[$kind]['name'])) {
                $d[$kind]['name'] = $value;
            }
        }
    }

    /* ─── Підсумок ─── */

    public static function blank()
    {
        return array('area' => array(), 'city' => array(), 'point' => array(), 'street' => array(), 'building' => array(), 'flat' => array(), 'candidates' => array(), 'how' => array(), 'postomat' => false, 'error' => null);
    }

    private static function has(array $d, $kind)
    {
        return isset($d[$kind]['name']) || isset($d[$kind]['ref']) || isset($d[$kind]['number']);
    }

    public static function result(array $d)
    {
        if (!self::has($d, 'city') && !self::has($d, 'point') && !self::has($d, 'street') && !$d['candidates']) {
            return null;
        }
        $v = function ($kind, $field) use ($d) {
            return isset($d[$kind][$field]) ? $d[$kind][$field] : null;
        };
        $name = $v('point', 'name');
        $number = $v('point', 'number');
        if ($number === null && preg_match('/№\s*(\d+)/u', (string) $name, $m)) {
            $number = $m[1];
        }
        $postomat = $d['postomat'] || preg_match('/поштомат|почтомат|postomat|po(sh|ch)tomat/iu', (string) $name);
        $point = self::has($d, 'point') || $d['candidates'];
        $service = !$point && self::has($d, 'street') ? 'address' : ($postomat ? 'postomat' : 'warehouse');
        $full = self::has($d, 'city') && ($service === 'address' ? self::has($d, 'street') : self::has($d, 'point'));
        return array(
            'carrier' => 'novaposhta',
            'service' => $service,
            'status' => $full ? 'ok' : 'partial',
            'point' => array(
                'area' => array('ref' => $v('area', 'ref'), 'name' => $v('area', 'name')),
                'city' => array('ref' => $v('city', 'ref'), 'name' => $v('city', 'name')),
                'warehouse' => array('ref' => $v('point', 'ref'), 'name' => $name, 'number' => $number, 'type' => $point ? $service : null),
            ),
            'address' => array('street' => $v('street', 'name'), 'building' => $v('building', 'name'), 'flat' => $v('flat', 'name')),
            'candidates' => array_values(array_slice(array_unique($d['candidates']), 0, 5)),
            'found_by' => implode(', ', array_unique($d['how'])),
        );
    }

    /** Не знайдено: у журнал модуля — які таблиці й поля є (без даних покупця), щоб було видно причину */
    private static function report(Order $o, array $d)
    {
        $list = array();
        foreach (self::$columns ?: array() as $t => $c) {
            $list[] = $t . ' (' . implode(', ', $c) . ')';
        }
        GcClient::write(array('ts' => date('c'), 'event' => 'delivery', 'order_id' => (int) $o->id, 'http_code' => 0, 'result' => 'error', 'message' => Tools::substr('Nova Poshta: no city and branch found. ' . ($d['error'] ? $d['error'] . '. ' : '') . ($list ? 'Tables: ' . implode('; ', $list) : 'No tables'), 0, 2000), 'url' => '', 'origin' => '', 'duration_ms' => 0));
    }
}
