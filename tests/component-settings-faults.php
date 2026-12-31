<?php
// Every rule of the settings of components is broken on purpose in a copy of the code: the two tests must notice each.
// COMPONENT_SETTINGS_TEST=local php tests/component-settings-faults.php [part/of, 1/4]
if (getenv('COMPONENT_SETTINGS_TEST') !== 'local') { throw new RuntimeException('Set COMPONENT_SETTINGS_TEST=local on a disposable local site.'); }
const S = 'services/CmsComponentSettingsService.php';
const V = 'services/ComponentSettingValues.php';
$admin = "    {\n        \$this->assertAdministrator();\n        ";
$faults = [
    'any employee reads the list' => [S, $admin.'$components = [];', "    {\n        \$components = [];"],
    'any employee reads a record' => [S, 'if (!$this->isOwn($arguments)) {', 'if (false) {'],
    'own personal settings are taken away' => [S, 'if (!$this->isOwn($arguments)) {', 'if (true) {'],
    'personal settings of anybody' => [S, "&& (string)\$arguments['user_id'] === (string)\\Yii::\$app->user->id", ''],
    'a list of roles instead of the right' => [S, '\Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)', '(\Yii::$app->authManager->getAssignment(CmsManager::ROLE_ADMIN, \Yii::$app->user->id) || \Yii::$app->authManager->getAssignment(CmsManager::ROLE_ROOT, \Yii::$app->user->id))'],
    'any employee reads the effective settings' => [S, $admin."\$component = \$this->resolveComponent(\$arguments['component']);\n        if (!\$this->isConf", "    {\n        \$component = \$this->resolveComponent(\$arguments['component']);\n        if (!\$this->isConf"],
    'any employee writes' => [S, "        \$this->assertAdministrator();\n        \$component = \$this->resolveComponent(\$arguments['component']);\n        if (!\$component instanceof CmsComponent)", "        \$component = \$this->resolveComponent(\$arguments['component']);\n        if (!\$component instanceof CmsComponent)"],
    'the list as it is' => [S, "\$this->page(\$query, \$arguments, [\$this, 'settingsData'])", '$this->page($query, $arguments)'],
    'a record as it is' => [S, "array_map([\$this, 'settingsData'], \$query->all())", "array_map([\$this, 'recordData'], \$query->all())"],
    'effective settings as they are' => [S, "'settings' => \$shown->show(\$values)];\n        }\n", "'settings' => \$values];\n        }\n"],
    'a behaviour of settings as it is' => [S, "'settings' => \$shown->show(\$values)];\n    }", "'settings' => \$values];\n    }"],
    'the answer after a change as it is' => [S, "'effective_settings' => \$shown->show(\$values)", "'effective_settings' => \$values"],
    'any component of the site is read' => [S, 'if (!$this->isConfigurable($component)) {', 'if (false) {'],
    'a mark is written over the key' => [S, '$attributes[$name] = $shown->restore($name, $value, $saved);', ''],
    'what was only read counts as changed' => [S, 'if (ComponentSettingValues::hasMarks($value) && ', 'if (false && '],
    'the text of a check as it is' => [S, '$shown->errors($component->errors, $attributes)', '$this->errorsArray($component->errors)'],
    'earlier keys in the text of a check' => [S, '$shown->show($component->getAttributes($allowed));', ''],
    'a failure as it is' => [S, 'throw $this->withoutValues($e, $shown);', 'throw $e;'],
    'a failure of the database as it is' => [S, '$e instanceof \yii\db\Exception || ', 'false || '],
    'names are not looked at' => [V, 'return (bool)preg_match(self::SECRET, self::words($name));', 'return false;'],
    'camelCase is not taken apart' => [V, 'return strtolower(preg_replace(', 'return strtolower(true ? $name : preg_replace('],
    'values are not looked at' => [V, "        if (!is_string(\$value)) {\n            return false;\n        }\n", "        return false;\n"],
    'a key in an address' => [V, "strpos(\$value, '<') === false && preg_match(self::REVEALS_IN_ADDRESS, \$value)", 'false'],
    'a key in markup hides the text' => [V, "strpos(\$value, '<') === false && preg_match(self::REVEALS_IN_ADDRESS", 'preg_match(self::REVEALS_IN_ADDRESS'],
    'a key in JSON' => [V, 'is_array($data) && self::hasMarks(', 'false && self::hasMarks('],
    'a serialized value' => [V, "return (bool)preg_match('~^[aO]:\\d+:~', \$value);", 'return false;'],
    'counters are hidden' => [V, "|| in_array(\$name, self::PUBLISHED, true)", ''],
    'the length of a password is hidden' => [V, "in_array(\$name, self::PLAIN, true) || ", ''],
    'the same name of a foreign component is open' => [V, 'in_array($name, self::PUBLISHED, true)) && $this->isOurs($name)', 'in_array($name, self::PUBLISHED, true))'],
    'a foreign field is open' => [V, '$this->view($name, $value, !$this->isOurs($name), 0);', '$this->view($name, $value, false, 0);'],
    'our field is closed in a component of a project' => [V, "strpos(\$property ? \$property->getDeclaringClass()->getName() : \$this->class, 'skeeks\\\\')", "strpos(\$this->class, 'skeeks\\\\')"],
    'nested handlers are open' => [V, "\$strict = \$strict || isset(\$value['class']);", ''],
    'nested values are not looked at' => [V, "\$this->view(\$of, \$one, \$strict, \$depth + 1)", '$one'],
    'a pair of a name and a value' => [V, "\$key === 'value' && is_string(\$pair)", 'false && is_string($pair)'],
    'a list with the name of a key' => [V, '$depth > 8 || $this->isSecretName($name)', '$depth > 8'],
    'the kind of the field is not looked at' => [V, '($depth === 0 && $this->fieldIs($name, PasswordField::class))', 'false'],
    'a choice of a foreign component is closed' => [V, '$this->fieldIs($name, SelectField::class)', 'false'],
    'a number of a foreign component is closed' => [V, '$this->fieldIs($name, NumberField::class) || ', ''],
    'yes and no are closed' => [V, 'if ($this->isFlag($name, $value) || ', 'if ('],
    'an empty key is not told' => [V, '$empty ? self::EMPTY : self::FILLED', 'self::FILLED'],
    'an absent key is not told' => [V, '$this->isSecretName($name) && $value === null ? self::EMPTY : $value', '$value'],
    'the mark becomes the password' => [V, '&& $this->isMark($name, $sent, $saved) ? $saved : $sent', '&& false ? $saved : $sent'],
    'any text like a mark is lost' => [V, '&& $this->isMark($name, $sent, $saved) ?', '?'],
    'keys go to the row by its place' => [V, 'if (is_int($key)) {', 'if (false) {'],
    'rows alike are taken for one' => [V, 'if (count($same) !== 1) {', 'if (!$same) {'],
    'a mark with nothing behind it' => [V, 'if (!array_key_exists($from, $saved)) {', 'if (false) {'],
    'errors of a closed field as they are' => [V, "\$isClosed ? ['значение не подошло'] : (array)\$messages", '(array)$messages'],
    'nothing is taken out of a text' => [V, "\$hidden ? str_replace(\$hidden, '…', \$text) : \$text", '$text'],
];
[$part, $of] = array_map('intval', explode('/', $argv[1] ?? '1/1'));
$missed = 0; $done = 0; $no = 0;
foreach ($faults as $what => [$file, $from, $to]) {
    if ($no++ % $of !== $part - 1) { continue; }
    $dir = sys_get_temp_dir().'/cs-fault-'.getmypid();
    $code = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__).'/src/'.$file));
    if (substr_count($code, $from) < 1) { echo "NOT FOUND: $what\n"; ++$missed; continue; }
    @mkdir(dirname("$dir/$file"), 0777, true);
    file_put_contents("$dir/$file", str_replace($from, $to, $code));
    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg("$dir/$file").' 2>&1', $lint, $broken);
    $line = '';
    foreach ($broken ? [] : ['component-setting-values', 'component-settings'] as $test) {
        $out = [];
        exec('COMPONENT_SETTINGS_SRC='.escapeshellarg($dir).' TEST_VENDOR='.escapeshellarg((getenv('TEST_APP_ROOT') ?: '/app').'/vendor').' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__."/$test.php").' 2>&1', $out, $result);
        // Noticed — by a check or by a refusal where none was expected, not by a broken file.
        $line = current(preg_grep('~FAIL|UserException: |ForbiddenHttpException: ~', $out)) ?: '';
        if ($result !== 0 && $line !== '') { break; }
        $line = '';
    }
    unlink("$dir/$file"); rmdir(dirname("$dir/$file")); rmdir($dir);
    if ($line === "") { echo "MISSED: $what — ".$result." ".mb_substr(strip_tags(implode(" ", $out)), 0, 600)."\n"; ++$missed; } else { ++$done; if (getenv('SAY')) { echo "noticed: $what — ".mb_substr($line, 0, 170)."\n"; } }
}
echo ($missed ? "FAILED: $missed of " : 'OK: ').($missed + $done)." faults\n";
exit($missed ? 1 : 0);
