<?php
// Isolated form rendering: synthetic members, SQLite metadata, no payment API.
if (PHP_SAPI !== 'cli') exit(1);
define('YII_DEBUG', false);
define('YII_ENV', 'test');
define('YII_ENABLE_ERROR_HANDLER', false);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
$vendor = getenv('NAPAY_TEST_VENDOR') ?: $root . '/vendor';
$output = getenv('NAPAY_UI_OUTPUT') ?: sys_get_temp_dir() . '/napay-payment-search';
foreach ([$output, "$output/assets", "$output/runtime"] as $directory) {
    if (!is_dir($directory)) mkdir($directory, 0700, true);
}
$loader = require "$vendor/autoload.php";
$loader->addPsr4('app\\', $root . '/', true);
require "$vendor/yiisoft/yii2/Yii.php";
$app = new yii\web\Application([
    'id' => 'payment-search-fixture', 'basePath' => $root, 'vendorPath' => $vendor,
    'runtimePath' => "$output/runtime", 'language' => 'en-US',
    'aliases' => ['@webroot' => "$root/web", '@web' => '', '@bower' => '@vendor/bower-asset', '@npm' => '@vendor/npm-asset'],
    'components' => [
        'request' => ['cookieValidationKey' => 'fixture-only', 'scriptFile' => "$root/web/index.php", 'scriptUrl' => '/index.php',
            'url' => '/association/payment-create', 'hostInfo' => 'http://127.0.0.1'],
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
        'assetManager' => ['basePath' => "$output/assets", 'baseUrl' => '/assets'],
        'session' => ['savePath' => "$output/runtime"],
    ],
    'params' => ['bsVersion' => '5.x'],
]);
$app->db->createCommand('CREATE TABLE membership_payments (id INTEGER PRIMARY KEY, user_id INTEGER, fee_id INTEGER,
    amount TEXT, payment_method_id INTEGER, status TEXT, registered_on TEXT, starts_on TEXT, expires_on TEXT,
    paypal_txn_id TEXT, btcpay_invoice_id TEXT, receipt_number INTEGER, year INTEGER)')->execute();
$payment = new app\models\MembershipPayments(['user_id' => 2, 'status' => 'pending']);
$controller = new yii\web\Controller('association', $app);
$app->controller = $controller;
$html = $controller->renderPartial('payment-form', [
    'payment' => $payment,
    'users' => [1 => 'Rossi Ada - ada@example.invalid', 2 => 'Bianchi Luca - luca@example.invalid',
        3 => '<img src=x onerror="window.fixtureXss=true"> Test - xss@example.invalid'],
    'fees' => [1 => 'Annual fee'], 'methods' => [1 => 'Cash'],
]);
$dom = new DOMDocument(); @$dom->loadHTML($html); $xpath = new DOMXPath($dom);
$checks = 0;
$check = static function ($condition, string $label) use (&$checks): void {
    if (!$condition) throw new RuntimeException($label);
    ++$checks; echo "PASS: $label\n";
};
$select = $xpath->query('//select[@name="MembershipPayments[user_id]"]')->item(0);
$check($select !== null && $select->getAttribute('data-krajee-select2') !== '', 'member field uses the installed Select2 widget');
$check($xpath->query('//select[@name="MembershipPayments[user_id]"]/option[@value="2" and @selected]')->length === 1, 'selected member ID preserved');
$check($xpath->query('//select[@name="MembershipPayments[user_id]"]/option[@value="1"]')->length === 1, 'original member values preserved');
$check($xpath->query('//select[@name="MembershipPayments[user_id]"]//img')->length === 0, 'untrusted member label encoded');
$check($xpath->query('//input[@name="_csrf"]')->length === 1, 'existing CSRF protection preserved');
$check($xpath->query('//select[@name="MembershipPayments[fee_id]"]')->length === 1, 'fee selector unchanged');
$check($xpath->query('//select[@name="MembershipPayments[payment_method_id]"]')->length === 1, 'payment method selector unchanged');
$check($xpath->query('//form[@id="payment-form" and @method="post"]')->length === 1, 'payment form still submits POST');
$view = $app->view;
ob_start();
$view->beginPage(); echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
$view->head(); echo '</head><body>'; $view->beginBody(); echo $html; $view->endBody(); echo '</body></html>'; $view->endPage();
$page = ob_get_clean();
file_put_contents("$output/payment.html", $page);
echo "PASS $checks payment member search checks\n";
