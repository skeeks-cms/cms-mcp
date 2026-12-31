<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// cms_component_settings_*: who may, no saved key in an answer, a refusal or the log, ordinary settings are read and changed as before.
// COMPONENT_SETTINGS_TEST=local php tests/component-settings.php ; the rules of values — tests/component-setting-values.php ; deliberate faults — tests/component-settings-faults.php
namespace {
    if (getenv('COMPONENT_SETTINGS_TEST') !== 'local') { throw new RuntimeException('Set COMPONENT_SETTINGS_TEST=local on a disposable local site.'); }
    require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
    if ($src = getenv('COMPONENT_SETTINGS_SRC')) { // a copy of src/ with a fault in it goes before the real one
        spl_autoload_register(static function ($class) use ($src) {
            $file = strpos($class, 'skeeks\\cms\\mcp\\') === 0 ? $src.'/'.str_replace('\\', '/', substr($class, 15)).'.php' : '';
            if ($file && is_file($file)) { require $file; }
        }, true, true);
    }
}

namespace skeeks\cms\probe {
    class MailSettings extends \skeeks\cms\base\Component
    {
        public $title = '';
        public $host = '';
        public $password = '';
        public $limit_per_day = 10;
        public $hook = '';
        public $services = [];
        public $boom = '';
        public static function descriptorConfig() { return array_merge(parent::descriptorConfig(), ['name' => 'Проба']); }
        public function rules()
        {
            return [[['title', 'host', 'hook', 'services', 'limit_per_day'], 'safe'],
                [['password'], function ($a) { if (strpos((string)$this->$a, 'bad') === 0) { $this->addError($a, 'Не подходит: '.$this->$a); } }],
                [['title'], function ($a) { if ($this->$a === 'bad') { $this->addError($a, 'Рядом с '.$this->password.' нельзя'); } }],
                [['boom'], function ($a) { if ($this->$a === 'db') { \Yii::$app->db->createCommand("SELECT '".$this->password."' FROM no_such_table")->execute(); } if ($this->$a) { throw new \RuntimeException('Сломалось на '.$this->password); } }],
            ];
        }
    }
    class Configured extends \skeeks\yii2\config\ConfigComponent
    {
        public $client_secret = 'S3cr3t-Zx81';
        public $heading = 'Заголовок';
    }
}

namespace {
    use skeeks\cms\mcp\services\ComponentSettingValues as Values;
    use skeeks\cms\models\CmsComponentSettings;
    use skeeks\cms\models\CmsUser;
    use skeeks\cms\probe\MailSettings;
    use skeeks\cms\rbac\CmsManager;

    const SECRET = 'S3cr3t-Zx81';
    $checks = 0;
    function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
    function same($is, $must, $message) { check($is === $must, $message.' — '.json_encode($is, JSON_UNESCAPED_UNICODE)); }
    $app = Yii::$app; $db = $app->db;
    $log = new class extends yii\log\Target { public $text = ''; public $exportInterval = 1; public $logVars = []; public function export() { foreach ($this->messages as $m) { $this->text .= print_r($m[0], true)."\n"; } } };
    $log->categories = ['skeeks.cms.api.*', 'skeeks\cms\mcp\*']; $app->log->targets['probe'] = $log;
    $token = new class { public $client_id = 1; public function hasScope($s) { return true; } };
    $call = static function (string $tool, array $a = []) use ($app, $token) {
        $answer = $app->cmsMcp->executeTool($tool, $a, $token, ['transport' => 'rest']);
        check(strpos(json_encode($answer, JSON_UNESCAPED_UNICODE), SECRET) === false, $tool.' gives a key '.json_encode(array_keys($a)));
        return $answer;
    };
    $refused = static function (callable $do, string $message, string $says = '') {
        try { $do(); } catch (Throwable $e) {
            if (strpos($e->getMessage(), 'FAIL') === 0) { throw $e; }
            for ($x = $e; $x; $x = $x->getPrevious()) { check(strpos($x->getMessage(), SECRET) === false, $message.': the refusal repeats a key'); }
            check($says === '' || mb_strpos($e->getMessage(), $says) !== false, $message.' — '.$e->getMessage());
            return;
        }
        throw new RuntimeException('FAIL, not refused: '.$message);
    };
    $app->set('probeMail', ['class' => MailSettings::class]);
    $app->set('probeConfigured', ['class' => skeeks\cms\probe\Configured::class]);
    $site = $app->skeeks->site;
    $db->createCommand("SELECT GET_LOCK('component-settings-test', 300)")->queryScalar(); // rights are changed inside: neighbours one by one
    $tx = $db->beginTransaction(yii\db\Transaction::READ_COMMITTED);
    try {
        // Who may: the section «Настройки» of administration is open to an administrator only.
        $all = ['cms_component_settings_list' => [], 'cms_component_settings_get' => ['component' => 'probeMail'], 'cms_component_settings_get_effective' => ['component' => 'probeMail'], 'cms_component_settings_update' => ['component' => 'probeMail', 'attributes' => ['title' => 'x']]];
        $people = [];
        $person = static function (string $role) use ($app, $db) {
            $user = new CmsUser(); $user->cms_site_id = $app->skeeks->site->id; $user->first_name = $role; $user->generateAuthKey(); check($user->save(false), 'a person is made: '.$role);
            foreach (array_unique([CmsManager::ROLE_WORKER, $role]) as $one) { $db->createCommand()->insert('auth_assignment', ['item_name' => $one, 'cms_user_id' => $user->id, 'created_at' => time()])->execute(); }
            return $user;
        };
        $enter = static function (CmsUser $user) use ($app) { $app->authManager->invalidateCache(); $app->user->setIdentity(CmsUser::findOne($user->id)); };
        $before = $db->createCommand('SELECT COUNT(*), MAX(id) FROM cms_component_settings')->queryOne();
        $locked = static function (string $who) use ($all, $call, $refused) { foreach ($all as $tool => $a) { $refused(static function () use ($call, $tool, $a) { $call($tool, $a); }, $tool.' — '.$who, 'Возможности администратора'); $refused(static function () use ($call, $tool, $a) { $call($tool, $a); }, $tool.' — '.$who, 'Повторять запрос не нужно'); } };
        foreach (['ROLE_MANGER', 'ROLE_EDITOR', 'ROLE_MAIN_EDITOR', 'ROLE_MARKETER', 'ROLE_WORKER'] as $role) {
            $role = constant(CmsManager::class.'::'.$role); $people[$role] = $person($role); $enter($people[$role]);
            check($app->user->can($app->cmsMcp->permissionName), $role.' uses the API'); $locked($role);
        }
        same($db->createCommand('SELECT COUNT(*), MAX(id) FROM cms_component_settings')->queryOne(), $before, 'refusals changed nothing');
        $worker = $people[CmsManager::ROLE_MANGER];
        // His own personal record he reads, that of a neighbour and the level of the site he does not.
        $own = new CmsComponentSettings(); $own->setAttributes(['component' => MailSettings::class, 'user_id' => $worker->id, 'value' => ['title' => 'Личное', 'password' => SECRET]], false); $own->save(false); $enter($worker);
        $got = $call('cms_component_settings_get', ['component' => 'probeMail', 'user_id' => $worker->id]); same([count($got['items']), $got['items'][0]['value']], [1, ['title' => 'Личное', 'password' => Values::FILLED]], 'own personal settings');
        foreach ([$people[CmsManager::ROLE_EDITOR]->id, 0, null, ''] as $id) { $refused(static function () use ($call, $id) { $call('cms_component_settings_get', ['component' => 'probeMail', 'user_id' => $id]); }, 'personal settings of somebody else', 'Возможности администратора'); }
        $refused(static function () use ($call, $worker) { $call('cms_component_settings_get_effective', ['component' => 'probeMail', 'user_id' => $worker->id]); }, 'effective settings carry those of the site', 'Возможности администратора');
        $own->delete();
        // An administrator by his role, then the right itself given to another role: as in administration.
        $boss = $person(CmsManager::ROLE_ADMIN); $enter($boss); $call('cms_component_settings_get_effective', ['component' => 'probeMail']); $call('cms_component_settings_list');
        $auth = $app->authManager; $right = $auth->getPermission(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS); $auth->addChild($auth->getRole(CmsManager::ROLE_EDITOR), $right); $enter($people[CmsManager::ROLE_EDITOR]);
        foreach ($all as $tool => $a) { $call($tool, $a); } $enter($worker); $locked('a manager, when editors have the right');
        $auth->removeChild($auth->getRole(CmsManager::ROLE_EDITOR), $right); $db->createCommand()->delete('cms_component_settings', ['component' => MailSettings::class])->execute(); $enter($people[CmsManager::ROLE_EDITOR]); $locked('an editor again');
        // An administrator with a key without the grant.
        $poor = new class { public $client_id = 1; public function hasScope($s) { return !in_array($s, ['cms.settings.read', 'cms.settings.write'], true); } };
        $enter($boss); foreach ($all as $tool => $a) { $refused(static function () use ($app, $poor, $tool, $a) { $app->cmsMcp->executeTool($tool, $a, $poor, ['transport' => 'rest']); }, $tool.' by a key without the grant', 'Missing OAuth scope: cms.settings.'); }
        same((int)$db->createCommand('SELECT COUNT(*) FROM cms_component_settings WHERE component=:c', [':c' => MailSettings::class])->queryScalar(), 0, 'nothing is written by any refusal');
        $app->authManager->invalidateCache();
        $app->user->setIdentity(CmsUser::findOne((int)getenv('TEST_ADMIN_ID') ?: 1));
        $app->set('probeMail', ['class' => MailSettings::class]); // the component remembers who was signed in when it was made

        // Every level holds keys: default, site, user; a component that is gone; a foreign one.
        $row = static function (string $component, array $value, array $more = []) use ($db) { $m = new CmsComponentSettings(); $m->setAttributes($more + ['component' => $component, 'value' => $value], false); check($m->save(false), 'a record is saved'); return (int)$m->id; };
        $services = ['pay' => ['class' => 'x\Pay', 'login' => SECRET, 'is_test' => 1], 'map' => ['title' => 'Карта', 'api_key' => SECRET]];
        $saved = ['title' => 'Лавка', 'host' => 'smtp.example.test', 'password' => SECRET, 'limit_per_day' => 25, 'hook' => 'https://u:'.SECRET.'@example.test', 'services' => $services];
        $default = $row(MailSettings::class, $saved);
        $user = $row(MailSettings::class, ['password' => SECRET, 'title' => 'Своё'], ['user_id' => $worker->id]);
        $gone = $row('vendorx\Gone', ['anything' => SECRET, 'enabled' => 1]);
        $all = $call('cms_component_settings_list', ['limit' => 100]); while (count($all['settings']['items']) < $all['settings']['total']) { $more = $call('cms_component_settings_list', ['limit' => 100, 'offset' => count($all['settings']['items'])]); check($more['settings']['items'] !== [], 'the next page'); $all['settings']['items'] = array_merge($all['settings']['items'], $more['settings']['items']); }
        $byId = array_column($all['settings']['items'], null, 'id');
        same($byId[$default]['value']['password'], Values::FILLED, 'the list says a password is filled'); same($byId[$default]['value']['title'], 'Лавка', 'the list gives ordinary settings');
        same($byId[$gone]['value'], ['anything' => Values::FILLED, 'enabled' => 1], 'a component that is gone');
        check(in_array('probeMail', array_column($all['components'], 'id'), true) && in_array('probeConfigured', array_column($all['components'], 'id'), true), 'components are listed');
        $got = $call('cms_component_settings_get', ['component' => 'probeMail']); same(count($got['items']), 2, 'every level is given');
        $got = $call('cms_component_settings_get', ['component' => MailSettings::class, 'user_id' => $worker->id]); same($got['items'][0]['value'], ['password' => Values::FILLED, 'title' => 'Своё'], 'the level of a user');
        $now = $call('cms_component_settings_get_effective', ['component' => 'probeMail', 'cms_site_id' => $site->id])['settings'];
        same([$now['title'], $now['host'], $now['limit_per_day'], $now['password'], $now['hook']], ['Лавка', 'smtp.example.test', 25, Values::FILLED, Values::FILLED], 'the effective settings');
        same($now['services'], ['pay' => ['class' => 'x\Pay', 'login' => Values::FILLED, 'is_test' => 1], 'map' => ['title' => 'Карта', 'api_key' => Values::FILLED]], 'nested keys');
        $other = $call('cms_component_settings_get_effective', ['component' => 'probeConfigured'])['settings']; same([$other['client_secret'], $other['heading']], [Values::FILLED, 'Заголовок'], 'a component with a behaviour of settings');
        foreach (['db', 'request', 'user', 'mailer', 'cache', 'shop'] as $id) { if ($app->has($id) && !$app->get($id) instanceof skeeks\cms\base\Component) { $refused(static function () use ($call, $id) { $call('cms_component_settings_get_effective', ['component' => $id]); }, 'a component without settings: '.$id, 'не компонент с настройками'); } }

        // Changing: a neighbour keeps the key, a mark never replaces it.
        $kept = static function () use ($default) { return CmsComponentSettings::findOne($default)->value; };
        $write = static function (array $attributes) use ($call, $site) { return $call('cms_component_settings_update', ['component' => 'probeMail', 'cms_site_id' => $site->id, 'attributes' => $attributes]); };
        if ($site->is_default) {
            $r = $write(['title' => 'Лавка на углу', 'limit_per_day' => 30]); same([$r['changed_settings'], $r['effective_settings']['title'], $r['effective_settings']['password']], [['title', 'limit_per_day'], 'Лавка на углу', Values::FILLED], 'an ordinary change'); same([$kept()['title'], $kept()['password'], $kept()['hook'], $kept()['services']], ['Лавка на углу', SECRET, $saved['hook'], $services], 'keys are kept');
            $r = $write(['title' => 'Ещё', 'password' => Values::FILLED, 'hook' => Values::FILLED, 'services' => $now['services']]); same([$r['changed_settings'], $r['kept_settings']], [['title'], ['password', 'hook', 'services']], 'what was read is sent back'); same([$kept()['title'], $kept()['password'], $kept()['hook'], $kept()['services']], ['Ещё', SECRET, $saved['hook'], $services], 'the marks changed nothing');
            $r = $write(['password' => Values::FILLED]); same([$r['changed_settings'], $kept()['password']], [[], SECRET], 'only a mark');
            $s = $now['services']; $s['map']['title'] = 'Схема'; $write(['services' => $s]); $must = $services; $must['map']['title'] = 'Схема'; same($kept()['services'], $must, 'a neighbour inside a list of services');
            $refused(static function () use ($write) { $write(['services' => ['new' => ['api_key' => Values::FILLED]]]); }, 'a mark with nothing behind it', 'прежнего значения нет');
            $r = $write(['password' => SECRET.'-new']); same($kept()['password'], SECRET.'-new', 'a new password is taken as before');
            $write(['title' => Values::FILLED]); same($kept()['title'], Values::FILLED, 'an ordinary text of the same letters');
            // Refusals and failures.
            $refused(static function () use ($write) { $write(['password' => 'bad'.SECRET]); }, 'a wrong password', 'password: значение не подошло');
            $refused(static function () use ($write) { $write(['title' => 'bad']); }, 'the text of a check names a key', 'Рядом с');
            $refused(static function () use ($write) { $write(['boom' => 'x']); }, 'a failure of the component', 'Сломалось на');
            $refused(static function () use ($write) { $write(['boom' => 'db']); }, 'a failure of the database', 'внутренняя ошибка');
            $refused(static function () use ($write) { $write(['nothing' => 1]); }, 'an unknown setting', 'nothing');
            same($kept()['password'], SECRET.'-new', 'refusals changed nothing');
            $write(['password' => '']); same($kept()['password'], '', 'a password is taken away'); same($call('cms_component_settings_get_effective', ['component' => 'probeMail'])['settings']['password'], Values::EMPTY, 'and that is seen');
        }
        // Another site keeps its own record.
        $id = (int)$db->createCommand("SELECT id FROM cms_site WHERE id<>:id AND (is_default IS NULL OR is_default=0) ORDER BY id LIMIT 1", [':id' => $site->id])->queryScalar();
        if ($id) { $own = $row(MailSettings::class, ['password' => SECRET, 'title' => 'Филиал'], ['cms_site_id' => $id]); $r = $call('cms_component_settings_update', ['component' => 'probeMail', 'cms_site_id' => $id, 'attributes' => ['title' => 'Филиал 2', 'password' => Values::FILLED]]); $v = CmsComponentSettings::findOne($own)->value; same([$r['override'], $v['title'], $v['password']], ['site', 'Филиал 2', SECRET], 'the record of another site'); }
        // Every component that is really installed answers.
        foreach ($all['components'] as $one) { $call('cms_component_settings_get_effective', ['component' => $one['id']]); }
        check(strlen($log->text) > 1000 && strpos($log->text, SECRET) === false, 'no key in the log');
    } finally { $tx->rollBack(); }
    echo "OK: $checks checks\n";
}
