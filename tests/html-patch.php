<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// cms_html_patch, cms_revision_list, cms_revision_restore through the registry of tools: scopes, sites, answers.
// HTML_PATCH_TEST=local php tests/html-patch.php
if (getenv('HTML_PATCH_TEST') !== 'local') { throw new RuntimeException('Set HTML_PATCH_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
use skeeks\cms\models\CmsContent;
use skeeks\cms\models\CmsSite;
use skeeks\cms\models\CmsSiteRevision;
use skeeks\cms\models\CmsTheme;
use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsUser;
$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
/** A refusal, never a breakage: a PHP or database error fails the test. */
function refused($callback, $message, $says = '') {
    try { $callback(); } catch (Throwable $e) {
        check(get_class($e) === yii\base\Exception::class || $e instanceof yii\base\UserException, $message.' — '.get_class($e).': '.$e->getMessage());
        check($says === '' || mb_strpos($e->getMessage(), $says) !== false, $message.' — '.$e->getMessage());
        return $e->getMessage();
    }
    throw new RuntimeException('FAIL, not refused: '.$message);
}
/** An OAuth key with these scopes. */
class TestKey {
    public $client_id = 7; public $client; private $scopes;
    public function __construct(array $scopes, string $client = 'Проверка') { $this->scopes = $scopes; $this->client = (object)['name' => $client]; }
    public function getClient() { return $this->client; }
    public function hasScope($scope) { return in_array($scope, $this->scopes, true); }
}
$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    $admin = CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1));
    Yii::$app->user->setIdentity($admin);
    $site = Yii::$app->skeeks->site = CmsSite::find()->default()->one();
    $mcp = Yii::$app->cmsMcp;
    $all = new TestKey(['cms.tree.read', 'cms.tree.write', 'cms.content.read', 'cms.content.write', 'cms.theme.read', 'cms.theme.write']);
    $call = static function (string $tool, array $arguments, $key = null) use ($mcp, $all) { return $mcp->executeTool($tool, $arguments, $key ?: $all); };

    // ---------- who sees the tools ----------
    $names = static function ($key) use ($mcp) { return array_column($mcp->getAuthorizedToolSchemas($key, true), 'requiredScope', 'name'); };
    $seen = $names($all);
    check($seen['cms_html_patch'] === 'cms.tree.write' && $seen['cms_revision_list'] === 'cms.tree.read' && $seen['cms_revision_restore'] === 'cms.tree.write', 'A key is shown one scope of a tool');
    $theme = new TestKey(['cms.theme.write']);
    check(($names($theme)['cms_html_patch'] ?? '') === 'cms.theme.write' && !isset($names($theme)['cms_revision_list']), 'A key of themes alone: its own scope, no reading');
    check(!isset($names(new TestKey(['cms.task.write', 'cms.tree.read']))['cms_html_patch']), 'A key without a right to write texts has no tool');
    check(!preg_grep('/delete|remove|clear/', preg_grep('/revision|html_patch/', array_keys($mcp->getTools()))), 'There is no removal');

    // ---------- a section ----------
    $made = $call('cms_tree_create', ['parent_id' => $site->rootCmsTree->id, 'name' => 'Проверка правки куска', 'attributes' => ['description_full' => '<h1>Плитка&nbsp;и камень</h1><p>Цена: 100 ₽</p>']]);
    $id = (int)$made['id'];
    check($made['revisions']['description_full']['number'] === 0 && $made['published'] === false, 'A new section: a state without a number');
    $patch = ['object' => 'cms_tree', 'id' => $id, 'field' => 'description_full', 'edits' => [['old' => 'Цена: 100 ₽', 'new' => 'Цена: 120 ₽']], 'revision' => $made['revisions']['description_full']['revision']];
    $done = $call('cms_html_patch', $patch);
    check($done['changed'] && !$done['already_applied'] && $done['number'] > 0 && $done['previous_number'] > 0 && $done['id'] === $id && !isset($done['text']), 'A line is changed, the text itself is not sent back');
    $now = $call('cms_tree_get', ['id' => $id]);
    check($now['description_full'] === '<h1>Плитка&nbsp;и камень</h1><p>Цена: 120 ₽</p>' && $now['revisions']['description_full']['revision'] === $done['revision'], 'It is on the site, the state is the one of the answer');
    $again = $call('cms_html_patch', $patch);
    check(!$again['changed'] && $again['already_applied'] && $again['number'] === $done['number'], 'The same request again changes nothing');
    refused(function () use ($call, $patch) { $call('cms_html_patch', ['edits' => [['old' => 'Цена', 'new' => 'Стоимость']]] + $patch); }, 'A state that is no more', 'Текст изменился после того');
    refused(function () use ($call, $patch) { $call('cms_html_patch', ['edits' => [['old' => 'Плитка и', 'new' => 'x']], 'revision' => null] + $patch); }, 'A piece without its entity', '&nbsp;');
    refused(function () use ($call, $patch) { $call('cms_html_patch', ['edits' => 'x'] + $patch); }, 'Edits are not a list', 'edits');
    refused(function () use ($call, $patch) { $call('cms_html_patch', ['object' => 'cms_user'] + $patch); }, 'Another table', 'cms_content_element');
    refused(function () use ($call, $patch) { $call('cms_html_patch', ['field' => 'name'] + $patch); }, 'Another field', 'description_full');
    refused(function () use ($call, $patch) { $call('cms_html_patch', ['id' => 999999999] + $patch); }, 'No such section', 'такого номера нет');
    refused(function () use ($call, $patch) { $call('cms_html_patch', ['revision' => ['x']] + $patch); }, 'A revision of another kind', 'revision');

    // ---------- the right to the very record ----------
    refused(function () use ($call, $patch, $theme) { $call('cms_html_patch', $patch, $theme); }, 'A key of themes does not change a section', 'cms.tree.write');
    refused(function () use ($call, $done) { $call('cms_revision_restore', ['number' => $done['previous_number']], new TestKey(['cms.content.write'])); }, 'A key of records does not return a section', 'cms.tree.write');
    refused(function () use ($call, $done) { $call('cms_revision_list', ['number' => $done['previous_number']], new TestKey(['cms.theme.read'])); }, 'A key of themes does not read the text of a section', 'cms.tree.read');
    refused(function () use ($call, $patch) { $call('cms_html_patch', $patch, new TestKey(['cms.tree.read'])); }, 'Reading is not writing', 'Missing OAuth scope');

    // ---------- another site ----------
    $other = CmsSite::find()->andWhere(['!=', 'id', $site->id])->one();
    $foreign = $other ? CmsTree::find()->andWhere(['cms_site_id' => $other->id])->orderBy(['level' => SORT_DESC])->one() : null;
    if ($foreign) {
        $foreign->description_full = 'Чужой текст';
        check($foreign->save(), 'A section of another site');
        $number = (int)CmsSiteRevision::find()->andWhere(['object_type' => 'cms_tree', 'object_id' => $foreign->id])->min('id');
        $alien = ['object' => 'cms_tree', 'id' => $foreign->id, 'field' => 'description_full', 'edits' => [['old' => 'Чужой', 'new' => 'Мой']]];
        refused(function () use ($call, $alien) { $call('cms_html_patch', $alien); }, 'A section of another site', 'другому сайту');
        refused(function () use ($call, $alien) { $call('cms_revision_list', ['object' => 'cms_tree', 'id' => $alien['id']]); }, 'Its history', 'другому сайту');
        refused(function () use ($call, $number) { $call('cms_revision_list', ['number' => $number]); }, 'One of its revisions', 'другому сайту');
        refused(function () use ($call, $number) { $call('cms_revision_restore', ['number' => $number, 'confirm' => true]); }, 'A return of it', 'другому сайту');
        check(CmsTree::findOne($foreign->id)->description_full === 'Чужой текст', 'Nothing of it is changed');
        check($call('cms_html_patch', $alien + ['cms_site_id' => $other->id])['changed'], 'With its site named it is');
    } else {
        echo "SKIP: the stand has one site\n";
    }

    // ---------- history and return ----------
    $list = $call('cms_revision_list', ['object' => 'cms_tree', 'id' => $id, 'field' => 'description_full']);
    check($list['total'] === 2 && array_column($list['items'], 'kind') === ['change', 'initial'] && $list['items'][0]['is_latest'] && !isset($list['items'][0]['text'], $list['items'][0]['content']), 'The history, the latest first, without texts');
    check($list['items'][0]['client'] === 'Проверка' && $list['items'][0]['source'] === 'api' && $list['items'][0]['created_by']['id'] === (int)$admin->id && $list['items'][1]['created_by'] === null, 'Who and by what');
    check($call('cms_revision_list', ['object' => 'cms_tree', 'id' => $id, 'limit' => 1])['limit'] === 1 && $list['limit'] === 20, 'Pages');
    $one = $call('cms_revision_list', ['number' => $done['previous_number']]);
    check($one['text'] === '<h1>Плитка&nbsp;и камень</h1><p>Цена: 100 ₽</p>' && !$one['is_latest'], 'One revision with its text');
    refused(function () use ($call) { $call('cms_revision_list', ['number' => 999999999]); }, 'No such revision', 'нет в истории');
    refused(function () use ($call, $id) { $call('cms_revision_list', ['object' => 'cms_tree', 'id' => $id, 'field' => 'css_code']); }, 'A field of another record', 'description_full');
    $back = $call('cms_revision_restore', ['number' => $done['previous_number']]);
    check($back['changed'] && $back['previous_number'] === $done['number'] && $back['restored_number'] === $done['previous_number'] && $call('cms_tree_get', ['id' => $id])['description_full'] === $one['text'], 'The line is back');
    check(!$call('cms_revision_restore', ['number' => $done['previous_number']])['changed'], 'A return sent twice');

    // The owner edits the page by hand under the same account (as the administration does).
    $call('cms_html_patch', ['revision' => null] + $patch);
    $page = CmsTree::findOne($id);
    $page->description_full .= '<p>Рукой владельца</p>';
    check($page->save(), 'An edit by hand');
    $warned = $call('cms_revision_restore', ['number' => $done['previous_number']]);
    check(!$warned['changed'] && $warned['requires_confirmation'] && count($warned['later_changes']) === 1 && $warned['later_changes'][0]['source'] === 'site', 'It warns and names the later change');
    check(strpos(CmsTree::findOne($id)->description_full, 'Рукой владельца') !== false, 'And changes nothing');
    $deaf = $call('cms_revision_restore', ['number' => $done['previous_number'], 'confirm' => true]);
    check(!$deaf['changed'] && $deaf['requires_confirmation'], 'confirm alone is not enough: which state was agreed upon is unknown');
    $forced = $call('cms_revision_restore', ['number' => $done['previous_number'], 'confirm' => true, 'revision' => $warned['revision']]);
    check($forced['changed'] && !isset($forced['requires_confirmation']) && strpos($call('cms_revision_list', ['number' => $forced['previous_number']])['text'], 'Рукой владельца') !== false, 'Confirmed: returned, the edit by hand is in the history');
    // Another program of the same person.
    $codex = new TestKey(['cms.tree.read', 'cms.tree.write'], 'Другая программа');
    check(!empty($call('cms_revision_restore', ['number' => $forced['previous_number']], $codex)['requires_confirmation']), 'What another program did is somebody else\'s');

    // The whole text by the former tool: the history is the same.
    $before = $call('cms_revision_list', ['object' => 'cms_tree', 'id' => $id])['total'];
    $call('cms_tree_update', ['id' => $id, 'attributes' => ['description_full' => 'Целиком']]);
    check($call('cms_revision_list', ['object' => 'cms_tree', 'id' => $id])['total'] === $before + 1, 'cms_tree_update is in the history too');

    // ---------- a record and a theme ----------
    $content = CmsContent::find()->andWhere(['base_role' => null])->one();
    $element = $call('cms_content_element_create', ['content_id' => $content->id, 'name' => 'Запись', 'attributes' => ['description_short' => 'Кратко о записи']]);
    check(isset($element['revisions']['description_short']['revision']), 'A record has states too');
    check($call('cms_html_patch', ['object' => 'cms_content_element', 'id' => $element['id'], 'field' => 'description_short', 'edits' => [['old' => 'Кратко', 'new' => 'Коротко']]])['changed'], 'A text of a record');
    check($call('cms_content_element_get', ['id' => $element['id']])['description_short'] === 'Коротко о записи', 'It is there');
    $active = CmsTheme::findActiveForSite($site->id);
    $key = $active ? array_intersect(['css_code'], $active->objectTheme->configFormModel->safeAttributes()) : [];
    if ($key) {
        $call('cms_theme_update', ['id' => $active->id, 'config' => ['css_code' => ".a{color:red}\n.b{color:red}"]]);
        $state = $call('cms_theme_get_active', [])['revisions'];
        check(isset($state['css_code'], $state['header_custom_html'], $state['footer_custom_html']), 'The active theme gives the states of its texts');
        refused(function () use ($call, $active) { $call('cms_html_patch', ['object' => 'cms_theme', 'id' => $active->id, 'field' => 'css_code', 'edits' => [['old' => 'color:red', 'new' => 'color:blue']]]); }, 'The piece is there twice', 'не один');
        $css = $call('cms_html_patch', ['object' => 'cms_theme', 'id' => $active->id, 'field' => 'css_code', 'edits' => [['old' => '.b{color:red}', 'new' => '.b{color:blue}']], 'revision' => $state['css_code']['revision']], $theme);
        check($css['changed'] && $css['is_active'] && CmsTheme::findOne($active->id)->config['css_code'] === ".a{color:red}\n.b{color:blue}", 'CSS of the theme by a key of themes');
    } else {
        echo "SKIP: the active theme has no css_code\n";
    }

    // After a call the context of the API is gone.
    $page = CmsTree::findOne($id);
    $page->description_full = 'Опять рукой';
    $page->save();
    check($call('cms_revision_list', ['object' => 'cms_tree', 'id' => $id])['items'][0]['source'] === 'site', 'A save outside of a call is not called an API one');
    echo "OK, {$checks} checks\n";
} finally {
    $tx->rollBack();
}
