<?php

// Run from the consuming application's root; compatible with PHP 7.2, no Yii bootstrap.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/src/services/logs/DiagnosticLogs.php';
require_once dirname(__DIR__) . '/src/services/logs/RemoteLogsClient.php';

use yamaguchi\regionsync\services\logs\DiagnosticLogs;
use yamaguchi\regionsync\services\logs\RemoteLogsClient;

$usage = "Usage: php vendor/yamaguchi/yii2-region-sync/bin/query-logs.php [file [\"/route[?id=123]\" | trace_id]]\n"
    . "       php vendor/yamaguchi/yii2-region-sync/bin/query-logs.php --init https://site.example/regionsync/logs\n";
try {
    if (($argv[1] ?? null) === '--help') {
        fwrite(STDOUT, $usage);
        exit(0);
    }
    if (($argv[1] ?? null) === '--init' && $argc === 3) {
        $paths = RemoteLogsClient::createAccess(getcwd(), $argv[2]);
        fwrite(STDOUT, "Created server hash configuration: " . $paths['server'] . "\n"
            . "Created local client configuration: " . $paths['client'] . "\n"
            . "Deploy only the server file. Keep the client file on this workstation.\n");
        exit(0);
    }
    if ($argc > 3 || (isset($argv[1]) && !DiagnosticLogs::isName($argv[1]))) {
        throw new \InvalidArgumentException($usage);
    }
    $parameters = [];
    if (isset($argv[1])) {
        $parameters = ['file' => $argv[1], 'limit' => 100];
    }
    if (isset($argv[2])) {
        if (DiagnosticLogs::isTrace($argv[2])) {
            $parameters['trace_id'] = $argv[2];
        } else {
            $parts = explode('?', $argv[2], 2);
            if (!DiagnosticLogs::isRoute($parts[0])
                || (isset($parts[1]) && !preg_match('/\Aid=([1-9][0-9]{0,18})\z/', $parts[1], $match))) {
                throw new \InvalidArgumentException($usage);
            }
            $parameters['route'] = $parts[0];
            if (isset($parts[1])) {
                $parameters['id'] = $match[1];
            }
        }
    }
    $configFile = getcwd() . '/config/remote-logs-client.local.php';
    $config = is_readable($configFile) ? require $configFile : [];
    $result = (new RemoteLogsClient())->query(is_array($config) ? $config : [], $parameters);
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
