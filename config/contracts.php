<?php

return [
    /*
     * Подпись договора обязательна при максимальной мощности
     * НЕ МЕНЕЕ этого значения (кВт), то есть 670 включительно.
     */
    'signing_power_threshold_kw' => 670,
    'cryptcp_path'    => env('CRYPTCP_PATH', 'C:\\Program Files\\Crypto Pro\\CSP\\cryptcp.exe'),
    'cryptcp_timeout' => (int) env('CRYPTCP_TIMEOUT', 30),
];