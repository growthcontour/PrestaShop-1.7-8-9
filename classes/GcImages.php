<?php
/**
 * Фото товарів і категорій із системи.
 * Завантаження й мініатюри — найповільніша частина обміну, тому фото йдуть через чергу growthcontour_image:
 * обмін товарів ставить їх у чергу й обробляє, скільки встигає; решту — наступні пакети, кінець обміну,
 * виклик системи кожні 10 хв (carts.run), планувальник модуля й відкрита сторінка налаштувань.
 * Ім'я файлу в системі = хеш вмісту: однаковий файл удруге не завантажується.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcImages
{
    const MAX_TRIES = 5;
    const MAX_BYTES = 10485760;

    private static function table()
    {
        return '`' . _DB_PREFIX_ . 'growthcontour_image`';
    }

    /** Ім'я файлу, якщо адреса справді веде в систему (той самий домен, що в налаштуваннях) */
    private static function fileName($url)
    {
        $own = parse_url((string) GcSync::cfg('GC_DOMAIN'), PHP_URL_HOST);
        $host = parse_url((string) $url, PHP_URL_HOST);
        $scheme = strtolower((string) parse_url((string) $url, PHP_URL_SCHEME));
        $name = basename((string) parse_url((string) $url, PHP_URL_PATH));
        if (!$own || !$host || strcasecmp($own, $host) !== 0 || !in_array($scheme, array('http', 'https'), true)) {
            return '';
        }
        return preg_match('/^[a-zA-Z0-9_-]{8,120}\.(jpe?g|png|webp|gif)$/i', $name) ? $name : '';
    }

    /** Фото товару: порядок — як у системі, перше — обкладинка. Порожній список — фото на сайті не чіпаємо */
    public static function plan($idProduct, $urls)
    {
        $want = array();
        foreach ((array) $urls as $u) {
            $n = self::fileName($u);
            if ($n !== '' && !isset($want[$n])) {
                $want[$n] = (string) $u;
            }
        }
        if (!$want) {
            return;
        }
        $have = array();
        foreach (GcSync::rows('SELECT name, id_image FROM ' . self::table() . ' WHERE id_product = ' . (int) $idProduct) as $r) {
            $id = (int) $r['id_image'];
            if (!isset($want[$r['name']])) {
                if ($id) {
                    self::remove($id);
                }
                GcSync::exec('DELETE FROM ' . self::table() . ' WHERE id_product = ' . (int) $idProduct . ' AND name = ' . GcSync::q($r['name']));
            } else {
                // Фото видалили на сайті вручну — завантажимо знову
                $have[$r['name']] = $id && GcSync::exists('image', $id) ? $id : 0;
            }
        }
        $pos = 0;
        foreach ($want as $n => $u) {
            GcSync::exec(
                'INSERT INTO ' . self::table() . ' (id_product, name, url, position, id_image, tries, date_upd) VALUES (' . (int) $idProduct . ', ' . GcSync::q($n) . ', ' . GcSync::q($u) . ', '
                . (++$pos) . ', ' . (isset($have[$n]) ? $have[$n] : 0) . ', 0, ' . GcSync::q(GcSync::now()) . ')
                 ON DUPLICATE KEY UPDATE url = VALUES(url), position = VALUES(position), id_image = VALUES(id_image), tries = 0, date_upd = VALUES(date_upd)'
            );
        }
        if (count(array_filter($have)) === count($want)) {
            self::arrange($idProduct);
        }
    }

    public static function waiting()
    {
        return (int) GcSync::val('SELECT COUNT(*) FROM ' . self::table() . ' WHERE id_image = 0 AND tries < ' . self::MAX_TRIES);
    }

    /** Обробити чергу, доки не вийде $seconds. → { done, failed, left } */
    public static function work($seconds)
    {
        $out = array('done' => 0, 'failed' => 0, 'left' => 0);
        // Одночасно працює один обробник: інакше те саме фото додалось би двічі
        if ((int) GcSync::val("SELECT GET_LOCK('" . pSQL(_DB_PREFIX_) . "gc_images', 0)") !== 1) {
            $out['left'] = self::waiting();
            return $out;
        }
        $till = microtime(true) + $seconds;
        try {
            while (microtime(true) < $till) {
                $r = GcSync::row('SELECT * FROM ' . self::table() . ' WHERE id_image = 0 AND tries < ' . self::MAX_TRIES . ' ORDER BY tries, date_upd, id_product, position');
                if (!$r) {
                    break;
                }
                $where = ' WHERE id_product = ' . (int) $r['id_product'] . ' AND name = ' . GcSync::q($r['name']);
                if (!GcSync::exists('product', $r['id_product'])) {
                    GcSync::exec('DELETE FROM ' . self::table() . ' WHERE id_product = ' . (int) $r['id_product']);
                    continue;
                }
                // Спроба рахується до роботи: якщо процес обірветься на завеликому фото, черга не застрягне на ньому
                GcSync::exec('UPDATE ' . self::table() . ' SET tries = tries + 1, date_upd = ' . GcSync::q(GcSync::now()) . $where);
                try {
                    $id = self::add((int) $r['id_product'], $r['url'], (int) $r['position']);
                    GcSync::exec('UPDATE ' . self::table() . ' SET id_image = ' . (int) $id . $where);
                    $out['done']++;
                } catch (Throwable $e) {
                    $out['failed']++;
                    if ((int) $r['tries'] + 1 >= self::MAX_TRIES) {
                        GcClient::write(array('ts' => date('c'), 'event' => 'image', 'order_id' => 0, 'http_code' => 0, 'result' => 'error', 'message' => 'product #' . (int) $r['id_product'] . ': ' . GcSync::message($e), 'url' => $r['url'], 'origin' => '', 'duration_ms' => 0));
                    }
                }
                if (!(int) GcSync::val('SELECT COUNT(*) FROM ' . self::table() . ' WHERE id_image = 0 AND tries < ' . self::MAX_TRIES . ' AND id_product = ' . (int) $r['id_product'])) {
                    self::arrange((int) $r['id_product']);
                }
            }
        } finally {
            GcSync::rows("SELECT RELEASE_LOCK('" . pSQL(_DB_PREFIX_) . "gc_images')");
        }
        $out['left'] = self::waiting();
        return $out;
    }

    /** Усі фото товару на місці: прибрати ті, яких немає в системі, виставити порядок і обкладинку */
    private static function arrange($idProduct)
    {
        $p = _DB_PREFIX_;
        $ours = array_map('intval', array_column(GcSync::rows('SELECT id_image FROM ' . self::table() . ' WHERE id_product = ' . (int) $idProduct . ' AND id_image > 0 ORDER BY position'), 'id_image'));
        if (!$ours) {
            return; // жодне фото не завантажилось — наявні на сайті лишаємо
        }
        $failed = (int) GcSync::val('SELECT COUNT(*) FROM ' . self::table() . ' WHERE id_product = ' . (int) $idProduct . ' AND id_image = 0');
        $other = array_map('intval', array_column(GcSync::rows("SELECT id_image FROM `{$p}image` WHERE id_product = " . (int) $idProduct . ' AND id_image NOT IN (' . implode(',', $ours) . ') ORDER BY position'), 'id_image'));
        if (!$failed) {
            foreach ($other as $id) {
                self::remove($id);
            }
            $other = array();
        }
        // cover: NULL у всіх, крім однієї (унікальний ключ "товар + обкладинка")
        GcSync::exec("UPDATE `{$p}image` SET cover = NULL WHERE id_product = " . (int) $idProduct);
        GcSync::exec("UPDATE `{$p}image_shop` SET cover = NULL WHERE id_product = " . (int) $idProduct);
        foreach (array_merge($ours, $other) as $i => $id) {
            GcSync::exec("UPDATE `{$p}image` SET position = " . ($i + 1) . ($i ? '' : ', cover = 1') . ' WHERE id_image = ' . $id);
        }
        GcSync::exec("UPDATE `{$p}image_shop` SET cover = 1 WHERE id_image = " . $ours[0]);
        @unlink(_PS_TMP_IMG_DIR_ . 'product_' . (int) $idProduct . '.jpg');
        foreach (GcSync::shopIds() as $s) {
            @unlink(_PS_TMP_IMG_DIR_ . 'product_mini_' . (int) $idProduct . '_' . $s . '.jpg');
        }
    }

    private static function remove($idImage)
    {
        $img = new Image((int) $idImage);
        if (!Validate::isLoadedObject($img)) {
            return;
        }
        $dir = (defined('_PS_PRODUCT_IMG_DIR_') ? _PS_PRODUCT_IMG_DIR_ : _PS_PROD_IMG_DIR_) . Image::getImgFolderStatic((int) $idImage);
        try {
            $img->delete();
        } catch (Throwable $e) {
            // 9.0: запис уже видалено, а файли — ні (класу Image бракує контейнера Symfony) — прибираємо їх самі
            foreach (array_merge((array) glob($dir . (int) $idImage . '.*'), (array) glob($dir . (int) $idImage . '-*')) as $f) {
                @unlink($f);
            }
        }
    }

    /** Усі фото товару — до видалення самого товару */
    public static function clear($idProduct)
    {
        foreach (GcSync::rows('SELECT id_image FROM `' . _DB_PREFIX_ . 'image` WHERE id_product = ' . (int) $idProduct) as $r) {
            self::remove($r['id_image']);
        }
        self::forget($idProduct);
    }

    /** Завантажити файл системи в тимчасовий. Без переходів на інші адреси */
    private static function download($url)
    {
        $tmp = tempnam(_PS_TMP_IMG_DIR_, 'gc');
        if (!$tmp) {
            throw new Exception('cannot write to ' . _PS_TMP_IMG_DIR_);
        }
        $fh = fopen($tmp, 'wb');
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_FILE => $fh,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => function ($c, $total, $now) {
                return $total > GcImages::MAX_BYTES || $now > GcImages::MAX_BYTES ? 1 : 0;
            },
        ));
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);
        $info = $code === 200 && !$err ? @getimagesize($tmp) : false;
        if (!$info) {
            @unlink($tmp);
            throw new Exception('image was not downloaded: ' . ($err ?: ($code === 200 ? 'not an image' : 'HTTP ' . $code)));
        }
        // PrestaShop 1.7 не читає webp — перетворюємо на png
        if ($info[2] === 18 && version_compare(_PS_VERSION_, '8.0.0', '<')) {
            $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false;
            if (!$im) {
                @unlink($tmp);
                throw new Exception('PHP on this server cannot read webp images');
            }
            imagepalettetotruecolor($im);
            imagealphablending($im, false);
            imagesavealpha($im, true);
            imagepng($im, $tmp);
            imagedestroy($im);
        }
        if (!ImageManager::checkImageMemoryLimit($tmp)) {
            @unlink($tmp);
            throw new Exception('not enough PHP memory for this image (' . $info[0] . 'x' . $info[1] . ')');
        }
        return $tmp;
    }

    /** Формати мініатюр: jpg завжди, webp / avif — якщо ввімкнені в магазині (8.1+) */
    private static function formats()
    {
        $f = array('jpg');
        foreach (explode(',', (string) Configuration::get('PS_IMAGE_FORMAT')) as $x) {
            $x = trim($x);
            if (($x === 'webp' && function_exists('imagewebp')) || ($x === 'avif' && function_exists('imageavif'))) {
                $f[] = $x;
            }
        }
        return $f;
    }

    private static function thumbnails($src, $path, $type)
    {
        foreach (ImageType::getImagesTypes($type) as $t) {
            foreach (self::formats() as $f) {
                if (!ImageManager::resize($src, $path . '-' . stripslashes($t['name']) . '.' . $f, (int) $t['width'], (int) $t['height'], $f, $f !== 'jpg') && $f === 'jpg') {
                    return false;
                }
            }
        }
        return true;
    }

    private static function add($idProduct, $url, $position)
    {
        $tmp = self::download($url);
        $img = new Image();
        try {
            $img->id_product = (int) $idProduct;
            $img->position = 1000 + $position; // справжній порядок ставить arrange(), коли всі фото на місці
            $img->cover = GcSync::val('SELECT 1 FROM `' . _DB_PREFIX_ . 'image` WHERE id_product = ' . (int) $idProduct . ' AND cover = 1') ? null : 1;
            $names = array();
            foreach (GcSync::rows('SELECT id_lang, name FROM `' . _DB_PREFIX_ . 'product_lang` WHERE id_product = ' . (int) $idProduct . ' ORDER BY id_shop DESC') as $r) {
                $names[(int) $r['id_lang']] = GcSync::name($r['name'], 128);
            }
            $img->legend = GcSync::fillLangs(array_filter($names));
            GcSync::save($img);
            $path = $img->getPathForCreation();
            if (!$path || !ImageManager::resize($tmp, $path . '.jpg') || !self::thumbnails($path . '.jpg', $path, 'products')) {
                throw new Exception('image file was not created (check permissions of /img/p)');
            }
            Hook::exec('actionWatermark', array('id_image' => (int) $img->id, 'id_product' => (int) $idProduct));
        } catch (Throwable $e) {
            if ($img->id) {
                self::remove($img->id);
            }
            throw $e;
        } finally {
            @unlink($tmp);
        }
        return (int) $img->id;
    }

    /** Фото категорії: один файл на категорію, повторно — лише якщо в системі інший файл */
    public static function category($id, $url)
    {
        $name = self::fileName($url);
        if ($name === '') {
            return;
        }
        $mark = _PS_CAT_IMG_DIR_ . (int) $id . '.jpg';
        $key = abs(crc32($name)) % 2000000000;
        $m = GcSync::mapRow('category_image', $id);
        if ($m && (int) $m['extra'] === $key && is_file($mark)) {
            return;
        }
        try {
            $tmp = self::download($url);
        } catch (Throwable $e) {
            GcClient::write(array('ts' => date('c'), 'event' => 'image', 'order_id' => 0, 'http_code' => 0, 'result' => 'error', 'message' => 'category #' . (int) $id . ': ' . GcSync::message($e), 'url' => $url, 'origin' => '', 'duration_ms' => 0));
            return;
        }
        $ok = ImageManager::resize($tmp, $mark) && self::thumbnails($mark, _PS_CAT_IMG_DIR_ . (int) $id, 'categories');
        @unlink($tmp);
        if ($ok) {
            GcSync::mapSet('category_image', $id, $id, null, null, $key);
        }
    }

    public static function forget($idProduct)
    {
        GcSync::exec('DELETE FROM ' . self::table() . ' WHERE id_product = ' . (int) $idProduct);
    }
}
