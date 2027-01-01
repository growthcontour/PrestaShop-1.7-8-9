<?php
/**
 * Варіанти й опції товару системи → комбінації й поля персоналізації PrestaShop.
 *  - варіант (розмір + колір) → комбінація: власний артикул, EAN, ціна, вага, залишок;
 *  - опція зі значеннями (список, перемикач, колір) → група атрибутів, що перемножується з варіантами;
 *    необов'язкова опція отримує значення "—" (без вибору), прапорці — групу "—" / "+" на кожне значення;
 *  - опція без значень (текст, число, дата, файл) → поле персоналізації.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcVariants
{
    const MAX = 1000;

    private static $dict = array();

    /** 8.0+ — ProductAttribute (у PHP 8 ім'я Attribute зайняте), 1.7 — Attribute */
    private static function valueClass()
    {
        return class_exists('ProductAttribute') ? 'ProductAttribute' : 'Attribute';
    }

    private static function names($list, $max, $fallback)
    {
        $out = array();
        foreach (GcSync::byLang($list, 'name') as $lid => $n) {
            $n = GcSync::name($n, $max);
            if ($n !== '') {
                $out[$lid] = $n;
            }
        }
        return $out ?: array((int) Configuration::get('PS_LANG_DEFAULT') => $fallback);
    }

    /** Група атрибутів. $key + $crm — запис у growthcontour_map */
    private static function group($key, $crm, $names, $type)
    {
        $cache = $key . ':' . $crm;
        if (isset(self::$dict[$cache])) {
            return self::$dict[$cache];
        }
        $hash = md5(json_encode(array($names, $type)));
        $m = GcSync::mapRow($key, $crm);
        $id = $m && GcSync::exists('attribute_group', $m['site_id']) ? (int) $m['site_id'] : 0;
        if (!$id) {
            // Наявна група магазину з такою назвою ("Розмір") — використовуємо її
            foreach ($names as $lid => $n) {
                $id = (int) GcSync::val(
                    'SELECT gl.id_attribute_group FROM `' . _DB_PREFIX_ . 'attribute_group_lang` gl WHERE gl.id_lang = ' . (int) $lid . ' AND gl.name = ' . GcSync::q($n) . ' AND' . GcSync::notMapped($key, 'gl.id_attribute_group') . 'ORDER BY gl.id_attribute_group'
                );
                if ($id) {
                    break;
                }
            }
        }
        if (!$id || !$m || $m['hash'] !== $hash) {
            $g = new AttributeGroup($id ?: null);
            $f = array();
            foreach ($id ? $names : GcSync::fillLangs($names) as $lid => $n) {
                $g->name[$lid] = $n;
                $f['name'][$lid] = true;
                if (!$id || empty($g->public_name[$lid]) || $m) {
                    $g->public_name[$lid] = Tools::substr($n, 0, 64);
                    $f['public_name'][$lid] = true;
                }
            }
            if (!$id) {
                $g->group_type = $type;
            }
            GcSync::save($g, $f);
            $id = (int) $g->id;
            GcSync::mapSet($key, $crm, $id, $hash, null);
        }
        return self::$dict[$cache] = $id;
    }

    /** Значення атрибута в групі */
    private static function value($key, $crm, $idGroup, $names, $color, $position)
    {
        $cache = $key . ':' . $crm;
        if (isset(self::$dict[$cache])) {
            return self::$dict[$cache];
        }
        $hash = md5(json_encode(array($idGroup, $names, $color)));
        $p = _DB_PREFIX_;
        $m = GcSync::mapRow($key, $crm);
        $id = $m ? (int) GcSync::val("SELECT id_attribute FROM `{$p}attribute` WHERE id_attribute = " . (int) $m['site_id'] . ' AND id_attribute_group = ' . (int) $idGroup) : 0;
        if (!$id) {
            foreach ($names as $lid => $n) {
                $id = (int) GcSync::val(
                    "SELECT a.id_attribute FROM `{$p}attribute` a JOIN `{$p}attribute_lang` al ON al.id_attribute = a.id_attribute AND al.id_lang = " . (int) $lid . '
                      WHERE a.id_attribute_group = ' . (int) $idGroup . ' AND al.name = ' . GcSync::q($n) . ' AND' . GcSync::notMapped($key, 'a.id_attribute') . 'ORDER BY a.id_attribute'
                );
                if ($id) {
                    break;
                }
            }
        }
        if (!$id || !$m || $m['hash'] !== $hash) {
            $class = self::valueClass();
            $a = new $class($id ?: null);
            $f = array();
            foreach ($id ? $names : GcSync::fillLangs($names) as $lid => $n) {
                $a->name[$lid] = $n;
                $f['name'][$lid] = true;
            }
            if (preg_match('/^#[0-9a-fA-F]{6}$/', (string) $color)) {
                $a->color = $color;
                $f['color'] = true;
            }
            if (!$id) {
                $a->id_attribute_group = (int) $idGroup;
                $a->position = max(0, (int) $position);
            }
            GcSync::save($a, $f);
            $id = (int) $a->id;
            GcSync::mapSet($key, $crm, $id, $hash, null);
        }
        return self::$dict[$cache] = $id;
    }

    /* ─── Бажаний набір комбінацій ─── */

    /** Опції зі значеннями → список осей; кожна вісь — варіанти вибору [attribute, price, weight, quantity|null] */
    private static function axes($options, $price)
    {
        $axes = array();
        foreach ((array) $options as $o) {
            $type = isset($o['type']) ? $o['type'] : '';
            if (empty($o['crm_id']) || empty($o['values']) || !in_array($type, array('select', 'radio', 'color', 'checkbox'), true)) {
                continue;
            }
            $oid = (int) $o['crm_id'];
            $oNames = self::names(isset($o['names']) ? $o['names'] : array(), 128, 'Option ' . $oid);
            $dash = array((int) Configuration::get('PS_LANG_DEFAULT') => '—');
            $none = array('price' => 0.0, 'weight' => 0.0, 'quantity' => null);
            $choices = array();
            foreach ($o['values'] as $i => $v) {
                if (empty($v['crm_id'])) {
                    continue;
                }
                $vid = (int) $v['crm_id'];
                $vNames = self::names(isset($v['names']) ? $v['names'] : array(), 128, 'Value ' . $vid);
                $c = array(
                    'price' => isset($v['price_mode']) && $v['price_mode'] === 'percent' ? round($price * (float) $v['price'] / 100, 4) : (float) $v['price'],
                    'weight' => (float) (isset($v['weight']) ? $v['weight'] : 0),
                    'quantity' => !empty($v['subtract']) ? max(0, (int) $v['quantity']) : null,
                );
                if ($type === 'checkbox') {
                    // Кожен прапорець — окремий вибір "так / ні"
                    $gNames = array();
                    foreach ($vNames as $lid => $n) {
                        $gNames[$lid] = Tools::substr((isset($oNames[$lid]) ? $oNames[$lid] : reset($oNames)) . ': ' . $n, 0, 128);
                    }
                    $g = self::group('opt_check', $vid, $gNames, 'radio');
                    $axes[] = array(
                        array('attribute' => self::value('opt_check_no', $vid, $g, $dash, '', 0)) + $none,
                        array('attribute' => self::value('opt_check_yes', $vid, $g, array((int) Configuration::get('PS_LANG_DEFAULT') => '+'), '', 1)) + $c,
                    );
                    continue;
                }
                $g = self::group('option', $oid, $oNames, $type === 'radio' ? 'radio' : 'select');
                $choices[] = array('attribute' => self::value('option_value', $vid, $g, $vNames, '', isset($v['sort_order']) ? $v['sort_order'] : $i)) + $c;
            }
            if ($choices) {
                if (empty($o['required'])) {
                    array_unshift($choices, array('attribute' => self::value('option_none', $oid, self::group('option', $oid, $oNames, 'select'), $dash, '', 0)) + $none);
                }
                $axes[] = $choices;
            }
        }
        return $axes;
    }

    /** → [ключ набору атрибутів => комбінація] */
    private static function wanted($it, $factor)
    {
        $price = (float) $it['price'];
        $track = !empty($it['track']);
        $base = array();
        $hasVariants = !empty($it['variants']);
        foreach ($hasVariants ? $it['variants'] : array() as $v) {
            // Вимкнений варіант на сайті не продається — комбінації для нього немає
            if (empty($v['status']) || empty($v['values'])) {
                continue;
            }
            $attrs = array();
            foreach ($v['values'] as $i => $x) {
                $color = isset($x['color_hex']) ? (string) $x['color_hex'] : '';
                $g = self::group('axis', (int) $x['attr_crm_id'], self::names($x['attr_names'], 128, 'Attribute ' . (int) $x['attr_crm_id']), $color !== '' ? 'color' : 'select');
                $attrs[] = self::value('axis_value', (int) $x['value_crm_id'], $g, self::names($x['value_names'], 128, 'Value ' . (int) $x['value_crm_id']), $color, 0);
            }
            $base[] = array(
                'attrs' => $attrs,
                'crm' => (int) $v['crm_id'],
                'sku' => (string) (isset($v['sku']) ? $v['sku'] : ''),
                'ean' => GcProducts::ean(isset($v['ean']) ? $v['ean'] : ''),
                'price' => (float) $v['price'] - $price,
                'weight' => (float) (isset($v['weight_impact']) ? $v['weight_impact'] : 0),
                'quantity' => $track ? max(0, (int) $v['quantity']) : 0,
                'default' => !empty($v['is_default']),
            );
        }
        if ($hasVariants && !$base) {
            return array(); // усі варіанти вимкнено
        }
        $axes = self::axes(isset($it['options']) ? $it['options'] : array(), $price);
        if (!$base) {
            if (!$axes) {
                return array();
            }
            $base[] = array('attrs' => array(), 'crm' => 0, 'sku' => '', 'ean' => '', 'price' => 0.0, 'weight' => 0.0, 'quantity' => $track ? max(0, (int) $it['quantity']) : 0, 'default' => true);
        }
        $n = count($base);
        foreach ($axes as $a) {
            $n *= count($a);
        }
        if ($n > self::MAX) {
            throw new Exception('too many combinations: ' . $n . ' (max ' . self::MAX . ') — reduce the number of options with values');
        }
        foreach ($axes as $a) {
            $next = array();
            foreach ($base as $b) {
                foreach ($a as $i => $c) {
                    $x = $b;
                    $x['attrs'][] = $c['attribute'];
                    $x['price'] += $c['price'];
                    $x['weight'] += $c['weight'];
                    if ($track && $c['quantity'] !== null) {
                        $x['quantity'] = min($x['quantity'], $c['quantity']);
                    }
                    $x['default'] = $b['default'] && $i === 0;
                    $x['crm'] = 0;
                    $next[] = $x;
                }
            }
            $base = $next;
        }
        $out = array();
        foreach ($base as $b) {
            $b['price'] = GcProducts::decimal($b['price'] / $factor);
            $b['weight'] = GcProducts::decimal($b['weight']);
            $out[self::key($b['attrs'])] = $b;
        }
        return $out;
    }

    private static function key($attrs)
    {
        $attrs = array_values(array_unique(array_map('intval', $attrs)));
        sort($attrs);
        return implode('-', $attrs);
    }

    /* ─── Застосування ─── */

    /** true — товар має комбінації (залишок ведеться по них) */
    public static function sync($product, $it, $factor, $canStruct, $canPrice, $canQty)
    {
        $id = (int) $product->id;
        $p = _DB_PREFIX_;
        $have = array();
        foreach (GcSync::rows(
            "SELECT pa.*, pac.id_attribute FROM `{$p}product_attribute` pa LEFT JOIN `{$p}product_attribute_combination` pac ON pac.id_product_attribute = pa.id_product_attribute
              WHERE pa.id_product = " . $id . ' ORDER BY pa.id_product_attribute, pac.id_attribute'
        ) as $r) {
            $ipa = (int) $r['id_product_attribute'];
            if (!isset($have[$ipa])) {
                $have[$ipa] = $r + array('attrs' => array());
            }
            $have[$ipa]['attrs'][] = (int) $r['id_attribute'];
        }
        if (!$canStruct && (!$have || (!$canPrice && !$canQty))) {
            return (bool) $have;
        }
        $want = self::wanted($it, $factor);
        if ($canStruct) {
            self::customization($product, isset($it['options']) ? $it['options'] : array());
        }

        $byKey = array();
        foreach ($have as $ipa => $r) {
            $k = self::key($r['attrs']);
            if (!isset($byKey[$k])) {
                $byKey[$k] = $ipa;
            }
        }
        $keep = array();
        $default = 0;
        foreach ($want as $k => $w) {
            $ipa = isset($byKey[$k]) ? $byKey[$k] : 0;
            if (!$ipa && $w['crm']) {
                // Той самий варіант системи, але набір значень змінився — комбінація лишається (її id є в кошиках)
                $old = GcSync::mapGet('variant', $w['crm']);
                $ipa = $old && isset($have[$old]) && !isset($want[self::key($have[$old]['attrs'])]) ? $old : 0;
            }
            if (!$ipa && !$canStruct) {
                continue;
            }
            $ipa = self::write($id, $ipa, $ipa ? $have[$ipa] : null, $w, $k, $canStruct, $canPrice);
            $keep[$ipa] = true;
            $default = $w['default'] || !$default ? $ipa : $default;
            if ($canQty || !isset($have[$ipa])) {
                GcProducts::quantity($id, $ipa, $w['quantity']);
            }
        }
        if (!$canStruct) {
            return true;
        }

        // Зайві комбінації. У системі варіантів немає взагалі — прибираємо лише створені обміном
        $ours = array_flip(array_map('intval', array_column(GcSync::rows("SELECT crm_id FROM `{$p}growthcontour_map` WHERE entity = 'combo' AND site_id = " . $id), 'crm_id')));
        $hasSystem = !empty($it['variants']) || $want;
        $left = count($keep);
        foreach ($have as $ipa => $r) {
            if (isset($keep[$ipa])) {
                continue;
            }
            if (!$hasSystem && !isset($ours[$ipa])) {
                $left++;
                continue;
            }
            $c = new Combination($ipa);
            if (!$c->delete()) {
                throw new Exception('combination #' . $ipa . ' was not deleted');
            }
            GcSync::mapDelete('combo', $ipa);
            GcSync::mapDelete('priced', $ipa);
            GcSync::mapDeleteSite('variant', $ipa);
        }
        self::setDefault($product, $default, $left, (bool) $have);
        return $left > 0;
    }

    private static function write($idProduct, $ipa, $row, $w, $key, $canStruct, $canPrice)
    {
        $c = new Combination($ipa ?: null);
        $f = array();
        $put = function ($field, $v) use ($c, &$f, $ipa) {
            if (!$ipa || (string) $c->{$field} !== (string) $v) {
                $c->{$field} = $v;
                $f[$field] = true;
            }
        };
        if ($canPrice || !$ipa) {
            if (!$ipa || GcProducts::decimal($c->price) !== $w['price']) {
                $put('price', $w['price']);
            }
        }
        if ($canStruct) {
            if (!$ipa || GcProducts::decimal($c->weight) !== $w['weight']) {
                $put('weight', $w['weight']);
            }
            $put('reference', GcSync::name($w['sku'], 64));
            $put('ean13', $w['ean']);
            $field = GcProducts::skuField();
            if ($field !== 'reference') {
                $put($field, GcSync::name($w['sku'], $field === 'mpn' ? 40 : 64));
            }
        }
        if (!$ipa) {
            $c->id_product = $idProduct;
            $c->minimal_quantity = 1;
            $c->default_on = null;
        }
        if (!$ipa || $f) {
            GcSync::save($c, $f);
        }
        if (!$ipa || ($canStruct && self::key($row['attrs']) !== $key)) {
            if (!$c->setAttributes(array_map('intval', explode('-', $key)))) {
                throw new Exception('combination attributes were not saved');
            }
        }
        if (!$ipa) {
            GcSync::mapSet('combo', $c->id, $idProduct, null, null);
        }
        if ($w['crm'] && $canStruct) {
            GcSync::mapSet('variant', $w['crm'], $c->id, null, null);
        }
        return (int) $c->id;
    }

    private static function setDefault($product, $default, $left, $had)
    {
        $id = (int) $product->id;
        if ($default) {
            $now = (int) GcSync::val('SELECT id_product_attribute FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE id_product = ' . $id . ' AND default_on = 1');
            if ($now !== $default || (int) $product->cache_default_attribute !== $default) {
                $product->deleteDefaultAttributes();
                $product->setDefaultAttribute($default);
            }
            if (!Configuration::get('PS_COMBINATION_FEATURE_ACTIVE')) {
                Configuration::updateGlobalValue('PS_COMBINATION_FEATURE_ACTIVE', 1);
            }
        } elseif ($had && !$left) {
            GcSync::exec('UPDATE `' . _DB_PREFIX_ . 'product` SET cache_default_attribute = 0' . (GcSync::field('Product', 'product_type') ? ", product_type = 'standard'" : '') . ' WHERE id_product = ' . $id);
            GcSync::exec('UPDATE `' . _DB_PREFIX_ . 'product_shop` SET cache_default_attribute = 0 WHERE id_product = ' . $id);
        }
    }

    /* ─── Персоналізація (опції без значень) ─── */

    private static function customization($product, $options)
    {
        $p = _DB_PREFIX_;
        $id = (int) $product->id;
        $def = (int) Configuration::get('PS_LANG_DEFAULT');
        $want = array();
        foreach ((array) $options as $o) {
            $type = isset($o['type']) ? $o['type'] : '';
            if (empty($o['crm_id']) || !in_array($type, array('text', 'textarea', 'number', 'date', 'time', 'datetime', 'file'), true)) {
                continue;
            }
            $want[] = array('type' => $type === 'file' ? 0 : 1, 'required' => !empty($o['required']) ? 1 : 0, 'names' => GcSync::fillLangs(self::names(isset($o['names']) ? $o['names'] : array(), 255, 'Option ' . (int) $o['crm_id'])));
        }
        $ours = array();
        foreach (GcSync::rows(
            "SELECT f.id_customization_field AS id, f.type, f.required, l.name FROM `{$p}customization_field` f
               JOIN `{$p}growthcontour_map` m ON m.entity = 'custom_field' AND m.crm_id = f.id_customization_field
               LEFT JOIN `{$p}customization_field_lang` l ON l.id_customization_field = f.id_customization_field AND l.id_lang = " . $def . "
              WHERE f.id_product = " . $id . ' AND f.is_deleted = 0'
        ) as $r) {
            $ours[(int) $r['id']] = $r;
        }
        if (!$want && !$ours) {
            return;
        }
        foreach ($want as $w) {
            $found = 0;
            foreach ($ours as $cid => $r) {
                if ((int) $r['type'] === $w['type'] && (string) $r['name'] === (string) $w['names'][$def]) {
                    $found = $cid;
                    break;
                }
            }
            $c = new CustomizationField($found ?: null);
            if ($found && (int) $c->required === $w['required']) {
                unset($ours[$found]);
                continue;
            }
            $c->id_product = $id;
            $c->type = $w['type'];
            $c->required = $w['required'];
            $c->is_module = 0;
            $c->is_deleted = 0;
            $c->name = $w['names'];
            GcSync::save($c);
            GcSync::mapSet('custom_field', $c->id, $id, null, null);
            unset($ours[$found]);
        }
        foreach (array_keys($ours) as $cid) {
            // Поле може бути в старих замовленнях — позначаємо видаленим, як і сам PrestaShop
            GcSync::exec("UPDATE `{$p}customization_field` SET is_deleted = 1 WHERE id_customization_field = " . (int) $cid);
            GcSync::mapDelete('custom_field', $cid);
        }
        $n = array(0 => 0, 1 => 0);
        $req = 0;
        foreach (GcSync::rows("SELECT type, required FROM `{$p}customization_field` WHERE is_deleted = 0 AND id_product = " . $id) as $r) {
            $n[(int) $r['type']]++;
            $req = max($req, (int) $r['required']);
        }
        $product->customizable = $n[0] + $n[1] ? ($req ? 2 : 1) : 0;
        $product->text_fields = $n[1];
        $product->uploadable_files = $n[0];
        GcSync::save($product, array('customizable' => true, 'text_fields' => true, 'uploadable_files' => true));
        if ($n[0] + $n[1] && !Configuration::get('PS_CUSTOMIZATION_FEATURE_ACTIVE')) {
            Configuration::updateGlobalValue('PS_CUSTOMIZATION_FEATURE_ACTIVE', 1);
        }
    }

    public static function forget($idProduct)
    {
        $p = _DB_PREFIX_;
        $ids = array_map('intval', array_column(GcSync::rows("SELECT crm_id FROM `{$p}growthcontour_map` WHERE entity = 'combo' AND site_id = " . (int) $idProduct), 'crm_id'));
        if ($ids) {
            GcSync::exec("DELETE FROM `{$p}growthcontour_map` WHERE entity = 'variant' AND site_id IN (" . implode(',', $ids) . ')');
        }
        GcSync::exec("DELETE FROM `{$p}growthcontour_map` WHERE entity IN ('combo', 'priced', 'custom_field') AND site_id = " . (int) $idProduct);
    }
}
