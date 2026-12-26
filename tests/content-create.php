<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// cms_content_create, cms_content_update: a kind of content with its fields and records, made by the tools alone.
// CONTENT_CREATE_TEST=local php tests/content-create.php
if (getenv('CONTENT_CREATE_TEST') !== 'local') { throw new RuntimeException('Set CONTENT_CREATE_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
use skeeks\cms\mcp\services\PageTemplates;
use skeeks\cms\models\CmsContent;
use skeeks\cms\models\CmsContentType;
use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;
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
    $admin = CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1));
    Yii::$app->user->setIdentity($admin);
    $tools = Yii::$app->cmsMcp->getTools();
    check($tools['cms_content_create']->getRequiredScope() === 'cms.content.write' && $tools['cms_content_update']->getRequiredScope() === 'cms.content.write', 'No new scope');
    $call = static function (string $tool, array $arguments) use ($tools) { return $tools[$tool]->execute($arguments); };

    $code = 'test-dealers';
    $made = $call('cms_content_create', ['name' => ' Дилеры ', 'code' => $code, 'name_one' => 'Дилер', 'is_visible' => true, 'is_have_page' => true]);
    $site = Yii::$app->skeeks->site;
    check($made['name'] === 'Дилеры' && $made['name_one'] === 'Дилер' && $made['name_meny'] === 'Дилеры' && (int)$made['is_visible'] === 1 && (int)$made['is_have_page'] === 1 && (int)$made['is_active'] === 1 && $made['content_type'] === null, 'A kind of content');
    if ((new PageTemplates())->exists('default', (int)$site->id, PageTemplates::ELEMENT) === true) {
        check($made['view_file'] === 'default' && count($made['warnings']) === 1, 'The theme has no template of this name: the common one, so that pages open');
        refused(function () use ($call, $made) { $call('cms_content_update', ['id' => $made['id'], 'view_file' => 'no-such-template']); }, 'A template that is not there', 'no-such-template');
    } else {
        echo "SKIP: the theme has no default template of a record\n";
    }
    check((int)$made['created_by'] === (int)$admin->id, 'Its author');

    // The menu of the administration is made of these very rows.
    $menu = CmsContent::find()->andWhere(['content_type' => null, 'is_visible' => 1])->select('id')->column();
    check(in_array((string)$made['id'], array_map('strval', $menu), true), 'It is in the menu of the administration');

    refused(function () use ($call, $code) { $call('cms_content_create', ['name' => 'Ещё', 'code' => $code]); }, 'The same request again makes no second one', 'уже есть');
    refused(function () use ($call) { $call('cms_content_create', ['name' => 'Ещё', 'code' => 'TEST-DEALERS']); }, 'The code differs by the case only', 'уже есть');
    refused(function () use ($call) { $call('cms_content_create', ['name' => 'Без кода']); }, 'No code', 'code');
    refused(function () use ($call) { $call('cms_content_create', ['name' => '  ', 'code' => 'test-x']); }, 'An empty name', 'name');
    refused(function () use ($call) { $call('cms_content_create', ['name' => 'Дилеры', 'code' => 'дилеры']); }, 'A code in Russian letters', 'code');
    refused(function () use ($call) { $call('cms_content_create', ['name' => 'X', 'code' => 'test-x', 'content_type' => 'no-such-group']); }, 'A group that is not there', 'no-such-group');
    refused(function () use ($call) { $call('cms_content_create', ['name' => 'X', 'code' => 'test-x', 'base_role' => 'products']); }, 'Not given by the API', 'base_role');
    refused(function () use ($call) { $call('cms_content_create', ['name' => 'X', 'code' => 'test-x', 'is_visible' => 'maybe']); }, 'Neither yes nor no', 'is_visible');
    check(!CmsContent::find()->andWhere(['code' => 'test-x'])->exists(), 'Refusals make nothing');

    $list = $call('cms_content_create', ['name' => 'Города', 'code' => 'test-cities', 'is_have_page' => false, 'is_visible' => false]);
    check((int)$list['is_have_page'] === 0 && (int)$list['is_visible'] === 0 && !$list['view_file'] && empty($list['warnings']), 'A directory without pages needs no template');

    $changed = $call('cms_content_update', ['id' => $made['id'], 'name' => 'Наши дилеры', 'is_visible' => false]);
    check($changed['name'] === 'Наши дилеры' && (int)$changed['is_visible'] === 0 && $changed['code'] === $code && (int)$changed['is_have_page'] === 1 && $changed['name_one'] === 'Дилер', 'Only what is passed is changed');
    if ($type = CmsContentType::find()->one()) {
        check($call('cms_content_update', ['id' => $made['id'], 'content_type' => $type->code])['content_type'] === $type->code, 'Into a group of the menu');
        check($call('cms_content_update', ['id' => $made['id'], 'content_type' => null])['content_type'] === null, 'And out of it');
    }
    refused(function () use ($call, $made) { $call('cms_content_update', ['id' => $made['id']]); }, 'Nothing to change', 'ни одного');
    refused(function () use ($call, $made) { $call('cms_content_update', ['id' => $made['id'], 'code' => 'test-cities']); }, 'A code of another one', 'уже есть');

    // Fields and records by the tools that were there.
    $text = 'skeeks\\cms\\relatedProperties\\propertyTypes\\PropertyTypeText';
    foreach (['city' => 'Город', 'address' => 'Адрес', 'phone' => 'Телефон'] as $field => $name) {
        check($call('cms_content_property_create', ['name' => $name, 'code' => 'test_'.$field, 'component' => $text, 'content_ids' => [$made['id']]])['content_ids'] === [(int)$made['id']], 'A field: '.$name);
    }
    $record = $call('cms_content_element_create', ['content_id' => $made['id'], 'name' => 'ООО «Камень»', 'publish' => true, 'properties' => ['test_city' => 'Казань', 'test_address' => 'ул. Баумана, 1']]);
    check($record['published'] && $record['properties']['test_city'] === 'Казань' && $record['url'], 'A record with its fields');
    check($call('cms_content_element_list', ['content_id' => $made['id']])['total'] === 1, 'It is in the list');

    $plain = null;
    foreach (CmsUser::find()->andWhere(['is_active' => 1])->limit(300)->each() as $user) {
        if (!Yii::$app->authManager->checkAccess($user->id, CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) { $plain = $user; break; }
    }
    check($plain, 'The stand has a user who is not an administrator');
    Yii::$app->user->setIdentity($plain);
    refused(function () use ($call) { $call('cms_content_create', ['name' => 'X', 'code' => 'test-x']); }, 'Not an administrator', 'администратор');
    refused(function () use ($call, $made) { $call('cms_content_update', ['id' => $made['id'], 'name' => 'X']); }, 'Not an administrator, a change', 'администратор');
    echo "OK, {$checks} checks\n";
} finally {
    $tx->rollBack();
}
