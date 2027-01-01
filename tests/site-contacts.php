<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// Телефон, почта, адрес и соцсеть сайта: скрыть и вернуть через API, адрес без точки на карте, удаления нет.
// SITE_CONTACTS_TEST=local php tests/site-contacts.php
if (getenv('SITE_CONTACTS_TEST') !== 'local') { throw new RuntimeException('Set SITE_CONTACTS_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
use skeeks\cms\models\CmsSite;
use skeeks\cms\models\CmsUser;
$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
function refused($callback, $message, $says) {
    try { $callback(); } catch (Throwable $e) {
        check((get_class($e) === yii\base\Exception::class || $e instanceof yii\base\UserException) && mb_strpos($e->getMessage(), $says) !== false, $message.' — '.get_class($e).': '.$e->getMessage());
        return;
    }
    throw new RuntimeException('FAIL, not refused: '.$message);
}
$tx = Yii::$app->db->beginTransaction();
try {
    Yii::$app->user->setIdentity(CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1)));
    $siteId = (int)Yii::$app->skeeks->site->id;
    $tools = Yii::$app->cmsMcp->getTools();
    $call = static function (string $tool, array $arguments) use ($tools) { return $tools[$tool]->execute($arguments); };
    check(!array_filter(array_keys($tools), static function ($name) { return strpos($name, 'cms_site_') === 0 && strpos($name, 'delete') !== false; }), 'Удаления в API нет');
    $kinds = [
        'phone' => [['value' => '+7 921 000-11-22', 'name' => 'Проверка'], 'cmsSitePhones', 'cmsSitePhone'],
        'email' => [['value' => 'hidden-check@example.com'], 'cmsSiteEmails', 'cmsSiteEmail'],
        'address' => [['value' => 'Проверочная улица, 1'], 'cmsSiteAddresses', 'cmsSiteAddress'],
        'social' => [['social_type' => 'vk', 'url' => 'https://vk.com/hidden-check'], 'cmsSiteSocials', null],
    ];
    foreach ($kinds as $kind => [$data, $many, $one]) {
        $tool = "cms_site_$kind";
        foreach (['create', 'update', 'list'] as $action) {
            check(isset($tools["{$tool}_$action"]->getInputSchema()['properties']['is_active']), "$kind $action: is_active в схеме");
        }
        // Первым по порядку: одиночная связь сайта берёт первый показанный.
        $made = $call("{$tool}_create", $data + ['priority' => -1000]);
        $id = (int)$made['id'];
        $shown = static function () use ($siteId, $many) { return array_map('intval', array_column(CmsSite::findOne($siteId)->{$many}, 'id')); };
        $single = static function () use ($siteId, $one) { $first = $one ? CmsSite::findOne($siteId)->{$one} : null; return $first ? (int)$first->id : null; };
        check((int)$made['is_active'] === 1 && in_array($id, $shown(), true) && (!$one || $single() === $id), "$kind: новая запись показана");
        $all = $shown();
        foreach ([false, 0, 'false', '0'] as $value) {
            $hidden = $call("{$tool}_update", ['id' => $id, 'is_active' => $value]);
            check((int)$hidden['is_active'] === 0 && $shown() === array_values(array_diff($all, [$id])) && $single() !== $id, "$kind: скрыта значением ".var_export($value, true));
            $back = $call("{$tool}_update", ['id' => $id, 'attributes' => ['is_active' => true]]);
            check((int)$back['is_active'] === 1 && $shown() === $all, "$kind: возвращена на своё место");
        }
        $call("{$tool}_update", ['id' => $id, 'is_active' => false]);
        $call("{$tool}_update", ['id' => $id, 'priority' => -999]);
        $ids = static function (array $filter) use ($call, $tool) { return array_map('intval', array_column($call("{$tool}_list", $filter + ['limit' => 200])['items'], 'id')); };
        check(in_array($id, $ids([]), true) && in_array($id, $ids(['is_active' => false]), true) && !in_array($id, $ids(['is_active' => true]), true), "$kind: правка другого поля не показывает скрытое, список видит всё и отбирает");
        $row = array_values(array_filter($call("{$tool}_list", ['limit' => 200])['items'], static function ($row) use ($id) { return (int)$row['id'] === $id; }))[0];
        check((int)$row['is_active'] === 0, "$kind: признак в списке");
        refused(static function () use ($call, $tool, $id) { $call("{$tool}_update", ['id' => $id, 'is_active' => 'может быть']); }, "$kind: не да и не нет", 'validation failed');
        check((int)$call("{$tool}_create", array_merge($data, $kind === 'social' ? ['url' => 'https://vk.com/hidden-check-2'] : ['value' => ['phone' => '+7 921 000-11-23', 'email' => 'hidden-check-2@example.com', 'address' => 'Проверочная улица, 2'][$kind]], ['is_active' => false]))['is_active'] === 0, "$kind: создана скрытой");
    }

    // Адрес без точки: на сайте есть, на карте нет.
    $address = $call('cms_site_address_create', ['value' => 'Проверочная улица, 3']);
    check($address['latitude'] === null && $address['longitude'] === null, 'адрес без координат: '.json_encode($address, JSON_UNESCAPED_UNICODE));
    foreach ([['latitude' => 55.7], ['longitude' => 37.6]] as $half) {
        refused(static function () use ($call, $half) { $call('cms_site_address_create', ['value' => 'Проверочная улица, 4'] + $half); }, 'половина точки', 'Укажите обе координаты');
        refused(static function () use ($call, $half, $address) { $call('cms_site_address_update', ['id' => $address['id']] + $half); }, 'половина точки у готового', 'Укажите обе координаты');
    }
    refused(static function () use ($call) { $call('cms_site_address_create', ['value' => 'Проверочная улица, 5', 'latitude' => 0, 'longitude' => 0]); }, 'нулевая точка', 'Адрес указан некорректно');
    $point = $call('cms_site_address_update', ['id' => $address['id'], 'latitude' => 55.75, 'longitude' => 37.61]);
    check((float)$point['latitude'] === 55.75 && (float)$point['longitude'] === 37.61, 'точка добавлена');
    refused(static function () use ($call, $address) { $call('cms_site_address_update', ['id' => $address['id'], 'latitude' => null]); }, 'половина точки убрана', 'Укажите обе координаты');
    $point = $call('cms_site_address_update', ['id' => $address['id'], 'latitude' => null, 'longitude' => null]);
    check($point['latitude'] === null && $point['longitude'] === null, 'точка убрана');
    check(!isset($tools['cms_site_domain_update']->getInputSchema()['properties']['is_active']), 'домен не скрывают');
    // Режим работы: один вид у сайта, адреса и склада, непонятное не сохраняется
    $hours = [['day' => [1, 2], 'startHour' => 9, 'endHour' => 19]]; $kept = [['day' => ['1', '2'], 'startHour' => '09', 'startMinutes' => '00', 'endHour' => '19', 'endMinutes' => '00']];
    // Свой сайт: строку основного держали бы до конца, и соседние испытания встретились бы на ней.
    Yii::$app->db->createCommand()->insert('cms_site', ['name' => 'Проверка режима', 'is_active' => 0])->execute();
    $targets = ['cms_site_update' => ['id' => (int)Yii::$app->db->lastInsertID], 'cms_site_address_update' => ['id' => $address['id']]];
    if (isset($tools['shop_store_create'])) {
        $store = $call('shop_store_create', ['name' => 'Проверка', 'is_active' => true, 'is_supplier' => false, 'attributes' => ['address' => 'Проверочная улица, 6', 'is_sync_external' => false]]);
        check((int)$store['is_active'] === 1 && (int)$store['is_supplier'] === 0 && (int)$store['is_sync_external'] === 0 && $store['address'] === 'Проверочная улица, 6', 'склад: да и нет, адрес');
        foreach (['address', 'work_time', 'is_supplier'] as $name) { check(isset($tools['shop_store_update']->getInputSchema()['properties'][$name]['type']), "склад: $name в схеме"); }
        $targets['shop_store_update'] = ['id' => $store['id']];
    }
    foreach ($targets as $tool => $where) {
        check(strpos($tools[$tool]->getInputSchema()['properties']['work_time']['description'], 'startHour') !== false, "$tool: вид назван в схеме");
        check($call($tool, $where + ['work_time' => $hours])['work_time'] == $kept, "$tool: режим сохранён");
        refused(static function () use ($call, $tool, $where) { $call($tool, $where + ['work_time' => 'каждый день с 10 до 20']); }, "$tool: строка", 'startHour');
        refused(static function () use ($call, $tool, $where) { $call($tool, $where + ['attributes' => ['work_time' => [['days' => [1], 'from' => '10:00']]]]); }, "$tool: чужие поля", 'нет поля days');
        check(!$call($tool, $where + ['work_time' => null])['work_time'], "$tool: режим снят");
    }
    echo "OK: $checks checks\n";
} finally {
    $tx->rollBack();
}
