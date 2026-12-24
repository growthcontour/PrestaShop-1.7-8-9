<?php
/**
 * Характеристики: система → магазин (Характеристики / Features).
 * Груп характеристик у PrestaShop немає. Короткі значення — спільні (працюють у фільтрах), довгі — власні значення товару.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcFeatures
{
    const SHARED_MAX = 128;

    private static $ids = array();

    /** Наявна характеристика з такою назвою, ще не зв'язана із системою */
    private static function find($names)
    {
        foreach ($names as $lid => $n) {
            $id = (int) GcSync::val(
                'SELECT fl.id_feature FROM `' . _DB_PREFIX_ . 'feature_lang` fl WHERE fl.id_lang = ' . (int) $lid . ' AND fl.name = ' . GcSync::q($n) . '
                    AND' . GcSync::notMapped('attribute', 'fl.id_feature') . 'ORDER BY fl.id_feature'
            );
            if ($id) {
                return $id;
            }
        }
        return 0;
    }

    private static function names($list, $max)
    {
        $out = array();
        foreach (GcSync::byLang($list, 'name') as $lid => $n) {
            $n = GcSync::name($n, $max);
            if ($n !== '') {
                $out[$lid] = $n;
            }
        }
        return $out;
    }

    /** id характеристики на сайті. $o['job'] = null — викликано побічно, з товару */
    public static function ensure($a, $o, &$action)
    {
        $crm = (int) $a['crm_id'];
        if (isset(self::$ids[$crm])) {
            $action = 'unchanged';
            return self::$ids[$crm];
        }
        $sort = isset($a['sort_order']) ? (int) $a['sort_order'] : 0;
        $names = self::names(isset($a['names']) ? $a['names'] : array(), 128);
        $hash = md5(json_encode(array($sort, $names)));
        $m = GcSync::mapRow('attribute', $crm);
        if ($o['match'] === 'id') {
            $id = GcSync::exists('feature', $crm) ? $crm : 0;
        } else {
            $id = $m && GcSync::exists('feature', $m['site_id']) ? (int) $m['site_id'] : 0;
            if (!$id && $o['match'] === 'name') {
                $id = self::find($names);
            }
        }

        if ($id && $m && (int) $m['site_id'] === $id && $m['hash'] === $hash && !$o['force']) {
            if ($o['job'] !== null) {
                GcSync::mapTouch('attribute', $crm, $o['job']);
            }
            $action = 'unchanged';
        } elseif ($id && !$o['update']) {
            GcSync::mapSet('attribute', $crm, $id, null, $o['job']);
            $action = 'skipped';
        } elseif (!$id && !$o['create']) {
            $action = 'skipped';
            return 0;
        } else {
            if (!$id && !$names) {
                throw new Exception('attribute #' . $crm . ' has no name');
            }
            $action = $id ? 'updated' : 'created';
            $f = new Feature($id ?: null);
            $fields = array('position' => true);
            foreach ($id ? $names : GcSync::fillLangs($names) as $lid => $n) {
                $f->name[$lid] = $n;
                $fields['name'][$lid] = true;
            }
            $f->position = max(0, $sort);
            if (!$id && $o['match'] === 'id') {
                $f->id = $crm;
                $f->force_id = true;
            }
            GcSync::save($f, $fields);
            $id = (int) $f->id;
            // Feature::add() сам ставить останню позицію — повертаємо порядок системи
            GcSync::exec('UPDATE `' . _DB_PREFIX_ . 'feature` SET position = ' . max(0, $sort) . ' WHERE id_feature = ' . $id);
            GcSync::mapSet('attribute', $crm, $id, $hash, $o['job']);
        }
        return self::$ids[$crm] = $id;
    }

    /** attributes.sync { job, items:[{crm_id, sort_order, group, names}] } */
    public static function sync($d)
    {
        $o = GcSync::rules('attributes', 'name', $d);
        $results = array();
        foreach (GcSync::items($d, 1000) as $a) {
            try {
                $action = '';
                $id = self::ensure($a, $o, $action);
                $results[] = array('ref' => (int) $a['crm_id'], 'ok' => true, 'id' => $id ? (string) $id : null, 'action' => $action);
            } catch (Throwable $e) {
                $results[] = array('ref' => (int) $a['crm_id'], 'ok' => false, 'error' => GcSync::message($e));
            }
        }
        return array('results' => $results);
    }

    /** Характеристики товару: повна заміна. Відсутні в довіднику створюються, якщо це дозволено в розділі "Характеристики" */
    public static function forProduct($product, $list)
    {
        $o = array(
            'match' => (string) GcSync::opt('attributes', 'match', 'name'),
            'create' => (bool) GcSync::opt('attributes', 'create', 0),
            'update' => (bool) GcSync::opt('attributes', 'update', 0),
            'force' => false,
            'job' => null,
        );
        $values = array();
        foreach ((array) $list as $a) {
            $action = '';
            $idFeature = self::ensure($a, $o, $action);
            $texts = array();
            foreach (GcSync::byLang(isset($a['values']) ? $a['values'] : array(), 'text') as $lid => $t) {
                $t = GcSync::name($t, GcSync::size('FeatureValue', 'value', 255));
                if ($t !== '') {
                    $texts[$lid] = $t;
                }
            }
            if ($idFeature && $texts) {
                $values[$idFeature] = $texts;
            }
        }
        $product->deleteFeatures();
        foreach ($values as $idFeature => $texts) {
            Product::addFeatureProductImport((int) $product->id, $idFeature, self::value($idFeature, $texts));
        }
    }

    /** products.update: характеристики за id сайту [{id, languages:[{code,text}]}] — повна заміна */
    public static function patch($product, $list)
    {
        $values = array();
        foreach ((array) $list as $a) {
            $id = isset($a['id']) ? (int) $a['id'] : 0;
            $texts = array();
            foreach (GcSync::byLang(isset($a['languages']) ? $a['languages'] : array(), 'text') as $lid => $t) {
                $t = GcSync::name($t, GcSync::size('FeatureValue', 'value', 255));
                if ($t !== '') {
                    $texts[$lid] = $t;
                }
            }
            if ($texts && GcSync::exists('feature', $id)) {
                $values[$id] = $texts;
            }
        }
        $product->deleteFeatures();
        foreach ($values as $id => $texts) {
            Product::addFeatureProductImport((int) $product->id, $id, self::value($id, $texts));
        }
    }

    private static function value($idFeature, $texts)
    {
        $langs = GcSync::fillLangs($texts);
        $def = reset($langs);
        $shared = Tools::strlen($def) <= self::SHARED_MAX;
        if ($shared) {
            $id = (int) GcSync::val(
                'SELECT v.id_feature_value FROM `' . _DB_PREFIX_ . 'feature_value` v JOIN `' . _DB_PREFIX_ . 'feature_value_lang` l ON l.id_feature_value = v.id_feature_value AND l.id_lang = ' . (int) key($langs) . '
                  WHERE v.id_feature = ' . (int) $idFeature . ' AND (v.custom = 0 OR v.custom IS NULL) AND l.value = ' . GcSync::q($def) . ' ORDER BY v.id_feature_value'
            );
            if ($id) {
                return $id;
            }
        }
        $v = new FeatureValue();
        $v->id_feature = (int) $idFeature;
        $v->custom = $shared ? 0 : 1;
        $v->value = $langs;
        GcSync::save($v);
        return (int) $v->id;
    }

    /** attributes.list { page, limit } */
    public static function listing($d)
    {
        $limit = max(1, min(1000, isset($d['limit']) ? (int) $d['limit'] : 500));
        $page = max(1, isset($d['page']) ? (int) $d['page'] : 1);
        $total = (int) GcSync::val('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'feature`');
        $items = array();
        $langs = GcSync::languages();
        foreach (GcSync::rows('SELECT id_feature, position FROM `' . _DB_PREFIX_ . 'feature` ORDER BY id_feature LIMIT ' . (($page - 1) * $limit) . ', ' . $limit) as $r) {
            $items[(int) $r['id_feature']] = array('id' => (string) $r['id_feature'], 'group_id' => null, 'sort_order' => (int) $r['position'], 'languages' => array(), 'group' => array());
        }
        if ($items) {
            foreach (GcSync::rows('SELECT id_feature, id_lang, name FROM `' . _DB_PREFIX_ . 'feature_lang` WHERE id_feature IN (' . implode(',', array_keys($items)) . ')') as $r) {
                if (isset($langs[(int) $r['id_lang']])) {
                    $items[(int) $r['id_feature']]['languages'][] = array('code' => $langs[(int) $r['id_lang']], 'name' => (string) $r['name']);
                }
            }
        }
        return array('items' => array_values($items), 'page' => $page, 'pages' => max(1, (int) ceil($total / $limit)), 'total' => $total);
    }

    /** attributes.update { items:[{ref, id?, sort_order?, languages:[{code,name}]}] } */
    public static function update($d)
    {
        $results = array();
        foreach (GcSync::items($d, 500) as $it) {
            $ref = isset($it['ref']) ? $it['ref'] : null;
            $id = isset($it['id']) ? (int) $it['id'] : 0;
            try {
                if ($id && !GcSync::exists('feature', $id)) {
                    throw new Exception('attribute not found');
                }
                if (!$id && !GcSync::opt('attributes', 'create', 0)) {
                    throw new Exception('creating attributes is disabled in the shop module');
                }
                $names = self::names(isset($it['languages']) ? $it['languages'] : array(), 128);
                if (!$id && !$names) {
                    throw new Exception('attribute has no name');
                }
                $f = new Feature($id ?: null);
                $fields = array();
                foreach ($id ? $names : GcSync::fillLangs($names) as $lid => $n) {
                    $f->name[$lid] = $n;
                    $fields['name'][$lid] = true;
                }
                if (isset($it['sort_order'])) {
                    $f->position = max(0, (int) $it['sort_order']);
                    $fields['position'] = true;
                }
                if (!$id || $fields) {
                    GcSync::save($f, $fields);
                }
                $results[] = array('ref' => $ref, 'ok' => true, 'id' => (string) $f->id);
            } catch (Throwable $e) {
                $results[] = array('ref' => $ref, 'ok' => false, 'error' => GcSync::message($e));
            }
        }
        return array('results' => $results);
    }

    /** Політика "Відсутні в системі": вимкнути характеристику PrestaShop не дає — лише видалити */
    public static function missing($id, $mode)
    {
        if ($mode !== 'delete' || !GcSync::exists('feature', $id)) {
            return false;
        }
        $f = new Feature($id);
        return (bool) $f->delete();
    }
}
