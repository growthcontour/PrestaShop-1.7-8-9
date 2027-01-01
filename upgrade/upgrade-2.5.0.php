<?php
/**
 * 2.5.0 — черга передачі замовлень: таблиця growthcontour_outbox.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_5_0($module)
{
    return GcOrders::installTables();
}
