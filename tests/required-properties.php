<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// Required properties of records and sections: a new one is refused without them, an update answers only for what is passed.
// REQUIRED_PROPERTIES_TEST=local php tests/required-properties.php
if (getenv('REQUIRED_PROPERTIES_TEST') !== 'local') { throw new RuntimeException('Set REQUIRED_PROPERTIES_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
use skeeks\cms\models\CmsContentElement;
use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsUser;
use skeeks\cms\relatedProperties\PropertyType;
use skeeks\cms\relatedProperties\propertyTypes\PropertyTypeBool;
use skeeks\cms\relatedProperties\propertyTypes\PropertyTypeList;
use skeeks\cms\relatedProperties\propertyTypes\PropertyTypeText;
use yii\base\UserException;
$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
function refused($callback, $message, array $says) {
    try { $callback(); } catch (Throwable $e) {
        foreach ($says as $part) { check($e instanceof yii\base\Exception && !$e instanceof yii\db\Exception && mb_strpos($e->getMessage(), $part) !== false, $message.' — '.get_class($e).': '.$e->getMessage()); }
        return;
    }
    throw new RuntimeException('FAIL, not refused: '.$message);
}
/** A kind of property from another package: reads its value from the API and says what it is by two optional methods. */
class ColorFromAnotherPackage extends PropertyType {
    public $code = 'X';
    public $name = 'Цвет';
    public function getApiHint(): string { return 'цвет: red или green'; }
    public function fromApi($value) { if (!in_array($value, ['red', 'green'], true)) { throw new UserException('цвета «'.$value.'» нет'); } return $value === 'red' ? 1 : 2; }
}
$tx = Yii::$app->db->beginTransaction();
try {
    Yii::$app->user->setIdentity(CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1)));
    Yii::$app->cms->relatedHandlers = Yii::$app->cms->relatedHandlers + ['ColorFromAnotherPackage' => ['class' => ColorFromAnotherPackage::class]];
    $tools = Yii::$app->cmsMcp->getTools();
    $call = static function (string $tool, array $arguments) use ($tools) { CmsContentElement::$_relatedProperties = []; return $tools[$tool]->execute($arguments); };
    $x = 'req'.mt_rand(1000, 9999);
    $kind = $call('cms_content_create', ['name' => 'Анкеты', 'code' => $x])['id'];
    $was = $call('cms_content_element_create', ['content_id' => $kind, 'name' => 'Старая'])['id'];
    $field = static function (string $code, string $component, array $more = []) use ($call, $kind, $x) { return $call('cms_content_property_create', $more + ['name' => 'Поле '.$code, 'code' => $x.$code, 'component' => $component, 'content_ids' => [$kind]]); };
    $field('city', PropertyTypeText::class, ['is_required' => true]);
    $list = $field('kind', PropertyTypeList::class, ['is_required' => true, 'component_settings' => ['fieldElement' => 'selectMulti']])['id'];
    $enum = $call('cms_content_property_enum_create', ['property_id' => $list, 'value' => 'Салон'])['id'];
    $color = $field('color', 'ColorFromAnotherPackage');
    $field('note', PropertyTypeText::class);
    $field('off', PropertyTypeText::class, ['is_required' => true, 'is_active' => false]);
    check($color['value_hint'] === 'цвет: red или green' && !isset($call('cms_content_property_get', ['id' => $list])['value_hint']), 'A hint only where the kind gives one');
    $kinds = array_column($call('cms_content_property_component_list', [])['items'], null, 'id');
    check($kinds['ColorFromAnotherPackage']['value_hint'] === 'цвет: red или green' && !isset($kinds[PropertyTypeBool::class]['value_hint']), 'And in the catalog of kinds');

    $all = $call('cms_content_property_list', ['q' => $x]);
    check(count($all['items']) === 5 && count($call('cms_content_property_list', ['q' => $x, 'content_id' => $kind])['items']) === 5, 'Properties of the whole site: whether a code is taken');

    $new = ['content_id' => $kind, 'name' => 'Новая'];
    $count = static function () use ($kind) { return (int)CmsContentElement::find()->andWhere(['content_id' => $kind])->count(); };
    foreach ([$new, $new + ['properties' => []], $new + ['properties' => [$x.'city' => ' ', $x.'kind' => ['']]]] as $try) {
        refused(static function () use ($call, $try) { $call('cms_content_element_create', $try); }, 'Without the required', [$x.'city «Поле city» — текст', $x.'kind', 'property_id='.$list, 'Ничего не создано']);
        $answer = $call('cms_content_element_validate', $try);
        check(!$answer['valid'] && isset($answer['property_errors'][$x.'city'], $answer['property_errors'][$x.'kind']) && !isset($answer['property_errors'][$x.'off']), 'The check says the same');
    }
    refused(static function () use ($call, $new, $x) { $call('cms_content_element_create', $new + ['properties' => [$x.'color' => 'blue']]); }, 'All in one answer', [$x.'city', $x.'kind', 'цвета «blue» нет']);
    check($count() === 1, 'Refusals make nothing');
    $made = $call('cms_content_element_create', $new + ['properties' => [$x.'city' => 'Тверь', $x.'kind' => [$enum], $x.'color' => 'green']]);
    check($made['properties'][$x.'city'] === 'Тверь' && (string)$made['properties'][$x.'color'] === '2', 'Created, the value is read by its kind');

    check($call('cms_content_element_update', ['id' => $was, 'properties' => [$x.'note' => 'x']])['properties'][$x.'note'] === 'x', 'An old record without the required ones is edited');
    check($call('cms_content_element_validate', ['id' => $was, 'properties' => [$x.'note' => 'y']])['valid'] === true, 'And checked');
    foreach ([[$x.'city' => ''], [$x.'city' => null], [$x.'kind' => []], [$x.'kind' => ['']]] as $clear) {
        refused(static function () use ($call, $made, $clear) { $call('cms_content_element_update', ['id' => $made['id'], 'name' => 'Другая', 'properties' => $clear]); }, 'A required one is not cleared', ['нельзя очистить', 'Ничего не изменено']);
    }
    check(CmsContentElement::findOne($made['id'])->name === 'Новая', 'And the rest is not changed by a refusal');

    // Sections.
    $parent = CmsTree::find()->andWhere(['cms_site_id' => Yii::$app->skeeks->site->id])->andWhere(['not', ['tree_type_id' => null]])->orderBy(['level' => SORT_ASC, 'id' => SORT_ASC])->one();
    $type = (int)($parent->treeType->defaultChildrenTreeType ? $parent->treeType->defaultChildrenTreeType->id : $parent->tree_type_id);
    $call('cms_tree_type_property_create', ['name' => 'Обязательное', 'code' => $x, 'component' => PropertyTypeText::class, 'tree_type_ids' => [$type], 'is_required' => true]);
    refused(static function () use ($call, $parent, $x) { $call('cms_tree_create', ['parent_id' => $parent->id, 'name' => $x]); }, 'The type comes from the parent, its properties with it', [$x.' «Обязательное»', 'Ничего не создано']);
    check(!$call('cms_tree_validate', ['parent_id' => $parent->id, 'name' => $x])['valid'] && !CmsTree::find()->andWhere(['name' => $x])->exists(), 'No section');
    $id = $call('cms_tree_create', ['parent_id' => $parent->id, 'name' => $x, 'properties' => [$x => 'есть']])['id'];
    refused(static function () use ($call, $id, $x) { $call('cms_tree_update', ['id' => $id, 'name' => 'Другой', 'properties' => [$x => '']]); }, 'Not cleared', ['нельзя очистить']);
    check(CmsTree::findOne($id)->name === $x, 'A refused property leaves the section as it was');
    echo "OK: $checks checks\n";
} finally {
    $tx->rollBack();
}
