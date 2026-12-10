<?php
// SIP-048 over real HTTP: unconfirmed accounts hidden from members, Users order/filter, admin delete of unconfirmed accounts.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require $root . '/config/env.php';
if (env('NAPAY_TEST_DB_CONFIRM') !== 'isolated-fixture' || env('DB_DATABASE') !== 'napay_test_runtime') exit(1);
define('YII_ENABLE_ERROR_HANDLER', false);
require $root . '/vendor/autoload.php'; require $root . '/vendor/yiisoft/yii2/Yii.php';
$app = new yii\web\Application(require $root . '/config/web.php');
$db = $app->db;
$checks = 0; $jar = null;
function check($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    ++$checks; echo 'PASS: ' . $label . "\n";
}
function request($path, ?array $form = null) {
    global $jar;
    $curl = curl_init('http://127.0.0.1' . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 15, CURLOPT_PROXY => '', CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($form !== null) curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form)]);
    $raw = curl_exec($curl);
    if ($raw === false) throw new RuntimeException('Pending accounts HTTP transport failed.');
    $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $result = ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $size), 'body' => substr($raw, $size)];
    curl_close($curl); return $result;
}
function xpath($page) { $doc = new DOMDocument(); @$doc->loadHTML($page['body'], LIBXML_NONET); return new DOMXPath($doc); }
function csrf($page) {
    $nodes = xpath($page)->query('//meta[@name="csrf-token"]/@content');
    if ($nodes->length !== 1) throw new RuntimeException('Pending accounts CSRF unavailable.');
    return $nodes->item(0)->nodeValue;
}
function login($role) {
    global $jar;
    $jar = tempnam('/tmp', 'napay-pending-');
    $page = request('/site/login');
    return request('/site/login', ['_csrf' => csrf($page), 'LoginForm' => ['email' => $role . '@example.invalid', 'password' => 'fixture-password-only']])['status'];
}
function userId($username) { global $db; return (int) $db->createCommand('SELECT id FROM users WHERE username=:u', [':u' => $username])->queryScalar(); }
function emails($page) { return array_map(fn($n) => trim($n->nodeValue), iterator_to_array(xpath($page)->query('//table//a[starts-with(@href,"mailto:")]'))); }
function users(array $params) { return emails(request('/users/index?' . http_build_query($params))); }
function deleteForms($page) { return xpath($page)->query('//form[contains(@action,"/users/delete")]')->length; }
// ids in links are encrypted with a per-session key: take them from the Users page of the signed-in administrator
function viewPath($email) {
    $nodes = xpath(request('/users/index?' . http_build_query(['UsersSearch' => ['email' => $email]])))
        ->query('//tr[.//a[@href="mailto:' . $email . '"]]//a[contains(@href,"/users/view")]/@href');
    if ($nodes->length !== 1) throw new RuntimeException('Users row missing: ' . $email);
    return html_entity_decode($nodes->item(0)->nodeValue);
}
function deletePath($view) { return str_replace('/users/view', '/users/delete', $view); }

// fixture: two accounts waiting for the activation mail (same shape as the sign-up), one of them a merchant
$level0 = (int) $db->createCommand('SELECT id FROM privileges WHERE level=0 ORDER BY id LIMIT 1')->queryScalar();
$pending = static function ($name, $merchant) use ($db, $level0) {
    $db->createCommand()->insert('users', ['username' => $name, 'email' => $name . '@example.invalid', 'password' => password_hash('fixture-password-only', PASSWORD_BCRYPT),
        'first_name' => 'XkQpLmZrTbWvNa', 'last_name' => 'Fixture', 'oauth_provider' => 'SELF', 'oauth_uid' => $name,
        'authKey' => (string) random_int(1000000000000000, 9999999999999999), 'accessToken' => bin2hex(random_bytes(32)),
        'picture' => '/favicon.ico', 'privilege_id' => $level0, 'is_merchant' => $merchant, 'is_active' => 0])->execute();
    $id = (int) $db->getLastInsertID();
    $db->createCommand()->insert('member_profiles', ['user_id' => $id, 'approval_state' => app\models\MemberProfiles::APPROVAL_PENDING, 'requested_at' => time()])->execute();
    return $id;
};
$bot = $pending('pending-bot', 0);
$protected = $pending('pending-merchant', 1);
$db->createCommand()->insert('consent_events', ['user_id' => $bot, 'item' => 'statute', 'action' => 'given', 'source' => 'signup', 'created_at' => time()])->execute();
$consent = (int) $db->getLastInsertID();
$disabled = userId('runtime-disabled');

check(login('admin') === 302, 'administrator signs in');
$botView = viewPath('pending-bot@example.invalid'); $protectedView = viewPath('pending-merchant@example.invalid');
$disabledView = viewPath('disabled@example.invalid'); $userView = viewPath('user@example.invalid');

// members list and its counters: only confirmed email addresses
$members = emails(request('/association/members'));
check(in_array('user@example.invalid', $members, true), 'confirmed member is listed');
check(in_array('disabled@example.invalid', $members, true), 'account disabled by an administrator is still a member');
check(!in_array('pending-bot@example.invalid', $members, true) && !in_array('pending-merchant@example.invalid', $members, true), 'unconfirmed accounts are not members');
check((new app\models\search\MembersSearch())->search([])->query->andWhere(['u.id' => [$bot, $protected]])->count() == 0, 'member counters ignore unconfirmed accounts');

// Users: order of registration and confirmation filter
$recent = users(['sort' => '-id']);
check(($recent[0] ?? '') === 'pending-merchant@example.invalid', 'most recent first shows the newest account on top');
$oldest = users(['sort' => 'id']);
check(array_search('user@example.invalid', $oldest, true) < array_search('pending-bot@example.invalid', $oldest, true), 'oldest first keeps registration order');
$onlyPending = users(['UsersSearch' => ['confirmation' => 'pending']]);
sort($onlyPending);
check($onlyPending === ['pending-bot@example.invalid', 'pending-merchant@example.invalid'], 'filter shows only accounts waiting for confirmation');
$confirmed = users(['UsersSearch' => ['confirmation' => 'confirmed']]);
check(in_array('user@example.invalid', $confirmed, true) && in_array('disabled@example.invalid', $confirmed, true)
    && !in_array('pending-bot@example.invalid', $confirmed, true), 'confirmed filter excludes unconfirmed accounts only');
foreach (['authKey' => 'fixture-user', 'accessToken' => 'fixture-user', 'activationCode' => 'x'] as $field => $value) {
    $filtered = users(['UsersSearch' => [$field => $value]]);
    check(in_array('user@example.invalid', $filtered, true) && in_array('other@example.invalid', $filtered, true), 'credential column ' . $field . ' cannot be used as a filter');
}

// delete button only on unconfirmed accounts without linked records
check(deleteForms(request($botView)) === 1, 'unconfirmed account shows the delete form');
check(deleteForms(request($protectedView)) === 0, 'unconfirmed merchant has no delete form');
check(deleteForms(request($disabledView)) === 0 && deleteForms(request($userView)) === 0, 'confirmed accounts have no delete form');

// method and CSRF
$token = csrf(request($botView));
check(request(deletePath($botView))['status'] === 405, 'delete refuses GET');
check(request(deletePath($botView), [])['status'] === 400, 'delete requires the CSRF token');

// refused targets stay
$refused = request(deletePath($disabledView), ['_csrf' => $token]);
check($refused['status'] === 302 && userId('runtime-disabled') === $disabled, 'disabled but confirmed account is not deleted');
check(request(deletePath($protectedView), ['_csrf' => $token])['status'] === 302 && userId('pending-merchant') === $protected, 'unconfirmed merchant is not deleted');

// other roles cannot delete
$adminJar = $jar;
check(login('higher') === 302, 'higher role signs in');
$higherToken = csrf(request('/site/index'));
check(request(deletePath($botView), ['_csrf' => $higherToken])['status'] === 403 && userId('pending-bot') === $bot, 'only the administrator can delete');
check(login('user') === 302 && request(deletePath($botView), ['_csrf' => csrf(request('/site/index'))])['status'] === 403, 'members cannot delete');
$jar = $adminJar;

// the unconfirmed account goes, with its member profile; the consent history stays without the person
$deleted = request(deletePath($botView), ['_csrf' => $token]);
check($deleted['status'] === 302 && str_contains($deleted['headers'], 'sort=-id'), 'delete returns to the most recent users');
check(userId('pending-bot') === 0, 'unconfirmed account deleted');
check($db->createCommand('SELECT COUNT(*) FROM member_profiles WHERE user_id=:u', [':u' => $bot])->queryScalar() == 0, 'member profile deleted with the account');
check($db->createCommand('SELECT user_id FROM consent_events WHERE id=:id', [':id' => $consent])->queryScalar() === null, 'consent history kept without the person');
check(request(deletePath($botView), ['_csrf' => $token])['status'] === 404, 'deleting twice finds nothing');

// leave the shared runtime DB as other tests expect it
$db->createCommand()->delete('users', ['id' => $protected])->execute();
echo 'PASS ' . $checks . " SIP-048 pending account checks\n";
