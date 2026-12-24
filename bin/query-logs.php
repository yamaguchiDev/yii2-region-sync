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

$usage = "Usage: php vendor/yamaguchi/yii2-region-sync/bin/query-logs.php [file [\"/route[?id=123]\" | trace_id] [--limit=10]]\n"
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
    $args = array_slice($argv, 1);
    $limit = 100;
    if (isset($args[1]) && strpos(end($args), '--limit=') === 0) {
        if (!preg_match('/\A--limit=([1-9][0-9]?|100)\z/', array_pop($args), $match)) {
            throw new \InvalidArgumentException($usage);
        }
        $limit = (int)$match[1];
    }
    if (count($args) > 2 || (isset($args[0]) && !DiagnosticLogs::isName($args[0]))) {
        throw new \InvalidArgumentException($usage);
    }
    $parameters = [];
    if (isset($args[0])) {
        $parameters = ['file' => $args[0], 'limit' => $limit];
    }
    if (isset($args[1])) {
        if (DiagnosticLogs::isTrace($args[1])) {
            $parameters['trace_id'] = $args[1];
        } else {
            $parts = explode('?', $args[1], 2);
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
