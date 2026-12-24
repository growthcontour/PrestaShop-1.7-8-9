<?php
/**
 * Відгуки: офіційний модуль PrestaShop "Product Comments" (productcomments).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcReviews
{
    public static function available()
    {
        return GcSync::tableExists('product_comment');
    }

    private static function need()
    {
        if (!self::available()) {
            throw new Exception('module "Product Comments" (productcomments) is not installed in the shop');
        }
    }

    private static function t()
    {
        return '`' . _DB_PREFIX_ . 'product_comment`';
    }

    private static function has($id)
    {
        return (int) $id > 0 && (bool) GcSync::val('SELECT 1 FROM ' . self::t() . ' WHERE id_product_comment = ' . (int) $id);
    }

    /** reviews.list { cursor, limit } → { items, next_cursor, has_more }. crm_id — відгук уже записала сюди система */
    public static function listing($d)
    {
        self::need();
        $limit = max(1, min(500, isset($d['limit']) ? (int) $d['limit'] : 200));
        $cursor = isset($d['cursor']) ? (int) $d['cursor'] : 0;
        $rows = GcSync::rows(
            'SELECT r.*, m.crm_id, c.firstname, c.lastname FROM ' . self::t() . ' r
               LEFT JOIN `' . _DB_PREFIX_ . "growthcontour_map` m ON m.entity = 'review' AND m.site_id = r.id_product_comment
               LEFT JOIN `" . _DB_PREFIX_ . 'customer` c ON c.id_customer = r.id_customer AND r.id_customer > 0
              WHERE r.deleted = 0 AND r.id_product_comment > ' . $cursor . ' ORDER BY r.id_product_comment LIMIT ' . ($limit + 1)
        );
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $langs = GcSync::languages();
        $items = array();
        foreach ($rows as $r) {
            $cursor = (int) $r['id_product_comment'];
            $author = trim((string) $r['customer_name']);
            $title = trim(html_entity_decode((string) $r['title'], ENT_QUOTES, 'UTF-8'));
            $text = trim(html_entity_decode((string) $r['content'], ENT_QUOTES, 'UTF-8'));
            $items[] = array(
                'external_id' => (string) $cursor,
                'crm_id' => $r['crm_id'] !== null ? (int) $r['crm_id'] : null,
                'external_product_id' => (string) $r['id_product'],
                'external_variant_id' => '',
                'rating' => max(1, min(5, (int) round((float) $r['grade']))),
                'author_name' => html_entity_decode($author !== '' ? $author : trim($r['firstname'] . ' ' . $r['lastname']), ENT_QUOTES, 'UTF-8'),
                'text' => $title !== '' && $title !== $text ? trim($title . "\n\n" . $text) : $text,
                'status' => (int) $r['validate'] === 1 ? 'approved' : 'pending',
                'verified' => false,
                'lang' => reset($langs),
                'date_add' => date('c', strtotime($r['date_add'])),
                'photos' => array(),
            );
        }
        return array('items' => $items, 'next_cursor' => (string) $cursor, 'has_more' => $more);
    }

    /** reviews.update { items:[{external_id, status, deleted}] } — модерація із системи */
    public static function update($d)
    {
        if (!(int) GcSync::opt('reviews', 'moderation', 1)) {
            return array('updated' => 0, 'skipped' => 'moderation disabled in the shop module');
        }
        self::need();
        $n = 0;
        foreach (GcSync::items($d, 500) as $it) {
            $id = isset($it['external_id']) ? (int) $it['external_id'] : 0;
            if (self::has($id)) {
                $on = empty($it['deleted']) && isset($it['status']) && $it['status'] === 'approved' ? 1 : 0;
                GcSync::exec('UPDATE ' . self::t() . ' SET validate = ' . $on . ' WHERE id_product_comment = ' . $id);
                $n++;
            }
        }
        return array('updated' => $n);
    }

    /** reviews.sync { job, items:[{crm_id, product_crm_id, oc_id, own, author, text, rating, status, deleted, date_add}] } */
    public static function sync($d)
    {
        self::need();
        $o = GcSync::rules('reviews', 'map', $d);
        $results = array();
        foreach (GcSync::items($d, 1000) as $it) {
            $crm = (int) $it['crm_id'];
            try {
                $results[] = array('ref' => $crm, 'crm_id' => $crm, 'ok' => true) + self::one($it, $o);
            } catch (Throwable $e) {
                $results[] = array('ref' => $crm, 'crm_id' => $crm, 'ok' => false, 'error' => GcSync::message($e));
            }
        }
        return array('results' => $results);
    }

    private static function one($it, $o)
    {
        $crm = (int) $it['crm_id'];
        $hash = md5(json_encode($it));
        $m = GcSync::mapRow('review', $crm);
        if ($o['match'] === 'id') {
            $id = self::has($crm) ? $crm : 0;
        } else {
            $id = $m && self::has($m['site_id']) ? (int) $m['site_id'] : 0;
        }
        // Відгук прийшов із цього сайту — це той самий запис
        if (!$id && !empty($it['oc_id']) && self::has($it['oc_id'])) {
            $id = (int) $it['oc_id'];
        }

        // Відгук системи зняли з цього сайту — видаляємо (оригінали сайту лише приховуються)
        if (!empty($it['deleted']) && empty($it['own'])) {
            if ($id) {
                self::delete($id);
            }
            GcSync::mapDelete('review', $crm);
            return array('action' => $id ? 'updated' : 'skipped');
        }
        if ($id && $m && (int) $m['site_id'] === $id && $m['hash'] === $hash && !$o['force']) {
            GcSync::mapTouch('review', $crm, $o['job']);
            return array('id' => (string) $id, 'action' => 'unchanged');
        }
        if ($id && !$o['update']) {
            GcSync::mapSet('review', $crm, $id, null, $o['job']);
            return array('id' => (string) $id, 'action' => 'skipped');
        }
        if (!$id && (!empty($it['deleted']) || trim((string) $it['text']) === '')) {
            return array('action' => 'skipped');
        }
        if (!$id && !$o['create']) {
            throw new Exception('creating reviews is disabled in the shop module (Catalog → Reviews → Create new)');
        }
        $match = (string) GcSync::opt('products', 'match', 'sku');
        $pcrm = (int) $it['product_crm_id'];
        $pid = $match === 'id' ? $pcrm : GcSync::mapGet('product', $pcrm);
        if (!GcSync::exists('product', $pid)) {
            throw new Exception('product #' . $pcrm . ' is not on the site (sync products first)');
        }

        $date = preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $it['date_add']) ? Tools::substr($it['date_add'], 0, 19) : GcSync::now();
        $grade = max(1, min(5, (int) $it['rating']));
        $set = array(
            'id_product' => $pid,
            'content' => strip_tags((string) $it['text']),
            'customer_name' => Tools::substr(strip_tags((string) $it['author']), 0, 64),
            'grade' => $grade,
            'validate' => !empty($it['status']) ? 1 : 0,
            'deleted' => 0,
            'date_add' => $date,
        );
        if ($id) {
            $sql = array();
            foreach ($set as $k => $v) {
                $sql[] = '`' . $k . '` = ' . GcSync::q($v);
            }
            GcSync::exec('UPDATE ' . self::t() . ' SET ' . implode(', ', $sql) . ' WHERE id_product_comment = ' . $id);
            $action = 'updated';
        } else {
            $set += array('id_customer' => 0, 'id_guest' => 0, 'title' => '') + ($o['match'] === 'id' ? array('id_product_comment' => $crm) : array());
            GcSync::exec('INSERT INTO ' . self::t() . ' (`' . implode('`, `', array_keys($set)) . '`) VALUES (' . implode(', ', array_map(array('GcSync', 'q'), $set)) . ')');
            $id = $o['match'] === 'id' ? $crm : (int) GcSync::db()->Insert_ID();
            $action = 'created';
        }
        // Оцінка за критеріями, що діють для всіх товарів
        if (GcSync::tableExists('product_comment_grade') && GcSync::tableExists('product_comment_criterion')) {
            foreach (GcSync::rows('SELECT id_product_comment_criterion AS id FROM `' . _DB_PREFIX_ . 'product_comment_criterion` WHERE active = 1 AND id_product_comment_criterion_type = 1') as $c) {
                GcSync::exec('REPLACE INTO `' . _DB_PREFIX_ . 'product_comment_grade` (id_product_comment, id_product_comment_criterion, grade) VALUES (' . $id . ', ' . (int) $c['id'] . ', ' . $grade . ')');
            }
        }
        GcSync::mapSet('review', $crm, $id, $hash, $o['job']);
        return array('id' => (string) $id, 'action' => $action);
    }

    public static function delete($id)
    {
        foreach (array('product_comment_grade', 'product_comment_usefulness', 'product_comment_report', 'product_comment') as $t) {
            if (GcSync::tableExists($t)) {
                GcSync::exec('DELETE FROM `' . _DB_PREFIX_ . $t . '` WHERE id_product_comment = ' . (int) $id);
            }
        }
    }

    public static function missing($id, $mode)
    {
        if (!self::available() || !self::has($id)) {
            return false;
        }
        if ($mode === 'delete') {
            self::delete($id);
            return true;
        }
        $on = (int) GcSync::val('SELECT validate FROM ' . self::t() . ' WHERE id_product_comment = ' . (int) $id) === 1;
        GcSync::exec('UPDATE ' . self::t() . ' SET validate = 0 WHERE id_product_comment = ' . (int) $id);
        return $on;
    }
}
