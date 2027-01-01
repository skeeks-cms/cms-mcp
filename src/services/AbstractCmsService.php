<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\models\CmsContentElement;
use skeeks\cms\models\CmsContentElementImage;
use skeeks\cms\models\CmsSite;
use yii\base\Component;
use yii\base\Exception;
use yii\db\ActiveRecord;
use yii\db\ActiveQuery;

abstract class AbstractCmsService extends Component
{
    protected $systemAttributes = [
        'id', 'created_by', 'updated_by', 'created_at', 'updated_at',
        'auth_key', 'password_hash', 'password_reset_token', 'access_token',
        'logged_at', 'last_activity_at', 'last_admin_activity_at',
    ];

    /**
     * Секреты, которые API не отдаёт ни в одной записи, включая связанные
     * (createdBy, managers, users и т.п. сериализуются через recordData()).
     */
    protected $secretAttributes = [
        'auth_key', 'auth_key_hash', 'password_hash', 'password_reset_token', 'access_token',
        'secret_hash', 'token', 'token_hash', 'refresh_token_family', 'execution_token',
        'sip_password', 'oz_api_key',
    ];

    public function recordData($model): array
    {
        if (!$model instanceof ActiveRecord) {
            return (array)$model;
        }

        $data = $model->toArray();
        foreach ($this->secretAttributes as $attribute) {
            unset($data[$attribute]);
        }
        // The basis written into a bill names contracts the employee may not see: never a raw attribute
        // (cms-shop hides it in fields() too); shop_bill_get gives it as the card does.
        if ($model instanceof \skeeks\cms\shop\models\ShopBill) {
            unset($data['contract_basis']);
        }
        // The basis stored in a document names a contract too (document_data.upd.base_document_number, the list
        // base_documents, waybill.base_document): given by the rule of the bill — not named to an employee who does
        // not see the contract — wherever a document is serialized (its own tools, a relation of a bill or a service).
        if ($model instanceof \skeeks\cms\shop\models\ShopDocument && array_key_exists('document_data', $data)
            && method_exists('\skeeks\cms\shop\contract\BillContracts', 'documentDataFor')) {
            [$data['document_data'], $hidden] = \skeeks\cms\shop\contract\BillContracts::documentDataFor($model, $data['document_data'], \Yii::$app->user->identity);
            $data['contract_basis_hidden'] = $hidden;
        }
        if ($model instanceof \skeeks\cms\models\CmsDeal && array_key_exists('cms_contract_id', $data)) {
            // The contract of a service (skeeks/cms Д1-2) is named only to an employee who sees it; otherwise
            // only «указан» — wherever a service is serialized (its own tools, relations of other records).
            $contractId = (int)$data['cms_contract_id'];
            $data['contract_set'] = (bool)$contractId;
            if ($contractId && !$this->visibleContractIds([$contractId])) {
                unset($data['cms_contract_id']);
                $data['contract_hidden'] = true;
            }
        }
        return $data;
    }

    /** @var array "<user id>:<contract id>" => bool, for one request */
    private $_contractVisibility = [];

    /**
     * Which of the contracts the OAuth employee sees (CmsContractQuery::forManager()); one query for a page.
     *
     * @param int[] $ids
     * @return int[]
     */
    protected function visibleContractIds(array $ids): array
    {
        $class = 'skeeks\\cms\\models\\CmsContract';
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids || !class_exists($class)) {
            return [];
        }
        $prefix = (int)\Yii::$app->user->id.':';
        $unknown = array_values(array_filter($ids, function ($id) use ($prefix) {
            return !isset($this->_contractVisibility[$prefix.$id]);
        }));
        if ($unknown) {
            $seen = array_map('intval', $class::find()->forManager(\Yii::$app->user->identity)
                ->select($class::tableName().'.id')->andWhere([$class::tableName().'.id' => $unknown])->column());
            foreach ($unknown as $id) {
                $this->_contractVisibility[$prefix.$id] = in_array($id, $seen, true);
            }
        }

        return array_values(array_filter($ids, function ($id) use ($prefix) {
            return $this->_contractVisibility[$prefix.$id];
        }));
    }

    /** A contract in a few fields: what it is and its shown state (the API returns CmsContract::getState()). */
    protected function contractBrief($contract): array
    {
        return [
            'id' => (int)$contract->id,
            'title' => (string)$contract->asText(),
            'kind_name' => (string)$contract->getKindName(),
            'number' => $contract->number,
            'contract_date' => $contract->contract_date,
            'parent_id' => $contract->parent_id ? (int)$contract->parent_id : null,
            'state' => (string)$contract->state,
            'state_name' => (string)$contract->getStateName(),
            'sign_state' => (string)$contract->signState,
        ];
    }

    /**
     * The states of the texts of a section, a record or a theme, to be passed back with cms_html_patch and cms_revision_restore:
     * ['revisions' => [field => ['revision', 'number']]]; nothing with a core that keeps no history.
     */
    protected function revisionStates(ActiveRecord $model): array
    {
        $revisions = CmsRevisionService::isSupported() ? \skeeks\cms\revision\Revisions::instance() : null;
        return $revisions ? ['revisions' => $revisions->state($model)] : [];
    }

    public function propertyData($property): array
    {
        $data = $this->recordData($property);
        $data['label'] = $property->name ?? ($property->code ?? null);
        return $data + $this->propertyHint($property);
    }

    /** Что это за поле и как задать значение — у видов, которые принёс другой пакет: RecordProperties. */
    protected function propertyHint($property): array
    {
        $handler = $property instanceof \skeeks\cms\relatedProperties\models\RelatedPropertyModel ? $property->handler : null;
        return $handler && method_exists($handler, 'getApiHint') ? ['value_hint' => $handler->getApiHint()] : [];
    }

    /**
     * Компоненты дополнительных полей (Yii::$app->cms->relatedHandlers) — общий каталог
     * для характеристик контента и полей Form2.
     */
    public function relatedHandlerList(): array
    {
        $items = [];
        foreach (\Yii::$app->cms->relatedHandlers as $id => $handler) {
            $items[] = [
                'id' => (string)$id,
                'name' => (string)$handler->name,
                'class' => get_class($handler),
                'value_type' => (string)$handler->code,
                'is_multiple' => (bool)$handler->isMultiple,
                'default_settings' => $handler->toArray(),
            ] + (method_exists($handler, 'getApiHint') ? ['value_hint' => $handler->getApiHint()] : []);
        }
        return ['items' => $items, 'total' => count($items)];
    }

    /**
     * Порядок, при котором страницы списка не повторяют и не пропускают записи: последним ключом стоит номер. Без него база расставляет записи
     * с одинаковыми значениями как придётся, и на каждой странице по-своему.
     */
    protected function stableOrder($query)
    {
        if (!$query instanceof ActiveQuery) {
            return $query;
        }
        $class = $query->modelClass;
        $keys = $class::primaryKey();
        if (count($keys) !== 1) {
            return $query;
        }
        $table = $class::tableName();
        $alias = $table;
        foreach ((array)$query->from as $name => $source) {
            $alias = is_string($name) ? $name : (is_string($source) ? $source : $table);
            break;
        }
        $plain = static function (string $name): string { return str_replace(['`', '"', '[[', ']]', '{{', '}}', '%'], '', $name); };
        $own = array_map($plain, [$keys[0], $alias.'.'.$keys[0], $table.'.'.$keys[0]]);
        $direction = SORT_ASC;
        foreach ((array)$query->orderBy as $column => $order) {
            if (is_string($column) && in_array($plain($column), $own, true)) {
                return $query;
            }
            $direction = $order === SORT_DESC ? SORT_DESC : SORT_ASC;
        }
        return $query->addOrderBy([$alias.'.'.$keys[0] => $direction]);
    }

    protected function page($query, array $arguments, callable $serializer = null, array $telemetry = []): array
    {
        $query = $this->stableOrder($query);
        $limit = max(1, min(100, (int)($arguments['limit'] ?? 50)));
        $offset = max(0, (int)($arguments['offset'] ?? 0));
        $serializer = $serializer ?: [$this, 'recordData'];

        if (!$telemetry) {
            $total = (int)(clone $query)->count();
            return [
                'items' => array_map($serializer, $query->limit($limit)->offset($offset)->all()),
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
            ];
        }

        $baseContext = array_merge($telemetry, [
            'limit' => $limit,
            'offset' => $offset,
        ]);
        $pageStartedAt = ApiLogService::startedAt();

        $phaseStartedAt = ApiLogService::startedAt();
        ApiLogService::info('page.count.start', $baseContext, ApiLogService::CATEGORY_TASK, true);
        try {
            $total = (int)(clone $query)->count();
            $countMs = ApiLogService::durationMs($phaseStartedAt);
            ApiLogService::info('page.count.finish', array_merge($baseContext, [
                'duration_ms' => $countMs,
                'total' => $total,
            ]), ApiLogService::CATEGORY_TASK);
        } catch (\Throwable $e) {
            ApiLogService::error('page.count.error', array_merge($baseContext, [
                'duration_ms' => ApiLogService::durationMs($phaseStartedAt),
            ], ApiLogService::exception($e)), ApiLogService::CATEGORY_TASK, true);
            throw $e;
        }

        $phaseStartedAt = ApiLogService::startedAt();
        ApiLogService::info('page.fetch.start', array_merge($baseContext, [
            'total' => $total,
        ]), ApiLogService::CATEGORY_TASK, true);
        try {
            $models = $query->limit($limit)->offset($offset)->all();
            $fetchMs = ApiLogService::durationMs($phaseStartedAt);
            ApiLogService::info('page.fetch.finish', array_merge($baseContext, [
                'duration_ms' => $fetchMs,
                'models_count' => count($models),
            ]), ApiLogService::CATEGORY_TASK);
        } catch (\Throwable $e) {
            ApiLogService::error('page.fetch.error', array_merge($baseContext, [
                'duration_ms' => ApiLogService::durationMs($phaseStartedAt),
            ], ApiLogService::exception($e)), ApiLogService::CATEGORY_TASK, true);
            throw $e;
        }

        $phaseStartedAt = ApiLogService::startedAt();
        ApiLogService::info('page.serialize.start', array_merge($baseContext, [
            'models_count' => count($models),
        ]), ApiLogService::CATEGORY_TASK, true);
        try {
            $items = array_map($serializer, $models);
            $serializeMs = ApiLogService::durationMs($phaseStartedAt);
            ApiLogService::info('page.serialize.finish', array_merge($baseContext, [
                'duration_ms' => $serializeMs,
                'items_count' => count($items),
            ]), ApiLogService::CATEGORY_TASK);
        } catch (\Throwable $e) {
            ApiLogService::error('page.serialize.error', array_merge($baseContext, [
                'duration_ms' => ApiLogService::durationMs($phaseStartedAt),
            ], ApiLogService::exception($e)), ApiLogService::CATEGORY_TASK, true);
            throw $e;
        }

        $result = [
            'items' => $items,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
        ApiLogService::info('page.finish', array_merge($baseContext, [
            'duration_ms' => ApiLogService::durationMs($pageStartedAt),
            'count_ms' => $countMs,
            'fetch_ms' => $fetchMs,
            'serialize_ms' => $serializeMs,
            'total' => $total,
            'items_count' => count($items),
        ]), ApiLogService::CATEGORY_TASK, true);

        return $result;
    }

    protected function find(string $class, array $arguments)
    {
        $id = (int)($arguments['id'] ?? 0);
        $model = $class::findOne($id);
        if (!$model) {
            throw new Exception($class.' #'.$id.' not found.');
        }
        return $model;
    }

    protected function findAllowed(string $class, array $arguments, callable $prepareQuery = null)
    {
        $id = (int)($arguments['id'] ?? 0);
        if (!$id) { throw new Exception('id is required.'); }
        $query = $this->managerQuery($class);
        if ($prepareQuery) { $prepareQuery($query); }
        $model = $query->andWhere([$class::tableName().'.id' => $id])->one();
        if (!$model) { throw new Exception($class.' #'.$id.' not found or unavailable.'); }
        return $model;
    }

    protected function managerQuery(string $class): ActiveQuery
    {
        $query = $class::find();
        if (method_exists($query, 'forManager')) {
            $query->forManager(\Yii::$app->user->identity);
        }
        return $query;
    }

    protected function applyFilters(ActiveQuery $query, string $class, array $arguments, array $allowed): void
    {
        $filters = array_merge((array)($arguments['filters'] ?? []), $arguments);
        foreach ($allowed as $attribute) {
            if (array_key_exists($attribute, $filters) && $filters[$attribute] !== '' && $filters[$attribute] !== null) {
                $query->andWhere([$class::tableName().'.'.$attribute => $filters[$attribute]]);
            }
        }
    }

    protected function applySearch(ActiveQuery $query, string $class, array $arguments, array $attributes): void
    {
        if (empty($arguments['q']) || !$attributes) { return; }
        $or = ['or'];
        foreach ($attributes as $attribute) {
            $or[] = ['like', $class::tableName().'.'.$attribute, (string)$arguments['q']];
        }
        $query->andWhere($or);
    }

    protected function applyDateRange(ActiveQuery $query, string $class, array $arguments, string $attribute): void
    {
        if (!empty($arguments['date_from'])) {
            $query->andWhere(['>=', $class::tableName().'.'.$attribute, $this->timestamp($arguments['date_from'])]);
        }
        if (!empty($arguments['date_to'])) {
            $query->andWhere(['<=', $class::tableName().'.'.$attribute, $this->timestamp($arguments['date_to'], true)]);
        }
    }

    protected function applyWritable(ActiveRecord $model, array $arguments, array $allowed): void
    {
        $source = array_merge($arguments, (array)($arguments['attributes'] ?? []));
        foreach (array_diff($allowed, $this->systemAttributes) as $attribute) {
            if (!array_key_exists($attribute, $source) || !$model->canSetProperty($attribute)) { continue; }
            $value = $source[$attribute];
            if (substr($attribute, -3) === '_at' && $value !== null && $value !== '' && !is_numeric($value)) {
                $value = $this->timestamp($value);
            }
            $model->{$attribute} = $attribute === 'work_time' ? WorkTime::of($value) : $value;
        }
    }

    protected function save(ActiveRecord $model, string $label): ActiveRecord
    {
        if (!\Yii::$app->user->id) { throw new Exception('OAuth CMS user is required.'); }
        if ($model->isNewRecord && $model->hasAttribute('created_by')) { $model->created_by = \Yii::$app->user->id; }
        if ($model->hasAttribute('updated_by')) { $model->updated_by = \Yii::$app->user->id; }
        if (!$model->save()) { throw new Exception($label.': '.$this->modelErrors($model)); }
        $model->refresh();
        return $model;
    }

    protected function timestamp($value, bool $endOfDay = false): int
    {
        if (is_numeric($value)) { return (int)$value; }
        $text = trim((string)$value);
        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) { $text .= ' 23:59:59'; }
        $timestamp = strtotime($text);
        if (!$timestamp) { throw new Exception('Invalid date: '.$value); }
        return $timestamp;
    }

    protected function withRelations(ActiveRecord $model, array $relations, array $extra = []): array
    {
        $data = $this->recordData($model);
        foreach ($relations as $name) {
            $value = $model->{$name};
            $data[$name] = is_array($value)
                ? array_map([$this, 'recordData'], $value)
                : ($value ? $this->recordData($value) : null);
        }
        foreach ($extra as $name => $callback) { $data[$name] = $callback($model); }
        return $data;
    }

    protected function findSite(array $arguments): CmsSite
    {
        $id = (int)($arguments['cms_site_id'] ?? 0);
        $site = $id
            ? CmsSite::findOne($id)
            : (\Yii::$app->skeeks->site ?: CmsSite::find()->andWhere(['is_default' => 1])->one());
        if (!$site) {
            throw new Exception('cms_site not found.');
        }
        return $site;
    }

    protected function apply(ActiveRecord $model, array $arguments, array $allowed): void
    {
        $source = array_merge($arguments, (array)($arguments['attributes'] ?? []));

        if (array_key_exists('image_ids', $source) && $model->canSetProperty('imageIds')) {
            $imageIds = array_values(array_unique(array_filter(array_map('intval', (array)$source['image_ids']))));
            $canSetPrimaryImage = in_array('image_id', $allowed, true)
                && ($model->hasAttribute('image_id') || $model->canSetProperty('image_id'));

            if ($canSetPrimaryImage) {
                $hasExplicitPrimaryImage = array_key_exists('image_id', $source);
                if ($hasExplicitPrimaryImage) {
                    $primaryImageId = $source['image_id'] === null ? null : (int)$source['image_id'];
                } elseif ($imageIds) {
                    $primaryImageId = (int)array_shift($imageIds);
                    $source['image_id'] = $primaryImageId;
                } else {
                    $primaryImageId = $model->image_id ? (int)$model->image_id : null;
                }

                if ($primaryImageId) {
                    $imageIds = array_values(array_filter($imageIds, static function ($id) use ($primaryImageId) {
                        return (int)$id !== (int)$primaryImageId;
                    }));
                }
            }

            // Synchronize the gallery first. Explicit scalar attributes below must win,
            // especially image_id, because SkeekS storage behaviors process both fields.
            $model->imageIds = $imageIds;
        }

        if (array_key_exists('file_ids', $source) && $model->canSetProperty('fileIds')) {
            $model->fileIds = array_values(array_unique(array_filter(array_map('intval', (array)$source['file_ids']))));
        }

        foreach ($allowed as $name) {
            if (array_key_exists($name, $source) && $model->canSetProperty($name)) {
                $model->{$name} = $source[$name];
            }
        }
    }

    /**
     * Detach a legacy duplicate gallery relation without deleting the storage file
     * that is still referenced by image_id.
     */
    protected function preservePrimaryImageFromGallery(ActiveRecord $model, array $arguments): void
    {
        $source = array_merge($arguments, (array)($arguments['attributes'] ?? []));
        if (!array_key_exists('image_ids', $source)
            || $model->isNewRecord
            || !($model instanceof CmsContentElement)
            || !$model->canGetProperty('imageIds')) {
            return;
        }

        $primaryImageId = $model->hasAttribute('image_id') ? (int)$model->image_id : 0;
        if (!$primaryImageId || in_array($primaryImageId, array_map('intval', (array)$model->imageIds), true)) {
            return;
        }

        CmsContentElementImage::deleteAll([
            'content_element_id' => (int)$model->getPrimaryKey(),
            'storage_file_id' => $primaryImageId,
        ]);

        if ($model->isRelationPopulated('images')) {
            $images = array_values(array_filter((array)$model->images, static function ($image) use ($primaryImageId) {
                return (int)$image->id !== $primaryImageId;
            }));
            $model->populateRelation('images', $images);
        }
    }

    protected function publishedValue(array $arguments, $default): string
    {
        return array_key_exists('publish', $arguments)
            ? ($arguments['publish'] ? 'Y' : 'N')
            : (string)$default;
    }

    protected function saveProperties($model, array $arguments): void
    {
        if (!array_key_exists('properties', $arguments)) {
            return;
        }
        $properties = $model->relatedPropertiesModel;
        $properties->setAttributes((array)$arguments['properties']);
        if (!$properties->save()) {
            throw new Exception('Property validation failed: '.$this->errorsArray($properties->errors));
        }
    }

    protected function validateProperties($model, array $arguments): array
    {
        if (!array_key_exists('properties', $arguments)) {
            return [];
        }
        $properties = $model->relatedPropertiesModel;
        $properties->setAttributes((array)$arguments['properties']);
        $properties->validate();
        return $properties->errors;
    }

    protected function relatedValues($model): array
    {
        $properties = $model->relatedPropertiesModel;
        $result = [];
        foreach ($properties->attributes() as $attribute) {
            $result[$attribute] = $properties->getAttribute($attribute);
        }
        return $result;
    }

    protected function modelErrors($model): string
    {
        return $this->errorsArray($model->errors);
    }

    protected function errorsArray(array $errors): string
    {
        $result = [];
        foreach ($errors as $attribute => $messages) {
            foreach ((array)$messages as $message) {
                $result[] = $attribute.': '.$message;
            }
        }
        return implode('; ', $result);
    }
}
