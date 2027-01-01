<?php
/**
 * Планувальник модуля (за потреби): index.php?fc=module&module=growthcontour&controller=cron&token=<ключ доступу модуля>
 * Запускає автообмін розділів за інтервалами з налаштувань і довантажує фото.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GrowthcontourCronModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $auth = false;
    public $ajax = true;

    public function initContent()
    {
    }

    /** Обмін працює й у режимі обслуговування магазину */
    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }

    public function postProcess()
    {
        $got = trim((string) Tools::getValue('token'));
        $ok = false;
        foreach (array('GC_INBOUND_TOKEN', 'GC_INBOUND_TOKEN_OLD') as $k) {
            $t = trim((string) Configuration::get($k));
            $ok = $ok || ($got !== '' && $t !== '' && hash_equals($t, $got));
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (!$ok) {
            http_response_code(401);
            echo json_encode(array('ok' => false, 'error' => 'unauthorized'));
            exit;
        }
        if (!GcSync::cfg('GC_STATUS')) {
            echo json_encode(array('ok' => true, 'disabled' => true));
            exit;
        }
        GcSync::boot();
        try {
            echo json_encode(array('ok' => true) + GcAdmin::cron(), JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(array('ok' => false, 'error' => GcSync::message($e)), JSON_UNESCAPED_UNICODE);
        }
        exit;
    }
}
