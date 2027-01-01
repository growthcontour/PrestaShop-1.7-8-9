<?php
/**
 * Товари: система → магазин. Новий товар і "Повний перезапис" отримують усі дані,
 * наявний — лише поля, які дозволено в налаштуваннях модуля.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcProducts
{
    private static $rates = array();
    private static $brands = array();

    /* ─── Артикул і ціна ─── */

    /** Поле товару й комбінації, в якому магазин зберігає артикул */
    public static function skuField()
    {
        $f = (string) GcSync::cfg('GC_SYNC_PRODUCTS_SKU');
        return in_array($f, array('reference', 'supplier_reference', 'mpn'), true) ? $f : 'reference';
    }

    private static function find($sku)
    {
        $sku = trim((string) $sku);
        if ($sku === '') {
            return 0;
        }
        return (int) GcSync::val(
            'SELECT p.id_product FROM `' . _DB_PREFIX_ . 'product` p WHERE p.`' . bqSQL(self::skuField()) . '` = ' . GcSync::q($sku) . ' AND p.state = 1 AND' . GcSync::notMapped('product', 'p.id_product') . 'ORDER BY p.id_product'
        );
    }

    /** Множник ціни: ціни системи з податком, а PrestaShop зберігає без податку */
    public static function taxFactor($idTaxRulesGroup)
    {
        if (!(int) GcSync::cfg('GC_SYNC_PRICE_TAX') || !(int) $idTaxRulesGroup || !(int) Configuration::get('PS_TAX')) {
            return 1.0;
        }
        $id = (int) $idTaxRulesGroup;
        if (!isset(self::$rates[$id])) {
            $a = new Address();
            $a->id_country = (int) Configuration::get('PS_COUNTRY_DEFAULT');
            $a->id_state = 0;
            $a->postcode = 0;
            self::$rates[$id] = 1 + (float) TaxManagerFactory::getManager($a, $id)->getTaxCalculator()->getTotalRate() / 100;
        }
        return self::$rates[$id];
    }

    public static function decimal($v)
    {
        return sprintf('%.6F', round((float) $v, 6));
    }

    private static function brand($name)
    {
        $name = GcSync::name($name, 64);
        if ($name === '') {
            return 0;
        }
        if (!isset(self::$brands[$name])) {
            $id = (int) GcSync::val('SELECT id_manufacturer FROM `' . _DB_PREFIX_ . 'manufacturer` WHERE name = ' . GcSync::q($name) . ' ORDER BY id_manufacturer');
            if (!$id) {
                $m = new Manufacturer();
                $m->name = $name;
                $m->active = 1;
                GcSync::save($m);
                $id = (int) $m->id;
            }
            self::$brands[$name] = $id;
        }
        return self::$brands[$name];
    }

    /* ─── products.sync ─── */

    public static function sync($d)
    {
        $o = GcSync::rules('products', 'sku', $d) + array('cat_match' => (string) GcSync::opt('categories', 'match', 'name'), 'can' => GcSync::allowedFields());
        $results = array();
        foreach (GcSync::items($d, 500) as $it) {
            try {
                $results[] = self::one($it, $o);
            } catch (Throwable $e) {
                $results[] = array('ref' => (int) $it['crm_id'], 'ok' => false, 'error' => GcSync::message($e));
            }
        }
        // Фото — у межах часу, що лишився; решту доробить черга
        GcImages::work(max(2, 20 - GcSync::elapsed()));
        return array('results' => $results);
    }

    private static function one($it, $o)
    {
        $crm = (int) $it['crm_id'];
        $hash = md5(json_encode($it));
        $sku = trim((string) (isset($it['sku']) ? $it['sku'] : ''));
        $m = GcSync::mapRow('product', $crm);

        if ($o['match'] === 'id') {
            $id = GcSync::exists('product', $crm) ? $crm : 0;
        } else {
            $id = $m && GcSync::exists('product', $m['site_id']) ? (int) $m['site_id'] : 0;
            if (!$id && $o['match'] === 'sku') {
                $id = self::find($sku);
            }
        }

        if ($id && $m && (int) $m['site_id'] === $id && $m['hash'] === $hash && !$o['force']) {
            GcSync::mapTouch('product', $crm, $o['job']);
            return array('ref' => $crm, 'ok' => true, 'id' => (string) $id, 'action' => 'unchanged');
        }
        $new = !$id;
        if ($new && (!empty($it['deleted']) || !$o['create'])) {
            return array('ref' => $crm, 'ok' => true, 'action' => 'skipped');
        }
        if (!$new && !$o['update']) {
            GcSync::mapSet('product', $crm, $id, null, $o['job'], $m ? $m['extra'] : null);
            return array('ref' => $crm, 'ok' => true, 'id' => (string) $id, 'action' => 'skipped');
        }

        $all = $new || $o['force'];
        $can = function ($f) use ($all, $o) {
            return $all || isset($o['can'][$f]);
        };
        $p = $new ? new Product() : new Product($id);
        $f = array();
        $cats = $can('categories') ? GcCategories::forProduct($it, $o['cat_match']) : null;

        if ($new) {
            $p->id_tax_rules_group = (int) GcSync::cfg('GC_SYNC_TAX_GROUP');
            $p->state = 1;
            $p->minimal_quantity = 1;
            $p->visibility = 'both';
            $p->condition = 'new';
            $p->available_for_order = 1;
            $p->show_price = 1;
            $p->id_category_default = $cats ? $cats[0] : GcCategories::home();
            if (GcSync::field('Product', 'product_type')) {
                $p->product_type = 'standard';
            }
            if ($o['match'] === 'id') {
                $p->id = $crm;
                $p->force_id = true;
            }
        }
        $factor = self::taxFactor($p->id_tax_rules_group);
        if ($can('price')) {
            $p->price = self::decimal(max(0, (float) $it['price']) / $factor);
            $f['price'] = true;
        }
        if ($can('status')) {
            $p->active = !empty($it['status']) ? 1 : 0;
            $f['active'] = true;
        }
        if ($can('content')) {
            self::content($p, $it, $sku, $new, $f);
        }
        if ($cats && !$new) {
            $p->id_category_default = $cats[0];
            $f['id_category_default'] = true;
        }
        if ($new || $f) {
            GcSync::save($p, $f);
        }
        $id = (int) $p->id;

        try {
            if ($cats || $new) {
                $p->updateCategories($cats ? $cats[1] : array(GcCategories::home()));
            }
            if ($can('content')) {
                GcImages::plan($id, isset($it['images']) ? $it['images'] : array());
            }
            if ($can('attributes')) {
                GcFeatures::forProduct($p, isset($it['attributes']) ? $it['attributes'] : array());
            }
            $track = !empty($it['track']);
            $combos = GcVariants::sync($p, $it, $factor, $can('options'), $can('price'), $can('quantity'));
            $extra = $m ? $m['extra'] : null;
            if ($can('quantity')) {
                self::stockMode($id, $track, $new, (int) $extra === 1);
                $extra = $track ? null : 1;
                if (!$combos) {
                    self::quantity($id, 0, $track ? (int) $it['quantity'] : 0);
                }
            }
        } catch (Throwable $e) {
            // Товар уже створено — запам'ятовуємо зв'язок без відбитка: наступний обмін доробить його, а не створить дубль
            GcSync::mapSet('product', $crm, $id, null, $o['job'], $m ? $m['extra'] : null);
            throw $e;
        }
        self::after($id, $can('content') || $can('status'));
        GcSync::mapSet('product', $crm, $id, $hash, $o['job'], $extra);
        return array('ref' => $crm, 'ok' => true, 'id' => (string) $id, 'action' => $new ? 'created' : 'updated');
    }

    private static function content($p, $it, $sku, $new, &$f)
    {
        $crm = (int) $it['crm_id'];
        $p->reference = GcSync::name($sku !== '' || !$new ? $sku : 'GC-' . $crm, 64);
        $p->ean13 = self::ean(isset($it['ean']) ? $it['ean'] : '');
        $p->weight = self::decimal(max(0, (float) (isset($it['weight']) ? $it['weight'] : 0)));
        $p->id_manufacturer = self::brand(isset($it['brand']) ? $it['brand'] : '');
        $f += array('reference' => true, 'ean13' => true, 'weight' => true, 'id_manufacturer' => true);
        $field = self::skuField();
        if ($field !== 'reference') {
            $p->{$field} = GcSync::name($sku, $field === 'mpn' ? 40 : 64);
            $f[$field] = true;
        }
        self::texts($p, isset($it['languages']) ? $it['languages'] : array(), $new, $f);
        if ($new && !$p->name) {
            throw new Exception('product has no name');
        }
    }

    public static function ean($v)
    {
        $v = trim((string) $v);
        return preg_match('/^[0-9]{8,13}$/', $v) ? $v : '';
    }

    /** Назва, описи, мета, адреса. Наявний товар: змінюємо лише мови й поля, що прийшли */
    private static function texts($p, $langs, $new, &$f)
    {
        $nameMax = GcSync::size('Product', 'name', 128);
        $short = (int) Configuration::get('PS_PRODUCT_SHORT_DESC_LIMIT');
        $short = $short > 0 ? $short : 800;
        $set = array('name' => array(), 'link_rewrite' => array());
        $slugs = GcSync::byLang($langs, 'slug');
        foreach (GcSync::byLang($langs, 'name') as $lid => $n) {
            $n = GcSync::name($n, $nameMax);
            if ($n !== '') {
                $set['name'][$lid] = $n;
                if ($new || isset($slugs[$lid])) {
                    $set['link_rewrite'][$lid] = GcSync::slug(isset($slugs[$lid]) ? $slugs[$lid] : '', $n, 'product');
                }
            }
        }
        foreach ((array) $langs as $l) {
            $lid = isset($l['code']) ? GcSync::langId($l['code']) : 0;
            if (!$lid) {
                continue;
            }
            if (isset($l['description'])) {
                $set['description'][$lid] = GcSync::html($l['description']);
            }
            if (isset($l['short_description'])) {
                $t = GcSync::html($l['short_description']);
                // Ліміт короткого опису — налаштування магазину; довший PrestaShop не зберігає
                $set['description_short'][$lid] = Tools::strlen(strip_tags($t)) > $short ? Tools::substr(trim(strip_tags($t)), 0, $short) : $t;
            }
            foreach (array('meta_title' => 'meta_title', 'meta_description' => 'meta_description', 'meta_keywords' => 'meta_keywords') as $field => $from) {
                if (isset($l[$from]) && GcSync::field('Product', $field)) {
                    $set[$field][$lid] = GcSync::text($l[$from], GcSync::size('Product', $field, 255));
                }
            }
        }
        foreach ($set as $field => $values) {
            if ($new && $values) {
                $values = GcSync::fillLangs($values);
            }
            foreach ($values as $lid => $v) {
                if (!is_array($p->{$field})) {
                    $p->{$field} = array();
                }
                $p->{$field}[$lid] = $v;
                $f[$field][$lid] = true;
            }
        }
    }

    /* ─── Залишок ─── */

    public static function quantity($id, $ipa, $qty)
    {
        foreach (GcSync::shopIds() as $s) {
            if ((int) StockAvailable::getQuantityAvailableByProduct($id, $ipa, $s) !== (int) $qty || !StockAvailable::getStockAvailableIdByProductId($id, $ipa, $s)) {
                StockAvailable::setQuantity($id, $ipa, (int) $qty, $s);
            }
        }
    }

    /** Без обліку залишків — замовлення дозволені завжди. З обліком — правило магазину; ручне налаштування товару не чіпаємо */
    public static function stockMode($id, $track, $new, $wasUntracked)
    {
        if ($track && !$new && !$wasUntracked) {
            return;
        }
        foreach (GcSync::shopIds() as $s) {
            StockAvailable::setProductOutOfStock($id, $track ? 2 : 1, $s);
            GcSync::exec('UPDATE `' . _DB_PREFIX_ . 'stock_available` SET out_of_stock = ' . ($track ? 2 : 1) . ' WHERE id_product = ' . (int) $id . StockAvailable::addSqlShopRestriction(null, $s));
        }
    }

    private static function after($id, $index)
    {
        Product::flushPriceCache();
        if ($index && (int) Configuration::get('PS_SEARCH_INDEXATION')) {
            Search::indexation(false, (int) $id);
        }
    }

    /* ─── catalog.list ─── */

    /** { page, limit } → товари й комбінації з артикулами (для зв'язування за артикулом у системі) */
    public static function listing($d)
    {
        $p = _DB_PREFIX_;
        $limit = max(1, min(1000, isset($d['limit']) ? (int) $d['limit'] : 500));
        $page = max(1, isset($d['page']) ? (int) $d['page'] : 1);
        $total = (int) GcSync::val("SELECT COUNT(*) FROM `{$p}product` WHERE state = 1");
        $field = bqSQL(self::skuField());
        $rows = GcSync::rows(
            "SELECT p.id_product, p.reference, p.`{$field}` AS sku, pl.name FROM `{$p}product` p
               LEFT JOIN `{$p}product_lang` pl ON pl.id_product = p.id_product AND pl.id_lang = " . (int) Configuration::get('PS_LANG_DEFAULT') . ' AND pl.id_shop = ' . (int) Configuration::get('PS_SHOP_DEFAULT') . '
              WHERE p.state = 1 ORDER BY p.id_product LIMIT ' . (($page - 1) * $limit) . ', ' . $limit
        );
        $items = array();
        $combos = array();
        if ($rows) {
            foreach (GcSync::rows("SELECT id_product, id_product_attribute, reference, `{$field}` AS sku FROM `{$p}product_attribute` WHERE id_product IN (" . implode(',', array_map('intval', array_column($rows, 'id_product'))) . ') ORDER BY id_product_attribute') as $c) {
                $combos[(int) $c['id_product']][] = $c;
            }
        }
        foreach ($rows as $r) {
            $id = (int) $r['id_product'];
            $items[] = array('id' => (string) $id, 'variant_id' => null, 'sku' => trim((string) $r['sku']) !== '' ? trim($r['sku']) : trim((string) $r['reference']), 'name' => (string) $r['name']);
            foreach (isset($combos[$id]) ? $combos[$id] : array() as $c) {
                $items[] = array('id' => (string) $id, 'variant_id' => (string) $c['id_product_attribute'], 'sku' => trim((string) $c['sku']) !== '' ? trim($c['sku']) : trim((string) $c['reference']), 'name' => (string) $r['name']);
            }
        }
        return array('items' => $items, 'page' => $page, 'pages' => max(1, (int) ceil($total / $limit)), 'total' => $total);
    }

    /* ─── products.update ─── */

    /** items:[{ref, id, variant_id, price, track, quantity, status, languages, categories, main_category, attributes:[{id, languages:[{code,text}]}]}] */
    public static function update($d)
    {
        $can = GcSync::allowedFields();
        $results = array();
        foreach (GcSync::items($d, 500) as $it) {
            $ref = isset($it['ref']) ? $it['ref'] : null;
            try {
                self::patch($it, $can);
                $results[] = array('ref' => $ref, 'ok' => true);
            } catch (Throwable $e) {
                $results[] = array('ref' => $ref, 'ok' => false, 'error' => GcSync::message($e));
            }
        }
        return array('results' => $results);
    }

    private static function patch($it, $can)
    {
        $id = isset($it['id']) ? (int) $it['id'] : 0;
        $ipa = !empty($it['variant_id']) ? (int) $it['variant_id'] : 0;
        if (!GcSync::exists('product', $id)) {
            throw new Exception('product not found');
        }
        $p = new Product($id);
        $factor = self::taxFactor($p->id_tax_rules_group);
        $price = isset($can['price'], $it['price']) && is_numeric($it['price']) ? max(0, (float) $it['price']) / $factor : null;
        $qty = isset($can['quantity']) && !empty($it['track']) && isset($it['quantity']) && is_numeric($it['quantity']) ? (int) $it['quantity'] : null;

        if ($ipa) {
            $c = new Combination($ipa);
            if (!Validate::isLoadedObject($c) || (int) $c->id_product !== $id) {
                throw new Exception('combination not found');
            }
            if ($price !== null) {
                $c->price = self::decimal($price - (float) $p->price);
                GcSync::save($c, array('price' => true));
                GcSync::mapSet('priced', $ipa, $id, null, null);
            }
            if ($qty !== null) {
                self::quantity($id, $ipa, $qty);
            }
            Product::flushPriceCache();
            return;
        }

        $f = array();
        if ($price !== null && self::decimal($price) !== self::decimal($p->price)) {
            // Комбінації, для яких система передає власну ціну: змінилась ціна товару — їхня повна ціна має лишитись
            $diff = (float) $p->price - $price;
            foreach (GcSync::rows('SELECT crm_id FROM `' . _DB_PREFIX_ . "growthcontour_map` WHERE entity = 'priced' AND site_id = " . $id) as $r) {
                $c = new Combination((int) $r['crm_id']);
                if (Validate::isLoadedObject($c)) {
                    $c->price = self::decimal((float) $c->price + $diff);
                    GcSync::save($c, array('price' => true));
                }
            }
            $p->price = self::decimal($price);
            $f['price'] = true;
        }
        if (isset($can['status'], $it['status'])) {
            $p->active = (int) $it['status'] ? 1 : 0;
            $f['active'] = true;
        }
        if (isset($can['content']) && !empty($it['languages']) && is_array($it['languages'])) {
            self::texts($p, $it['languages'], false, $f);
        }
        $cats = isset($can['categories']) && !empty($it['categories']) ? GcCategories::forProduct($it, (string) GcSync::opt('categories', 'match', 'name')) : null;
        if ($cats) {
            $p->id_category_default = $cats[0];
            $f['id_category_default'] = true;
        }
        if ($f) {
            GcSync::save($p, $f);
        }
        if ($cats) {
            $p->updateCategories($cats[1]);
        }
        if (isset($can['quantity']) && array_key_exists('track', $it)) {
            if (empty($it['track'])) {
                self::stockMode($id, false, false, false);
            } elseif ($qty !== null && !$p->hasCombinations()) {
                self::quantity($id, 0, $qty);
            }
        }
        if (isset($can['attributes'], $it['attributes']) && is_array($it['attributes'])) {
            GcFeatures::patch($p, $it['attributes']);
        }
        self::after($id, isset($f['name']) || isset($f['active']) || isset($f['description']));
    }

    /* ─── products.state ─── */

    /** Які товари системи є на сайті й чи змінювали їх вручну. reset_modified — наступний обмін перезапише ручні правки */
    public static function state($d)
    {
        $p = _DB_PREFIX_;
        if (!empty($d['reset_modified']) && is_array($d['reset_modified'])) {
            $ids = array_slice(array_filter(array_map('intval', $d['reset_modified'])), 0, 5000);
            if ($ids) {
                GcSync::exec("UPDATE `{$p}growthcontour_map` SET hash = NULL WHERE entity = 'product' AND crm_id IN (" . implode(',', $ids) . ')');
            }
        }
        $after = isset($d['after']) ? (int) $d['after'] : 0;
        $limit = isset($d['limit']) ? max(1, min(2000, (int) $d['limit'])) : 1000;
        $out = array();
        foreach (GcSync::rows(
            "SELECT m.crm_id, m.site_id, m.date_modified, p.id_product, p.active, p.date_upd FROM `{$p}growthcontour_map` m
               LEFT JOIN `{$p}product` p ON p.id_product = m.site_id
              WHERE m.entity = 'product' AND m.crm_id > " . $after . ' ORDER BY m.crm_id LIMIT ' . $limit
        ) as $r) {
            $out[] = array(
                'crm_id' => (int) $r['crm_id'],
                'oc_id' => (int) $r['site_id'],
                'present' => $r['id_product'] === null ? 0 : 1,
                'status' => (int) $r['active'],
                'modified' => $r['id_product'] !== null && strtotime($r['date_upd']) > strtotime($r['date_modified']) + 5 ? 1 : 0,
            );
        }
        $res = array('items' => $out, 'next' => $out ? $out[count($out) - 1]['crm_id'] : $after, 'more' => count($out) === $limit);
        if (!$after) {
            // Товари сайту, не зв'язані із системою
            $res['unlinked'] = (int) GcSync::val("SELECT COUNT(*) FROM `{$p}product` p WHERE p.state = 1 AND" . GcSync::notMapped('product', 'p.id_product'));
        }
        return $res;
    }

    /* ─── "Відсутні в системі" ─── */

    public static function missing($id, $mode)
    {
        if (!GcSync::exists('product', $id)) {
            return false;
        }
        $p = new Product($id);
        if ($mode === 'delete') {
            return self::delete($p);
        }
        if ($mode === 'out_of_stock') {
            $ids = array_column(GcSync::rows('SELECT id_product_attribute FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE id_product = ' . (int) $id), 'id_product_attribute');
            foreach ($ids ?: array(0) as $ipa) {
                self::quantity($id, (int) $ipa, 0);
            }
            foreach (GcSync::shopIds() as $s) {
                GcSync::exec('UPDATE `' . _DB_PREFIX_ . 'stock_available` SET out_of_stock = 0 WHERE id_product = ' . (int) $id . StockAvailable::addSqlShopRestriction(null, $s));
            }
            // Повернеться в систему — правило замовлень відновиться (див. stockMode)
            GcSync::exec('UPDATE `' . _DB_PREFIX_ . "growthcontour_map` SET extra = 1 WHERE entity = 'product' AND site_id = " . (int) $id);
            return true;
        }
        if (!(int) GcSync::val('SELECT MAX(active) FROM `' . _DB_PREFIX_ . 'product_shop` WHERE id_product = ' . (int) $id)) {
            return false;
        }
        $p->active = 0;
        GcSync::save($p, array('active' => true));
        return true;
    }

    public static function delete($p)
    {
        $id = (int) $p->id;
        GcImages::clear($id);
        if (!$p->delete()) {
            throw new Exception('product #' . $id . ' was not deleted');
        }
        GcVariants::forget($id);
        return true;
    }
}
