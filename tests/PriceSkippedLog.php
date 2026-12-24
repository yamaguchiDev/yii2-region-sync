<?php

// Usage: PHP 7.2 tests/PriceSkippedLog.php <Yii application root>
// No network or database access; only an isolated runtime log is created.
$root = $argv[1] ?? '';
if (!is_dir($root . '/vendor/yiisoft/yii2')) {
    fwrite(STDERR, "Specify the Yii application root.\n");
    exit(1);
}
$loader = require $root . '/vendor/autoload.php';
$loader->addPsr4('yamaguchi\\regionsync\\', dirname(__DIR__) . '/src', true);
require $root . '/vendor/yiisoft/yii2/Yii.php';
new yii\console\Application([
    'id' => 'price-skipped-log-test', 'basePath' => $root,
    'runtimePath' => $root . '/runtime/price-skipped-log-' . uniqid(),
]);

function skippedAssert($condition, $message)
{
    if (!$condition) throw new RuntimeException($message);
    echo '[PASS] ' . $message . PHP_EOL;
}

try {
    $items = [['id' => 1, 'productId' => 42, 'itemId' => 123]];
    $items[] = ['id' => 2, 'productId' => 42];
    foreach ([null, '', 0, '0', false, []] as $value) {
        $items[] = ['id' => count($items) + 1, 'productId' => 42, 'itemId' => $value];
    }
    $items[] = ['id' => 9, 'itemId' => 0];
    $method = new ReflectionMethod('yamaguchi\regionsync\components\PriceImporter', 'logIncomingItemIds');
    $method->setAccessible(true);
    $importer = new yamaguchi\regionsync\components\PriceImporter();
    $method->invoke($importer, $items, 'https://user:secret@donor.example:8443/regions/export-data/get-prices?token=hidden');
    $file = Yii::$app->runtimePath . '/logs/regionsync-price-skipped-without-item-id.log';
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    skippedAssert(count($lines) === 9 && strpos($lines[0], 'skipped_without_item_id=8') !== false, 'Counter and one record per skipped variant');
    $expected = ['item_id_missing', 'item_id_null', 'item_id_empty', 'item_id_zero', 'item_id_zero', 'item_id_empty_value', 'item_id_empty_value', 'item_id_zero'];
    foreach (array_slice($lines, 1) as $index => $line) {
        $row = json_decode($line, true);
        skippedAssert($row['number'] === $index + 1 && $row['index'] === $index + 1, 'Sequential number and original index');
        skippedAssert($row['reason_code'] === $expected[$index] && $row['reason'] !== '', 'Exact reason for empty itemId');
        skippedAssert($row['source_variant_id'] === $index + 2 && $row['item'] === $items[$index + 1], 'Donor variant ID and original export retained');
        if ($index < 7) {
            skippedAssert($row['admin_url'] === 'https://donor.example:8443/product/admin/update/42', 'Admin URL uses donor productId and origin');
        } else {
            skippedAssert($row['admin_url'] === null && isset($row['admin_link_note']), 'No invented link when productId is missing');
        }
    }
    $text = file_get_contents($file);
    skippedAssert(strpos($text, 'secret') === false && strpos($text, 'hidden') === false, 'Skipped log contains no URL credentials/query token');
    $method->invoke($importer, [['id' => 10, 'productId' => 99, 'itemId' => null]], 'http://yamaguchi.loc');
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $last = json_decode(end($lines), true);
    skippedAssert(count($lines) === 11 && $last['number'] === 1, 'Next run appends a new numbered block');
    skippedAssert($last['admin_url'] === 'http://yamaguchi.loc/product/admin/update/99', 'Local donor URL supported');
    echo 'PRICE_SKIPPED_LOG_OK' . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, '[FAIL] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
