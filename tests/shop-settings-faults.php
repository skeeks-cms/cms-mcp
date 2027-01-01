<?php
// Every rule of the settings of the shop is broken on purpose in a copy of the code: shop-settings.php must notice each.
// SHOP_SETTINGS_TEST=local php tests/shop-settings-faults.php [part/of, 1/3]
if (getenv('SHOP_SETTINGS_TEST') !== 'local') { throw new RuntimeException('Set SHOP_SETTINGS_TEST=local on a disposable local site.'); }
const S = 'services/ShopSettingsService.php';
const H = 'services/ShopHandlerSettings.php';
const P = 'tools/ShopToolProvider.php';
$faults = [
    'any employee may' => [S, "!\\Yii::\$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)", 'false'],
    'writing by the right to read' => [P, "'cms.shop.settings.write',[\$service", "'cms.shop.settings.read',[\$service"],
    'the right of components is enough' => [P, "'cms.shop.settings.read',[\$service,'settingsGet']", "'cms.settings.read',[\$service,'settingsGet']"],
    'another site by its number' => [S, "\$this->number(\$arguments['cms_site_id']) !== (int)\$site->id", 'false'],
    'records of every site' => [S, "->andWhere([\$class::tableName().'.cms_site_id' => \$siteId])", ''],
    'a section of any site' => [S, ", 'cms_site_id' => (int)\$shop->id]) : null", ']) : null'],
    'properties of any site' => [S, "->andWhere(['or', [\$table.'.cms_site_id' => \$siteId], [\$table.'.cms_site_id' => null]])", ''],
    'no check of the catalog section' => [S, 'if (!$shop->catalogMainCmsTree)', 'if (false)'],
    'an unknown field is open' => [H, "\$data = ['kind' => 'closed',", "\$data = ['kind' => 'text',"],
    'a key in a list is open' => [H, ' && !preg_match(self::SECRET, $name)', ''],
    'the value of a key instead of «filled»' => [H, '$this->isFilled($name) ? self::FILLED : self::EMPTY]', '$this->handler->{$name}]'],
    'keys are taken' => [H, "if (\$field === null || \$field['kind'] === 'closed') {", 'if ($field === null) {'],
    'a key beside handler_settings is just unknown' => [S, "preg_match(ShopHandlerSettings::NEEDED, (string)\$name) || in_array(\$name, ['component_config', 'config'], true)", 'false'],
    'switched on without keys' => [S, '$this->assertReady($handler, $model, $where, $isNew);', ''],
    'only what the handler itself requires' => [H, "&& preg_match(self::NEEDED, \$name)", '&& false'],
    'the rules of the handler are not asked' => [H, '(isset($errors[$name]) && ($isClosed', '(false && ($isClosed'],
    'the handler is not asked about new settings' => [H, '$changed && !$this->handler->validate(array_keys($changed))', 'false'],
    'keys are lost with another handler' => [S, "\$changed && \$old !== '' && \$this->handler(\$model)->hasFilledKeys()", 'false'],
    'settings are written over the keys' => [S, 'array_merge($config, $change)', '$change'],
    'a handler that is gone may be switched on' => [S, 'if (!$handler->isInstalled()) {
            throw', 'if (false) {
            throw'],
    'a failure is told as it is' => [S, "throw new UserException('Настройки магазина: внутренняя ошибка, место записано в журнал сайта. Ничего не изменено.');", 'throw $e;'],
    'the text of a failure in the log' => [S, "get_class(\$e).' в '", "\$e->getMessage().' в '"],
    'a wrong address is repeated' => [S, "'адрес №'.(\$no + 1).' записан неверно'", "'адрес №'.(\$no + 1).' записан неверно: '.\$email"],
    'an unknown name is repeated as it is' => [H, "preg_match('~^[A-Za-z_][A-Za-z0-9_-]{0,39}$~', \$name)", 'true'],
    'no transaction' => [S, '$transaction->isActive && $transaction->rollBack();', '$transaction->isActive && $transaction->commit();'],
    'a dry run is saved' => [S, "\$transaction->rollBack();
            } else {", "\$transaction->commit();
            } else {"],
    'a dry run gives numbers' => [S, '$result = $this->withoutNumbers($result, $made);', ''],
    'dry_run of any kind' => [S, "if (\$dry === null) {", 'if (false) {'],
    'the memory is not renewed' => [S, "\\Yii::\$app->cache && TagDependency::invalidate(", 'false && TagDependency::invalidate('],
    'the page keeps the old settings' => [S, "unset(\$known->shopSite);", ''],
    'twins' => [S, "if (\$item !== \$model && \$this->same((string)\$item->name, \$name)) {", 'if (false) {'],
    'the whole record is checked' => [S, '$shop->validate(array_keys($changes))', '$shop->validate()'],
    'the whole record is written' => [S, '$model->isNewRecord ? null : $names)) {', 'null)) {'],
    'an unknown setting is let through' => [S, 'if ($unknown = array_diff(array_keys($settings), array_keys(self::SETTINGS))) {', 'if (false) {'],
    'an unknown field is let through' => [S, 'if ($unknown = array_diff(array_keys($row), $fields)) {', 'if (false) {'],
    'an unknown argument is let through' => [S, "if (\$unknown = array_diff(array_keys(\$arguments), \$known, ['cms_site_id'])) {", 'if (false) {'],
    'words are yes' => [S, "throw \$refuse('нужно true или false');", 'return 1;'],
    'any choice' => [S, "if (!(is_int(\$value) || is_string(\$value)) || !isset(\$allowed[\$value])) {", 'if (false) {'],
    'no required field at all' => [S, '!is_array($value) || !$value || array_filter(', '!is_array($value) || array_filter('],
    'any sum' => [S, "throw new UserException(\$where.': нужно число от 0", "return (float)\$value; throw new UserException(\$where.': нужно число от 0"],
    'scripts in a description' => [S, 'HtmlPurifier::process((string)$row[\'description\'])', "(string)\$row['description']"],
    'tags in a name' => [S, " || strpbrk(\$name, '<>') !== false", ''],
    'a link to a switched off payment' => [S, '(int)$pay->is_active !== 1 && !in_array(', 'false && !in_array('],
    'links are not saved' => [S, '$model->shopPaySystems = $links;', ''],
    'new ones do not stand last' => [S, '$item->priority; }, $items)) + 10 : 10', '$item->priority; }, $items)) - 10 : 10'],
    'unchanged is written' => [S, 'is_numeric($old) && is_numeric($new) ? (float)$old !== (float)$new :', ''],
    'no warnings about deliveries' => [S, 'if ($links && !array_filter($links, $on)) {', 'if (false) {'],
    'no warnings about a pick-up point' => [S, "if (\$delivery->component === 'pickup' && ", 'if (false && '],
    'no warnings about handlers' => [S, "if (\$item->component && (!(", 'if (false && (!('],
];
[$part, $of] = array_map('intval', explode('/', $argv[1] ?? '1/1'));
$missed = 0; $done = 0; $no = 0;
foreach ($faults as $what => [$file, $from, $to]) {
    [$from, $to] = str_replace("\r\n", "\n", [$from, $to]); // на Windows git отдаёт файл с другими концами строк
    if ($no++ % $of !== $part - 1) { continue; }
    $dir = sys_get_temp_dir().'/ss-fault-'.getmypid();
    $code = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__).'/src/'.$file));
    if (substr_count($code, $from) < 1) { echo "NOT FOUND: $what\n"; ++$missed; continue; }
    @mkdir(dirname("$dir/$file"), 0777, true);
    file_put_contents("$dir/$file", str_replace($from, $to, $code));
    // Noticed — by a check or by a refusal where none was expected, not by a broken file. A neighbour in the database is no notice: once more.
    for ($try = 1; $try <= 4; $try++) {
        $out = [];
        exec('SHOP_SETTINGS_SRC='.escapeshellarg($dir).' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/shop-settings.php').' 2>&1', $out, $result);
        $line = current(preg_grep('~FAIL|UserException: (?!Настройки магазина: внутренняя)|ForbiddenHttpException: ~u', $out)) ?: '';
        if ($result === 0 || $line !== '') { break; }
    }
    unlink("$dir/$file"); rmdir(dirname("$dir/$file")); rmdir($dir);
    if ($result === 0 || $line === '') { echo "MISSED: $what — ".mb_substr((string)end($out), 0, 200)."\n"; ++$missed; } else { ++$done; if (getenv('SAY')) { echo "noticed: $what — ".mb_substr($line, 0, 170)."\n"; } }
}
echo ($missed ? "FAILED: $missed of " : 'OK: ').($missed + $done)." faults\n";
exit($missed ? 1 : 0);
