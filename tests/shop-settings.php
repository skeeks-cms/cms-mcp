<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// Settings of the shop, deliveries and ways of payment: who may, what is refused, keys never go in or out, all or nothing.
// SHOP_SETTINGS_TEST=local php tests/shop-settings.php ; deliberate faults — tests/shop-settings-faults.php
if (getenv('SHOP_SETTINGS_TEST') !== 'local') { throw new RuntimeException('Set SHOP_SETTINGS_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
if ($src = getenv('SHOP_SETTINGS_SRC')) { // a copy of src/ with a fault in it goes before the real one
    spl_autoload_register(static function ($class) use ($src) {
        $file = strpos($class, 'skeeks\\cms\\mcp\\') === 0 ? $src.'/'.str_replace('\\', '/', substr($class, 15)).'.php' : '';
        if ($file && is_file($file)) { require $file; }
    }, true, true);
}
use skeeks\cms\mcp\services\ShopHandlerSettings;
use skeeks\cms\models\CmsUser;
use skeeks\cms\shop\delivery\DeliveryHandler;
use skeeks\cms\shop\models\CmsSite;
use skeeks\cms\shop\models\ShopDelivery;
use skeeks\cms\shop\models\ShopPaySystem;
use skeeks\cms\shop\models\ShopSite;
use skeeks\cms\shop\paysystem\PaysystemHandler;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\NumberField;
use skeeks\yii2\form\fields\SelectField;

const SECRET = 'S3cr3t-Zx81';
const MAIL = 'orders@example.test';
$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
function refused($callback, string $message, array $says = []) {
    try { $callback(); } catch (Throwable $e) {
        check($e instanceof yii\base\UserException || $e instanceof yii\web\ForbiddenHttpException, $message.' — '.get_class($e).': '.$e->getMessage());
        foreach ($says as $part) { check(mb_strpos($e->getMessage(), $part) !== false, $message.' — «'.$part.'» in: '.$e->getMessage()); }
        foreach ([SECRET, 'example.test'] as $leak) { check(strpos($e->getMessage(), $leak) === false, $message.': the refusal repeats a value'); }
        return $e->getMessage();
    }
    throw new RuntimeException('FAIL, not refused: '.$message);
}
/** A service of another package: this package knows none of its fields. */
class TestPay extends PaysystemHandler {
    public $login = '';
    public $secret_key = '';
    public $gateway = 'https://pay.example/';
    public $note = '';
    public $mode = 'one';
    public $token_kind = '';
    public $is_receipt = false;
    public static function descriptorConfig() { return array_merge(parent::descriptorConfig(), ['name' => 'Проверочная касса']); }
    public function rules() { return array_merge(parent::rules(), [[['login', 'secret_key', 'gateway', 'note', 'mode', 'token_kind'], 'string'], [['is_receipt'], 'boolean']]); }
    public function attributeLabels() { return ['login' => 'Логин', 'secret_key' => 'Секретный ключ', 'mode' => 'Режим']; }
    public function attributeHints() { return ['secret_key' => 'Например '.SECRET]; }
    public function getConfigFormFields() { return ['main' => ['class' => FieldSet::class, 'fields' => ['login', 'secret_key', 'gateway', 'note', 'mode' => ['class' => SelectField::class, 'items' => ['one' => 'Одностадийная', 'two' => 'Двухстадийная']],
        'token_kind' => ['class' => SelectField::class, 'items' => [SECRET => SECRET]], 'is_receipt' => ['class' => BoolField::class]]]]; }
}
class TestDelivery extends DeliveryHandler {
    public $api_token = '';
    public $number = '';
    public $weight = 1000;
    public $code = '';
    public static function descriptorConfig() { return array_merge(parent::descriptorConfig(), ['name' => 'Проверочная служба']); }
    public function rules() { return array_merge(parent::rules(), [[['api_token', 'number'], 'required'], [['api_token', 'number', 'code'], 'string'], [['weight'], 'integer', 'min' => 1]]); }
    public function getConfigFormFields() { return ['api_token', 'number', 'weight' => ['class' => NumberField::class], 'code' => ['class' => NumberField::class]]; }
}
class TestLog extends yii\log\Target {
    public $lines = [];
    public $exportInterval = 1;
    public $logVars = [];
    public function export() { foreach ($this->messages as $m) { $this->lines[] = $m[2].' '.$m[1].' '.(is_string($m[0]) ? $m[0] : print_r($m[0], true)); } }
}
final class TestToken {
    public $client_id = 7;
    private $scopes;
    public function __construct(array $scopes) { $this->scopes = $scopes; }
    public function hasScope($scope) { return in_array($scope, $this->scopes, true); }
}
const READ = 'cms.shop.settings.read';
const WRITE = 'cms.shop.settings.write';

$db = Yii::$app->db;
$app = Yii::$app;
$app->set('cache', ['class' => yii\caching\ArrayCache::class]);
$log = new TestLog(['categories' => ['skeeks.cms.api.*', 'skeeks\\cms\\mcp\\*']]);
$app->log->targets['test'] = $log;
$app->shop->paysystemHandlers += ['testpay' => ['class' => TestPay::class]];
$app->shop->deliveryHandlers += ['testship' => ['class' => TestDelivery::class], 'testgone' => ['class' => 'no\\such\\Handler']];
$tx = $db->beginTransaction(yii\db\Transaction::READ_COMMITTED); // no locks of empty places: several tests may go at once
try {
    $add = static function (string $table, array $row) use ($db): int { $db->createCommand()->insert($table, $row)->execute(); return (int)$db->lastInsertID; };
    $newSite = static function (string $name) use ($add): CmsSite { return CmsSite::findOne($add('cms_site', ['name' => $name, 'is_active' => 1])); };
    $site = $newSite('Проверка'); $other = $newSite('Чужой');
    $app->skeeks->site = $site;
    $admin = CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1));
    $app->user->setIdentity($admin);
    $key = new TestToken([READ, WRITE]);
    $call = static function (string $tool, array $arguments = [], $token = null) use ($app, $key) { return $app->cmsMcp->executeTool($tool, $arguments, $token ?: $key, ['transport' => 'rest']); };
    $get = static function () use ($call) { return $call('shop_settings_get'); };
    $set = static function (array $arguments) use ($call) { return $call('shop_settings_update', $arguments); };
    $settings = static function (array $settings) use ($set) { return $set(['settings' => $settings]); };
    $rows = static function () use ($db, $site) {
        $all = [];
        foreach (['shop_site' => 'id', 'shop_delivery' => 'cms_site_id', 'shop_pay_system' => 'cms_site_id'] as $table => $column) { $all[$table] = $db->createCommand("SELECT * FROM $table WHERE $column={$site->id} ORDER BY id")->queryAll(); }
        $all['links'] = $db->createCommand("SELECT delivery_id, pay_system_id FROM shop_delivery2pay_system l JOIN shop_delivery d ON d.id=l.delivery_id WHERE d.cms_site_id={$site->id} ORDER BY 1, 2")->queryAll();
        return $all;
    };
    /** Refused, and the database is as it was; the same with dry_run. */
    $no = static function (array $arguments, string $message, array $says) use ($set, $rows) {
        $was = $rows();
        $one = refused(static function () use ($set, $arguments) { $set($arguments); }, $message, $says);
        check($rows() === $was, $message.': something has changed');
        $two = refused(static function () use ($set, $arguments) { $set($arguments + ['dry_run' => true]); }, $message.', a dry run');
        check($one === $two, $message.": a dry run answers otherwise\n$one\n$two");
    };

    // Reading a new site makes nothing.
    $first = $get();
    check(!$db->createCommand("SELECT COUNT(*) FROM shop_site WHERE id={$site->id}")->queryScalar(), 'Reading writes nothing');
    check($first['settings']['is_show_cart']['value'] === true && $first['settings']['order_required_fields']['value'] === ['phone'] && $first['settings']['product_default_sort']['value'] === '-popular', 'The defaults of a new site');
    check(count($first['settings']) === 15 && !array_filter($first['settings'], static function ($s) { return !$s['title'] || !$s['about']; }), 'Every setting is explained');
    check(count(preg_grep('~способа (оплаты|доставки)~u', $first['warnings'])) === 2, 'Warnings of an empty shop');

    // The typical shop: one call; a dry run answers the same.
    $typical = ['settings' => ['order_required_fields' => ['phone', 'first_name'], 'notify_emails' => [MAIL]], 'pay_systems' => [['name' => 'Оплата при получении', 'description' => 'Наличными или картой']],
        'deliveries' => [['name' => 'Самовывоз', 'handler' => 'pickup'], ['name' => 'Курьер', 'handler' => 'simple', 'price' => 300, 'pay_systems' => ['оплата при получении ']]]];
    $dry = $set($typical + ['dry_run' => true]);
    check(!$db->createCommand("SELECT COUNT(*) FROM shop_site WHERE id={$site->id}")->queryScalar() && !array_filter($rows()), 'A dry run saves nothing');
    $done = $set($typical);
    $plain = static function (array $answer) { unset($answer['saved'], $answer['message']); $answer = json_decode(json_encode($answer), true); foreach (['pay_systems', 'deliveries'] as $list) { foreach ($answer[$list] as &$item) { unset($item['id'], $item['admin_url']); foreach (isset($item['pay_systems']) ? array_keys($item['pay_systems']) : [] as $no) { unset($item['pay_systems'][$no]['id']); } } unset($item); }
        foreach ($answer['warnings'] as &$w) { $w = preg_replace('~ (id=\d+|\(новая\))~u', '', $w); } return $answer; };
    check($dry['saved'] === false && $done['saved'] === true && $plain($dry) == $plain($done), 'A dry run answers the same: '.json_encode([$plain($dry), $plain($done)], JSON_UNESCAPED_UNICODE));
    check($dry['deliveries'][0]['id'] === null && $dry['deliveries'][1]['pay_systems'][0]['id'] === null, 'Numbers of a dry run are not given');
    $pay = $done['pay_systems'][0]['id']; [$pickup, $courier] = array_column($done['deliveries'], 'id');
    check(ShopDelivery::findOne($courier)->price == 300 && $rows()['links'] === [['delivery_id' => (string)$courier, 'pay_system_id' => (string)$pay]] || $rows()['links'] == [['delivery_id' => $courier, 'pay_system_id' => $pay]], 'The courier and its payment');
    check(array_column($get()['deliveries'], 'id') === [$pickup, $courier] && $get()['deliveries'][0]['pay_systems_about'] === 'все включённые', 'The order of the call; no link — every payment');
    check($done['settings']->notify_emails['to'] === [MAIL], 'The answer gives the addresses');
    check((bool)preg_grep('~забирать неоткуда~u', $done['warnings']), 'Nowhere to take the goods from');
    $point = $add('shop_store', ['cms_site_id' => $site->id, 'name' => 'Точка', 'is_active' => 1]);
    check((bool)preg_grep('~забирать неоткуда.+shop_store_update~u', $get()['warnings']), 'A point without an address is not a place to take the goods from');
    $db->createCommand()->update('shop_store', ['address' => 'Проверочная улица, 7'], ['cms_site_id' => $site->id, 'name' => 'Точка'])->execute();
    check(!preg_grep('~забирать неоткуда~u', $get()['warnings']), 'And now there is');
    $no($typical, 'A repeated call makes no twins', ['уже есть, id='.$pay]);

    // Only what is passed changes; the memory of the site is renewed.
    check($site->shopSite->order_min_price == 0, 'The site remembers its settings');
    $was = $rows()['shop_site'][0];
    $answer = $settings(['order_min_price' => 1500.5]);
    check((array)$answer['settings'] == ['order_min_price' => ['from' => 0.0, 'to' => 1500.5]], 'What it was and what it is');
    $now = $rows()['shop_site'][0];
    check(array_keys(array_diff_assoc($now, $was)) === ['order_min_price'], 'One column');
    check((float)CmsSite::findOne($site->id)->shopSite->order_min_price === 1500.5 && (float)$site->shopSite->order_min_price === 1500.5, 'The next page sees it');
    $settings(['is_show_cart' => false]);
    $set(['settings' => ['is_show_cart' => true], 'dry_run' => true]);
    check((int)CmsSite::findOne($site->id)->shopSite->is_show_cart === 0, 'A dry run leaves nothing in the memory');
    // Another request remembers the settings before the end of the transaction; another person changes a neighbouring setting meanwhile.
    $remember = static function () use ($site) { CmsSite::findOne($site->id)->shopSite; };
    yii\base\Event::on(ShopPaySystem::class, ShopPaySystem::EVENT_AFTER_UPDATE, $remember);
    $set(['settings' => ['is_show_cart' => true], 'pay_systems' => [['id' => $pay, 'priority' => 11]], 'dry_run' => true]);
    yii\base\Event::off(ShopPaySystem::class, ShopPaySystem::EVENT_AFTER_UPDATE, $remember);
    check((int)CmsSite::findOne($site->id)->shopSite->is_show_cart === 0, 'Nothing unsaved is remembered');
    $meanwhile = static function () use ($db, $site) { $db->createCommand()->update('shop_site', ['order_min_price' => 42], ['id' => $site->id])->execute(); };
    yii\base\Event::on(ShopSite::class, ShopSite::EVENT_BEFORE_VALIDATE, $meanwhile);
    $settings(['is_show_prices' => true]);
    yii\base\Event::off(ShopSite::class, ShopSite::EVENT_BEFORE_VALIDATE, $meanwhile);
    check((float)$rows()['shop_site'][0]['order_min_price'] === 42.0, 'A neighbouring setting is not written over');
    check($get()['warnings'] === ['Корзина выключена (is_show_cart): заказать на сайте нельзя.'], 'No cart — one warning');

    // Every setting there and back.
    $mine = $add('cms_content_property', ['cms_site_id' => $site->id, 'code' => 'ssmine', 'name' => 'Мой', 'property_type' => 'S']);
    $common = $add('cms_content_property', ['cms_site_id' => null, 'code' => 'sscommon', 'name' => 'Общий', 'property_type' => 'S']);
    $alien = $add('cms_content_property', ['cms_site_id' => $other->id, 'code' => 'ssalien', 'name' => 'Чужой', 'property_type' => 'S']);
    foreach (['is_show_cart', 'is_show_prices', 'is_show_prices_only_quantity', 'is_show_product_no_price', 'is_show_button_no_price', 'is_show_product_no_quantity', 'is_show_quantity_product'] as $name) {
        foreach ([[false, 0], [true, 1], ['0', 0], ['true', 1]] as [$value, $stored]) {
            $settings([$name => $value]);
            check((int)$rows()['shop_site'][0][$name] === $stored && $get()['settings'][$name]['value'] === (bool)$stored, $name);
        }
        $no(['settings' => [$name => 'да']], $name.' is not a word', [$name, 'true или false']);
    }
    foreach (['is_show_product_only_quantity' => [2, 0, 1], 'product_default_sort' => ['name', '-new', '-price', 'price', '-popular'], 'order_required_fields' => [['email'], ['phone', 'email', 'first_name', 'last_name']],
        'order_min_price' => [0, 99.99], 'notify_emails' => [[], [MAIL, 'two@example.test']]] as $name => $values) {
        foreach ($values as $value) { $settings([$name => $value]); check($get()['settings'][$name]['value'] == $value, $name); }
    }
    $settings(['show_filter_property_ids' => ['ssmine', $common], 'open_filter_property_ids' => ['sscommon']]);
    check(array_column($get()['settings']['show_filter_property_ids']['value'], 'code') === ['ssmine', 'sscommon'] && $rows()['shop_site'][0]['show_filter_property_ids'] === "$mine,$common", 'Filters by a code and a number');
    $settings(['show_filter_property_ids' => []]);
    check($get()['settings']['show_filter_property_ids']['value'] === [] && $get()['settings']['open_filter_property_ids']['value'][0]['id'] === $common, 'Cleared, the other one stays');
    foreach ([[['is_show_product_only_quantity' => 3], ['допустимо 0 (все товары)']], [['is_show_product_only_quantity' => 1.5], ['допустимо']], [['product_default_sort' => 'цена'], ['-popular']], [['order_required_fields' => []], ['хотя бы одно']], [['order_required_fields' => ['phone', 'inn']], ['хотя бы одно']],
        [['order_min_price' => -1], ['число от 0']], [['order_min_price' => '1e5'], ['число от 0']], [['order_min_price' => 1.234], ['двух знаков']], [['notify_emails' => [MAIL, 'broken example.test']], ['адрес №2']], [['notify_emails' => 5], ['список адресов']],
        [['show_filter_property_ids' => [$alien]], ['№1', 'cms_content_property_list']], [['open_filter_property_ids' => ['ssalien']], ['№1']], [['show_filter_property_ids' => 'ssmine'], ['список']], [['is_receiver' => 1], ['is_receiver', 'Есть: is_show_cart']], [['is_show_cart' => false, SECRET.' x' => 1], ['Нет такой настройки']]] as [$bad, $says]) {
        $no(['settings' => $bad], 'A wrong value of '.key($bad), $says);
    }
    // An old empty setting that would not pass today does not stand in the way of the others.
    $db->createCommand()->update('shop_site', ['order_required_fields' => ''], ['id' => $site->id])->execute();
    $settings(['is_show_cart' => true]);
    check($rows()['shop_site'][0]['order_required_fields'] === '', 'And stays as it is');
    $settings(['order_required_fields' => ['phone']]);

    // The section of the catalog.
    $tree = static function (int $siteId, ?int $type) use ($add, $db): int { $id = $add('cms_tree', ['cms_site_id' => $siteId, 'name' => 'Каталог', 'level' => 0, 'active' => 'Y', 'tree_type_id' => $type, 'priority' => 1, 'seo_h1' => '']); $db->createCommand()->update('cms_tree', ['pids' => (string)$id], ['id' => $id])->execute(); return $id; };
    $type = $app->shop->contentProducts ? (int)$app->shop->contentProducts->cms_tree_type_id : 0;
    check($type > 0, 'The stand has the type of a catalog section');
    $foreign = $tree((int)$other->id, $type);
    $bare = $tree((int)$site->id, null);
    $no(['settings' => ['catalog_cms_tree_id' => $bare]], 'No catalog section yet', ['Сначала создайте его']);
    $own = $tree((int)$site->id, $type);
    $no(['settings' => ['catalog_cms_tree_id' => $foreign]], 'A section of another site', ['на этом сайте нет такого раздела']);
    $settings(['catalog_cms_tree_id' => $own]);
    check($get()['settings']['catalog_cms_tree_id']['value'] === $own, 'The own section');
    $settings(['catalog_cms_tree_id' => null]);
    check($get()['settings']['catalog_cms_tree_id']['value'] === null, 'And back');

    // Who may.
    $worker = $add('cms_user', ['auth_key' => bin2hex(random_bytes(16)), 'cms_site_id' => $site->id, 'first_name' => 'Анна', 'is_active' => 1]);
    $auth = $app->authManager; $role = $auth->createRole('ss-test-'.getmypid()); $auth->add($role); $auth->addChild($role, $auth->getPermission(skeeks\cms\rbac\CmsManager::PERMISSION_ADMIN_ACCESS)); $auth->assign($role, $worker);
    $app->user->setIdentity(CmsUser::findOne($worker));
    check($app->cmsMcp->canExecuteTool($app->cmsMcp->getTool('shop_settings_get')), 'An employee with access to administration');
    refused($get, 'But not the administrator', ['только администратор']);
    $no(['settings' => ['is_show_cart' => false]], 'The same for writing', ['только администратор']);
    $app->user->setIdentity($admin);
    $names = static function ($token) use ($app) { return array_values(preg_grep('~^shop_settings~', array_column($app->cmsMcp->getAuthorizedToolSchemas($token), 'name'))); };
    check($names($key) === ['shop_settings_get', 'shop_settings_update'] && $names(new TestToken([READ])) === ['shop_settings_get'] && $names(new TestToken(['cms.settings.read', 'cms.settings.write', 'cms.shop.store.write', 'cms.shop.order.write'])) === [], 'A key sees only what it was given');
    refused(static function () use ($call) { $call('shop_settings_update', ['settings' => ['is_show_cart' => false]], new TestToken([READ, 'cms.settings.write'])); }, 'A key without the right', ['Missing OAuth scope: '.WRITE]);
    refused(static function () use ($call, $other) { $call('shop_settings_get', ['cms_site_id' => $other->id]); }, 'Another site', ['Для другого сайта обратитесь по его адресу']);
    $no(['cms_site_id' => $other->id, 'settings' => ['is_show_cart' => false]], 'Another site for writing', ['по его адресу']);
    check($call('shop_settings_get', ['cms_site_id' => $site->id])['cms_site_id'] === (int)$site->id, 'The own number is no trouble');
    $alienPay = $add('shop_pay_system', ['cms_site_id' => $other->id, 'name' => 'Чужая оплата', 'is_active' => 1, 'priority' => 1]);
    $alienDelivery = $add('shop_delivery', ['cms_site_id' => $other->id, 'name' => 'Чужая доставка', 'is_active' => 1, 'price' => 0, 'currency_code' => 'RUB', 'priority' => 1]);
    $no(['pay_systems' => [['id' => $alienPay, 'name' => 'Моя']]], 'A payment of another site', ['нет способа с таким id']);
    $no(['deliveries' => [['id' => $alienDelivery, 'price' => 1]]], 'A delivery of another site', ['нет способа с таким id']);
    $no(['deliveries' => [['id' => $courier, 'pay_systems' => [$alienPay]]]], 'A link to another site', ['№1 из списка на этом сайте нет']);
    check(strpos(json_encode($get(), JSON_UNESCAPED_UNICODE), 'Чужая') === false, 'And nothing of it is shown');

    // Keys.
    $no(['pay_systems' => [['name' => 'Касса', 'handler' => 'testpay']]], 'No keys — not switched on', ['нельзя включить', '«Логин», «Секретный ключ»', 'is_active: false']);
    $made = $set(['pay_systems' => [['name' => 'Касса', 'handler' => 'testpay', 'is_active' => false, 'handler_settings' => ['mode' => 'two', 'is_receipt' => true]]]])['pay_systems'][0];
    $cash = $made['id'];
    check((array)$made['handler_settings'] === ['mode' => 'two', 'is_receipt' => true] && $made['ready'] === false && array_keys((array)$made['keys']) === ['login', 'secret_key', 'gateway', 'note', 'token_kind'], 'Known kinds are open, all the rest are closed');
    check(array_column((array)$made['keys'], 'state', null) === ['не заполнено', 'не заполнено', 'заполнено', 'не заполнено', 'не заполнено'], 'Only filled or not');
    $no(['pay_systems' => [['id' => $cash, 'is_active' => true]]], 'Switching on without keys', ['нельзя включить', 'Магазин, способы оплаты']);
    foreach (['login', 'secret_key', 'gateway', 'note', 'token_kind'] as $name) { $no(['pay_systems' => [['id' => $cash, 'handler_settings' => ['is_receipt' => false, $name => SECRET]]]], 'A key in '.$name, ['Ключи и пароли через API не принимаются', $name]); }
    foreach (['component_config' => ['secret_key' => SECRET], 'secret_key' => SECRET, 'password' => SECRET] as $name => $value) { $no(['pay_systems' => [['id' => $cash, $name => $value]]], 'A key as '.$name, ['ключи и пароли через API не принимаются']); }
    $no(['pay_systems' => [['id' => $cash, 'handler_settings' => ['api_password' => SECRET]]]], 'A key nobody knows', ['Ключи и пароли']);
    $no(['pay_systems' => [['id' => $cash, 'handler_settings' => ['colour' => SECRET]]]], 'A setting nobody knows', ['нет настройки colour', 'Есть: mode, is_receipt']);
    $no(['pay_systems' => [['id' => $cash, 'handler_settings' => ['mode' => 'three']]]], 'A choice out of the list', ['допустимо one, two']);
    $no(['pay_systems' => [['id' => $cash, 'handler_settings' => ['is_receipt' => 'x']]]], 'Yes or no', ['true или false']);

    // The administrator fills the keys in: exactly what the form saves.
    $form = ShopPaySystem::findOne($cash); $handler = $form->handler;
    check($handler->mode === 'two' && $handler->is_receipt == 1, 'The form sees what the API has set');
    $handler->login = 'shop'; $handler->secret_key = SECRET; $handler->token_kind = SECRET; $form->component_config = $handler->toArray(); check($form->save(), 'The form is saved');
    $on = $set(['pay_systems' => [['id' => $cash, 'is_active' => true, 'handler_settings' => ['mode' => 'one']]]])['pay_systems'][0];
    check($on['is_active'] && $on['ready'] && ((array)$on['keys'])['secret_key']['state'] === 'заполнено', 'Now it is switched on');
    $kept = ShopPaySystem::findOne($cash)->handler;
    check($kept->secret_key === SECRET && $kept->login === 'shop' && $kept->mode === 'one' && $kept->is_receipt == 1, 'The keys are in their place');
    check(strpos(json_encode([$get(), $on], JSON_UNESCAPED_UNICODE), SECRET) === false, 'And are not given');
    check(strpos(json_encode($app->cmsMcp->getAuthorizedToolSchemas($key), JSON_UNESCAPED_UNICODE), SECRET) === false, 'Nor by the schemas');
    $no(['pay_systems' => [['id' => $cash, 'handler' => null]]], 'A change of the handler would lose the keys', ['ключи', 'Создайте новый способ']);
    $no(['pay_systems' => [['id' => $cash, 'handler' => 'nosuch']]], 'An unknown handler', ['допустимо', 'testpay', 'null']);

    // Nested settings as the form of a delivery saves them: the record inside the settings, keys and all.
    $ship = $set(['deliveries' => [['name' => 'Служба', 'handler' => 'testship', 'is_active' => false, 'handler_settings' => ['weight' => 500]]]])['deliveries'][0]['id'];
    $no(['deliveries' => [['id' => $ship, 'is_active' => true]]], 'A delivery without its key', ['нельзя включить']);
    $no(['deliveries' => [['id' => $ship, 'handler_settings' => ['weight' => 0]]]], 'The rules of the handler itself', ['Проверочная служба', 'weight']);
    $no(['deliveries' => [['id' => $ship, 'handler_settings' => ['weight' => '<b>5</b>']]]], 'No tags', ['без тегов']);
    $no(['deliveries' => [['id' => $ship, 'handler_settings' => ['code' => 7]]]], 'A number may be a key too', ['Ключи и пароли']);
    $form = ShopDelivery::findOne($ship); $handler = $form->handler; $handler->api_token = SECRET; $form->component_config = $handler->toArray(); $form->save();
    $no(['deliveries' => [['id' => $ship, 'is_active' => true]]], 'The handler itself requires one more', ['«number»']);
    $form = ShopDelivery::findOne($ship); $handler = $form->handler; $handler->number = '12'; $form->component_config = $handler->toArray(); $form->save(); $form = ShopDelivery::findOne($ship); $form->component_config = $form->handler->toArray(); $form->save();
    check(strpos((string)$db->createCommand("SELECT component_config FROM shop_delivery WHERE id=$ship")->queryScalar(), SECRET) !== false, 'The key is in the database');
    $on = $set(['deliveries' => [['id' => $ship, 'is_active' => true, 'handler_settings' => ['weight' => 700]]]]);
    check(ShopDelivery::findOne($ship)->handler->api_token === SECRET && (int)ShopDelivery::findOne($ship)->handler->weight === 700, 'The key stays, the weight is new');
    check(strpos(json_encode([$get(), $on], JSON_UNESCAPED_UNICODE), SECRET) === false, 'Nothing from the depth');

    // A handler that is gone.
    $db->createCommand()->update('shop_delivery', ['component' => 'testgone'], ['id' => $pickup])->execute();
    $gone = $get()['deliveries'][0];
    check($gone['ready'] === false && strpos($gone['problem'], 'не установлен') !== false && preg_grep("~id=$pickup включена, но её обработчик~u", $get()['warnings']), 'A handler that is gone is named');
    $set(['deliveries' => [['id' => $pickup, 'is_active' => false]]]);
    $no(['deliveries' => [['id' => $pickup, 'is_active' => true]]], 'And is not switched on', ['не установлен']);
    $set(['deliveries' => [['id' => $pickup, 'handler' => 'pickup', 'is_active' => true, 'handler_settings' => ['is_check_default' => false]]]]);
    check((int)ShopDelivery::findOne($pickup)->handler->is_check_default === 0, 'Changed for another');

    // Deliveries and payments: the rest of the fields.
    $same = $set(['deliveries' => [['id' => $courier, 'price' => '300.00', 'name' => 'Курьер', 'pay_systems' => [$pay]]]]);
    check($same['deliveries'][0]['action'] === 'unchanged', 'Nothing new — nothing is written');
    $set(['deliveries' => [['id' => $courier, 'price' => 0, 'free_price_from' => 3000, 'priority' => 1, 'description' => '<b>Завтра</b><script>alert(1)</script><img src=x onerror=alert(1)>', 'pay_systems' => [$pay, 'касса']]]]);
    $data = $get()['deliveries'][0];
    check($data['id'] === $courier && $data['price'] === 0.0 && $data['free_price_from'] === 3000.0 && array_column($data['pay_systems'], 'id') === [$pay, $cash], 'Changed and moved up');
    check(strpos($data['description'], '<b>Завтра</b>') === 0 && !preg_match('~script|onerror~', $data['description']), 'No scripts on the page of the order: '.$data['description']);
    $set(['pay_systems' => [['id' => $cash, 'is_active' => false]]]);
    check(array_column($get()['deliveries'][0]['pay_systems'], 'is_active') === [true, false], 'The link to a switched off one stays');
    $set(['deliveries' => [['id' => $courier, 'pay_systems' => [$cash]]]]);
    check((bool)preg_grep("~id=$courier: все способы оплаты~u", $get()['warnings']), 'Nothing left to pay with');
    $set(['deliveries' => [['id' => $courier, 'pay_systems' => []]]]);
    check($get()['deliveries'][0]['pay_systems'] === [] && $rows()['links'] === [], 'Any payment again');
    $no(['deliveries' => [['id' => $courier, 'pay_systems' => [$cash]]]], 'No new link to a switched off one: the form would drop it', ['выключен', 'Сначала включите']);
    foreach ([[['pay_systems' => [['description' => 'без имени']]], ['нужно название']], [['pay_systems' => [['name' => ' ']]], ['до 255']], [['pay_systems' => [['name' => '<i>x</i>']]], ['без тегов']], [['pay_systems' => [['id' => $cash, 'name' => 'ОПЛАТА при получении']]], ['уже есть']],
        [['deliveries' => [['id' => $courier, 'price' => -5]]], ['price', 'от 0']], [['deliveries' => [['id' => $courier, 'currency_code' => 'XXX']]], ['RUB']], [['deliveries' => [['id' => $courier, 'priority' => 1.5]]], ['целое число']], [['deliveries' => [['id' => $courier, 'is_active' => 'нет']]], ['true или false']],
        [['deliveries' => [['id' => $courier, 'delete' => true]]], ['нет поля delete', 'Удаления нет']], [['deliveries' => ['name' => 'x']], ['список объектов']], [['settings' => ['is_show_cart']], ['объект']], [['config' => 1], ['Нет параметра config']], [[], ['Нечего менять']], [['deliveries' => [['id' => $courier, 'pay_systems' => 'x']]], ['список id']]] as [$bad, $says]) {
        $no($bad, 'Refused: '.json_encode($bad, JSON_UNESCAPED_UNICODE), $says);
    }
    $was = $rows();
    refused(static function () use ($set) { $set(['settings' => ['is_show_cart' => false], 'dry_run' => 'да']); }, 'Not a dry run and not a real one', ['dry_run']);
    // All or nothing: the last row is wrong.
    $no(['settings' => ['is_show_cart' => false, 'order_min_price' => 7], 'pay_systems' => [['name' => 'Новая'], ['id' => $pay, 'name' => 'Другая']], 'deliveries' => [['id' => $courier, 'price' => 9], ['name' => 'Ещё', 'price' => 'x']]], 'The last of many', ['deliveries[1].price']);
    check((int)CmsSite::findOne($site->id)->shopSite->is_show_cart === 1, 'And the memory is as it was');

    // A failure of the database carries the whole row, keys included.
    $broken = static function () { throw new yii\db\Exception('SQL: UPDATE shop_pay_system SET component_config='.SECRET.' '.MAIL); };
    yii\base\Event::on(ShopPaySystem::class, ShopPaySystem::EVENT_AFTER_UPDATE, $broken);
    $no(['settings' => ['is_show_cart' => false], 'pay_systems' => [['id' => $cash, 'priority' => 77]]], 'A failure', ['внутренняя ошибка', 'Ничего не изменено']);
    yii\base\Event::off(ShopPaySystem::class, ShopPaySystem::EVENT_AFTER_UPDATE, $broken);

    // Handlers installed here: no field that may be a key is open.
    foreach (['paysystemHandlers', 'deliveryHandlers'] as $catalog) {
        foreach ($app->shop->{$catalog} as $id => $config) {
            $handler = new ShopHandlerSettings($app->shop->{$catalog}, (string)$id);
            foreach (array_keys($handler->describe()) as $name) { check(!preg_match('~pass|secret|key|login|username|account|secure|ikn|cert|url~i', $name), "$id.$name must be closed"); }
        }
    }
    $lines = implode("\n", $log->lines);
    check(count($log->lines) > 200 && strpos($lines, 'shop_settings_update') !== false && strpos($lines, 'внутренняя ошибка') !== false, 'The log of calls is written');
    foreach ([SECRET, 'example.test'] as $leak) { check(strpos($lines, $leak) === false, 'The log knows '.$leak); }
    echo "OK: $checks checks\n";
} finally {
    $tx->rollBack();
}
