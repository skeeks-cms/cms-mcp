<?php
// What of the settings of a component the API shows, without a site and a database: php tests/component-setting-values.php (PHP 7.4 and later).
// TEST_VENDOR — the vendor directory with yiisoft/yii2 and skeeks/yii2-form; deliberate faults — tests/component-settings-faults.php
namespace {
    $vendor = getenv('TEST_VENDOR') ?: '/app/vendor';
    error_reporting(E_ALL & ~E_DEPRECATED);
    require $vendor.'/yiisoft/yii2/Yii.php';
    spl_autoload_register(static function ($class) use ($vendor) {
        $src = getenv('COMPONENT_SETTINGS_SRC');
        foreach (array_filter([['skeeks\\cms\\mcp\\', $src], ['skeeks\\cms\\mcp\\', dirname(__DIR__).'/src'], ['skeeks\\yii2\\form\\', $vendor.'/skeeks/yii2-form/src'], ['skeeks\\yii2\\form\\', getenv('TEST_FORM')]], static function ($one) { return $one[1]; }) as $one) {
            $file = $one[1].'/'.str_replace('\\', '/', substr($class, strlen($one[0]))).'.php';
            if (strpos($class, $one[0]) === 0 && is_file($file)) { require $file; return; }
        }
    });
}

namespace skeeks\cms\probe {
    class Settings extends \yii\base\Component
    {
        public $title = '';
        public $transport_host = '';
        public $transport_password = '';
        public $geocoderApiKey = '';
        public $maxKeywordsLength = 10;
        public $is_header_auth = 0;
        public $pass_required_length = 8;
        public $note = '';
        public $header_content = '';
        public $countersContent = '';
        public $handlers = [];
        public $code_word = '';
        public $rows = [];
        public function getConfigFormFields() { return ['main' => ['class' => \skeeks\yii2\form\fields\FieldSet::class, 'fields' => ['title', 'code_word' => ['class' => \skeeks\yii2\form\fields\PasswordField::class]]]]; }
    }
}

namespace vendorx {
    class Settings extends \yii\base\Component
    {
        public $point = '';
        public $support_phone = '';
        public $count = 5;
        public $number = '';
        public $mode = '';
        public $api_token = '';
        public $is_on = 0;
        public $header_content = '';
        public $size = '';
        public $token_kind = '';
        public function getConfigFormFields() { return ['mode' => ['class' => \skeeks\yii2\form\fields\SelectField::class, 'items' => ['a' => 'A']], 'token_kind' => ['class' => \skeeks\yii2\form\fields\SelectField::class, 'items' => ['a' => 'A']], 'size' => ['class' => \skeeks\yii2\form\fields\NumberField::class], 'point']; }
    }
    /** A component of a project: ours, with one field of its own. */
    class Child extends \skeeks\cms\probe\Settings
    {
        public $extra = '';
    }
}

namespace {
    use skeeks\cms\mcp\services\ComponentSettingValues as Values;

    const SECRET = 'S3cr3t-Zx81';
    $checks = 0;
    function check($value, $message) { global $checks; if (!$value) { fwrite(STDERR, 'FAIL: '.$message."\n"); exit(1); } ++$checks; }
    function same($is, $must, $message) { check($is === $must, $message.' — '.json_encode($is, JSON_UNESCAPED_UNICODE)); }
    function refused($callback, $message) { try { $callback(); } catch (\yii\base\UserException $e) { check(strpos($e->getMessage(), SECRET) === false, $message.': the refusal repeats a value'); check(mb_strpos($e->getMessage(), 'Ничего не изменено') !== false, $message); return; } check(false, 'not refused: '.$message); }

    $ours = new Values('skeeks\cms\probe\Settings', new skeeks\cms\probe\Settings());
    $their = new Values('vendorx\Settings', new vendorx\Settings());
    $child = new Values('vendorx\Child', new vendorx\Child());

    // Our packages: ordinary settings are read as they are.
    foreach (['title' => 'Лавка', 'transport_host' => 'smtp.example.test', 'maxKeywordsLength' => 250, 'is_header_auth' => 1, 'pass_required_length' => 10, 'note' => "Звоните\n+7 900 000-00-00", 'rows' => ['a', 'b'],
        'header_content' => '<script src="https://maps.example/?apikey='.SECRET.'"></script>', 'countersContent' => 'ym("key='.SECRET.'"); https://u:p@counter.example/x'] as $name => $value) {
        same($ours->showOne($name, $value), $value, 'open: '.$name);
        same($child->showOne($name, $value), $value, 'open in a component of a project made from ours: '.$name);
    }
    foreach (['logo' => '/uploads/all/ab/c1/2f/1234567890abcdef1234567890abcdef.png', 'note' => 'col-lg-3-product-item-wide-block', 'text' => '<a href="https://example.test/?key=1">x</a>', 'about' => 'basic functionality'] as $name => $value) {
        same($ours->showOne($name, $value), $value, 'not a secret: '.$value);
    }
    // Names of keys and passwords, in any spelling.
    foreach (['transport_password', 'geocoderApiKey', 'suggest_apikey', 'sMerchantPass1', 'terminal_key', 'secure', 'login', 'transport_username', 'private_key', 'webhookSecret', 'tokenHash', 'githubClientSecret', 'key', 'ikn', 'dsn', 'proxy', 'account', 'open_api_cert'] as $name) {
        same($ours->showOne($name, SECRET), Values::FILLED, 'a key by its name: '.$name);
        same($ours->showOne($name, 12345678), Values::FILLED, 'a key of digits: '.$name);
        same($ours->showOne($name, ''), Values::EMPTY, 'an empty key: '.$name);
        same($ours->showOne($name, null), Values::EMPTY, 'no key: '.$name);
        same($ours->showOne($name, ['x' => ['y' => SECRET]]), Values::FILLED, 'a key as a list: '.$name);
    }
    same($ours->showOne('code_word', SECRET), Values::FILLED, 'a password by the kind of the field');
    // Values that tell a secret whatever the name.
    foreach (['https://user:'.SECRET.'@example.test/x', 'mysql:host=db;password='.SECRET, "-----BEGIN RSA PRIVATE KEY-----\nabc", '123456789:AAabcdefghijklmnopqrstuvwxyz0123456', 'Bearer abcdefghij0123456789', 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0.x', 'aB3dE5gH7jK9mN1pQ3sT5vW7x', md5('x'),
        'https://example.test/hook?token='.SECRET, '{"password":"'.SECRET.'"}', 'a:1:{s:1:"x";s:3:"abc";}'] as $value) {
        same($ours->showOne('note', $value), Values::FILLED, 'told by the value: '.$value);
    }
    // Nested settings.
    $handlers = ['pay' => ['class' => 'x\Pay', 'login' => 'shop', 'point' => SECRET, 'is_test' => 1, 'ttl' => 5, 'options' => ['url' => 'https://a:'.SECRET.'@b.test']], 'plain' => ['title' => 'Да', 'api_key' => SECRET]];
    same($ours->showOne('handlers', $handlers), ['pay' => ['class' => 'x\Pay', 'login' => Values::FILLED, 'point' => Values::FILLED, 'is_test' => 1, 'ttl' => 5, 'options' => ['url' => Values::FILLED]], 'plain' => ['title' => 'Да', 'api_key' => Values::FILLED]], 'nested handlers');
    same($ours->showOne('rows', [['name' => 'password', 'value' => SECRET], ['name' => 'Цвет', 'value' => 'синий']]), [['name' => 'password', 'value' => Values::FILLED], ['name' => 'Цвет', 'value' => 'синий']], 'a pair of a name and a value');
    same($ours->showOne('rows', [function () { return SECRET; }, (object)['password' => SECRET]]), [['class' => 'Closure'], ['password' => Values::FILLED]], 'objects');
    // A component of somebody else: what is not known is closed.
    foreach (['point' => 'x', 'number' => 1234, 'api_token' => SECRET, 'header_content' => 'x', 'unknown' => 'x', 'token_kind' => 'a'] as $name => $value) { same($their->showOne($name, $value), Values::FILLED, 'closed: '.$name); }
    foreach (['support_phone' => '+7 900', 'count' => 7, 'mode' => 'a', 'is_on' => 1, 'point' => '', 'size' => 5] as $name => $value) { same($their->showOne($name, $value), $value, 'open: '.$name); }
    same($their->showOne('header_content', 'https://a:'.SECRET.'@b.test'), Values::FILLED, 'the same name in a foreign component');
    same($child->showOne('extra', 'x'), Values::FILLED, 'an own field of a component of a project');
    same((new Values('gone\Settings'))->show(['anything' => 'x', 'enabled' => 1, 'title' => 'T']), ['anything' => Values::FILLED, 'enabled' => 1, 'title' => 'T'], 'a component that is not installed');
    same((new Values('skeeks\cms\gone\Settings'))->show(['anything' => 'x', 'password' => SECRET]), ['anything' => 'x', 'password' => Values::FILLED], 'our component that is not installed');

    // Back: a mark is never a value.
    same($ours->restore('transport_password', Values::FILLED, SECRET), SECRET, 'the mark keeps the password');
    same($ours->restore('transport_password', Values::EMPTY, SECRET), SECRET, 'the other mark keeps it as well');
    same($ours->restore('transport_password', Values::FILLED, ''), '', 'the mark of an empty password does not become one');
    same($ours->restore('transport_password', 'new', SECRET), 'new', 'a new password');
    same($ours->restore('transport_password', '', SECRET), '', 'the password is taken away');
    same($ours->restore('note', Values::FILLED, 'обычный'), Values::FILLED, 'an ordinary text of the same letters');
    same($ours->restore('note', Values::FILLED, 'https://u:'.SECRET.'@b.test'), 'https://u:'.SECRET.'@b.test', 'the mark in place of an address with a password');
    same($their->restore('point', Values::FILLED, 'x'), 'x', 'the mark of an unknown field');
    $sent = $ours->showOne('handlers', $handlers); $sent['plain']['title'] = 'Нет';
    $must = $handlers; $must['plain']['title'] = 'Нет';
    same($ours->restore('handlers', $sent, $handlers), $must, 'a neighbour of nested keys is changed, the keys stay');
    $rows = [['title' => 'A', 'token' => SECRET.'1'], ['title' => 'B', 'token' => SECRET.'2']];
    same($ours->restore('rows', array_reverse($ours->showOne('rows', $rows)), $rows), array_reverse($rows), 'rows changed places with their keys');
    refused(function () use ($ours, $rows) { $s = $ours->showOne('rows', $rows); $s[0]['title'] = 'C'; $ours->restore('rows', $s, $rows); }, 'a changed row of a list');
    refused(function () use ($ours) { $r = [['title' => 'A', 'token' => SECRET.'1'], ['title' => 'A', 'token' => SECRET.'2']]; $ours->restore('rows', $ours->showOne('rows', $r), $r); }, 'two rows alike');
    refused(function () use ($ours, $handlers) { $ours->restore('handlers', ['new' => ['api_key' => Values::FILLED]], $handlers); }, 'a mark with nothing behind it');

    // Refusals.
    $v = new Values('skeeks\cms\probe\Settings', new skeeks\cms\probe\Settings());
    same($v->errors(['transport_password' => ['«'.substr(SECRET, 0, 6).'» не подходит'], 'title' => ['Слишком длинно']], ['transport_password' => SECRET, 'title' => 'x']), 'transport_password: значение не подошло; title: Слишком длинно', 'errors of a check');
    $v->show(['transport_password' => SECRET, 'handlers' => ['a' => ['api_key' => 'Nested-77']]]);
    same($v->clean('нет '.SECRET.' и Nested-77'), 'нет … и …', 'values in a text');
    echo "OK: $checks checks, PHP ".PHP_VERSION."\n";
}
