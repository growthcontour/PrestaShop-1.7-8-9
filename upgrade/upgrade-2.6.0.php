<?php
/**
 * 2.6.0 — оплата, ТТН і серійні номери із системи на сторінці замовлення: таблиця, хуки, налаштування (покупцю нічого не показується).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_6_0($module)
{
    Growthcontour::installSettings();
    return GcOrderInfo::installTables()
        && $module->registerHook('displayOrderDetail')
        && $module->registerHook('displayAdminOrderMain');
}
