<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\rbac\CmsManager;
use skeeks\cms\relatedProperties\models\RelatedPropertyEnumModel;
use skeeks\cms\relatedProperties\models\RelatedPropertyModel;
use skeeks\cms\relatedProperties\PropertyType;
use yii\base\Exception;

/**
 * Общее у дополнительных полей записей и разделов: компонент, его настройки и варианты списка пишутся так же, как в администрировании.
 * Где поле показывается и чьё оно, решает служба, которая этим пользуется.
 */
trait PropertyStructure
{
    /** Структура полей меняется только администратором, как в разделах «Характеристики» и «Типы разделов». */
    protected function assertStructureAdmin(string $what): void
    {
        if (!\Yii::$app->user->id) {
            throw new Exception('OAuth CMS user is required.');
        }
        if (!\Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) {
            throw new Exception("Managing {$what} requires the administrator role, as in administration.");
        }
    }

    /** Обычные поля, компонент и его настройки. Служба дописывает привязки и сохраняет. */
    protected function applyPropertyStructure(RelatedPropertyModel $model, array $source, array $writable): void
    {
        $isNew = $model->isNewRecord;
        $component = (string)($source['component'] ?? $model->component);
        $componentChanged = !$isNew && array_key_exists('component', $source) && $component !== (string)$model->component;
        if (!$component || !\Yii::$app->cms->hasRelatedHandler($component)) {
            throw new Exception('Unknown property component. Read cms_content_property_component_list first.');
        }
        // Как в администрировании: тип списка с уже созданными вариантами не меняется
        if ($componentChanged && $model->property_type === PropertyType::CODE_LIST
            && \Yii::$app->cms->getRelatedHandler($component)->code !== PropertyType::CODE_LIST
            && $model->getEnums()->exists()) {
            throw new Exception('The list property already has enum values; its component can only be changed to another list component.');
        }

        $this->applyWritable($model, $source, $writable);
        if ($isNew || $componentChanged || array_key_exists('component_settings', $source)) {
            $settings = ($isNew || $componentChanged) ? [] : (array)$model->component_settings;
            if (array_key_exists('component_settings', $source)) {
                if (!is_array($source['component_settings'])) {
                    throw new Exception('component_settings must be an object.');
                }
                $settings = array_merge($settings, $source['component_settings']);
            }
            $model->component_settings = $this->propertyHandlerSettings($model, $component, $settings);
        }
    }

    /**
     * Настройки сохраняются как в администрировании: toArray() обработчика после load() и validate().
     * Служебные ключи (тип, имя компонента, ссылка на свойство) задаёт сам обработчик.
     */
    protected function propertyHandlerSettings(RelatedPropertyModel $property, string $component, array $settings): array
    {
        foreach (['id', 'code', 'name', 'property', 'activeForm', 'model'] as $key) {
            unset($settings[$key]);
        }
        $handler = clone \Yii::$app->cms->getRelatedHandler($component);
        $handler->property = $property;
        $handler->load($settings, '');
        if (!$handler->validate()) {
            throw new Exception('Property component settings validation failed: '.$this->modelErrors($handler));
        }
        return $handler->toArray();
    }

    /**
     * RelatedPropertyModel::_processBeforeSave() берёт property_type и is_multiple из $model->handler,
     * но к этому моменту поведение Serialize уже превратило component_settings в строку, и обработчик,
     * собранный впервые при сохранении, получает настройки по умолчанию (список — select, is_multiple=0).
     * Администрирование обходит это тем, что читает handler до save. Здесь так же: сбросить кеш
     * обработчика и собрать его заново из актуальных (ещё не сериализованных) настроек до записи.
     */
    protected function primeHandler(RelatedPropertyModel $model): void
    {
        \Closure::bind(function () {
            $this->_handler = null;
        }, $model, get_class($model))();
        $model->getHandler();
    }

    protected function assertListStructure(RelatedPropertyModel $property): void
    {
        if ($property->property_type !== PropertyType::CODE_LIST) {
            throw new Exception('Enum values are available only for a list property (property_type L).');
        }
    }

    /** Поля варианта: нормализация, свой код, который не повторится при создании пачкой, и проверка занятого. */
    protected function applyEnumStructure(RelatedPropertyEnumModel $model, array $arguments, array $writable): void
    {
        $source = array_merge($arguments, (array)($arguments['attributes'] ?? []));
        if (array_key_exists('default', $source) && !array_key_exists('def', $source)) {
            $source['def'] = $source['default'] ? 'Y' : 'N';
        } elseif (array_key_exists('def', $source) && is_bool($source['def'])) {
            $source['def'] = $source['def'] ? 'Y' : 'N';
        }
        if (array_key_exists('value', $source)) {
            $source['value'] = trim((string)$source['value']);
        }
        $this->applyWritable($model, $source, $writable);
        if ((string)$model->code === '') {
            // Стандартный код варианта (md5 от rand(1, 10) и времени) повторяется при создании пачкой
            $model->code = md5(random_bytes(16));
        } elseif ($model->isAttributeChanged('code') && $model::find()
                ->andWhere(['property_id' => $model->property_id, 'code' => $model->code])
                ->andFilterWhere(['!=', 'id', $model->id])
                ->exists()) {
            throw new Exception('Enum code "'.$model->code.'" is already used by this property.');
        }
    }

    /**
     * До 100 вариантов за вызов, у каждого свой итог.
     *
     * @param callable(array): array $create создаёт один вариант и отвечает его данными с created
     */
    protected function createEnumBatch(int $propertyId, array $arguments, callable $create): array
    {
        $items = array_values((array)($arguments['items'] ?? []));
        if (!$items || count($items) > 100) {
            throw new Exception('items must contain between 1 and 100 enum values.');
        }
        $results = [];
        $counts = ['created' => 0, 'existing' => 0, 'error' => 0];
        foreach ($items as $index => $item) {
            $item = is_array($item) ? $item : ['value' => $item];
            try {
                $enum = $create($item);
                $status = $enum['created'] ? 'created' : 'existing';
                $results[] = ['index' => $index, 'status' => $status, 'enum' => $enum];
            } catch (\Throwable $e) {
                $status = 'error';
                $results[] = ['index' => $index, 'status' => $status, 'value' => isset($item['value']) ? (string)$item['value'] : null, 'error' => $e->getMessage()];
            }
            $counts[$status]++;
        }
        return ['property_id' => $propertyId, 'counts' => $counts, 'items' => $results];
    }
}
