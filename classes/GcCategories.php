<?php
/**
 * Категорії: система → магазин. Корінь дерева системи — головна категорія магазину (PS_HOME_CATEGORY).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcCategories
{
    public static function home()
    {
        return (int) Configuration::get('PS_HOME_CATEGORY');
    }

    /** Службові категорії (корінь і головні категорії магазинів) обмін не змінює й не видаляє */
    private static function isSystem($id)
    {
        return (int) $id === (int) Configuration::get('PS_ROOT_CATEGORY') || (int) $id === self::home()
            || (int) GcSync::val('SELECT is_root_category FROM `' . _DB_PREFIX_ . 'category` WHERE id_category = ' . (int) $id) === 1;
    }

    /** id сайту для категорії системи з урахуванням режиму зіставлення; 0 — немає */
    public static function siteId($crm, $match)
    {
        $id = $match === 'id' ? (int) $crm : GcSync::mapGet('category', $crm);
        return $id && GcSync::exists('category', $id) && !($match === 'id' && self::isSystem($id)) ? $id : 0;
    }

    /** categories.list { after, limit } — дерево сайту для зіставлення в системі. Кореневі — parent 0 */
    public static function listing($d)
    {
        $after = isset($d['after']) ? (int) $d['after'] : 0;
        $limit = isset($d['limit']) ? max(1, min(2000, (int) $d['limit'])) : 1000;
        $p = _DB_PREFIX_;
        $rows = GcSync::rows(
            "SELECT c.id_category, c.active, cl.name, IF(p.is_root_category = 1 OR p.id_parent = 0 OR p.id_category IS NULL, 0, c.id_parent) AS parent
               FROM `{$p}category` c
               LEFT JOIN `{$p}category` p ON p.id_category = c.id_parent
               LEFT JOIN `{$p}category_lang` cl ON cl.id_category = c.id_category AND cl.id_lang = " . (int) Configuration::get('PS_LANG_DEFAULT') . '
                    AND cl.id_shop = ' . (int) Configuration::get('PS_SHOP_DEFAULT') . '
              WHERE c.id_category > ' . $after . ' AND c.id_parent > 0 AND c.is_root_category = 0
              ORDER BY c.id_category LIMIT ' . $limit
        );
        $out = array();
        foreach ($rows as $r) {
            $id = (int) $r['id_category'];
            $out[] = array('id' => $id, 'parent' => (int) $r['parent'], 'name' => (string) $r['name'] !== '' ? $r['name'] : '#' . $id, 'status' => (int) $r['active']);
        }
        return array('items' => $out, 'next' => $out ? $out[count($out) - 1]['id'] : $after, 'more' => count($out) === $limit);
    }

    /** categories.sync { job, items:[{crm_id, parent_crm_id, parent_site_id, status, deleted, sort_order, image, languages}] } */
    public static function sync($d)
    {
        $o = GcSync::rules('categories', 'name', $d);
        $pending = GcSync::items($d, 1000);
        $results = array();
        $parents = array();
        $moved = false;

        // Кілька проходів: дитина чекає, поки з'явиться батько
        while ($pending) {
            $next = array();
            foreach ($pending as $it) {
                $pcrm = isset($it['parent_crm_id']) ? (int) $it['parent_crm_id'] : 0;
                $parent = $pcrm ? self::siteId($pcrm, $o['match']) : self::home();
                // Корінь у системі, а на сайті — під вибраною категорією сайту
                if (!$pcrm && !empty($it['parent_site_id']) && GcSync::exists('category', $it['parent_site_id'])) {
                    $parent = (int) $it['parent_site_id'];
                }
                if (!$parent) {
                    $next[] = $it;
                    continue;
                }
                try {
                    $results[] = self::one($it, $parent, $o, $parents, $moved);
                } catch (Throwable $e) {
                    $results[] = array('ref' => (int) $it['crm_id'], 'ok' => false, 'error' => GcSync::message($e));
                }
            }
            if (count($next) === count($pending)) {
                foreach ($next as $it) {
                    $results[] = array('ref' => (int) $it['crm_id'], 'ok' => false, 'error' => 'parent category is not on the site');
                }
                break;
            }
            $pending = $next;
        }
        if ($parents || $moved) {
            self::rebuild(array_keys($parents), $moved);
        }
        return array('results' => $results);
    }

    private static function one($it, $parent, $o, &$parents, &$moved)
    {
        $crm = (int) $it['crm_id'];
        $sort = isset($it['sort_order']) ? (int) $it['sort_order'] : 0;
        $hash = md5(json_encode($it) . '|' . $parent);
        $m = GcSync::mapRow('category', $crm);

        if ($o['match'] === 'id') {
            if (self::isSystem($crm)) {
                throw new Exception('id ' . $crm . ' belongs to a built-in shop category — choose another matching mode');
            }
            $id = GcSync::exists('category', $crm) ? $crm : 0;
        } else {
            $id = $m && GcSync::exists('category', $m['site_id']) ? (int) $m['site_id'] : 0;
            if (!$id && $o['match'] === 'name') {
                $id = self::find($it, $parent);
            }
        }

        if ($id && $m && (int) $m['site_id'] === $id && $m['hash'] === $hash && !$o['force']) {
            GcSync::mapTouch('category', $crm, $o['job']);
            return array('ref' => $crm, 'ok' => true, 'id' => (string) $id, 'action' => 'unchanged');
        }
        if ($id && !$o['update']) {
            GcSync::mapSet('category', $crm, $id, null, $o['job'], $sort);
            return array('ref' => $crm, 'ok' => true, 'id' => (string) $id, 'action' => 'skipped');
        }
        if (!$id && (!empty($it['deleted']) || !$o['create'])) {
            return array('ref' => $crm, 'ok' => true, 'action' => 'skipped');
        }

        $langs = isset($it['languages']) ? $it['languages'] : array();
        $names = array();
        foreach (GcSync::byLang($langs, 'name') as $lid => $v) {
            $v = GcSync::name($v, GcSync::size('Category', 'name', 128));
            if ($v !== '') {
                $names[$lid] = $v;
            }
        }
        $c = $id ? new Category($id) : new Category();
        if (!$id && !$names) {
            throw new Exception('category has no name');
        }
        if ($id && ($parent === $id || self::isInside($parent, $id))) {
            throw new Exception('category cannot be moved into its own subcategory');
        }

        $f = array('active' => true, 'id_parent' => true, 'level_depth' => true, 'position' => true);
        $moved = $moved || !$id || (int) $c->id_parent !== $parent;
        $parents[$parent] = true;
        if ($id) {
            $parents[(int) $c->id_parent] = true;
        }
        $c->id_parent = $parent;
        $c->active = !empty($it['status']) ? 1 : 0;
        $c->doNotRegenerateNTree = true;
        self::texts($c, $langs, $names, !$id, $f);
        if (!$id) {
            $c->is_root_category = 0;
            $c->groupBox = array_map('intval', array_column(GcSync::rows('SELECT id_group FROM `' . _DB_PREFIX_ . 'group`'), 'id_group'));
            if ($o['match'] === 'id') {
                $c->id = $crm;
                $c->force_id = true;
            }
        }
        $c->level_depth = $c->calcLevelDepth();
        GcSync::save($c, $f);
        if (!$id) {
            // Зв'язок — одразу: якщо далі щось обірветься, наступний обмін доробить цю категорію, а не створить другу
            GcSync::mapSet('category', $crm, $c->id, null, $o['job'], $sort);
        }

        if (!empty($it['image'])) {
            GcImages::category((int) $c->id, (string) $it['image']);
        }
        GcSync::mapSet('category', $crm, $c->id, $hash, $o['job'], $sort);
        return array('ref' => $crm, 'ok' => true, 'id' => (string) $c->id, 'action' => $id ? 'updated' : 'created');
    }

    /** Назва, описи, мета й адреса всіма мовами. Наявний запис: змінюємо лише мови, що прийшли */
    private static function texts($c, $langs, $names, $new, &$f)
    {
        $set = array('name' => $names, 'link_rewrite' => array());
        $slugs = GcSync::byLang($langs, 'slug');
        foreach ($names as $lid => $n) {
            if ($new || isset($slugs[$lid])) {
                $set['link_rewrite'][$lid] = GcSync::slug(isset($slugs[$lid]) ? $slugs[$lid] : '', $n, 'category');
            }
        }
        $src = array('description' => 'description', 'additional_description' => 'description_bottom', 'meta_title' => 'meta_title', 'meta_description' => 'meta_description', 'meta_keywords' => 'meta_keywords');
        foreach ($src as $field => $from) {
            if (!GcSync::field('Category', $field)) {
                continue; // additional_description з'явилось у 8.0, meta_keywords зникло у 9.0
            }
            $set[$field] = array();
            foreach ((array) $langs as $l) {
                $lid = isset($l['code']) ? GcSync::langId($l['code']) : 0;
                if ($lid && isset($l[$from])) {
                    $set[$field][$lid] = strpos($field, 'meta_') === 0 ? GcSync::text($l[$from], GcSync::size('Category', $field, 255)) : GcSync::html($l[$from]);
                }
            }
        }
        foreach ($set as $field => $values) {
            if ($new) {
                $values = $values || $field === 'name' ? GcSync::fillLangs($values) : $values;
            }
            foreach ($values as $lid => $v) {
                $c->{$field}[$lid] = $v;
                $f[$field][$lid] = true;
            }
        }
    }

    /** Наявна категорія з такою назвою під тим самим батьком, ще не зв'язана із системою */
    private static function find($it, $parent)
    {
        foreach (GcSync::byLang(isset($it['languages']) ? $it['languages'] : array(), 'name') as $lid => $n) {
            $id = (int) GcSync::val(
                'SELECT c.id_category FROM `' . _DB_PREFIX_ . 'category` c JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.id_category = c.id_category AND cl.id_lang = ' . (int) $lid . '
                  WHERE c.id_parent = ' . (int) $parent . ' AND c.is_root_category = 0 AND cl.name = ' . GcSync::q(GcSync::name($n, GcSync::size('Category', 'name', 128))) . '
                    AND' . GcSync::notMapped('category', 'c.id_category') . 'ORDER BY c.id_category'
            );
            if ($id) {
                return $id;
            }
        }
        return 0;
    }

    private static function isInside($id, $ancestor)
    {
        for ($i = 0; $id && $i < 50; $i++) {
            if ((int) $id === (int) $ancestor) {
                return true;
            }
            $id = (int) GcSync::val('SELECT id_parent FROM `' . _DB_PREFIX_ . 'category` WHERE id_category = ' . (int) $id);
        }
        return false;
    }

    /** Порядок у змінених гілках (за порядком системи), глибина й межі дерева — один раз на пакет */
    public static function rebuild($parents, $tree = true)
    {
        $p = _DB_PREFIX_;
        foreach ($parents as $parent) {
            $rows = GcSync::rows(
                "SELECT c.id_category, c.position, MIN(m.extra) AS sort FROM `{$p}category` c
                   LEFT JOIN `{$p}growthcontour_map` m ON m.entity = 'category' AND m.site_id = c.id_category
                  WHERE c.id_parent = " . (int) $parent . ' GROUP BY c.id_category, c.position ORDER BY c.position, c.id_category'
            );
            foreach ($rows as $i => $r) {
                $rows[$i]['i'] = $i;
                $rows[$i]['key'] = $r['sort'] === null ? $i : (int) $r['sort'];
            }
            usort($rows, function ($a, $b) {
                return $a['key'] === $b['key'] ? $a['i'] - $b['i'] : ($a['key'] < $b['key'] ? -1 : 1);
            });
            foreach ($rows as $i => $r) {
                GcSync::exec("UPDATE `{$p}category` SET position = " . (int) $i . ' WHERE id_category = ' . (int) $r['id_category']);
                GcSync::exec("UPDATE `{$p}category_shop` SET position = " . (int) $i . ' WHERE id_category = ' . (int) $r['id_category']);
            }
        }
        if ($tree) {
            $root = (int) Configuration::get('PS_ROOT_CATEGORY');
            $level = array($root);
            for ($depth = 1; $level && $depth < 50; $depth++) {
                $in = implode(',', array_map('intval', $level));
                $level = array_column(GcSync::rows("SELECT id_category FROM `{$p}category` WHERE id_parent IN ({$in}) AND id_category <> id_parent"), 'id_category');
                if ($level) {
                    GcSync::exec("UPDATE `{$p}category` SET level_depth = {$depth} WHERE id_category IN (" . implode(',', array_map('intval', $level)) . ')');
                }
            }
            Category::regenerateEntireNtree();
        }
        Cache::clean('Category::*');
        Cache::clean('objectmodel_Category_*');
    }

    /** Політика "Відсутні в системі" */
    public static function missing($id, $mode)
    {
        if (!GcSync::exists('category', $id) || self::isSystem($id)) {
            return false;
        }
        $p = _DB_PREFIX_;
        if ($mode !== 'delete') {
            $on = (int) GcSync::val("SELECT active FROM `{$p}category` WHERE id_category = " . (int) $id) === 1;
            if ($on) {
                $c = new Category($id);
                $c->active = 0;
                $c->doNotRegenerateNTree = true;
                GcSync::save($c, array('active' => true));
            }
            return $on;
        }

        // Підкатегорії піднімаємо на рівень вище: PrestaShop видалила б їх разом із батьком
        $c = new Category($id);
        $parent = (int) $c->id_parent ?: self::home();
        self::moveProducts($id, $parent);
        if (GcSync::val("SELECT 1 FROM `{$p}category` WHERE id_parent = " . (int) $id)) {
            GcSync::exec("UPDATE `{$p}category` SET id_parent = " . $parent . ' WHERE id_parent = ' . (int) $id);
            // Підкатегорії PrestaShop шукає за межами дерева (nleft / nright) — перебудовуємо їх до видалення
            self::rebuild(array());
            $c = new Category($id);
        }
        $c->doNotRegenerateNTree = true;
        if (!$c->delete()) {
            throw new Exception('category #' . $id . ' was not deleted');
        }
        return true;
    }

    /** Товари видаленої категорії: інша їхня категорія стає основною, а якщо її немає — батьківська */
    private static function moveProducts($id, $parent)
    {
        $p = _DB_PREFIX_;
        GcSync::exec(
            "INSERT IGNORE INTO `{$p}category_product` (id_category, id_product, position)
             SELECT " . (int) $parent . ", cp.id_product, 0 FROM `{$p}category_product` cp
              WHERE cp.id_category = " . (int) $id . " AND NOT EXISTS (SELECT 1 FROM (SELECT id_product, id_category FROM `{$p}category_product`) x WHERE x.id_product = cp.id_product AND x.id_category <> " . (int) $id . ')'
        );
        foreach (array('product', 'product_shop') as $t) {
            GcSync::exec(
                "UPDATE `{$p}{$t}` SET id_category_default = COALESCE((SELECT MIN(cp.id_category) FROM `{$p}category_product` cp WHERE cp.id_product = `{$p}{$t}`.id_product AND cp.id_category <> " . (int) $id . '), ' . (int) $parent . ')
                  WHERE id_category_default = ' . (int) $id
            );
        }
    }

    /**
     * Категорії товару: id системи → id сайту, плюс категорії сайту, вибрані в системі напряму.
     * → [основна, [усі]] або null, якщо нічого не зіставилось (тоді категорії товару не чіпаємо)
     */
    public static function forProduct($it, $match)
    {
        $all = array();
        foreach (isset($it['categories']) ? (array) $it['categories'] : array() as $crm) {
            $all[] = self::siteId((int) $crm, $match);
        }
        foreach (isset($it['site_categories']) ? (array) $it['site_categories'] : array() as $id) {
            $all[] = GcSync::exists('category', (int) $id) ? (int) $id : 0;
        }
        $all = array_values(array_unique(array_filter($all)));
        if (!$all) {
            return null;
        }
        $main = !empty($it['site_main_category']) && in_array((int) $it['site_main_category'], $all, true) ? (int) $it['site_main_category'] : 0;
        if (!$main && !empty($it['main_category'])) {
            $main = self::siteId((int) $it['main_category'], $match);
        }
        if (!$main) {
            $main = $all[0];
        } elseif (!in_array($main, $all, true)) {
            $all[] = $main;
        }
        return array($main, $all);
    }
}
