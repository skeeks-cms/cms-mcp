<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// THEME_ACTIVATE_TEST=local php tests/theme-activate.php
if (getenv('THEME_ACTIVATE_TEST') !== 'local') { throw new RuntimeException('Set THEME_ACTIVATE_TEST=local on a disposable local site.'); }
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
foreach (['services/AbstractCmsService', 'services/CmsSiteService', 'tools/CallbackTool', 'tools/CoreToolProvider'] as $file) { require_once dirname(__DIR__).'/src/'.$file.'.php'; }
use skeeks\cms\mcp\services\CmsSiteService;
use skeeks\cms\models\CmsTheme;
use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;
$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException($message); } ++$checks; }
function rejects($callback, $message) { try { $callback(); } catch (Throwable $e) { check(true, $message); return $e->getMessage(); } throw new RuntimeException($message); }
$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    $adminId = (int)(getenv('TEST_ADMIN_ID') ?: 1);
    $admin = CmsUser::findOne($adminId);
    if (!$admin || !Yii::$app->authManager->checkAccess($adminId, CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) { throw new RuntimeException('Local administrator #'.$adminId.' is required.'); }
    Yii::$app->user->setIdentity($admin);
    $site = Yii::$app->skeeks->site;

    $view = Yii::$app->view;
    $themes = (array)$view->themes;
    $firstCode = array_key_first($themes);
    check($firstCode !== null, 'The local site configures at least one theme');
    // A second theme of the same class, available only in this process.
    $themes['mcp_test_theme'] = $themes[$firstCode];
    $themes['mcp_test_hidden'] = array_merge((array)$themes[$firstCode], ['site_ids' => [-1]]);
    $view->themes = $themes;
    $view->setAvailableThemes(null);

    $active = CmsTheme::findActiveForSite($site->id);
    if (!$active) {
        $active = CmsTheme::find()->andWhere(['cms_site_id' => $site->id, 'code' => $firstCode])->one() ?: new CmsTheme(['cms_site_id' => $site->id, 'code' => $firstCode]);
        $active->is_active = 1;
        check($active->save(), 'Prepare an active theme');
    }
    $model = $active->objectTheme ? $active->objectTheme->configFormModel : null;
    check($model, 'Active theme exposes a config form');
    $safe = $model->safeAttributes();
    $key = in_array('css_code', $safe, true) ? 'css_code' : $safe[0];
    $active->config = array_merge((array)$active->config, [$key => '/* mcp-test */', 'mcp_unknown_key' => 1]);
    check($active->save(), 'Store settings in the active theme');

    $target = new CmsTheme(['cms_site_id' => $site->id, 'code' => 'mcp_test_theme']);
    check($target->save(), 'Create target theme');
    $hidden = new CmsTheme(['cms_site_id' => $site->id, 'code' => 'mcp_test_hidden']);
    check($hidden->save(), 'Create a theme not available for the site');

    $api = new CmsSiteService();
    $tools = [];
    foreach (Yii::$app->cmsMcp->getTools() as $tool) { $tools[$tool->getName()] = $tool; }
    check(isset($tools['cms_theme_activate']) && $tools['cms_theme_activate']->getRequiredScope() === 'cms.theme.write', 'cms_theme_activate is registered with cms.theme.write');

    // Preview changes nothing.
    $preview = $tools['cms_theme_activate']->execute(['id' => $target->id, 'copy_config' => true]);
    check(!empty($preview['requires_confirmation']) && $preview['changed'], 'Preview requires confirmation');
    check($preview['previous_theme']['id'] === (int)$active->id && $preview['target_theme']['id'] === (int)$target->id, 'Preview names the previous and target themes');
    check(in_array($key, $preview['copied_settings'], true) && ((array)$preview['skipped_settings'])['mcp_unknown_key'] === 'not_supported', 'Preview lists copied and skipped settings');
    check((int)CmsTheme::findActiveForSite($site->id)->id === (int)$active->id, 'Preview keeps the active theme');

    rejects(function () use ($api, $hidden) { $api->themeActivate(['id' => $hidden->id, 'confirm' => true]); }, 'A theme unavailable for the site is refused');
    rejects(function () use ($api, $target) { $api->themeActivate(['id' => $target->id, 'cms_site_id' => -5, 'confirm' => true]); }, 'A foreign cms_site_id is refused');
    rejects(function () use ($api, $active) { $api->themeUpdate(['id' => $active->id, 'is_active' => 1, 'config' => ['x' => 1]]); }, 'cms_theme_update refuses is_active');

    // Switch without copying.
    $done = $api->themeActivate(['id' => $target->id, 'confirm' => true]);
    check($done['changed'] && $done['active_theme']['id'] === (int)$target->id && $done['previous_theme']['id'] === (int)$active->id, 'Activation reports old and new theme');
    check(!$done['copied_settings'], 'Nothing copied by default');
    $activeIds = CmsTheme::find()->select('id')->andWhere(['cms_site_id' => $site->id, 'is_active' => 1])->column();
    check($activeIds == [$target->id], 'Exactly one active theme on the site');
    $target->refresh();
    check(!array_key_exists($key, (array)$target->config), 'Settings stay with the previous theme');

    // Already active: no change.
    $again = $api->themeActivate(['id' => $target->id, 'confirm' => true]);
    check(!$again['changed'], 'Activating the active theme changes nothing');

    // Back with copying selected keys.
    $target->config = [$key => '/* from target */'];
    check($target->save(), 'Store target settings');
    $back = $api->themeActivate(['id' => $active->id, 'copy_config' => [$key, 'absent_key'], 'confirm' => true]);
    $active->refresh();
    check($back['copied_settings'] === [$key] && ((array)$back['skipped_settings'])['absent_key'] === 'not_set', 'Selected keys copied, absent reported');
    check(((array)$active->config)[$key] === '/* from target */', 'Copied value stored in the activated theme');
    check((int)CmsTheme::findActiveForSite($site->id)->id === (int)$active->id, 'Previous theme active again');

    // The database keeps one active theme per site (unique cms_site_id + is_active, inactive = NULL).
    rejects(function () use ($target) { CmsTheme::updateAll(['is_active' => 1], ['id' => $target->id]); }, 'A second active row is refused by the unique index');

    echo "OK, {$checks} checks\n";
} finally {
    $tx->rollBack();
}
