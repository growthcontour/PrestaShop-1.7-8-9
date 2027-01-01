<?php
/**
 * Клієнти: система → магазин. Паролі не передаються: покупець задає свій через "Забули пароль?".
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcCustomers
{
    private static $countries = array();

    /** customers.sync { job, items:[{crm_id, oc_id, firstname, lastname, email, telephone, newsletter, status, deleted, addresses}] } */
    public static function sync($d)
    {
        $o = GcSync::rules('customers', 'email', $d);
        $results = array();
        foreach (GcSync::items($d, 1000) as $it) {
            try {
                $results[] = array('ref' => (int) $it['crm_id'], 'ok' => true) + self::one($it, $o);
            } catch (Throwable $e) {
                $results[] = array('ref' => (int) $it['crm_id'], 'ok' => false, 'error' => GcSync::message($e));
            }
        }
        return array('results' => $results);
    }

    private static function one($it, $o)
    {
        $crm = (int) $it['crm_id'];
        $hash = md5(json_encode($it));
        $email = trim((string) $it['email']);
        $m = GcSync::mapRow('customer', $crm);

        if ($o['match'] === 'id') {
            $id = GcSync::exists('customer', $crm) ? $crm : 0;
        } else {
            $id = $m && GcSync::exists('customer', $m['site_id']) ? (int) $m['site_id'] : 0;
            // Покупець уже є на сайті: система знає його id із замовлень
            if (!$id && !empty($it['oc_id']) && GcSync::exists('customer', $it['oc_id'])) {
                $id = (int) $it['oc_id'];
            }
            if (!$id && $o['match'] === 'email' && $email !== '') {
                // Зареєстрований покупець має перевагу над гостем із тією самою поштою
                $id = (int) GcSync::val(
                    'SELECT c.id_customer FROM `' . _DB_PREFIX_ . 'customer` c WHERE c.email = ' . GcSync::q($email) . ' AND c.deleted = 0 AND' . GcSync::notMapped('customer', 'c.id_customer') . 'ORDER BY c.is_guest, c.id_customer'
                );
            }
        }

        if ($id && $m && (int) $m['site_id'] === $id && $m['hash'] === $hash && !$o['force']) {
            GcSync::mapTouch('customer', $crm, $o['job']);
            return array('id' => (string) $id, 'action' => 'unchanged');
        }
        if ($id && !$o['update']) {
            GcSync::mapSet('customer', $crm, $id, null, $o['job']);
            return array('id' => (string) $id, 'action' => 'skipped');
        }
        // Без пошти покупця в PrestaShop створити не можна
        if (!$id && (!empty($it['deleted']) || !$o['create'] || !Validate::isEmail($email))) {
            return array('action' => 'skipped');
        }

        $c = new Customer($id ?: null);
        $c->firstname = self::person($it['firstname'], $id ? $c->firstname : '-');
        $c->lastname = self::person($it['lastname'], $id ? $c->lastname : '-');
        if (Validate::isEmail($email)) {
            $c->email = $email;
        }
        $c->newsletter = !empty($it['newsletter']) ? 1 : 0;
        $c->active = !empty($it['status']) ? 1 : 0;
        if (!$id) {
            $c->passwd = Tools::hash(bin2hex(random_bytes(16)));
            $c->id_default_group = (int) Configuration::get('PS_CUSTOMER_GROUP');
            $c->id_lang = (int) Configuration::get('PS_LANG_DEFAULT');
            $shop = new Shop((int) Configuration::get('PS_SHOP_DEFAULT'));
            $c->id_shop = (int) $shop->id;
            $c->id_shop_group = (int) $shop->id_shop_group;
            $c->is_guest = 0;
            if ($o['match'] === 'id') {
                $c->id = $crm;
                $c->force_id = true;
            }
        }
        GcSync::save($c);
        self::addresses($c, isset($it['addresses']) ? (array) $it['addresses'] : array(), (string) $it['telephone']);
        GcSync::mapSet('customer', $crm, $c->id, $hash, $o['job']);
        return array('id' => (string) $c->id, 'action' => $id ? 'updated' : 'created');
    }

    /** Ім'я в межах правил PrestaShop (без цифр і службових знаків) */
    private static function person($v, $fallback)
    {
        $v = trim(preg_replace('/\s+/u', ' ', preg_replace('/[0-9!<>,;?=+()\/\\\\@#"°*`{}_^$%:¤\[\]|]+/u', ' ', (string) $v)));
        $v = preg_replace('/([.。])(?!\s|$)/u', '$1 ', $v);
        $v = trim(Tools::substr($v, 0, 255));
        return $v !== '' && Validate::isCustomerName($v) ? $v : $fallback;
    }

    private static function clean($v, $max)
    {
        return trim(Tools::substr(preg_replace('/\s+/u', ' ', str_replace(array('<', '>', '{', '}', '=', '#', ';', '!', '?', '@', '"', '°', '*', '`', '^', '$', '%'), ' ', (string) $v)), 0, $max));
    }

    private static function country($iso)
    {
        $iso = strtoupper(trim((string) $iso));
        if (!isset(self::$countries[$iso])) {
            $id = preg_match('/^[A-Z]{2}$/', $iso) ? (int) Country::getByIso($iso) : 0;
            self::$countries[$iso] = $id ?: (int) Configuration::get('PS_COUNTRY_DEFAULT');
        }
        return self::$countries[$iso];
    }

    private static function state($idCountry, $region)
    {
        $region = trim((string) $region);
        if ($region === '') {
            return 0;
        }
        return (int) GcSync::val('SELECT id_state FROM `' . _DB_PREFIX_ . 'state` WHERE id_country = ' . (int) $idCountry . ' AND (name = ' . GcSync::q($region) . ' OR iso_code = ' . GcSync::q($region) . ')');
    }

    /** Адреси системи. Адреси, які покупець додав на сайті сам, не чіпаємо */
    private static function addresses($c, $list, $phone)
    {
        $phone = trim(preg_replace('/[^0-9+().\/ -]/', '', $phone));
        $fields = array('firstname', 'lastname', 'company', 'address1', 'address2', 'city', 'postcode', 'id_country', 'id_state', 'phone');
        $have = array();
        foreach (GcSync::rows('SELECT * FROM `' . _DB_PREFIX_ . 'address` WHERE deleted = 0 AND id_customer = ' . (int) $c->id) as $r) {
            $k = array();
            foreach ($fields as $f) {
                $k[] = mb_strtolower(trim((string) $r[$f]));
            }
            $have[md5(implode('|', $k))] = (int) $r['id_address'];
        }
        $keep = array();
        foreach ($list as $i => $a) {
            $country = self::country(isset($a['country']) ? $a['country'] : '');
            $v = array(
                'firstname' => self::person(isset($a['firstname']) ? $a['firstname'] : '', $c->firstname),
                'lastname' => self::person(isset($a['lastname']) ? $a['lastname'] : '', $c->lastname),
                'company' => self::clean(isset($a['company']) ? $a['company'] : '', 255),
                'address1' => self::clean(isset($a['address_1']) ? $a['address_1'] : '', 128) ?: '-',
                'address2' => self::clean(isset($a['address_2']) ? $a['address_2'] : '', 128),
                'city' => self::clean(isset($a['city']) ? $a['city'] : '', 64) ?: '-',
                'postcode' => trim(Tools::substr(preg_replace('/[^a-zA-Z0-9 -]/', '', (string) (isset($a['postcode']) ? $a['postcode'] : '')), 0, 12)),
                'id_country' => $country,
                'id_state' => self::state($country, isset($a['region']) ? $a['region'] : ''),
                'phone' => Tools::substr($phone, 0, 32),
            );
            if ($v['address1'] === '-' && $v['city'] === '-') {
                continue;
            }
            $k = array();
            foreach ($fields as $f) {
                $k[] = mb_strtolower(trim((string) $v[$f]));
            }
            $k = md5(implode('|', $k));
            if (isset($have[$k])) {
                $keep[$have[$k]] = true;
                continue;
            }
            $x = new Address();
            $x->id_customer = (int) $c->id;
            $x->alias = 'Address ' . ($i + 1);
            foreach ($v as $f => $val) {
                $x->{$f} = $val;
            }
            GcSync::save($x);
            GcSync::mapSet('address', $x->id, $c->id, null, null);
            $have[$k] = (int) $x->id;
            $keep[(int) $x->id] = true;
        }
        foreach (GcSync::rows('SELECT crm_id FROM `' . _DB_PREFIX_ . "growthcontour_map` WHERE entity = 'address' AND site_id = " . (int) $c->id) as $r) {
            $id = (int) $r['crm_id'];
            if (!isset($keep[$id])) {
                $x = new Address($id);
                if (Validate::isLoadedObject($x)) {
                    $x->delete(); // використана в замовленні адреса лише позначається видаленою
                }
                GcSync::mapDelete('address', $id);
            }
        }
    }

    public static function missing($id, $mode)
    {
        if (!GcSync::exists('customer', $id)) {
            return false;
        }
        $c = new Customer($id);
        // Покупця із замовленнями не видаляємо — лише вимикаємо
        if ($mode === 'delete' && !GcSync::val('SELECT 1 FROM `' . _DB_PREFIX_ . 'orders` WHERE id_customer = ' . (int) $id)) {
            return self::delete($c);
        }
        if (!(int) $c->active) {
            return false;
        }
        $c->active = 0;
        GcSync::save($c);
        return true;
    }

    public static function delete($c)
    {
        $id = (int) $c->id;
        if (!$c->delete()) {
            throw new Exception('customer #' . $id . ' was not deleted');
        }
        GcSync::exec('DELETE FROM `' . _DB_PREFIX_ . "growthcontour_map` WHERE entity = 'address' AND site_id = " . $id);
        return true;
    }
}
