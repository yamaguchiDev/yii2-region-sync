<?php

// PHP 7.2 tests/RemoteLogs.php <application-root>. Synthetic files; no DB or external HTTP.
$root = $argv[1] ?? '';
if (!is_dir($root . '/vendor/yiisoft/yii2')) {
    fwrite(STDERR, "Specify the Yii application root.\n");
    exit(1);
}
$loader = require $root . '/vendor/autoload.php';
$loader->addPsr4('yamaguchi\\regionsync\\', dirname(__DIR__) . '/src', true);
require $root . '/vendor/yiisoft/yii2/Yii.php';

use yamaguchi\regionsync\services\logs\DiagnosticLogs;
use yamaguchi\regionsync\services\logs\RemoteLogsClient;
use yamaguchi\regionsync\services\logs\RequestContext;

class LogsTestRequest extends yii\web\Request
{
    public $testMethod = 'GET';
    public $secure = true;
    public function getMethod() { return $this->testMethod; }
    public function getIsSecureConnection() { return $this->secure; }
}

function logsAssert($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo '[PASS] ' . $message . PHP_EOL;
}

function logsThrows(callable $call, $message)
{
    try {
        $call();
    } catch (Exception $e) {
        echo '[PASS] ' . $message . PHP_EOL;
        return;
    }
    throw new RuntimeException($message);
}

$directory = $root . '/runtime/remote-logs-' . uniqid();
mkdir($directory . '/config', 0700, true);
$exit = 0;
try {
    $app = new yii\web\Application([
        'id' => 'remote-logs-test', 'basePath' => $root, 'runtimePath' => $directory,
        'components' => [
            'request' => [
                'class' => LogsTestRequest::class, 'cookieValidationKey' => 'fixture',
                'scriptFile' => $root . '/web/index.php', 'scriptUrl' => '/index.php',
            ],
        ],
        'modules' => [
            'regionsync' => [
                'class' => yamaguchi\regionsync\RegionSyncModule::class,
                'geoCityId' => 1, 'apiHost' => 'https://fixture.invalid', 'apiToken' => '', 'apiSecret' => '',
            ],
        ],
    ]);
    $token = 'rlog_' . str_repeat('a', 64);
    $trace = str_repeat('b', 32);
    $source = $directory . '/app.log';
    $reportPath = $directory . '/availability-item-audit.json';
    $auditDocument = '{"geo_city_ids":[70033],"items":[{"itemId":137,"reason":"absent_from_snapshots"}],"formats":{}}';
    file_put_contents($reportPath, $auditDocument);
    $sources = [
        'app.log' => ['path' => $source, 'topic' => 'Fixture', 'routeFilter' => true],
        'missing.log' => ['path' => $directory . '/absent.log'],
        'payment.jsonl' => ['path' => $directory . '/payment.jsonl'],
        'availability-item-audit.json' => ['path' => $reportPath, 'format' => 'json'],
        'outside.json' => ['path' => __FILE__, 'format' => 'json'],
    ];
    $request = $app->request;
    $request->setPathInfo('cart/site/add');
    $request->setQueryParams(['id' => '42', 'token' => 'private-query']);
    $target = new yii\log\FileTarget(['prefix' => [RequestContext::class, 'prefix'], 'logVars' => []]);
    $entry = $target->formatMessage([
        "Call to undefined method app\\modules\\cart\\Cart::missing() in D:/site/modules/cart/Cart.php:71\n"
        . "'password' => 'PRIVATE_PASSWORD'\nAuthorization: Bearer PRIVATE_TOKEN\nemail: private@example.test\n"
        . "'event' => 'checkout_failed'\nSQLSTATE[HY000]: secret SQL payload",
        yii\log\Logger::LEVEL_ERROR, 'application', microtime(true), [],
    ]);
    file_put_contents($source, $entry . "\n");
    $request->setQueryParams(['id' => '99']);
    $entry2 = $target->formatMessage([
        'Undefined variable: quantity in D:/site/modules/product/Product.php:19',
        yii\log\Logger::LEVEL_WARNING, 'application', microtime(true), [],
    ]);
    file_put_contents($source, $entry2 . "\n", FILE_APPEND);
    file_put_contents($directory . '/payment.jsonl', json_encode([
        'time' => '2026-12-24T11:00:00+03:00', 'trace_id' => $trace, 'event' => 'payment_failed',
        'token' => 'PRIVATE_TOKEN', 'customer' => ['phone' => 'PRIVATE_PHONE'],
    ]) . "\n");
    $reader = new DiagnosticLogs($sources, $directory);
    $catalog = $reader->catalog();
    logsAssert($catalog[0]['available'] && !$catalog[1]['available'], 'Catalog reports configured source availability');
    logsAssert(strpos(json_encode($catalog), $directory) === false, 'Catalog does not expose filesystem paths');
    logsAssert($catalog[3]['format'] === 'json' && $catalog[3]['available'] && !$catalog[4]['available'],
        'Configured JSON report is visible; sources outside the allowed root are unavailable');
    $events = $reader->recent('app.log', 100)['events'];
    logsAssert(count($events) === 2 && $events[0]['undefined_symbol'] === 'quantity', 'Yii multiline events, newest first');
    logsAssert($events[1]['location'] === 'modules/cart/Cart.php:71'
        && $events[1]['undefined_method'] === 'app\\modules\\cart\\Cart::missing()'
        && $events[1]['sqlstate'] === 'HY000', 'Actionable symbols, relative code location and SQLSTATE');
    $encoded = json_encode($events);
    logsAssert(strpos($encoded, 'PRIVATE_') === false && strpos($encoded, 'private@') === false
        && strpos($encoded, 'secret SQL') === false && strpos($encoded, 'private-query') === false,
        'Secrets, personal data, raw payload and SQL excluded');
    $filtered = $reader->recent('app.log', 100, ['route' => '/cart/site/add', 'id' => '42']);
    logsAssert(count($filtered['events']) === 1 && $filtered['events'][0]['event'] === 'checkout_failed',
        'Exact route and id filter matches RequestContext prefix');
    logsAssert(count($reader->recent('app.log', 1)['events']) === 1, 'Result limit enforced');
    logsAssert($reader->recent('app.log', 100, ['route' => '/cart/site/other'])['events'] === [], 'Unmatched route has no events');
    logsAssert(count($reader->recent('payment.jsonl', 10, ['trace_id' => $trace])['events']) === 1, 'JSONL trace filter');
    logsThrows(function () use ($reader) { $reader->recent('../app.log'); }, 'Traversal rejected');
    logsThrows(function () use ($reader) { $reader->recent('missing.log'); }, 'Unavailable file rejected');
    logsThrows(function () use ($reader) { $reader->recent('payment.jsonl', 1, ['route' => '/cart/site/add']); }, 'Unsupported route filter rejected');
    logsThrows(function () use ($reader) { $reader->recent('app.log', 101); }, 'Oversized limit rejected');
    $module = $app->getModule('regionsync');
    $module->remoteLogs = ['enabled' => true, 'tokenHashes' => [hash('sha256', $token)], 'sources' => $sources, 'sourceRoot' => $directory];
    $call = function (array $query = []) use ($app, $request) {
        $request->setQueryParams($query);
        $app->response->headers->removeAll();
        return $app->runAction('regionsync/logs/index');
    };
    $request->headers->removeAll();
    $call();
    logsAssert($app->response->statusCode === 401, 'Missing authorization rejected');
    $call(['file' => 'availability-item-audit.json']);
    logsAssert($app->response->statusCode === 401, 'Report requires authentication too');
    $request->headers->set('Authorization', 'Bearer rlog_' . str_repeat('c', 64));
    $call();
    logsAssert($app->response->statusCode === 401, 'Wrong project token rejected');
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $request->testMethod = 'POST';
    $call();
    logsAssert($app->response->statusCode === 405 && $app->response->headers->get('Allow') === 'GET', 'POST rejected without CSRF/session dependency');
    $request->testMethod = 'GET';
    $request->secure = false;
    $call();
    logsAssert($app->response->statusCode === 403, 'Unencrypted HTTP rejected');
    $request->secure = true;
    $result = $call();
    logsAssert($app->response->statusCode === 200 && count($result['data']['sources']) === 5
        && $app->response->headers->get('Cache-Control') === 'no-store', 'Authenticated catalog and no-store response');
    foreach ([['file' => ['app.log']], ['limit' => '101'], ['limit' => []], ['file' => '../app.log'], ['file' => $reportPath],
        ['route' => '/cart/site/add'], ['file' => 'app.log', 'trace_id' => []], ['token' => $token],
        ['file' => 'app.log', 'id' => '42'], ['file' => 'app.log', 'route' => []]] as $query) {
        $call($query);
        logsAssert($app->response->statusCode === 400, 'Invalid API parameters rejected: ' . implode(',', array_keys($query)));
    }
    $call(['file' => 'missing.log']);
    logsAssert($app->response->statusCode === 404, 'Unavailable API source is 404');
    $result = $call(['file' => 'app.log', 'route' => '/cart/site/add', 'id' => '42', 'limit' => '100']);
    logsAssert($app->response->statusCode === 200 && count($result['data']['events']) === 1, 'Real module route returns filtered diagnostics');
    $report = $call(['file' => 'availability-item-audit.json', 'limit' => '1']);
    logsAssert($app->response->statusCode === 200 && $report['data']['format'] === 'json'
        && json_encode($report['data']['document']) === $auditDocument, 'Complete JSON is returned without applying an event limit');
    $call(['file' => 'outside.json']);
    logsAssert($app->response->statusCode === 404, 'Files outside the allowed root cannot be returned');
    $call(['file' => 'availability-item-audit.json', 'trace_id' => $trace]);
    logsAssert($app->response->statusCode === 400, 'Event filters rejected for JSON reports');
    file_put_contents($reportPath, '');
    $invalid = $call(['file' => 'availability-item-audit.json']);
    logsAssert($app->response->statusCode === 422 && $invalid['data']['error'] === 'invalid_json_report', 'Empty or incomplete report rejected');
    file_put_contents($reportPath, str_repeat(' ', DiagnosticLogs::JSON_MAX_BYTES) . $auditDocument);
    $oversize = $call(['file' => 'availability-item-audit.json']);
    logsAssert($app->response->statusCode === 413 && $oversize['data']['error'] === 'report_too_large', 'Report size bound enforced');
    @unlink($reportPath);
    $call(['file' => 'availability-item-audit.json']);
    logsAssert($app->response->statusCode === 404, 'Absent report returns source unavailable');
    $module->remoteLogs = [];
    $disabled = $call();
    logsAssert($app->response->statusCode === 404 && $disabled['data']['error'] === 'disabled', 'Other installations disabled by default');
    $client = new RemoteLogsClient();
    $config = ['endpoint' => 'https://fixture.invalid/regionsync/logs', 'token' => $token];
    $parameters = ['file' => 'app.log', 'route' => '/cart/site/add', 'id' => '42'];
    $received = $client->query($config, $parameters, function ($url, $credential) use ($result, $token) {
        logsAssert(strpos($url, $token) === false && $credential === $token, 'Client does not put token in URL');
        return ['status' => 200, 'body' => json_encode($result)];
    });
    logsAssert($received === $result, 'Client verifies response contract');
    $receivedReport = $client->query($config, ['file' => 'availability-item-audit.json'], function () use ($report) {
        return ['status' => 200, 'body' => json_encode($report)];
    });
    logsAssert(json_encode($receivedReport['data']['document']) === $auditDocument, 'Client preserves JSON report structure');
    try {
        $client->query($config, [], function () use ($disabled) {
            return ['status' => 404, 'body' => json_encode($disabled)];
        });
        throw new LogicException('Client allowed a disabled endpoint.');
    } catch (RuntimeException $e) {
        logsAssert(strpos($e->getMessage(), 'HTTP 404, disabled') !== false, 'Client distinguishes a disabled API from a missing file');
    }
    logsThrows(function () use ($client, $config, $parameters) {
        $client->query($config, $parameters, function () { return ['status' => 302, 'body' => '']; });
    }, 'Redirect response rejected');
    logsThrows(function () use ($client, $config, $parameters, $result) {
        $result['data']['filter'] = [];
        $client->query($config, $parameters, function () use ($result) { return ['status' => 200, 'body' => json_encode($result)]; });
    }, 'Client rejects silently ignored filter');
    foreach (['http://fixture.invalid/logs', 'https://user:pass@fixture.invalid/logs',
        'https://fixture.invalid/logs?token=secret', 'https://fixture.invalid/logs#fragment'] as $url) {
        logsAssert(!RemoteLogsClient::validEndpoint($url), 'Unsafe endpoint rejected');
    }
    $paths = RemoteLogsClient::createAccess($directory, $config['endpoint']);
    $serverConfig = require $paths['server'];
    $clientConfig = require $paths['client'];
    logsAssert($serverConfig['tokenHashes'][0] === hash('sha256', $clientConfig['token'])
        && strpos(file_get_contents($paths['server']), $clientConfig['token']) === false, 'Server stores only the generated token hash');
    logsThrows(function () use ($directory, $config) { RemoteLogsClient::createAccess($directory, $config['endpoint']); }, 'Existing credentials never overwritten');
    $link = $directory . '/linked.log';
    if (@symlink($source, $link)) {
        $linkedReader = new DiagnosticLogs(['linked.log' => ['path' => $link]]);
        logsThrows(function () use ($linkedReader) { $linkedReader->recent('linked.log'); }, 'Symlink source rejected');
        unlink($link);
    } else {
        echo "[SKIP] OS does not permit symlink creation.\n";
    }
    file_put_contents($source, str_repeat('X', DiagnosticLogs::FILTER_WINDOW_BYTES + 10) . "\n" . $entry2 . "\n");
    $bounded = $reader->recent('app.log');
    logsAssert($bounded['truncated'] && $bounded['window_bytes'] <= DiagnosticLogs::WINDOW_BYTES
        && count($bounded['events']) === 1, 'Bounded tail drops incomplete leading event');
    logsAssert(count($reader->recent('app.log', 100, ['route' => '/cart/site/add', 'id' => '99'])['events']) === 1, 'Filtered bounded tail');
    echo "REMOTE_LOGS_OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, '[FAIL] ' . $e->getMessage() . PHP_EOL);
    $exit = 1;
} finally {
    foreach (glob($directory . '/config/*') as $file) {
        unlink($file);
    }
    foreach (glob($directory . '/*.log') as $file) {
        unlink($file);
    }
    @unlink($directory . '/payment.jsonl');
    @unlink($directory . '/availability-item-audit.json');
    rmdir($directory . '/config');
    rmdir($directory);
}
exit($exit);
