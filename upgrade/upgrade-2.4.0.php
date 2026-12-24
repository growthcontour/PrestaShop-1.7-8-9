<?php
/**
 * 2.4.0 — обмін каталогу: таблиці відповідності, завдань і черги фото, нові налаштування (усі розділи вимкнено).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_4_0($module)
{
    Growthcontour::installSettings();
    return GcSync::installTables();
}
