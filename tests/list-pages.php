<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// Списки по страницам: ни одной записи дважды и ни одной пропущенной, даже когда у всех одинаковая сортировка.
// LIST_PAGES_TEST=local php tests/list-pages.php
if (getenv('LIST_PAGES_TEST') !== 'local') { throw new RuntimeException('Set LIST_PAGES_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsUser;
$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    $adminId = (int)(getenv('TEST_ADMIN_ID') ?: 1);
    Yii::$app->user->setIdentity(CmsUser::findOne($adminId));
    $siteId = (int)Yii::$app->skeeks->site->id;
    // Одинаковое всё, по чему списки сортируют; строки разной длины и с правками вперемешку: так база вернее расставит их по-разному.
    $tree = CmsTree::find()->andWhere(['cms_site_id' => $siteId, 'level' => 1])->one();
    for ($i = 0; $i < 230; $i++) {
        $db->createCommand()->insert('{{%cms_content}}', ['name' => 'Список '.str_repeat('x', $i % 40), 'code' => "list-pages-$i", 'priority' => 500])->execute();
        $db->createCommand()->insert('{{%cms_tree}}', ['cms_site_id' => $siteId, 'pid' => $tree->pid, 'level' => 1, 'priority' => 700, 'name' => 'Список '.str_repeat('y', $i % 30), 'code' => "list-pages-$i", 'dir' => "list-pages-$i", 'active' => 'Y', 'seo_h1' => ''])->execute();
        $i < 60 and $db->createCommand()->insert('{{%cms_user_schedule}}', ['cms_user_id' => $adminId, 'start_at' => 1700000000, 'end_at' => 1700003600])->execute();
    }
    $tools = Yii::$app->cmsMcp->getTools();
    $listed = 0;
    foreach ($tools as $name => $tool) {
        $schema = $tool->getInputSchema();
        $properties = (array)($schema['properties'] ?? []);
        if (!empty($schema['required']) || !isset($properties['limit'], $properties['offset']) || strpos($name, '_list') === false) { continue; }
        $limit = in_array($name, ['cms_content_list', 'cms_tree_list', 'cms_user_schedule_list'], true) ? 50 : 7;
        $ids = [];
        $total = null;
        for ($offset = 0; $offset === 0 || $offset < min($total, $limit * 5); $offset += $limit) {
            try { $page = $tool->execute(['limit' => $limit, 'offset' => $offset]); } catch (yii\base\UserException $e) { continue 2; } catch (yii\base\Exception $e) { continue 2; }
            Yii::getLogger()->messages = [];
            if (!isset($page['total'], $page['items'])) { continue 2; }
            $total = (int)$page['total'];
            foreach ($page['items'] as $item) { $id = $item['id'] ?? ($item['record']['id'] ?? null); if ($id !== null) { $ids[] = (int)$id; } }
        }
        check(count($ids) === count(array_unique($ids)), "$name: записи повторяются, ".count($ids).' строк, разных '.count(array_unique($ids)));
        if ($ids && $total <= $limit * 5) { check(count($ids) === $total, "$name: из $total найдено ".count($ids)); ++$listed; }
    }
    foreach (['cms_content_list' => [230, []], 'cms_tree_list' => [230, ['pid' => (int)$tree->pid]], 'cms_user_schedule_list' => [60, ['cms_user_id' => $adminId]]] as $name => [$least, $filter]) {
        check(isset($tools[$name]), $name);
        $seen = [];
        for ($offset = 0, $total = 1; $offset < $total; $offset += 50) {
            $page = $tools[$name]->execute(['limit' => 50, 'offset' => $offset] + $filter);
            Yii::getLogger()->messages = []; // журнал отладки держит каждый запрос
            $total = $page['total'];
            array_push($seen, ...array_column($page['items'], 'id'));
        }
        check($total >= $least && count($seen) === $total && count(array_unique($seen)) === $total, "$name: из $total разных ".count(array_unique($seen)));
    }
    check($listed >= 10, "Списков проверено целиком: $listed");
    // Порядок, который список называл сам, прежний, номер — только последним.
    $service = new class extends skeeks\cms\mcp\services\AbstractCmsService { public function order($q) { return $this->stableOrder($q)->orderBy; } };
    $t = CmsTree::tableName();
    foreach ([
        [CmsTree::find()->orderBy(['level' => SORT_ASC, 'priority' => SORT_DESC]), ['level' => SORT_ASC, 'priority' => SORT_DESC, "$t.id" => SORT_DESC]],
        [CmsTree::find()->orderBy(['id' => SORT_DESC]), ['id' => SORT_DESC]],
        [CmsTree::find()->orderBy(["$t.id" => SORT_ASC]), ["$t.id" => SORT_ASC]],
        [CmsTree::find()->alias('x')->orderBy(['x.id' => SORT_DESC, 'x.name' => SORT_ASC]), ['x.id' => SORT_DESC, 'x.name' => SORT_ASC]],
        [CmsTree::find()->alias('x')->orderBy(['p.id' => SORT_ASC]), ['p.id' => SORT_ASC, 'x.id' => SORT_ASC]],
        [CmsTree::find()->orderBy([]), ["$t.id" => SORT_ASC]],
    ] as $i => [$query, $right]) {
        check($service->order($query) === $right, "порядок $i: ".json_encode($query->orderBy));
    }
} finally {
    $tx->rollBack();
}
echo "OK: {$checks} checks, {$listed} lists read to the end, all changes rolled back.\n";
