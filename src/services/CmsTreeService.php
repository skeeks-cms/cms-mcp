<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\models\CmsTree;
use skeeks\cms\models\CmsTreeType;
use skeeks\cms\revision\Revisions;
use yii\base\Exception;
use yii\base\UserException;
use yii\db\ActiveQuery;

class CmsTreeService extends AbstractCmsService
{
    use RecordProperties;

    public function treeList(array $arguments): array
    {
        $query = CmsTree::find();
        foreach (['cms_site_id', 'pid', 'tree_type_id', 'active'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $query->andWhere([$key => $arguments[$key]]);
            }
        }
        $others = $this->otherSites($query, $arguments);

        return $this->page($query->orderBy(['level' => SORT_ASC, 'priority' => SORT_ASC]), $arguments, [$this, 'treeData']) + $others;
    }

    /** Without cms_site_id the list holds the sections of all sites of the installation: the answer says so, once. */
    private function otherSites(ActiveQuery $query, array $arguments): array
    {
        $site = \Yii::$app->skeeks->site;
        if (!$site || isset($arguments['cms_site_id'])) {
            return [];
        }
        $others = (int)(clone $query)->andWhere(['<>', CmsTree::tableName().'.cms_site_id', $site->id])->count();

        return $others ? ['site' => [
            'cms_site_id' => (int)$site->id,
            'others' => $others,
            'hint' => "others — разделы других сайтов установки: у них is_this_site=false, и на этом сайте они не открываются. Убрать их — cms_site_id={$site->id}.",
        ]] : [];
    }

    public function treeGet(array $arguments): array
    {
        return $this->card($this->find(CmsTree::class, $arguments));
    }

    private function card(CmsTree $tree): array
    {
        $data = $this->treeData($tree, true);
        foreach (CmsRevisionService::pageTexts() as $texts) {
            $data += $texts->describe($tree);
        }
        return $data;
    }

    /**
     * From the question whether this page may be written until the save nobody makes another page of it: a change set publishes under the
     * same lock (Revisions::together()). Null — nothing to hold.
     */
    private function holdPage(CmsTree $model): ?string
    {
        $revisions = CmsRevisionService::isSupported() ? Revisions::instance() : null;
        if (!$revisions || !CmsRevisionService::pageTexts() || !$model->getDirtyAttributes(['description_full', 'view_file'])) {
            return null;
        }
        $held = $revisions->hold($model);
        if ($held === null && $revisions->isReady()) {
            throw new UserException('Эту страницу сейчас меняют. Ничего не изменено, повторите через несколько секунд.');
        }
        return $held;
    }

    /** A page made of something else than its text: the package that shows it says what may be written. */
    private function assertPageTexts(CmsTree $model): void
    {
        $changed = array_keys($model->getDirtyAttributes(['description_full', 'view_file']));
        foreach ($changed ? CmsRevisionService::pageTexts() : [] as $texts) {
            $texts->assertWrite($model, $changed);
        }
    }

    public function treeResolve(array $arguments): array
    {
        if (!empty($arguments['id'])) {
            return $this->treeGet($arguments);
        }
        $site = $this->findSite($arguments);
        $tree = null;
        if (!empty($arguments['path'])) {
            $tree = $site->rootCmsTree;
            foreach (array_values(array_filter(explode('/', trim($arguments['path'], '/')))) as $code) {
                $tree = CmsTree::find()->andWhere(['pid' => $tree->id, 'code' => $code])->one();
                if (!$tree) {
                    break;
                }
            }
        } elseif (!empty($arguments['code'])) {
            $tree = CmsTree::find()->andWhere(['cms_site_id' => $site->id, 'code' => $arguments['code']])->one();
        }
        if (!$tree) {
            throw new Exception('cms_tree not found.');
        }
        return $this->card($tree);
    }

    public function treeCreate(array $arguments): array
    {
        $parent = CmsTree::findOne((int)($arguments['parent_id'] ?? 0));
        if (!$parent) {
            throw new Exception('Parent cms_tree not found.');
        }
        $model = new CmsTree();
        $this->apply($model, $arguments, $this->writableAttributes());
        $this->prepareRedirect($model, $arguments);
        $this->ensureRedirectTarget($model, (int)$parent->cms_site_id);
        $this->ensureViewFile($model, (int)$parent->cms_site_id);
        $model->cms_site_id = $parent->cms_site_id;
        $this->assertPageTexts($model);
        $model->active = $this->publishedValue($arguments, 'N');
        // Тип, который раздел получил бы при сохранении: от него зависят поля.
        $model->tree_type_id = $model->tree_type_id ?: $this->defaultTypeId($parent);
        $this->assertRecordProperties($model, $arguments, true);
        $transaction = CmsTree::getDb()->beginTransaction();
        try {
            if (!$model->appendTo($parent)->save()) {
                throw new Exception($this->modelErrors($model));
            }
            $this->saveRecordProperties($model, $arguments, true);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $model->refresh();
        return $this->treeData($model, true);
    }

    public function treeUpdate(array $arguments): array
    {
        $model = $this->find(CmsTree::class, $arguments);
        $this->apply($model, $arguments, $this->writableAttributes());
        $this->prepareRedirect($model, $arguments);
        $this->ensureRedirectTarget($model);
        $this->ensureViewFile($model, (int)$model->cms_site_id);
        if (array_key_exists('publish', $arguments)) {
            $model->active = $this->publishedValue($arguments, $model->active);
        }
        $this->assertRecordProperties($model, $arguments, false);
        $held = $this->holdPage($model);
        try {
            $this->assertPageTexts($model);
            if (!$model->save()) {
                throw new Exception($this->modelErrors($model));
            }
        } finally {
            if ($held !== null) {
                Revisions::instance()->release($held);
            }
        }
        $this->saveRecordProperties($model, $arguments, false);
        $model->refresh();
        return ['state' => 'published'] + $this->treeData($model, true);
    }

    public function treeValidate(array $arguments): array
    {
        $model = !empty($arguments['id']) ? $this->find(CmsTree::class, $arguments) : new CmsTree();
        $this->apply($model, $arguments, $this->writableAttributes());
        $this->prepareRedirect($model, $arguments);
        $valid = $model->validate();
        if ($redirectError = $this->redirectTargetError($model)) {
            $model->addError('redirect_tree_id', $redirectError);
            $valid = false;
        }
        $parent = $model->isNewRecord ? CmsTree::findOne((int)($arguments['parent_id'] ?? 0)) : null;
        if (!$model->hasErrors('view_file') && $viewError = $this->viewFileError($model, (int)($parent ? $parent->cms_site_id : $model->cms_site_id))) {
            $model->addError('view_file', $viewError);
            $valid = false;
        }
        $propertyErrors = $this->recordPropertyErrors($this->typed($model, $parent), $arguments, $model->isNewRecord);
        return [
            'valid' => $valid && !$propertyErrors,
            'errors' => $model->errors,
            'property_errors' => $propertyErrors,
            'tree_type_id' => $model->tree_type_id,
        ];
    }

    /** Как в Tree::beforeSave: по родителю, а без него — первый тип. */
    private function defaultTypeId(?CmsTree $parent): ?int
    {
        if ($parent && $parent->treeType) {
            return (int)($parent->treeType->defaultChildrenTreeType ? $parent->treeType->defaultChildrenTreeType->id : $parent->tree_type_id);
        }
        return (int)CmsTreeType::find()->select('id')->orderBy(['priority' => SORT_ASC])->limit(1)->scalar() ?: null;
    }

    /** Новый раздел с типом, который он получит: сама проверка отвечает о переданном. */
    private function typed(CmsTree $model, ?CmsTree $parent): CmsTree
    {
        if (!$model->isNewRecord || $model->tree_type_id) {
            return $model;
        }
        return new CmsTree(['tree_type_id' => $this->defaultTypeId($parent)]);
    }

    public function treeTypeList(array $arguments): array
    {
        return $this->page(CmsTreeType::find()->orderBy(['priority' => SORT_ASC]), $arguments);
    }

    public function treeTypeGet(array $arguments): array
    {
        $model = $this->find(CmsTreeType::class, $arguments);
        return [
            'type' => $this->recordData($model),
            'properties' => array_map([$this, 'propertyData'], $model->cmsTreeTypeProperties),
        ];
    }

    public function treeTypePropertyList(array $arguments): array
    {
        $type = CmsTreeType::findOne((int)$arguments['tree_type_id']);
        if (!$type) {
            throw new Exception('cms_tree_type not found.');
        }
        return ['items' => array_map([$this, 'propertyData'], $type->cmsTreeTypeProperties)];
    }

    public function treeData(CmsTree $tree, bool $details = false): array
    {
        $data = array_merge($tree->toArray(), [
            'url' => $tree->absoluteUrl,
            'published' => $tree->active === 'Y',
            'is_this_site' => (int)$tree->cms_site_id === (int)(\Yii::$app->skeeks->site->id ?? 0),
        ]);
        if ($details) {
            if (\Yii::$app->request instanceof \yii\web\Request) {
                $route = \skeeks\cms\backend\helpers\BackendUrlHelper::createByParams(['/cms/admin-tree/update', 'pk' => $tree->id]);
                $data['edit_url'] = \yii\helpers\Url::to($route->url, true);
            }
            $data['properties'] = $this->relatedValues($tree);
            $data['property_definitions'] = array_map([$this, 'propertyData'], $tree->relatedProperties);
            $data += $this->revisionStates($tree);
        }
        return $data;
    }

    protected function writableAttributes(): array
    {
        return [
            'name', 'code', 'tree_type_id', 'description_short', 'description_full',
            'description_short_type', 'description_full_type', 'seo_h1', 'meta_title',
            'meta_description', 'meta_keywords', 'priority', 'active', 'is_index',
            'view_file', 'image_id', 'image_full_id', 'redirect_tree_id', 'redirect_code',
            'shop_has_collections', 'shop_show_collections',
        ];
    }

    protected function prepareRedirect(CmsTree $model, array $arguments): void
    {
        $source = array_merge($arguments, (array)($arguments['attributes'] ?? []));
        if (empty($source['redirect_tree_id'])) {
            return;
        }

        // A section can have only one redirect destination. Internal tree redirects
        // deliberately take precedence over legacy URL/content/filter destinations.
        $model->redirect = null;
        $model->redirect_content_element_id = null;
        $model->redirect_saved_filter_id = null;
    }

    protected function ensureRedirectTarget(CmsTree $model, ?int $cmsSiteId = null): void
    {
        if ($error = $this->redirectTargetError($model, $cmsSiteId)) {
            throw new Exception($error);
        }
    }

    protected function redirectTargetError(CmsTree $model, ?int $cmsSiteId = null): ?string
    {
        $targetId = (int)$model->redirect_tree_id;
        if (!$targetId) {
            return null;
        }
        if (!$model->isNewRecord && $targetId === (int)$model->id) {
            return 'A cms_tree section cannot redirect to itself.';
        }

        $target = CmsTree::findOne($targetId);
        if (!$target) {
            return 'Redirect target cms_tree #'.$targetId.' not found.';
        }

        $sourceSiteId = $cmsSiteId ?: (int)$model->cms_site_id;
        if ($sourceSiteId && (int)$target->cms_site_id !== $sourceSiteId) {
            return 'Redirect target cms_tree must belong to the same site.';
        }

        return null;
    }

    protected function ensureViewFile(CmsTree $model, int $cmsSiteId): void
    {
        if ($error = $this->viewFileError($model, $cmsSiteId)) {
            throw new Exception($error);
        }
    }

    /**
     * A page with a template that is not there answers 500, so a new name of a template must be found where the page looks for it
     * (PageTemplates). Only a changed value is checked: a section saved earlier with a missing template can still be edited.
     */
    protected function viewFileError(CmsTree $model, int $cmsSiteId): ?string
    {
        $name = $model->view_file;
        if ($name === null || $name === '' || (!$model->isNewRecord && (string)$name === (string)$model->getOldAttribute('view_file'))) {
            return null;
        }
        if (!is_string($name) || (new PageTemplates())->exists($name, $cmsSiteId) !== false) {
            // Not a name at all is told by the rule of the model, what cannot be checked is not refused.
            return null;
        }
        return 'Шаблона страницы «'.$name.'» нет у темы этого сайта: страница перестала бы открываться. Уберите view_file или возьмите шаблон, который уже есть у другого раздела сайта.';
    }
}
