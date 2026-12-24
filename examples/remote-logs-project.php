<?php

// Copy to the application's config/remote-logs.php.
$accessFile = __DIR__ . '/remote-logs-access.local.php';
$access = is_readable($accessFile) ? require $accessFile : [];
return [
    'enabled' => is_array($access) && !empty($access['enabled']),
    'tokenHashes' => is_array($access) ? ($access['tokenHashes'] ?? []) : [],
    'sourceRoot' => '@runtime',
    'sources' => [
        'app.log' => [
            'path' => '@runtime/logs/app.log',
            'topic' => 'Ошибки и предупреждения PHP / Yii',
            'routeFilter' => true,
        ],
        // Add other actual project logs explicitly; no directory auto-discovery.
        // 'availability-item-audit.json' => [
        //     'path' => '@runtime/availability-item-audit.json', 'format' => 'json',
        //     'topic' => 'Отчёт проверки itemId по данным донора',
        // ],
    ],
];
