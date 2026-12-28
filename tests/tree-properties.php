<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// cms_tree_type_property_*: дополнительные поля разделов и варианты списка только инструментами.
// TREE_PROPERTIES_TEST=local php tests/tree-properties.php
if (getenv('TREE_PROPERTIES_TEST') !== 'local') { throw new RuntimeException('Set TREE_PROPERTIES_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsTreeType;
use skeeks\cms\models\CmsTreeTypeProperty;
use skeeks\cms\models\CmsTreeTypePropertyEnum;
use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\relatedProperties\propertyTypes\PropertyTypeBool;
use skeeks\cms\relatedProperties\propertyTypes\PropertyTypeList;
use skeeks\cms\relatedProperties\propertyTypes\PropertyTypeText;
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
    $call = static function (string $tool, array $arguments) use ($tools) { return $tools[$tool]->execute($arguments); };
    foreach (['get' => 'read', 'create' => 'write', 'update' => 'write', 'enum_list' => 'read', 'enum_get' => 'read', 'enum_create' => 'write', 'enum_create_batch' => 'write', 'enum_update' => 'write'] as $name => $scope) {
        check(isset($tools["cms_tree_type_property_$name"]) && $tools["cms_tree_type_property_$name"]->getRequiredScope() === "cms.tree.$scope", $name);
    }
    check(!array_filter(array_keys($tools), static function ($name) { return strpos($name, 'cms_tree_type_property') === 0 && strpos($name, 'delete') !== false; }), 'No delete tools');

    $tree = CmsTree::find()->andWhere(['cms_site_id' => Yii::$app->skeeks->site->id])->andWhere(['>', 'level', 0])->andWhere(['not', ['tree_type_id' => null]])->orderBy(['id' => SORT_ASC])->one();
    $type = (int)$tree->tree_type_id;
    $second = (int)CmsTreeType::find()->select('id')->andWhere(['!=', 'id', $type])->orderBy(['id' => SORT_ASC])->scalar();
    $code = 'test_short_'.mt_rand(1000, 9999);
    $made = $call('cms_tree_type_property_create', ['name' => 'Короткое имя', 'code' => $code, 'component' => PropertyTypeText::class, 'tree_type_ids' => [$type], 'hint' => 'Для меню', 'is_active' => true]);
    check($made['property_type'] === 'S' && (int)$made['is_multiple'] === 0 && $made['tree_type_ids'] === [$type] && (int)$made['is_active'] === 1 && (int)$made['priority'] === 500 && $made['hint'] === 'Для меню', json_encode($made, JSON_UNESCAPED_UNICODE));
    check(in_array($made['id'], array_column($call('cms_tree_type_property_list', ['tree_type_id' => $type])['items'], 'id')), 'в списке типа');
    check(!in_array($made['id'], array_column($call('cms_tree_type_property_list', ['tree_type_id' => $second])['items'], 'id')), 'и только его');

    // Значение поля у раздела пишет обычный инструмент раздела.
    $call('cms_tree_update', ['id' => $tree->id, 'properties' => [$code => 'Панели']]);
    check(CmsTree::findOne($tree->id)->relatedPropertiesModel->getAttribute($code) === 'Панели', 'значение раздела');

    refused(static function () use ($call, $code, $type) { $call('cms_tree_type_property_create', ['name' => 'Дубль', 'code' => $code, 'component' => PropertyTypeText::class, 'tree_type_ids' => [$type]]); }, 'код занят', 'validation failed');
    refused(static function () use ($call, $code, $second) { $call('cms_tree_type_property_create', ['name' => 'Дубль', 'code' => $code, 'component' => PropertyTypeText::class, 'tree_type_ids' => [$second]]); }, 'и у другого типа', 'validation failed');
    refused(static function () use ($call) { $call('cms_tree_type_property_create', ['name' => 'x', 'component' => PropertyTypeText::class]); }, 'без типа', 'tree_type_ids');
    refused(static function () use ($call) { $call('cms_tree_type_property_create', ['name' => 'x', 'component' => PropertyTypeText::class, 'tree_type_ids' => []]); }, 'пустые типы', 'at least one');
    refused(static function () use ($call) { $call('cms_tree_type_property_create', ['name' => 'x', 'component' => PropertyTypeText::class, 'tree_type_ids' => [99999999]]); }, 'нет типа', 'not found');
    refused(static function () use ($call, $type) { $call('cms_tree_type_property_create', ['name' => 'x', 'component' => 'Nope', 'tree_type_ids' => [$type]]); }, 'нет компонента', 'component');
    refused(static function () use ($call, $type) { $call('cms_tree_type_property_create', ['name' => 'x', 'code' => '1-x', 'component' => PropertyTypeText::class, 'tree_type_ids' => [$type]]); }, 'неверный код', 'validation failed');
    refused(static function () use ($call, $type) { $call('cms_tree_type_property_create', ['name' => 'x', 'component' => PropertyTypeList::class, 'component_settings' => ['fieldElement' => 'nope'], 'tree_type_ids' => [$type]]); }, 'неверные настройки', 'settings');
    refused(static function () use ($call) { $call('cms_tree_type_property_get', ['id' => 99999999]); }, 'нет поля', 'not found');

    $upd = $call('cms_tree_type_property_update', ['id' => $made['id'], 'name' => 'Имя для меню', 'tree_type_ids' => [$second, $type], 'is_active' => false]);
    check($upd['name'] === 'Имя для меню' && $upd['tree_type_ids'] === [min($type, $second), max($type, $second)] && (int)$upd['is_active'] === 0 && $upd['code'] === $code, 'правка и привязки');
    $upd = $call('cms_tree_type_property_update', ['id' => $made['id'], 'is_active' => true]);
    check(count($upd['tree_type_ids']) === 2 && (int)$upd['is_active'] === 1 && $upd['name'] === 'Имя для меню', 'не названное не меняется');

    // Список: одиночный и множественный, варианты.
    refused(static function () use ($call, $made) { $call('cms_tree_type_property_enum_create', ['property_id' => $made['id'], 'value' => 'x']); }, 'варианты только у списка', 'list property');
    $list = $call('cms_tree_type_property_create', ['name' => 'Метка', 'code' => $code.'_list', 'component' => PropertyTypeList::class, 'component_settings' => ['fieldElement' => PropertyTypeList::FIELD_ELEMENT_SELECT_MULTI], 'tree_type_ids' => [$type]]);
    check($list['property_type'] === 'L' && (int)$list['is_multiple'] === 1 && (int)CmsTreeTypeProperty::find()->select('is_multiple')->andWhere(['id' => $list['id']])->scalar() === 1, 'множественный список');
    check((int)$call('cms_tree_type_property_update', ['id' => $list['id'], 'component_settings' => ['fieldElement' => PropertyTypeList::FIELD_ELEMENT_SELECT]])['is_multiple'] === 0, 'стал одиночным');
    $new = $call('cms_tree_type_property_enum_create', ['property_id' => $list['id'], 'value' => ' Новое ', 'default' => true, 'priority' => 100]);
    check($new['created'] === true && $new['value'] === 'Новое' && $new['def'] === 'Y' && $new['default'] === true && strlen($new['code']) === 32, 'вариант');
    check($call('cms_tree_type_property_enum_create', ['property_id' => $list['id'], 'value' => 'новое'])['id'] === $new['id'], 'повтор не дублирует');
    $batch = $call('cms_tree_type_property_enum_create_batch', ['property_id' => $list['id'], 'items' => ['Хит', ['value' => 'Скоро', 'code' => 'soon'], 'Новое', ['value' => ''], ['value' => 'Ещё', 'code' => 'soon']]]);
    check($batch['counts'] === ['created' => 2, 'existing' => 1, 'error' => 2], json_encode($batch, JSON_UNESCAPED_UNICODE));
    $hit = $batch['items'][0]['enum'];
    check($call('cms_tree_type_property_enum_update', ['id' => $hit['id'], 'value' => 'Хит продаж', 'priority' => 50])['code'] === $hit['code'], 'код прежний');
    refused(static function () use ($call, $hit) { $call('cms_tree_type_property_enum_update', ['id' => $hit['id'], 'code' => 'soon']); }, 'код варианта занят', 'already used');
    $all = $call('cms_tree_type_property_enum_list', ['property_id' => $list['id']]);
    check($all['total'] === 3 && $all['items'][0]['value'] === 'Хит продаж' && $call('cms_tree_type_property_enum_list', ['property_id' => $list['id'], 'q' => 'скор'])['total'] === 1, 'список и поиск');
    check($call('cms_tree_type_property_enum_get', ['id' => $hit['id']])['value'] === 'Хит продаж' && $call('cms_tree_type_property_get', ['id' => $list['id']])['enums_total'] === 3, 'карточки');
    refused(static function () use ($call, $list) { $call('cms_tree_type_property_update', ['id' => $list['id'], 'component' => PropertyTypeBool::class]); }, 'список с вариантами остаётся списком', 'list component');

    // Сотрудник без прав администратора структуру не меняет.
    $count = [CmsTreeTypeProperty::find()->count(), CmsTreeTypePropertyEnum::find()->count()];
    foreach (CmsUser::find()->andWhere(['!=', 'id', $admin->id])->orderBy(['id' => SORT_ASC])->all() as $user) {
        if (!Yii::$app->authManager->checkAccess($user->id, CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) {
            Yii::$app->user->setIdentity($user);
            $service = new skeeks\cms\mcp\services\CmsTreePropertyService();
            foreach (['propertyCreate' => ['name' => 'x', 'component' => PropertyTypeText::class, 'tree_type_ids' => [$type]], 'propertyUpdate' => ['id' => $made['id'], 'name' => 'x'], 'enumCreate' => ['property_id' => $list['id'], 'value' => 'x'],
                'enumCreateBatch' => ['property_id' => $list['id'], 'items' => ['x']], 'enumUpdate' => ['id' => $hit['id'], 'value' => 'x']] as $method => $arguments) {
                refused(static function () use ($service, $method, $arguments) { $service->$method($arguments); }, "без прав: $method", 'administrator role');
            }
            Yii::$app->user->setIdentity($admin);
            break;
        }
    }
    check($count === [CmsTreeTypeProperty::find()->count(), CmsTreeTypePropertyEnum::find()->count()], 'отказы ничего не создали');
} finally {
    $tx->rollBack();
}
echo "OK: {$checks} checks, all changes rolled back.\n";
