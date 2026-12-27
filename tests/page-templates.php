<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// PAGE_TEMPLATES_TEST=local php tests/page-templates.php
// view_file of a section is taken only when the page would find such a template; saved settings of a theme can be taken out.
if (getenv('PAGE_TEMPLATES_TEST') !== 'local') { throw new RuntimeException('Set PAGE_TEMPLATES_TEST=local on a disposable local site.'); }
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev'); define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();
set_exception_handler(static function (Throwable $e) { fwrite(STDERR, get_class($e).': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n"); exit(1); });
use skeeks\cms\mcp\services\CmsSiteService;
use skeeks\cms\mcp\services\CmsTreeService;
use skeeks\cms\mcp\services\PageTemplates;
use skeeks\cms\models\CmsTheme;
use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsUser;
$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAILED: '.$message); } ++$checks; }
function rejects($callback, $message) { try { $callback(); } catch (Throwable $e) { check(true, $message); return $e->getMessage(); } throw new RuntimeException('FAILED: '.$message); }

/** The page itself: the file yii finds for this template, or null — «view not found», which a visitor sees as an error 500. */
function pageFinds($name)
{
    $module = Yii::$app->getModule('cms');
    $controller = $module->createControllerByID('tree');
    $view = new class extends yii\web\View { public $found; public function renderPhpFile($_file_, $_params_ = []) { $this->found = $_file_; return ''; } };
    $theme = Yii::$app->view->theme;
    $view->theme = clone $theme;
    $was = Yii::$app->view;
    Yii::$app->set('view', $view);
    $controller->setView($view); $controller->layout = false;
    try { $controller->render(skeeks\cms\validators\ViewNameValidator::forRender($name), []); return $view->found; }
    catch (yii\base\ViewNotFoundException $e) { return null; }
    finally { Yii::$app->set('view', $was); }
}

$tx = Yii::$app->db->beginTransaction();
try {
    Yii::$app->user->setIdentity(CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1)));
    $site = Yii::$app->skeeks->site;
    $templates = new PageTemplates();

    // Every template used on this site and every file of the folders the page looks in: the same answer as the page's own search.
    $names = CmsTree::find()->select('view_file')->distinct()->andWhere(['cms_site_id' => $site->id])->andWhere(['not', ['view_file' => [null, '']]])->column();
    foreach ((array)(Yii::$app->view->theme->pathMap['@app/views'] ?? []) as $folder) {
        foreach (glob(Yii::getAlias($folder).'/modules/cms/tree/*.php') ?: [] as $file) { $names[] = basename($file, '.php'); }
        foreach (glob(Yii::getAlias($folder).'/modules/cms/tree/*/*.php') ?: [] as $file) { $names[] = '@app/views/modules/cms/tree/'.basename(dirname($file)).'/'.basename($file, '.php'); }
    }
    foreach (glob(Yii::getAlias('@skeeks/cms/views/tree/*.php')) as $file) { $names[] = basename($file, '.php'); }
    $names = array_merge($names, ['no-such-template', 'html-contentt', '@app/views/modules/cms/tree/none', 'folder/none', 'text.php', 'default']);
    $found = $lost = 0;
    foreach (array_unique($names) as $name) {
        try { $page = pageFinds($name) !== null; } catch (yii\base\InvalidConfigException $e) { continue; }
        check($templates->exists($name, (int)$site->id) === $page, 'the same answer as the page: '.$name.' ('.($page ? 'found' : 'not found').')');
        $page ? ++$found : ++$lost;
    }
    check($found > 5 && $lost >= 4, "found $found, not found $lost");
    check($templates->exists('../../secret', (int)$site->id) === null, 'a wrong name is left to the rule of the model');

    $api = new CmsTreeService();
    $root = $site->rootCmsTree;
    $text = rejects(fn() => $api->treeCreate(['parent_id' => $root->id, 'name' => 'Mcp template', 'attributes' => ['view_file' => 'no-such-template']]), 'a new section with a missing template is refused');
    check(strpos($text, 'no-such-template') !== false && strpos($text, 'нет у темы') !== false, 'the refusal says why: '.$text);
    check(!CmsTree::find()->andWhere(['name' => 'Mcp template'])->exists(), 'nothing is created');
    $made = $api->treeCreate(['parent_id' => $root->id, 'name' => 'Mcp template', 'attributes' => ['view_file' => 'text']]);
    check($made['view_file'] === 'text', 'a section with a real template is created');
    rejects(fn() => $api->treeUpdate(['id' => $made['id'], 'attributes' => ['view_file' => 'no-such-template', 'name' => 'Other']]), 'a change to a missing template is refused');
    check(CmsTree::findOne($made['id'])->name === 'Mcp template', 'and nothing of it is saved');
    $bad = $api->treeValidate(['id' => $made['id'], 'attributes' => ['view_file' => 'no-such-template']]);
    check($bad['valid'] === false && !empty($bad['errors']['view_file']), 'the check without saving says the same');
    check($api->treeValidate(['parent_id' => $root->id, 'name' => 'x', 'attributes' => ['view_file' => 'text']])['valid'] === true, 'a real template passes the check');
    check($api->treeUpdate(['id' => $made['id'], 'attributes' => ['view_file' => null]])['view_file'] === null, 'the template can be taken away');
    // A section saved with a missing template before: its other fields can still be changed, and the same value passed along.
    CmsTree::updateAll(['view_file' => 'gone-template'], ['id' => $made['id']]);
    check($api->treeUpdate(['id' => $made['id'], 'attributes' => ['name' => 'Fixed', 'view_file' => 'gone-template']])['name'] === 'Fixed', 'an old missing template does not close the section');
    // What cannot be told is not refused.
    $view = Yii::$app->view; $themes = $view->themes; $theme = $view->theme;
    Yii::$app->getModule('cms')->controllerMap['tree'] = get_class(new class('tree', Yii::$app->getModule('cms')) extends skeeks\cms\controllers\TreeController { public function render($view, $params = []) { return ''; } });
    check($templates->exists('no-such-template', (int)$site->id) === null, 'a page controller of the project: not known');
    unset(Yii::$app->getModule('cms')->controllerMap['tree']);
    check($templates->exists('no-such-template', (int)$site->id) === false, 'the ordinary one: surely none');

    // ---------- settings of the theme ----------
    $sites = new CmsSiteService();
    $active = CmsTheme::findActiveForSite($site->id);
    if (!$active) {
        $active = new CmsTheme(['cms_site_id' => $site->id, 'code' => array_key_first((array)$view->themes), 'is_active' => 1]);
        $active->save();
    }
    $safe = $active->objectTheme->configFormModel->safeAttributes();
    [$one, $two] = in_array('css_code', $safe, true) ? ['css_code', 'main_theme_color1'] : $safe;
    $own = (new CmsTheme(['cms_site_id' => $site->id, 'code' => $active->code]))->objectTheme->configFormModel->getAttributes([$one, $two]);
    $active->config = ['mcp_unknown_key' => 'kept'];
    $active->save();
    $sites->themeUpdate(['id' => $active->id, 'config' => [$one => 'a{}', $two => '#123456']]);
    $answer = $sites->themeUpdate(['id' => $active->id, 'unset' => [$one]]);
    $now = $sites->themeGet(['id' => $active->id]);
    check($answer['unset_settings'] === [$one] && !array_key_exists($one, $now['config']) && $now['config'][$two] === '#123456' && $now['config']['mcp_unknown_key'] === 'kept', 'one key is taken out, the others stay');
    check($now['effective_config'][$one] === $own[$one], 'the theme shows its own value again');
    $sites->themeUpdate(['id' => $active->id, 'config' => [$one => 'b{}'], 'unset' => [$two, $two]]);
    $now = $sites->themeGet(['id' => $active->id]);
    check($now['config'] == ['mcp_unknown_key' => 'kept', $one => 'b{}'], 'both in one call');
    check($sites->themeUpdate(['id' => $active->id, 'unset' => [$two]])['unset_settings'] === [$two], 'a key that is not saved: nothing happens');
    foreach ([[], ['config' => []], ['unset' => []], ['unset' => 'css_code'], ['unset' => [1]], ['unset' => ['mcp_unknown_key']], ['config' => [$one => 'c'], 'unset' => [$one]]] as $wrong) {
        rejects(fn() => $sites->themeUpdate(['id' => $active->id] + $wrong), 'refused: '.json_encode($wrong));
    }
    check($sites->themeGet(['id' => $active->id])['config'][$one] === 'b{}', 'refusals change nothing');
    $plain = $sites->themeUpdate(['id' => $active->id, 'config' => [$one => 'd{}']]);
    check(array_keys($plain) === ['theme', 'state', 'changed_settings', 'changed_config'] && $plain['state'] === 'published', 'the former keys and the state of the change');
    echo "OK: $checks checks (templates found: $found, not found: $lost)\n";
} finally {
    $tx->rollBack();
}
