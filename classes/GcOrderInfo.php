<?php
/**
 * Стан замовлення із системи: оплата, відправлення (ТТН), серійні номери / IMEI.
 * Система передає повний стан подією order_updated. Номер посилки записується і в саме замовлення PrestaShop,
 * решта — в окрему таблицю для сторінки замовлення: покупцю — що дозволено в налаштуваннях, в адмінці — все.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcOrderInfo
{
    const STATES = 'pending,partial,paid,partially_refunded,refunded';
    const SHIP = 'created,in_transit,delivered,returned';

    /** Дані системи → перевірений запис. Адреса відстеження — лише https, довжини обмежені */
    public static function normalize($data)
    {
        $str = function ($v, $len) {
            return is_scalar($v) ? mb_substr(trim((string) $v), 0, $len) : '';
        };
        $list = function ($v, $max) {
            return is_array($v) ? array_slice(array_values(array_filter($v, 'is_array')), 0, $max) : array();
        };
        $p = isset($data['payment']) && is_array($data['payment']) ? $data['payment'] : array();
        $state = isset($p['state']) ? (string) $p['state'] : '';
        $out = array(
            'payment' => array(
                'state' => in_array($state, explode(',', self::STATES), true) ? $state : 'pending',
                'total' => isset($p['total']) ? (float) $p['total'] : 0.0,
                'paid' => isset($p['paid']) ? (float) $p['paid'] : 0.0,
                'refunded' => isset($p['refunded']) ? (float) $p['refunded'] : 0.0,
                'currency' => isset($p['currency']) && preg_match('/^[A-Z]{3}$/', (string) $p['currency']) ? (string) $p['currency'] : '',
            ),
            'shipments' => array(),
            'serials' => array(),
        );
        foreach ($list(isset($data['shipments']) ? $data['shipments'] : null, 50) as $s) {
            $number = $str(isset($s['number']) ? $s['number'] : '', 64);
            if ($number === '') {
                continue;
            }
            $url = $str(isset($s['url']) ? $s['url'] : '', 500);
            $st = isset($s['state']) ? (string) $s['state'] : '';
            $out['shipments'][] = array(
                'carrier' => $str(isset($s['carrier_name']) ? $s['carrier_name'] : (isset($s['carrier']) ? $s['carrier'] : ''), 100),
                'number' => $number,
                'state' => in_array($st, explode(',', self::SHIP), true) ? $st : 'created',
                'url' => preg_match('~^https://[^\s"<>]+$~i', $url) ? $url : '',
            );
        }
        $labels = array('imei' => 'IMEI', 'vin' => 'VIN', 'serial' => 'S/N');
        foreach ($list(isset($data['serials']) ? $data['serials'] : null, 200) as $s) {
            $numbers = array();
            foreach (isset($s['numbers']) && is_array($s['numbers']) ? array_slice($s['numbers'], 0, 500) : array() as $n) {
                if ($str($n, 140) !== '') {
                    $numbers[] = $str($n, 140);
                }
            }
            if ($numbers) {
                $type = isset($s['type']) ? (string) $s['type'] : '';
                $out['serials'][] = array('name' => $str(isset($s['name']) ? $s['name'] : '', 255), 'label' => isset($labels[$type]) ? $labels[$type] : 'S/N', 'numbers' => $numbers);
            }
        }
        return $out;
    }

    /**
     * Таблиця "Оплата і доставка". $t — тексти (info_*), $show — що показувати, $money — function (сума, валюта).
     * Немає що показати — порожній рядок.
     */
    public static function html($info, $t, $show, $money)
    {
        $e = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $rows = array();
        if (in_array('payment', $show, true)) {
            $p = $info['payment'];
            $text = '<b>' . $e($t['info_pay_' . $p['state']]) . '</b>';
            $part = $p['state'] === 'partially_refunded' ? $p['refunded'] : $p['paid'];
            if (in_array($p['state'], array('partial', 'partially_refunded'), true) && $p['total'] > 0) {
                $text .= ' (' . $e(sprintf($t['info_amount'], $money($part, $p['currency']), $money($p['total'], $p['currency']))) . ')';
            }
            $rows[] = array($e($t['info_payment']), $text);
        }
        if (in_array('shipments', $show, true)) {
            foreach ($info['shipments'] as $s) {
                $text = '<b>' . $e($s['number']) . '</b> - ' . $e($t['info_ship_' . $s['state']]);
                if ($s['url'] !== '') {
                    $text .= '<br><a href="' . $e($s['url']) . '" target="_blank" rel="noopener noreferrer">' . $e($t['info_track']) . '</a>';
                }
                $rows[] = array($e($s['carrier']), $text);
            }
        }
        if (in_array('serials', $show, true)) {
            foreach ($info['serials'] as $s) {
                $rows[] = array($e($s['name'] !== '' ? $s['name'] : $t['info_serials']), $e($s['label'] . ': ' . implode(', ', $s['numbers'])));
            }
        }
        if (!$rows) {
            return '';
        }
        $html = '';
        foreach ($rows as $r) {
            $html .= '<tr><td style="width:35%">' . $r[0] . '</td><td style="word-break:break-word">' . $r[1] . '</td></tr>';
        }
        return '<table class="table table-bordered">' . $html . '</table>';
    }

    public static function installTables()
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'growthcontour_order_info` (
              `id_order` INT(11) UNSIGNED NOT NULL,
              `info` MEDIUMTEXT NOT NULL,
              `date_upd` DATETIME NOT NULL,
              PRIMARY KEY (`id_order`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
    }

    /** Подія системи order_updated */
    public static function apply($body)
    {
        $id = preg_match('/(\d+)$/', isset($body['external_id']) ? (string) $body['external_id'] : '', $m) ? (int) $m[1] : 0;
        $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : array();
        if (!$id || !isset($data['payment'])) {
            return array('ok' => false, 'code' => 422, 'message' => 'missing order or data');
        }
        $order = new Order($id);
        if (!Validate::isLoadedObject($order)) {
            return array('ok' => false, 'code' => 404, 'message' => 'order not found');
        }
        $old = self::get($id);
        $info = self::normalize($data);
        $json = json_encode($info, JSON_UNESCAPED_UNICODE | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0));
        Db::getInstance()->execute(
            'REPLACE INTO `' . _DB_PREFIX_ . 'growthcontour_order_info` (id_order, info, date_upd) VALUES (' . $id . ", '" . pSQL($json, true) . "', NOW())"
        );
        self::tracking($order, $info, $old);
        return array('ok' => true, 'message' => 'order info saved');
    }

    /** Номер посилки в доставці замовлення. Номер, який магазин ввів сам, не стирається */
    private static function tracking(Order $order, $info, $old)
    {
        $idCarrier = (int) $order->getIdOrderCarrier();
        $oc = $idCarrier ? new OrderCarrier($idCarrier) : null;
        if (!$oc || !Validate::isLoadedObject($oc)) {
            return;
        }
        $last = $info['shipments'] ? end($info['shipments']) : null;
        $was = $old && $old['shipments'] ? end($old['shipments']) : null;
        $now = (string) $oc->tracking_number;
        if ($last) {
            if ($now === $last['number'] || !Validate::isTrackingNumber($last['number'])) {
                return;
            }
            $oc->tracking_number = $last['number'];
        } elseif ($was && $now === $was['number']) {
            $oc->tracking_number = ''; // ТТН видалено в системі
        } else {
            return;
        }
        $oc->update();
    }

    public static function get($id)
    {
        self::installTables();
        $json = Db::getInstance()->getValue('SELECT info FROM `' . _DB_PREFIX_ . 'growthcontour_order_info` WHERE id_order = ' . (int) $id, false);
        $info = $json ? json_decode($json, true) : null;
        return is_array($info) ? $info : null;
    }
}
