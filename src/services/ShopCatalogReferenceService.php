<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\models\CmsSite;
use skeeks\cms\shop\helpers\CatalogProducts;
use skeeks\cms\shop\models\ShopBrand;
use skeeks\cms\shop\models\ShopCollection;
use skeeks\cms\shop\models\ShopCollectionSticker;
use yii\base\UserException;
use yii\db\ActiveQuery;
use yii\db\ActiveRecord;
use yii\db\Expression;

class ShopCatalogReferenceService extends AbstractCmsService
{
    protected $brandWritable=['name','code','is_active','description_short','description_full','logo_image_id','country_alpha2','website_url','seo_h1','meta_title','meta_description','meta_keywords','priority','external_id'];
    protected $collectionWritable=['name','code','is_active','description_short','description_full','cms_image_id','shop_brand_id','seo_h1','meta_title','meta_description','meta_keywords','priority','external_id','show_counter','shopCollectionStickers'];
    protected $stickerWritable=['name','color','description','priority'];

    public function brandList(array $a): array { $q=ShopBrand::find();$this->applyFilters($q,ShopBrand::class,$a,['is_active','country_alpha2','external_id']);$this->applySearch($q,ShopBrand::class,$a,['name','code','description_short','description_full','external_id']);return $this->shownPage($q,ShopBrand::class,$a,function($m){return $this->brandData($m)+$this->shownState($m);}); }
    public function brandGet(array $a): array { $m=$this->find(ShopBrand::class,$a);return $this->brandData($m,true)+$this->shownState($m); }
    public function brandCreate(array $a): array { $m=new ShopBrand();$m->loadDefaultValues();return $this->mutateBrand($m,$a); }
    public function brandUpdate(array $a): array { return $this->mutateBrand($this->find(ShopBrand::class,$a),$a); }
    public function collectionList(array $a): array { $q=ShopCollection::find();$this->applyFilters($q,ShopCollection::class,$a,['shop_brand_id','is_active','external_id']);$this->applySearch($q,ShopCollection::class,$a,['name','code','description_short','description_full','external_id']);return $this->shownPage($q,ShopCollection::class,$a,function($m){return $this->collectionData($m)+$this->shownState($m);}); }
    public function collectionGet(array $a): array { $m=$this->find(ShopCollection::class,$a);return $this->collectionData($m,true)+$this->shownState($m); }
    public function collectionCreate(array $a): array { $m=new ShopCollection();$m->loadDefaultValues();return $this->mutateCollection($m,$a); }
    public function collectionUpdate(array $a): array { return $this->mutateCollection($this->find(ShopCollection::class,$a),$a); }
    public function stickerList(array $a): array { $q=ShopCollectionSticker::find();$this->applySearch($q,ShopCollectionSticker::class,$a,['name','description','color']);return $this->page($q->orderBy(['priority'=>SORT_ASC]),$a); }
    public function stickerGet(array $a): array { return $this->recordData($this->find(ShopCollectionSticker::class,$a)); }
    public function stickerCreate(array $a): array { $m=new ShopCollectionSticker();$m->loadDefaultValues();return $this->mutateSticker($m,$a); }
    public function stickerUpdate(array $a): array { return $this->mutateSticker($this->find(ShopCollectionSticker::class,$a),$a); }
    protected function mutateBrand(ShopBrand $m,array $a): array { $a=$this->normalizeFlags($a,['is_active']);$this->apply($m,$a,$this->brandWritable);return $this->brandData($this->save($m,'Brand validation failed'),true); }
    protected function mutateCollection(ShopCollection $m,array $a): array { $a=$this->normalizeFlags($a,['is_active','show_counter']);$this->apply($m,$a,$this->collectionWritable);if(isset($a['sticker_ids'])){$m->shopCollectionStickers=$a['sticker_ids'];}return $this->collectionData($this->save($m,'Collection validation failed'),true); }
    protected function mutateSticker(ShopCollectionSticker $m,array $a): array { $this->applyWritable($m,$a,$this->stickerWritable);return $this->recordData($this->save($m,'Collection sticker validation failed')); }
    public function brandData(ShopBrand $m,bool $details=false): array { $d=$this->recordData($m);$d['url']=$m->absoluteUrl;if($details){$d['products_count']=(int)$m->getProducts()->count();}return $d; }
    public function collectionData(ShopCollection $m,bool $details=false): array { $d=$this->recordData($m);$d['url']=$m->absoluteUrl;$d['image_ids']=$m->imageIds;if($details){$d['brand']=$m->brand?$this->recordData($m->brand):null;$d['stickers']=array_map([$this,'recordData'],$m->shopCollectionStickers);$d['products_count']=(int)$m->getShopProducts()->count();}return $d; }

    /** @var array<string, array<int, int>|null> model class => [id => number of products this site shows now], for one request */
    private $_shown = [];

    /**
     * Brands and collections are one directory for all sites of an installation and have no site of their own. What belongs to this site is told by its products, by the rule
     * of the shop itself (CatalogProducts::counts(), the numbers of blocks and of the theme). null — the shop cannot tell: it is older than 3.2.7.64 or this site has none.
     *
     * @return array<int, int>|null
     */
    protected function shownProducts(string $class): ?array
    {
        if (array_key_exists($class, $this->_shown)) {
            return $this->_shown[$class];
        }
        $shown = null;
        if (method_exists(CatalogProducts::class, 'counts') && isset(\Yii::$app->skeeks->site->shopSite)) {
            $counts = CatalogProducts::counts();
            $shown = $class === ShopBrand::class ? $counts->brands() : $counts->collections();
        }

        return $this->_shown[$class] = $shown;
    }

    protected function shownState(ActiveRecord $model): array
    {
        $shown = $this->shownProducts($model instanceof ShopBrand ? ShopBrand::class : ShopCollection::class);
        if ($shown === null) {
            return [];
        }
        $count = $shown[(int)$model->id] ?? 0;

        return ['is_shown_on_site' => $count > 0 && (int)$model->is_active === 1, 'shown_products_count' => $count];
    }

    /** The whole directory as before: a hidden record would be created twice. Those of this site come first, the answer tells how many others there are. */
    protected function shownPage(ActiveQuery $query, string $class, array $arguments, callable $serializer): array
    {
        $only = $this->onlyShown($arguments);
        $shown = $this->shownProducts($class);
        if ($shown === null) {
            if ($only !== null) {
                throw new UserException('Отбор shown_on_site здесь не работает: нужен магазин на этом сайте и skeeks/cms-shop 3.2.7.64 или новее. Без отбора список отдаётся весь.');
            }

            return $this->page($query->orderBy(['priority' => SORT_ASC]), $arguments, $serializer);
        }
        $table = $class::tableName();
        // Thousands of ids: they are integers and go into the text of the query, not into its parameters.
        $own = $shown ? "($table.is_active = 1 AND $table.id IN (".implode(',', array_map('intval', array_keys($shown))).'))' : '(0 = 1)';
        $ownTotal = (int)(clone $query)->andWhere(new Expression($own))->count();
        $total = (int)(clone $query)->count();
        if ($only !== null) {
            $query->andWhere(new Expression($only ? $own : "NOT $own"));
        }
        // With one site nothing is foreign, so the order stays as it was.
        $query->orderBy(($this->hasManySites() ? [new Expression("$own DESC")] : []) + ['priority' => SORT_ASC]);

        return $this->page($query, $arguments, $serializer) + ['site' => [
            'cms_site_id' => (int)\Yii::$app->skeeks->site->id,
            'shown_on_site' => $ownTotal,
            'others' => $total - $ownTotal,
        ] + ($total > $ownTotal ? ['hint' => 'Справочник общий для всех сайтов установки. others — записи, чьих товаров на этом сайте сейчас не видно: другого сайта, выключенные, новые или без товаров в продаже. Их url открывается и здесь, но страница будет без товаров. '
            .($only ? 'Сейчас они убраны отбором; перед созданием новой записи ищите без него.' : 'Убрать их — shown_on_site=true.')] : [])];
    }

    protected function hasManySites(): bool
    {
        return (int)CmsSite::find()->count() > 1;
    }

    private function onlyShown(array $arguments): ?bool
    {
        $value = $arguments['shown_on_site'] ?? ((array)($arguments['filters'] ?? []))['shown_on_site'] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        $flag = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($flag === null) {
            throw new UserException('shown_on_site — true или false.');
        }

        return $flag;
    }

    protected function normalizeFlags(array $arguments,array $names): array { foreach($names as $name){if(array_key_exists($name,$arguments)&&is_bool($arguments[$name])){$arguments[$name]=$arguments[$name]?1:0;}if(isset($arguments['attributes'])&&is_array($arguments['attributes'])&&array_key_exists($name,$arguments['attributes'])&&is_bool($arguments['attributes'][$name])){$arguments['attributes'][$name]=$arguments['attributes'][$name]?1:0;}}return $arguments; }
}
