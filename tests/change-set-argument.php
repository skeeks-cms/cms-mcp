<?php
// change_set_id («only the draft»): a tool that does not know it refuses before it runs, whatever package it comes from; the four
// tools of texts go to the change sets of another package. Nothing is written.
// CHANGE_SET_TEST=local php tests/change-set-argument.php
if (getenv('CHANGE_SET_TEST') !== 'local') { throw new RuntimeException('Set CHANGE_SET_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
use skeeks\cms\mcp\McpComponent;
use skeeks\cms\mcp\tools\CallbackTool;
use skeeks\cms\mcp\tools\ChangeSetsInterface;

$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
function refused($callback, $says, $message) {
    try { $callback(); } catch (yii\base\UserException $e) { check(mb_strpos($e->getMessage(), $says) !== false, $message.' — '.$e->getMessage()); return; }
    throw new RuntimeException('FAIL, not refused: '.$message);
}
class AnyKey { public $client_id = 7; public $client; public function hasScope($scope) { return true; } }
class TestSets implements ChangeSetsInterface {
    public static $calls = [];
    public function draftTools(): array { return ['site_text' => ['change_set_id' => ['type' => 'integer'], 'more' => ['type' => 'string']], 'no_such_tool' => ['change_set_id' => ['type' => 'integer']]]; }
    public function execute(string $tool, array $arguments): array { self::$calls[] = [$tool, $arguments]; return ['state' => 'draft']; }
}
$ran = [];
$tool = static function (string $name, $properties = []) use (&$ran) {
    return Yii::createObject(['class' => CallbackTool::class, 'name' => $name, 'description' => $name, 'requiredScope' => '', 'inputSchema' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => true],
        'callback' => static function (array $arguments) use (&$ran, $name) { $ran[] = $name; return ['state' => 'published']; }]);
};
$component = static function (array $tools, $sets) {
    $mcp = new McpComponent(['toolProviders' => [], 'paramsKey' => 'none', 'permissionName' => null, 'enableApiLogging' => false, 'changeSets' => $sets]);
    (function () use ($tools) { $this->_tools = null; $this->tools = array_map(static function ($tool) { return static function () use ($tool) { return $tool; }; }, $tools); })->call($mcp);
    return $mcp;
};
$key = new AnyKey();
$tools = [$tool('site_text', ['text' => ['type' => 'string']]), $tool('plain'), $tool('object_schema', (object)[]), $tool('own', ['change_set_id' => ['type' => 'integer']])];

// ---------- without a package of change sets ----------
$mcp = $component($tools, []);
check(!isset($mcp->getTool('site_text')->getInputSchema()['properties']['change_set_id']), 'No sets: no such argument in the schema');
foreach (['site_text', 'plain', 'object_schema'] as $name) {
    refused(static function () use ($mcp, $name, $key) { $mcp->executeTool($name, ['change_set_id' => 5], $key); }, 'не работает с набором', $name);
}
check($ran === [], 'None of them has run');
$mcp->executeTool('site_text', ['text' => 'a'], $key);
$mcp->executeTool('own', ['change_set_id' => 5], $key);
check($ran === ['site_text', 'own'], 'Without the argument, and with a tool that names it, everything is as before');

// ---------- with one ----------
$ran = [];
$mcp = $component($tools, ['test' => TestSets::class, 'off' => null]);
$schema = $mcp->getTool('site_text')->getInputSchema()['properties'];
check(isset($schema['change_set_id'], $schema['more'], $schema['text']) && !isset($mcp->getTools()['no_such_tool']), 'The arguments are added to a tool that is there');
check($mcp->executeTool('site_text', ['change_set_id' => 5, 'text' => 'b'], $key) === ['state' => 'draft'] && TestSets::$calls === [['site_text', ['change_set_id' => 5, 'text' => 'b']]] && $ran === [], 'The draft is changed, the tool itself does not run');
check($mcp->executeTool('site_text', ['text' => 'b'], $key) === ['state' => 'published'], 'Without the number — the site');
refused(static function () use ($mcp, $key) { $mcp->executeTool('plain', ['change_set_id' => 5], $key); }, 'не работает с набором', 'A tool the sets do not know');
$ran = TestSets::$calls = [];
foreach ([null, 0, -1, '', '0', 'x', '5x', true, [], [5], 1.5] as $value) {
    refused(static function () use ($mcp, $key, $value) { $mcp->executeTool('site_text', ['change_set_id' => $value], $key); }, 'номер набора', 'A number that is not one: '.json_encode($value));
}
foreach ([['changeSetId' => 5], ['Change_Set_Id' => 5], ['change-set-id' => 5], ['attributes' => ['change_set_id' => 5]], ['a' => [['b' => ['change_set_id' => 5]]]], ['change_set_id' => 5, 'config' => ['change_set_id' => 5]]] as $wrong) {
    foreach (['site_text', 'plain'] as $name) {
        refused(static function () use ($mcp, $key, $wrong, $name) { $mcp->executeTool($name, $wrong, $key); }, 'верхнем уровне', 'Out of place: '.json_encode($wrong));
    }
}
check($ran === [] && TestSets::$calls === [], 'Nothing has run');

// ---------- the tools of this site ----------
$count = 0;
foreach (Yii::$app->cmsMcp->getTools() as $name => $one) {
    if (!isset(((array)($one->getInputSchema()['properties'] ?? []))['change_set_id'])) {
        refused(static function () use ($name, $key) { Yii::$app->user->setIdentity(null); $mcp = Yii::$app->cmsMcp; $was = $mcp->permissionName; $mcp->permissionName = null; try { $mcp->executeTool($name, ['id' => 1, 'change_set_id' => 1], $key); } finally { $mcp->permissionName = $was; } }, 'не работает с набором', $name);
        $count++;
    }
}
check($count > 50, 'Tools of the site: '.$count);
echo "OK, $checks checks, $count tools of the site refuse\n";
