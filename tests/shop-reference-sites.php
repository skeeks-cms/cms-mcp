<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// Brands, collections and sections of an installation with several sites: nothing is hidden, what belongs to this site is marked and comes first.
// REFERENCE_SITES_TEST=local php tests/shop-reference-sites.php ; deliberate faults — tests/shop-reference-sites-faults.php
if (getenv('REFERENCE_SITES_TEST') !== 'local') { throw new RuntimeException('Set REFERENCE_SITES_TEST=local on a disposable local site.'); }
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
if ($src = getenv('REFERENCE_SITES_SRC')) { // a copy of src/ with a fault in it goes before the real one
    spl_autoload_register(static function ($class) use ($src) {
        $file = strpos($class, 'skeeks\\cms\\mcp\\') === 0 ? $src.'/'.str_replace('\\', '/', substr($class, 15)).'.php' : '';
        if ($file && is_file($file)) { require $file; }
    }, true, true);
}
use skeeks\cms\mcp\services\CmsTreeService;
use skeeks\cms\mcp\services\ShopCatalogReferenceService;
use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsUser;
use skeeks\cms\shop\models\CmsSite;
$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
$app = Yii::$app;
$db = $app->db;
$app->set('cache', new yii\caching\ArrayCache());
$tx = $db->beginTransaction();
try {
    $app->user->setIdentity(CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1)));
    $add = static function (string $table, array $row) use ($db): int { $db->createCommand()->insert('{{%'.$table.'}}', $row)->execute(); return (int)$db->lastInsertID; };
    $content = (int)$app->shop->contentProducts->id;
    $sites = $trees = $prices = [];
    foreach ([0, 1, 2] as $n) {
        $sites[$n] = $add('cms_site', ['name' => "Установка $n", 'is_active' => 1]);
        $trees[$n] = $add('cms_tree', ['cms_site_id' => $sites[$n], 'name' => "Главная $n", 'level' => 0, 'active' => 'Y', 'seo_h1' => '', 'priority' => 100]);
        if ($n < 2) { // the third site has no shop
            $add('shop_site', ['id' => $sites[$n], 'catalog_cms_tree_id' => $trees[$n], 'is_show_product_no_price' => 0, 'is_show_product_only_quantity' => 0]);
            $prices[$n] = $add('shop_type_price', ['cms_site_id' => $sites[$n], 'name' => 'Розничная', 'is_default' => 1]);
        }
    }
    $mark = 'refsites'.bin2hex(random_bytes(3));
    $add('cms_tree', ['cms_site_id' => $sites[0], 'pid' => $trees[0], 'name' => "$mark свой", 'code' => "$mark-a", 'dir' => "$mark-a", 'level' => 1, 'active' => 'Y', 'seo_h1' => '', 'priority' => 200]);
    // priority goes against the expected order: foreign ones stand first in the directory.
    $brands = $collections = [];
    foreach (['foreign' => 10, 'empty' => 20, 'own-late' => 300, 'own-early' => 30, 'off' => 5, 'hidden' => 40, 'both' => 30] as $name => $priority) {
        $brands[$name] = $add('shop_brand', ['name' => "$mark $name", 'code' => "$mark-$name", 'priority' => $priority, 'is_active' => $name === 'off' ? 0 : 1]);
        $collections[$name] = $add('shop_collection', ['name' => "$mark $name", 'code' => "$mark-$name", 'priority' => $priority, 'is_active' => $name === 'off' ? 0 : 1, 'shop_brand_id' => $brands[$name]]);
    }
    $product = static function (int $n, string $name, array $element = [], bool $hasPrice = true) use ($add, $content, $sites, $trees, $prices, $brands, $collections, $mark): void {
        static $i = 0;
        $i++;
        $id = $add('cms_content_element', $element + ['content_id' => $content, 'cms_site_id' => $sites[$n], 'tree_id' => $trees[$n], 'name' => "$mark $i", 'code' => "$mark-$i", 'active' => 'Y', 'published_at' => time() - 1000, 'meta_title' => '', 'seo_h1' => '']);
        $add('shop_product', ['id' => $id, 'product_type' => 'simple', 'brand_id' => $brands[$name], 'measure_code' => '796', 'quantity' => 1]);
        $hasPrice && $add('shop_product_price', ['product_id' => $id, 'type_price_id' => $prices[$n], 'price' => 100, 'currency_code' => 'RUB']);
        $add('shop_product2collection', ['shop_product_id' => $id, 'shop_collection_id' => $collections[$name]]);
    };
    foreach (['own-late', 'own-early', 'own-early', 'both', 'off'] as $name) { $product(0, $name); }
    foreach (['foreign', 'foreign', 'both'] as $name) { $product(1, $name); }
    $product(0, 'hidden', ['active' => 'N']);
    $product(0, 'hidden', [], false);

    /** The service as a new request of the site would have it. */
    $on = static function (int $n, string $class = ShopCatalogReferenceService::class) use ($app, $sites) {
        $app->cms->cmsSite = $site = CmsSite::findOne($sites[$n]);
        $app->skeeks->site = $site;
        (function () { $this->_shopUser = $this->_stores = $this->_supplierStores = $this->_supplierStoreIds = $this->_supplierStoreIdsSiteId = null; })->call($app->shop);
        return new $class;
    };
    $names = static function (array $page) use ($mark): array { return array_map(static function ($item) use ($mark) { return trim(str_replace($mark, '', $item['name'])); }, $page['items']); };
    $order = ['own-early', 'both', 'own-late', 'off', 'foreign', 'empty', 'hidden'];
    foreach (['brand' => $brands, 'collection' => $collections] as $kind => $ids) {
        $list = $kind.'List';
        $service = $on(0);
        $page = $service->$list(['q' => $mark]);
        check($names($page) === $order, "$kind: своя запись первой, дальше прежний порядок — ".implode(', ', $names($page)));
        check($page['total'] === 7, "$kind: ни одной записи не спрятано");
        $counts = array_combine($names($page), array_column($page['items'], 'shown_products_count'));
        check($counts === ['own-early' => 2, 'both' => 1, 'own-late' => 1, 'off' => 1, 'foreign' => 0, 'empty' => 0, 'hidden' => 0], "$kind: товары только этого сайта и только показанные — ".json_encode($counts));
        check(array_column($page['items'], 'is_shown_on_site') === [true, true, true, false, false, false, false], "$kind: признак; выключенная запись не видна, хотя товар есть");
        check($page['site']['cms_site_id'] === $sites[0] && $page['site']['shown_on_site'] === 3 && $page['site']['others'] === 4 && strpos($page['site']['hint'], 'shown_on_site=true') !== false, "$kind: сколько остальных и как их убрать");
        $read = [];
        for ($offset = 0; $offset < 7; $offset += 2) { $read = array_merge($read, $names($service->$list(['q' => $mark, 'limit' => 2, 'offset' => $offset]))); }
        check($read === $order, "$kind: страницами то же");
        $only = $service->$list(['q' => $mark, 'shown_on_site' => true]);
        check($names($only) === array_slice($order, 0, 3) && $only['total'] === 3 && $only['site']['others'] === 4 && strpos($only['site']['hint'], 'ищите без него') !== false, "$kind: только этого сайта");
        check($names($service->$list(['filters' => ['q' => 1, 'shown_on_site' => 'false'], 'q' => $mark])) === array_slice($order, 3), "$kind: все, кроме них, из filters");
        check($names($service->$list(['q' => $mark, 'is_active' => 0])) === ['off'], "$kind: прежний отбор");
        try { $service->$list(['shown_on_site' => 'да']); $said = ''; } catch (yii\base\UserException $e) { $said = $e->getMessage(); }
        check(strpos($said, 'true или false') !== false, "$kind: непонятный отбор");
        $get = $kind.'Get';
        $card = $service->$get(['id' => $ids['both']]);
        check($card['shown_products_count'] === 1 && $card['is_shown_on_site'] === true && $card['products_count'] === 2, "$kind: в карточке — товары этого сайта и, как раньше, все");

        $second = $on(1)->$list(['q' => $mark]);
        check($names($second) === ['foreign', 'both', 'off', 'empty', 'own-early', 'hidden', 'own-late'], "$kind: на втором сайте свои другие — ".implode(', ', $names($second)));

        $none = $on(2);
        $plain = $none->$list(['q' => $mark]);
        check($names($plain) === ['off', 'foreign', 'empty', 'own-early', 'both', 'hidden', 'own-late'] && !isset($plain['site']) && !isset($plain['items'][0]['is_shown_on_site']), "$kind: сайт без магазина отвечает как раньше");
        try { $none->$list(['shown_on_site' => true]); $said = ''; } catch (yii\base\UserException $e) { $said = $e->getMessage(); }
        check(strpos($said, '3.2.7.64') !== false, "$kind: отбор без магазина — понятный отказ");
    }

    $service = $on(0, CmsTreeService::class);
    $mine = (int)CmsTree::find()->andWhere(['cms_site_id' => $sites[0]])->count();
    $foreign = (int)CmsTree::find()->andWhere(['<>', 'cms_site_id', $sites[0]])->count();
    $page = $service->treeList(['limit' => 100]);
    check($page['total'] === $mine + $foreign && $page['site']['others'] === $foreign && strpos($page['site']['hint'], 'cms_site_id='.$sites[0]) !== false, 'разделы всех сайтов: сказано, сколько чужих');
    foreach ($page['items'] as $item) { check($item['is_this_site'] === ((int)$item['cms_site_id'] === $sites[0]), 'раздел: признак сайта'); }
    $page = $service->treeList(['cms_site_id' => $sites[0]]);
    check($page['total'] === 2 && !isset($page['site']) && array_column($page['items'], 'is_this_site') === [true, true], 'разделы этого сайта');
    $page = $service->treeList(['cms_site_id' => $sites[1]]);
    check($page['total'] === 1 && !isset($page['site']) && $page['items'][0]['is_this_site'] === false, 'разделы названного сайта');
    check(!isset($service->treeList(['pid' => $trees[0]])['site']), 'чужих среди найденных нет — и говорить не о чем');

    // Every field the services write is named in the schema.
    $tools = $app->cmsMcp->getTools();
    foreach (['brand' => 'brandWritable', 'collection' => 'collectionWritable'] as $kind => $property) {
        $writable = (function () use ($property) { return $this->$property; })->call(new ShopCatalogReferenceService);
        foreach (['create', 'update'] as $do) {
            $schema = $tools["shop_{$kind}_$do"]->getInputSchema()['properties'];
            // The counter of shows is not for an assistant, labels go as sticker_ids.
            check(!$lost = array_diff($writable, array_keys($schema), ['show_counter', 'shopCollectionStickers']), "shop_{$kind}_$do: в схеме нет ".implode(', ', $lost));
        }
        check(isset($tools["shop_{$kind}_list"]->getInputSchema()['properties']['shown_on_site']), "shop_{$kind}_list: отбор в схеме");
    }
    check(isset($tools['shop_collection_search']->getInputSchema()['properties']['shown_on_site']), 'shop_collection_search: отбор в схеме');

    // One site in the installation: nobody is foreign, the order stays as it was.
    $page = $on(0, get_class(new class extends ShopCatalogReferenceService { protected function hasManySites(): bool { return false; } }))->brandList(['q' => $mark]);
    check($names($page) === ['off', 'foreign', 'empty', 'own-early', 'both', 'hidden', 'own-late'] && $page['items'][3]['shown_products_count'] === 2, 'один сайт: прежние состав и порядок');
} finally {
    $tx->rollBack();
}
echo "OK: {$checks} checks, all changes rolled back.\n";
