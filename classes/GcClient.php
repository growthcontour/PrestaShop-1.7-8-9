<?php
/**
 * HTTP-клієнт системи Growth Contour і журнал обміну (var/logs/growthcontour.log, останні 1000 записів).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GcClient
{
    public static function logFile()
    {
        $dir = defined('_PS_ROOT_DIR_') && is_dir(_PS_ROOT_DIR_ . '/var/logs') ? _PS_ROOT_DIR_ . '/var/logs' : _PS_MODULE_DIR_ . 'growthcontour';
        return $dir . '/growthcontour.log';
    }

    /** Власний домен магазину з протоколом — заголовок Origin (система перевіряє його для ключа) */
    public static function origin()
    {
        if (!empty($_SERVER['HTTP_HOST'])) {
            $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            return ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
        }
        $shop = Context::getContext()->shop;
        if ($shop && $shop->domain_ssl) {
            return (Configuration::get('PS_SSL_ENABLED') ? 'https://' : 'http://') . $shop->domain_ssl;
        }
        return '';
    }

    /** POST JSON у систему: { http_code, error, raw, data } */
    public static function post($path, $body, $event = 'request', $idOrder = 0, $connect = 10, $timeout = 20)
    {
        $domain = rtrim((string) GcSync::cfg('GC_DOMAIN'), '/');
        $token = trim((string) GcSync::cfg('GC_TOKEN'));
        $url = $domain . $path;
        if ($domain === '' || $token === '') {
            return array('http_code' => 0, 'error' => 'not configured', 'raw' => '', 'data' => null);
        }
        $origin = self::origin();
        $headers = array('Content-Type: application/json; charset=utf-8', 'Accept: application/json', 'Authorization: Bearer ' . $token);
        if ($origin) {
            $headers[] = 'Origin: ' . $origin;
        }
        $t = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0)),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => (int) $connect,
            CURLOPT_TIMEOUT => (int) $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ));
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $r = array('http_code' => $code, 'error' => $err, 'raw' => (string) $raw, 'data' => json_decode((string) $raw, true));
        self::log($event, $url, $origin, (int) round((microtime(true) - $t) * 1000), $r, $idOrder);
        return $r;
    }

    /** Короткий опис результату для повідомлень в адмінці */
    public static function describe($r)
    {
        $code = (int) $r['http_code'];
        if ($code === 0) {
            return 'connection error' . ($r['error'] ? ': ' . $r['error'] : '');
        }
        $d = is_array($r['data']) ? $r['data'] : array();
        $why = isset($d['message']) ? $d['message'] : (isset($d['error']) ? $d['error'] : (isset($d['reason']) ? $d['reason'] : Tools::substr(strip_tags((string) $r['raw']), 0, 200)));
        return 'HTTP ' . $code . ($why ? ' — ' . $why : '');
    }

    private static function log($event, $url, $origin, $ms, $r, $idOrder)
    {
        $code = (int) $r['http_code'];
        if (in_array($code, array(200, 201, 202), true)) {
            $res = 'success';
        } elseif ($code === 409) {
            $res = 'duplicate';
        } else {
            $res = 'error';
        }
        $entry = array(
            'ts' => date('c'),
            'event' => $event,
            'order_id' => (int) $idOrder,
            'http_code' => $code,
            'result' => $res,
            'message' => Tools::substr($res === 'success' ? 'accepted' : self::describe($r), 0, 500),
            'url' => $url,
            'origin' => $origin,
            'duration_ms' => $ms,
        );
        self::write($entry);
    }

    /** Запис у журнал (і вхідні виклики API) */
    public static function write($entry)
    {
        $file = self::logFile();
        @file_put_contents($file, json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
        if (@filesize($file) > 400000) {
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines && count($lines) > 1000) {
                @file_put_contents($file, implode("\n", array_slice($lines, -1000)) . "\n", LOCK_EX);
            }
        }
    }

    public static function readLog($limit)
    {
        $file = self::logFile();
        if (!is_file($file)) {
            return array();
        }
        $out = array();
        foreach (array_reverse((array) @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) as $line) {
            $e = json_decode($line, true);
            if (is_array($e)) {
                $out[] = $e;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    public static function clearLog()
    {
        @file_put_contents(self::logFile(), '');
    }
}
