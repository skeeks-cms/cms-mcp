<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\models\CmsTreeType;
use skeeks\cms\models\CmsTreeTypeProperty;
use skeeks\cms\models\CmsTreeTypePropertyEnum;
use skeeks\cms\relatedProperties\PropertyType;
use yii\base\Exception;

/**
 * Дополнительные поля типов разделов, как в «Настройки → Типы разделов → Свойства»: например, короткое имя раздела для меню.
 * Поле общее для всей установки: сайта у него нет, как нет его и в администрировании. Удаления нет намеренно, ненужное поле выключают.
 */
class CmsTreePropertyService extends AbstractCmsService
{
    use PropertyStructure;

    protected $writable = ['name', 'code', 'priority', 'hint', 'is_active', 'is_required', 'component', 'cms_measure_code'];
    protected $enumWritable = ['value', 'code', 'priority', 'def'];

    public function propertyGet(array $arguments): array
    {
        return $this->fullData($this->findProperty($arguments['id'] ?? 0));
    }

    public function propertyCreate(array $arguments): array
    {
        $this->assertStructureAdmin('section properties');
        $source = $this->source($arguments);
        if (!array_key_exists('tree_type_ids', $source)) {
            throw new Exception('tree_type_ids is required: a property is shown only in sections of the selected cms_tree_type.');
        }
        $model = new CmsTreeTypeProperty();
        $model->loadDefaultValues();
        return $this->mutate($model, $source);
    }

    public function propertyUpdate(array $arguments): array
    {
        $this->assertStructureAdmin('section properties');
        return $this->mutate($this->findProperty($arguments['id'] ?? 0), $this->source($arguments));
    }

    public function enumList(array $arguments): array
    {
        $query = $this->findProperty($arguments['property_id'] ?? 0)->getEnums();
        if (!empty($arguments['q'])) {
            $query->andWhere(['like', 'value', (string)$arguments['q']]);
        }
        return $this->page($query->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC]), $arguments, [$this, 'enumData']);
    }

    public function enumGet(array $arguments): array
    {
        return $this->enumData($this->findEnum($arguments['id'] ?? 0));
    }

    public function enumCreate(array $arguments): array
    {
        $this->assertStructureAdmin('section properties');
        return $this->createEnum($this->findList($arguments), $arguments);
    }

    public function enumCreateBatch(array $arguments): array
    {
        $this->assertStructureAdmin('section properties');
        $property = $this->findList($arguments);
        return $this->createEnumBatch((int)$property->id, $arguments, function (array $item) use ($property) {
            return $this->createEnum($property, $item);
        });
    }

    public function enumUpdate(array $arguments): array
    {
        $this->assertStructureAdmin('section properties');
        $model = $this->findEnum($arguments['id'] ?? 0);
        $this->assertListStructure($model->property);
        return $this->saveEnum($model, $arguments);
    }

    private function source(array $arguments): array
    {
        $source = array_merge($arguments, (array)($arguments['attributes'] ?? []));
        foreach (['is_active', 'is_required'] as $attribute) {
            if (isset($source[$attribute]) && is_bool($source[$attribute])) {
                $source[$attribute] = $source[$attribute] ? 1 : 0;
            }
        }
        unset($source['attributes']);
        return $source;
    }

    private function mutate(CmsTreeTypeProperty $model, array $source): array
    {
        $this->applyPropertyStructure($model, $source, $this->writable);
        if (array_key_exists('tree_type_ids', $source)) {
            $model->cmsTreeTypes = $this->typeIds($source['tree_type_ids']);
        }
        $this->primeHandler($model);

        $transaction = CmsTreeTypeProperty::getDb()->beginTransaction();
        try {
            $this->save($model, 'cms_tree_type_property validation failed');
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        return $this->fullData($model);
    }

    private function typeIds($value): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$value))));
        if (!$ids) {
            throw new Exception('tree_type_ids must contain at least one cms_tree_type id.');
        }
        $found = array_map('intval', CmsTreeType::find()->select('id')->andWhere(['id' => $ids])->column());
        if ($missing = array_diff($ids, $found)) {
            throw new Exception('cms_tree_type not found: '.implode(', ', $missing).'.');
        }
        return $ids;
    }

    private function boundTypeIds(CmsTreeTypeProperty $model): array
    {
        return array_map('intval', $model->getCmsTreeTypeProperty2types()->select('cms_tree_type_id')->orderBy(['cms_tree_type_id' => SORT_ASC])->column());
    }

    private function fullData(CmsTreeTypeProperty $property): array
    {
        $data = [];
        foreach (['id', 'name', 'code', 'priority', 'property_type', 'component', 'hint', 'is_required', 'is_active', 'is_multiple', 'cms_measure_code', 'component_settings'] as $field) {
            $data[$field] = $property->getAttribute($field);
        }
        $data += $this->propertyHint($property);
        $data['tree_type_ids'] = $this->boundTypeIds($property);
        $data['enums_total'] = $property->property_type === PropertyType::CODE_LIST ? (int)$property->getEnums()->count() : 0;
        return $data;
    }

    public function enumData(CmsTreeTypePropertyEnum $enum): array
    {
        $data = [];
        foreach (['id', 'property_id', 'value', 'code', 'def', 'priority'] as $field) {
            $data[$field] = $enum->getAttribute($field);
        }
        $data['default'] = $enum->def === 'Y';
        return $data;
    }

    /** Идемпотентно: вариант с тем же значением (без учёта регистра, как сравнивает MySQL) не дублируется. */
    private function createEnum(CmsTreeTypeProperty $property, array $arguments): array
    {
        $value = trim((string)($arguments['value'] ?? ($arguments['attributes']['value'] ?? '')));
        if ($value === '') {
            throw new Exception('value is required.');
        }
        if ($existing = $property->getEnums()->andWhere(['value' => $value])->orderBy(['id' => SORT_ASC])->one()) {
            return $this->enumData($existing) + ['created' => false];
        }
        $model = new CmsTreeTypePropertyEnum();
        $model->loadDefaultValues();
        $model->property_id = (int)$property->id;
        return $this->saveEnum($model, $arguments) + ['created' => true];
    }

    private function saveEnum(CmsTreeTypePropertyEnum $model, array $arguments): array
    {
        $this->applyEnumStructure($model, $arguments, $this->enumWritable);
        return $this->enumData($this->save($model, 'cms_tree_type_property_enum validation failed'));
    }

    private function findProperty($id): CmsTreeTypeProperty
    {
        $model = CmsTreeTypeProperty::findOne((int)$id);
        if (!$model) {
            throw new Exception('cms_tree_type_property not found.');
        }
        return $model;
    }

    private function findList(array $arguments): CmsTreeTypeProperty
    {
        $property = $this->findProperty($arguments['property_id'] ?? 0);
        $this->assertListStructure($property);
        return $property;
    }

    private function findEnum($id): CmsTreeTypePropertyEnum
    {
        $model = CmsTreeTypePropertyEnum::findOne((int)$id);
        if (!$model) {
            throw new Exception('cms_tree_type_property_enum not found.');
        }
        return $model;
    }
}
