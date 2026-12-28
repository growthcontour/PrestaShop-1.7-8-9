<?php
/**
 * Експорт каталогу магазину в систему (імпорт товарів у Growth contour). Лише читання,
 * крім export.link / export.unlink — запис відповідності id у growthcontour_map.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcExport
{
    /** export.meta */
    public static function meta($d)
    {
        $p = _DB_PREFIX_;
        $def = (int) Configuration::get('PS_LANG_DEFAULT');
        $codes = GcSync::languages();
        $langs = array();
        foreach (GcSync::rows("SELECT id_lang, name, active FROM `{$p}lang` ORDER BY id_lang") as $l) {
            $langs[] = array('id' => (int) $l['id_lang'], 'code' => $codes[(int) $l['id_lang']], 'name' => (string) $l['name'], 'status' => (int) $l['active']);
        }
        $groups = array();
        foreach (GcSync::rows("SELECT g.id_group, gl.name FROM `{$p}group` g LEFT JOIN `{$p}group_lang` gl ON gl.id_group = g.id_group AND gl.id_lang = {$def} ORDER BY g.id_group") as $g) {
            $groups[] = array('id' => (int) $g['id_group'], 'name' => (string) $g['name'] !== '' ? $g['name'] : '#' . $g['id_group']);
        }
        $currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
        return array(
            'languages' => $langs,
            'default_language' => $codes[$def],
            'currency' => (string) $currency->iso_code,
            'customer_groups' => $groups,
            'default_customer_group' => (int) Configuration::get('PS_CUSTOMER_GROUP'),
            'weight_units' => array('1' => (string) Configuration::get('PS_WEIGHT_UNIT')),
            'length_units' => array('1' => (string) Configuration::get('PS_DIMENSION_UNIT')),
            'stock_statuses' => new stdClass(),
            'counts' => array(
                'products' => (int) GcSync::val("SELECT COUNT(*) FROM `{$p}product` WHERE state = 1"),
                'categories' => (int) GcSync::val("SELECT COUNT(*) FROM `{$p}category` WHERE id_parent > 0 AND is_root_category = 0"),
                'manufacturers' => (int) GcSync::val("SELECT COUNT(*) FROM `{$p}manufacturer`"),
            ),
            'max_product_id' => (int) GcSync::val("SELECT COALESCE(MAX(id_product), 0) FROM `{$p}product` WHERE state = 1"),
        );
    }

    private static function shop()
    {
        return (int) Configuration::get('PS_SHOP_DEFAULT');
    }

    private static function base()
    {
        $shop = new Shop(self::shop());
        $ssl = (bool) Configuration::get('PS_SSL_ENABLED') && $shop->domain_ssl;
        return rtrim(($ssl ? 'https://' . $shop->domain_ssl : 'http://' . $shop->domain) . $shop->getBaseURI(), '/');
    }

    private static function lang($id)
    {
        $l = GcSync::languages();
        return isset($l[(int) $id]) ? $l[(int) $id] : null;
    }

    /** Рядки запиту → [id => [рядки]] */
    private static function group($sql, $key)
    {
        $out = array();
        foreach (GcSync::rows($sql) as $r) {
            $out[(int) $r[$key]][] = $r;
        }
        return $out;
    }

    private static function of($map, $id)
    {
        return isset($map[$id]) ? $map[$id] : array();
    }

    /** Тексти запису всіма мовами: [descriptions, seo] */
    private static function texts($rows, $tags = array())
    {
        $desc = array();
        $seo = array();
        foreach ($rows as $r) {
            $code = self::lang($r['id_lang']);
            if ($code === null) {
                continue;
            }
            $desc[$code] = array(
                'name' => (string) $r['name'],
                'description' => (string) $r['description'] !== '' || empty($r['description_short']) ? (string) $r['description'] : (string) $r['description_short'],
                'meta_title' => (string) $r['meta_title'],
                'meta_description' => (string) $r['meta_description'],
                'meta_keyword' => isset($r['meta_keywords']) ? (string) $r['meta_keywords'] : '',
                'h1' => null,
            );
            if (isset($r['description_short'])) {
                $desc[$code]['short_description'] = (string) $r['description_short'];
                $desc[$code]['tag'] = isset($tags[(int) $r['id_lang']]) ? implode(', ', $tags[(int) $r['id_lang']]) : '';
            }
            if ((string) $r['link_rewrite'] !== '') {
                $seo[$code] = (string) $r['link_rewrite'];
            }
        }
        return array($desc ?: new stdClass(), $seo ?: new stdClass());
    }

    /** export.categories { after, limit } */
    public static function categories($d)
    {
        $p = _DB_PREFIX_;
        $after = isset($d['after']) ? max(0, (int) $d['after']) : 0;
        $limit = isset($d['limit']) ? max(1, min(1000, (int) $d['limit'])) : 500;
        $rows = GcSync::rows(
            "SELECT c.id_category, c.id_parent, c.active, c.position, pc.is_root_category AS top, pc.id_parent AS up FROM `{$p}category` c LEFT JOIN `{$p}category` pc ON pc.id_category = c.id_parent
              WHERE c.id_category > {$after} AND c.id_parent > 0 AND c.is_root_category = 0 ORDER BY c.id_category LIMIT {$limit}"
        );
        if (!$rows) {
            return array('items' => array(), 'next' => $after, 'more' => false);
        }
        $ids = implode(',', array_map('intval', array_column($rows, 'id_category')));
        $texts = self::group("SELECT * FROM `{$p}category_lang` WHERE id_shop = " . self::shop() . " AND id_category IN ({$ids})", 'id_category');
        $items = array();
        foreach ($rows as $r) {
            $id = (int) $r['id_category'];
            list($desc, $seo) = self::texts(self::of($texts, $id));
            $root = (int) $r['top'] === 1 || (int) $r['up'] === 0;
            $items[] = array(
                'id' => $id,
                'parent_id' => $root ? 0 : (int) $r['id_parent'],
                'status' => (int) $r['active'],
                'sort_order' => (int) $r['position'],
                'top' => $root ? 1 : 0,
                'image' => is_file(_PS_CAT_IMG_DIR_ . $id . '.jpg') ? self::base() . '/img/c/' . $id . '.jpg' : null,
                'descriptions' => $desc,
                'seo' => $seo,
            );
        }
        return array('items' => $items, 'next' => $id, 'more' => count($rows) === $limit);
    }

    /** export.manufacturers */
    public static function manufacturers($d)
    {
        $items = array();
        foreach (GcSync::rows('SELECT id_manufacturer, name FROM `' . _DB_PREFIX_ . 'manufacturer` ORDER BY id_manufacturer LIMIT 20000') as $i => $r) {
            $id = (int) $r['id_manufacturer'];
            $slug = Tools::str2url($r['name']);
            $items[] = array(
                'id' => $id,
                'name' => (string) $r['name'],
                'image' => is_file(_PS_MANU_IMG_DIR_ . $id . '.jpg') ? self::base() . '/img/m/' . $id . '.jpg' : null,
                'sort_order' => $i,
                'seo' => $slug ? array_fill_keys(array_values(GcSync::languages()), $slug) : new stdClass(),
            );
        }
        return array('items' => $items);
    }

    private static function imageUrl($idImage)
    {
        return self::base() . '/img/p/' . Image::getImgFolderStatic((int) $idImage) . (int) $idImage . '.jpg';
    }

    /**
     * export.products { after_id, limit, ids? } — товари повністю, по зростанню id.
     * Комбінації — variants (власні артикул, ціна, залишок), їхні атрибути — dict.variant_groups / dict.variant_values;
     * поля персоналізації — options (текст / файл).
     */
    public static function products($d)
    {
        $p = _DB_PREFIX_;
        $shop = self::shop();
        $after = isset($d['after_id']) ? max(0, (int) $d['after_id']) : 0;
        $limit = isset($d['limit']) ? max(1, min(200, (int) $d['limit'])) : 100;
        $where = 'p.id_product > ' . $after;
        if (!empty($d['ids']) && is_array($d['ids'])) {
            $only = array_filter(array_map('intval', array_slice($d['ids'], 0, 200)));
            $where = $only ? 'p.id_product IN (' . implode(',', $only) . ')' : '0 = 1';
        }
        $rows = GcSync::rows(
            "SELECT p.*, COALESCE(ps.price, p.price) AS price, COALESCE(ps.active, p.active) AS active, COALESCE(ps.id_category_default, p.id_category_default) AS id_category_default,
                    COALESCE(ps.id_tax_rules_group, p.id_tax_rules_group) AS id_tax_rules_group, COALESCE(ps.minimal_quantity, p.minimal_quantity) AS minimal_quantity
               FROM `{$p}product` p LEFT JOIN `{$p}product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = {$shop}
              WHERE p.state = 1 AND {$where} ORDER BY p.id_product LIMIT {$limit}"
        );
        if (!$rows) {
            return array('items' => array(), 'next_after' => $after, 'done' => true);
        }
        $ids = array_map('intval', array_column($rows, 'id_product'));
        $in = implode(',', $ids);
        $texts = self::group("SELECT * FROM `{$p}product_lang` WHERE id_shop = {$shop} AND id_product IN ({$in})", 'id_product');
        $images = self::group("SELECT id_image, id_product FROM `{$p}image` WHERE id_product IN ({$in}) ORDER BY id_product, (cover = 1) DESC, position, id_image", 'id_product');
        $cats = self::group("SELECT cp.id_product, cp.id_category FROM `{$p}category_product` cp JOIN `{$p}category` c ON c.id_category = cp.id_category AND c.is_root_category = 0 AND c.id_parent > 0 WHERE cp.id_product IN ({$in}) ORDER BY cp.id_category", 'id_product');
        $features = self::group("SELECT fp.id_product, fp.id_feature, l.id_lang, l.value FROM `{$p}feature_product` fp JOIN `{$p}feature_value_lang` l ON l.id_feature_value = fp.id_feature_value WHERE fp.id_product IN ({$in}) ORDER BY fp.id_feature, fp.id_feature_value", 'id_product');
        $related = self::group("SELECT id_product_1 AS id_product, id_product_2 AS id FROM `{$p}accessory` WHERE id_product_1 IN ({$in})", 'id_product');
        $stores = self::group("SELECT id_product, id_shop FROM `{$p}product_shop` WHERE id_product IN ({$in})", 'id_product');
        $custom = self::group("SELECT id_product, id_customization_field AS id, type, required FROM `{$p}customization_field` WHERE is_deleted = 0 AND id_product IN ({$in}) ORDER BY id_customization_field", 'id_product');
        $combos = self::group("SELECT pa.*, COALESCE(s.price, pa.price) AS price, COALESCE(s.weight, pa.weight) AS weight, COALESCE(s.default_on, pa.default_on) AS default_on FROM `{$p}product_attribute` pa LEFT JOIN `{$p}product_attribute_shop` s ON s.id_product_attribute = pa.id_product_attribute AND s.id_shop = {$shop} WHERE pa.id_product IN ({$in}) ORDER BY pa.id_product_attribute", 'id_product');
        $pairs = self::group("SELECT pac.id_product_attribute, pac.id_attribute, a.id_attribute_group FROM `{$p}product_attribute_combination` pac JOIN `{$p}attribute` a ON a.id_attribute = pac.id_attribute JOIN `{$p}attribute_group` g ON g.id_attribute_group = a.id_attribute_group JOIN `{$p}product_attribute` pa ON pa.id_product_attribute = pac.id_product_attribute WHERE pa.id_product IN ({$in}) ORDER BY g.position, a.id_attribute_group", 'id_product_attribute');
        $comboImages = self::group("SELECT pai.id_product_attribute, pai.id_image FROM `{$p}product_attribute_image` pai JOIN `{$p}product_attribute` pa ON pa.id_product_attribute = pai.id_product_attribute WHERE pai.id_image > 0 AND pa.id_product IN ({$in})", 'id_product_attribute');
        $prices = self::group("SELECT * FROM `{$p}specific_price` WHERE id_product IN ({$in}) AND id_product_attribute = 0 AND id_cart = 0 AND id_customer = 0 AND id_currency IN (0, " . (int) Configuration::get('PS_CURRENCY_DEFAULT') . ") AND id_country = 0 AND id_shop IN (0, {$shop}) ORDER BY from_quantity, id_group, id_specific_price", 'id_product');
        $tags = array();
        foreach (GcSync::rows("SELECT pt.id_product, t.id_lang, t.name FROM `{$p}product_tag` pt JOIN `{$p}tag` t ON t.id_tag = pt.id_tag WHERE pt.id_product IN ({$in})") as $t) {
            $tags[(int) $t['id_product']][(int) $t['id_lang']][] = $t['name'];
        }

        $dict = self::dictionaries($features, $custom, $pairs);
        $items = array();
        foreach ($rows as $r) {
            $id = (int) $r['id_product'];
            $factor = GcProducts::taxFactor($r['id_tax_rules_group']);
            $price = round((float) $r['price'] * $factor, 4);
            list($desc, $seo) = self::texts(self::of($texts, $id), isset($tags[$id]) ? $tags[$id] : array());
            $attributes = array();
            foreach (self::of($features, $id) as $f) {
                $code = self::lang($f['id_lang']);
                $fid = (int) $f['id_feature'];
                if ($code === null) {
                    continue;
                }
                if (!isset($attributes[$fid])) {
                    $attributes[$fid] = array('attribute_id' => $fid, 'texts' => array());
                }
                // Кілька значень однієї характеристики — через кому
                $attributes[$fid]['texts'][$code] = (isset($attributes[$fid]['texts'][$code]) ? $attributes[$fid]['texts'][$code] . ', ' : '') . $f['value'];
            }
            $gallery = array_map(array('GcExport', 'imageUrl'), array_column(self::of($images, $id), 'id_image'));
            $qty = (int) StockAvailable::getQuantityAvailableByProduct($id, 0, $shop);
            $variants = array();
            foreach (self::of($combos, $id) as $c) {
                $ipa = (int) $c['id_product_attribute'];
                $values = array();
                foreach (self::of($pairs, $ipa) as $x) {
                    $values[] = array('group_id' => (int) $x['id_attribute_group'], 'value_id' => (int) $x['id_attribute']);
                }
                $variants[] = array(
                    'id' => $ipa,
                    'sku' => (string) $c[GcProducts::skuField()] !== '' ? (string) $c[GcProducts::skuField()] : (string) $c['reference'],
                    'ean' => (string) $c['ean13'],
                    'upc' => (string) $c['upc'],
                    'mpn' => isset($c['mpn']) ? (string) $c['mpn'] : '',
                    'isbn' => (string) $c['isbn'],
                    'price' => round(((float) $r['price'] + (float) $c['price']) * $factor, 4),
                    'weight' => (float) $c['weight'],
                    'quantity' => (int) StockAvailable::getQuantityAvailableByProduct($id, $ipa, $shop),
                    'is_default' => (int) $c['default_on'] === 1 ? 1 : 0,
                    'images' => array_map(array('GcExport', 'imageUrl'), array_column(self::of($comboImages, $ipa), 'id_image')),
                    'values' => $values,
                );
            }
            $options = array();
            foreach (self::of($custom, $id) as $o) {
                $options[] = array('product_option_id' => (int) $o['id'], 'option_id' => (int) $o['id'], 'required' => (int) $o['required'], 'value' => '', 'values' => array());
            }
            list($specials, $discounts) = self::reductions(self::of($prices, $id), $price, $factor);
            $main = (int) $r['id_category_default'];
            $catIds = array_map('intval', array_column(self::of($cats, $id), 'id_category'));
            $sku = GcProducts::skuField();
            $items[] = array(
                'id' => $id,
                'model' => (string) $r['reference'],
                'sku' => (string) $r[$sku] !== '' ? (string) $r[$sku] : (string) $r['reference'],
                'upc' => (string) $r['upc'],
                'ean' => (string) $r['ean13'],
                'jan' => '',
                'isbn' => (string) $r['isbn'],
                'mpn' => isset($r['mpn']) ? (string) $r['mpn'] : '',
                'location' => (string) $r['location'],
                'quantity' => $qty,
                'stock_status_id' => 0,
                'image' => $gallery ? $gallery[0] : null,
                'images' => array_slice($gallery, 1),
                'manufacturer_id' => (int) $r['id_manufacturer'],
                'shipping' => (int) $r['is_virtual'] ? 0 : 1,
                'price' => $price,
                'points' => 0,
                'tax_class_id' => (int) $r['id_tax_rules_group'],
                'date_available' => $r['available_date'],
                'weight' => (float) $r['weight'],
                'weight_class_id' => 1,
                'length' => (float) $r['depth'],
                'width' => (float) $r['width'],
                'height' => (float) $r['height'],
                'length_class_id' => 1,
                'subtract' => (int) Configuration::get('PS_STOCK_MANAGEMENT') ? 1 : 0,
                'minimum' => (int) $r['minimal_quantity'],
                'sort_order' => 0,
                'status' => (int) $r['active'],
                'date_added' => $r['date_add'],
                'date_modified' => $r['date_upd'],
                'descriptions' => $desc,
                'seo' => $seo,
                'categories' => $catIds,
                'main_category_id' => in_array($main, $catIds, true) ? $main : 0,
                'attributes' => array_values($attributes),
                'options' => $options,
                'variants' => $variants,
                'specials' => $specials,
                'discounts' => $discounts,
                'related' => array_map('intval', array_column(self::of($related, $id), 'id')),
                'rewards' => array(),
                'stores' => array_map('intval', array_column(self::of($stores, $id), 'id_shop')),
            );
        }
        return array('items' => $items, 'dict' => $dict, 'next_after' => end($ids), 'done' => empty($d['ids']) ? count($rows) < $limit : true);
    }

    /** Спеціальні ціни → акції (від 1 шт.) і знижки від кількості: кінцева ціна */
    private static function reductions($rows, $price, $factor)
    {
        $out = array(array(), array());
        foreach ($rows as $s) {
            $base = (float) $s['price'] >= 0 ? (float) $s['price'] * $factor : $price;
            if ($s['reduction_type'] === 'percentage') {
                $new = $base * (1 - (float) $s['reduction']);
            } else {
                $new = $base - (float) $s['reduction'] * ((int) $s['reduction_tax'] ? 1 : $factor);
            }
            $new = round(max(0, $new), 4);
            if ($new >= $price) {
                continue;
            }
            $q = (int) $s['from_quantity'];
            $r = array('customer_group_id' => (int) $s['id_group'] ?: (int) Configuration::get('PS_CUSTOMER_GROUP'), 'priority' => 0, 'price' => $new, 'date_start' => $s['from'], 'date_end' => $s['to']);
            $out[$q > 1 ? 1 : 0][] = $q > 1 ? $r + array('quantity' => $q) : $r;
        }
        return $out;
    }

    /** Довідники, що трапились у порції: назви всіма мовами */
    private static function dictionaries($features, $custom, $pairs)
    {
        $p = _DB_PREFIX_;
        $collect = function ($map, $col) {
            $ids = array();
            foreach ($map as $list) {
                foreach ($list as $r) {
                    $ids[(int) $r[$col]] = true;
                }
            }
            return array_keys($ids);
        };
        $names = function ($sql, $extra) {
            $out = array();
            foreach (GcSync::rows($sql) as $r) {
                $id = (int) $r['id'];
                if (!isset($out[$id])) {
                    $out[$id] = array('id' => $id) + $extra($r) + array('names' => array());
                }
                $code = self::lang($r['id_lang']);
                if ($code !== null) {
                    $out[$id]['names'][$code] = (string) $r['name'];
                }
            }
            return array_values($out);
        };
        $dict = array('attributes' => array(), 'attribute_groups' => array(), 'options' => array(), 'option_values' => array(), 'variant_groups' => array(), 'variant_values' => array());
        if ($ids = $collect($features, 'id_feature')) {
            $dict['attributes'] = $names("SELECT f.id_feature AS id, f.position, l.id_lang, l.name FROM `{$p}feature` f LEFT JOIN `{$p}feature_lang` l ON l.id_feature = f.id_feature WHERE f.id_feature IN (" . implode(',', $ids) . ')', function ($r) {
                return array('group_id' => 0, 'sort_order' => (int) $r['position']);
            });
        }
        if ($ids = $collect($custom, 'id')) {
            $dict['options'] = $names("SELECT f.id_customization_field AS id, f.type, l.id_lang, l.name FROM `{$p}customization_field` f LEFT JOIN `{$p}customization_field_lang` l ON l.id_customization_field = f.id_customization_field AND l.id_shop = " . self::shop() . ' WHERE f.id_customization_field IN (' . implode(',', $ids) . ')', function ($r) {
                return array('type' => (int) $r['type'] === 1 ? 'text' : 'file', 'sort_order' => 0);
            });
        }
        if ($ids = $collect($pairs, 'id_attribute_group')) {
            $dict['variant_groups'] = $names("SELECT g.id_attribute_group AS id, g.group_type, g.position, l.id_lang, l.name FROM `{$p}attribute_group` g LEFT JOIN `{$p}attribute_group_lang` l ON l.id_attribute_group = g.id_attribute_group WHERE g.id_attribute_group IN (" . implode(',', $ids) . ')', function ($r) {
                return array('type' => $r['group_type'] === 'color' ? 'color' : 'select', 'sort_order' => (int) $r['position']);
            });
        }
        if ($ids = $collect($pairs, 'id_attribute')) {
            $dict['variant_values'] = $names("SELECT a.id_attribute AS id, a.id_attribute_group, a.color, a.position, l.id_lang, l.name FROM `{$p}attribute` a LEFT JOIN `{$p}attribute_lang` l ON l.id_attribute = a.id_attribute WHERE a.id_attribute IN (" . implode(',', $ids) . ')', function ($r) {
                return array('group_id' => (int) $r['id_attribute_group'], 'color' => (string) $r['color'], 'sort_order' => (int) $r['position']);
            });
        }
        return $dict;
    }

    /** export.link { items:[{entity, crm_id, oc_id}] } — щоб обмін із системи оновлював імпортовані записи, а не створював дублі */
    public static function link($d)
    {
        $n = 0;
        foreach (GcSync::items($d, 1000) as $it) {
            $entity = isset($it['entity']) ? (string) $it['entity'] : 'product';
            $crm = isset($it['crm_id']) ? (int) $it['crm_id'] : 0;
            $site = isset($it['oc_id']) ? (int) $it['oc_id'] : 0;
            if ($crm <= 0 || !in_array($entity, array('product', 'category'), true) || !GcSync::exists($entity, $site)) {
                continue;
            }
            // Порожній відбиток — наступний обмін оновить запис повністю
            GcSync::mapSet($entity, $crm, $site, null, null);
            $n++;
        }
        return array('updated' => $n);
    }

    /** export.unlink { items:[{entity, crm_id}] } — прибрати зв'язки; самі записи сайту не змінюються */
    public static function unlink($d)
    {
        $n = 0;
        foreach (GcSync::items($d, 1000) as $it) {
            $entity = isset($it['entity']) ? (string) $it['entity'] : 'product';
            $crm = isset($it['crm_id']) ? (int) $it['crm_id'] : 0;
            if ($crm > 0 && in_array($entity, array('product', 'category'), true) && GcSync::mapRow($entity, $crm)) {
                GcSync::mapDelete($entity, $crm);
                $n++;
            }
        }
        return array('updated' => $n);
    }
}
