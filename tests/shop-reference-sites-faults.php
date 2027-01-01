<?php
// Every rule of the lists is broken on purpose in a copy of the code: shop-reference-sites.php must notice each.
// REFERENCE_SITES_TEST=local php tests/shop-reference-sites-faults.php
if (getenv('REFERENCE_SITES_TEST') !== 'local') { throw new RuntimeException('Set REFERENCE_SITES_TEST=local on a disposable local site.'); }
const S = 'services/ShopCatalogReferenceService.php';
const T = 'services/CmsTreeService.php';
const P = 'tools/ShopToolProvider.php';
$faults = [
    'foreign ones are hidden' => [S, 'if ($only !== null) {
            $query->andWhere(', 'if (true) {
            $query->andWhere('],
    'own ones are not first' => [S, 'return (int)CmsSite::find()->count() > 1;', 'return false;'],
    'a new order with one site too' => [S, '$this->hasManySites() ?', 'true ?'],
    'a switched off one is shown' => [S, '$count > 0 && (int)$model->is_active === 1', '$count > 0'],
    'a switched off one is counted' => [S, '($table.is_active = 1 AND $table.id IN (', '(1 = 1 AND $table.id IN ('],
    'brands instead of collections' => [S, '$class === ShopBrand::class ? $counts->brands() : $counts->collections()', '$counts->brands()'],
    'the filter the other way round' => [S, '$only ? $own : "NOT $own"', '$only ? "NOT $own" : $own'],
    'a filter in filters is lost' => [S, "?? ((array)(\$arguments['filters'] ?? []))['shown_on_site']", ''],
    'a filter of any kind' => [S, 'if ($flag === null) {', 'if (false) {'],
    'the filter is silently ignored' => [S, 'if ($only !== null) {
                throw', 'if (false) {
                throw'],
    'a site without a shop' => [S, ' && isset(\Yii::$app->skeeks->site->shopSite)', ''],
    'no number in the card' => [S, "return \$this->brandData(\$m,true)+\$this->shownState(\$m);", 'return $this->brandData($m,true);'],
    'others are not counted' => [S, "'others' => \$total - \$ownTotal,", "'others' => 0,"],
    'sections: others are not named' => [T, 'return $others ? [', 'return false ? ['],
    'sections: told when nobody is foreign' => [T, 'return $others ? [', 'return true ? ['],
    'sections: told to those who named a site' => [T, "if (!\$site || isset(\$arguments['cms_site_id'])) {", 'if (!$site) {'],
    'sections: every one is ours' => [T, '(int)$tree->cms_site_id === (int)(\Yii::$app->skeeks->site->id ?? 0)', 'true'],
    'sections: the list is cut' => [T, '$others = $this->otherSites($query, $arguments);', '$others = $this->otherSites($query, $arguments); $query->andWhere([\'cms_site_id\' => \Yii::$app->skeeks->site->id]);'],
    'no description in the schema' => [P, "'description_full'=>\$text(", "'description_ful'=>\$text("],
    'no logo in the schema' => [P, "'logo_image_id'=>[", "'logo_id'=>["],
];
$missed = 0;
$run = [];
foreach ($faults as $what => [$file, $from, $to]) {
    $dir = sys_get_temp_dir().'/rs-fault-'.getmypid().'-'.count($run);
    $code = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__).'/src/'.$file));
    if (substr_count($code, $from) < 1) { echo "NOT FOUND: $what\n"; ++$missed; continue; }
    @mkdir(dirname("$dir/$file"), 0777, true);
    file_put_contents("$dir/$file", str_replace($from, $to, $code));
    $run[$what] = [$dir, $file];
}
$start = static function (string $dir) { return popen('REFERENCE_SITES_SRC='.escapeshellarg($dir).' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/shop-reference-sites.php').' 2>&1; echo "code $?"', 'r'); };
// Several at once: each works in its own transaction with its own sites.
foreach (array_chunk($run, 6, true) as $part) {
    $pipes = array_map(static function ($x) use ($start) { return $start($x[0]); }, $part);
    foreach ($pipes as $what => $pipe) {
        $out = stream_get_contents($pipe);
        pclose($pipe);
        // Noticed by a check, not by a broken file. A neighbour in the database (a lock) is no notice: once more, alone.
        if (strpos($out, 'code 0') === false && !preg_match('~FAIL: .*~u', $out)) { $again = $start($part[$what][0]); $out = stream_get_contents($again); pclose($again); }
        if (preg_match('~FAIL: .*~u', $out, $m)) { if (getenv('SAY')) { echo "noticed: $what — ".mb_substr($m[0], 0, 150)."\n"; } }
        else { ++$missed; echo "MISSED: $what — ".mb_substr(trim($out), 0, 300)."\n"; }
        unlink($part[$what][0].'/'.$part[$what][1]); rmdir(dirname($part[$what][0].'/'.$part[$what][1])); rmdir($part[$what][0]);
    }
}
echo ($missed ? "FAILED: $missed of " : 'OK: ').count($faults)." faults\n";
exit($missed ? 1 : 0);
