<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\models\CmsTreeTypeProperty;
use skeeks\cms\relatedProperties\models\RelatedPropertyModel;
use skeeks\cms\relatedProperties\PropertyType;
use yii\base\Exception;
use yii\base\UserException;

/**
 * Дополнительные поля записей и разделов, заданные через API.
 *
 * Создание требует все обязательные поля. Правка отвечает только за переданные: другое пустое обязательное поле старой записи её не останавливает,
 * но очистить обязательное нельзя. Товаров это не касается: их загрузка пишет поля через AbstractCmsService::saveProperties().
 *
 * Вид поля из другого пакета может сам прочитать значение и назвать себя — необязательными методами обработчика:
 *   fromApi($value) — значение для сохранения; UserException — почему оно не подходит;
 *   getApiHint(): string — что это и как задать значение, одной фразой.
 */
trait RecordProperties
{
    /** Проверка до сохранения самой записи: после отказа не должно остаться и её. @throws Exception */
    protected function assertRecordProperties($model, array $arguments, bool $isNew): void
    {
        $errors = $this->recordPropertyErrors($model, $arguments, $isNew, $missing);
        if (!$errors) {
            return;
        }
        $parts = [];
        if ($missing) {
            $parts[] = ($isNew ? 'Не заполнены обязательные поля: ' : 'Обязательные поля нельзя очистить: ')
                .implode('; ', array_map(function (RelatedPropertyModel $property) { return $property->code.' «'.$property->name.'» — '.$this->propertyValueHint($property); }, $missing))
                .($isNew ? '. Передайте их в properties вместе с остальными: {"'.reset($missing)->code.'": …}' : '');
        }
        if ($other = array_diff_key($errors, $missing)) {
            $parts[] = 'Property validation failed: '.$this->errorsArray($other);
        }
        throw new Exception(implode('. ', array_map(static function ($part) { return rtrim($part, '.'); }, $parts)).($isNew ? '. Ничего не создано.' : '. Ничего не изменено.'));
    }

    /** Сохраняет поля, уже проверенные assertRecordProperties() на этой же модели. */
    protected function saveRecordProperties($model, array $arguments, bool $isNew): void
    {
        if ($this->checkedCodes($model, $arguments, $isNew) === null) {
            return;
        }
        $properties = $model->relatedPropertiesModel;
        if (!$properties->save(false)) {
            throw new Exception('Property validation failed: '.$this->errorsArray($properties->errors));
        }
    }

    /**
     * Ставит переданные значения и говорит, что с ними не так, — тем же правилом и для сохранения, и для проверки без него.
     *
     * @param RelatedPropertyModel[]|null $missing незаполненные обязательные: код => поле
     * @return array<string, string[]> код => ошибки
     */
    protected function recordPropertyErrors($model, array $arguments, bool $isNew, ?array &$missing = null): array
    {
        $missing = [];
        $codes = $this->checkedCodes($model, $arguments, $isNew);
        if ($codes === null) {
            return [];
        }
        $properties = $model->relatedPropertiesModel;
        $values = (array)($arguments['properties'] ?? []);
        $unread = [];
        foreach ($values as $code => $value) {
            $property = $properties->getRelatedProperty($code);
            if ($property && method_exists($property->handler, 'fromApi')) {
                try {
                    $values[$code] = $property->handler->fromApi($value);
                } catch (UserException $e) {
                    $unread[$code] = [$e->getMessage()];
                    unset($values[$code]);
                }
            }
        }
        $properties->setAttributes($values);
        $errors = [];
        if ($checked = array_diff($codes, array_keys($unread))) {
            $properties->validate(array_values($checked));
            $errors = $properties->errors;
        }
        foreach ($checked as $code) {
            $property = $properties->getRelatedProperty($code);
            if ($property->is_active && $property->isRequired && $this->isPropertyEmpty($property, $properties->getAttribute($code))) {
                $missing[$code] = $property;
                $errors[$code] = ['Обязательное поле «'.$property->name.'»: '.$this->propertyValueHint($property)];
            }
        }
        return $unread + $errors;
    }

    /** @return string[]|null какие поля проверяются; null — ни проверять, ни сохранять нечего */
    private function checkedCodes($model, array $arguments, bool $isNew): ?array
    {
        $given = array_key_exists('properties', $arguments);
        if (!$given && !$isNew) {
            return null;
        }
        $all = $model->relatedPropertiesModel->properties;
        $named = array_map('strval', array_keys(array_intersect_key($all, (array)($arguments['properties'] ?? []))));
        if (!$isNew) {
            return $named;
        }
        // Выключенное поле в формах не показывают: требовать его нельзя.
        $active = array_filter($all, static function (RelatedPropertyModel $property) { return (bool)$property->is_active; });
        if (!$given && !array_filter($active, static function (RelatedPropertyModel $property) { return $property->isRequired; })) {
            return null;
        }
        return array_values(array_unique(array_merge(array_map('strval', array_keys($active)), $named)));
    }

    /** Пусто то, от чего в базе не останется ничего: и [''] у списка, и нулевой номер у ссылки. */
    private function isPropertyEmpty(RelatedPropertyModel $property, $value): bool
    {
        if (is_array($value)) {
            return !array_filter($value, static function ($one) { return is_array($one) ? (bool)$one : trim((string)$one) !== '' && (string)$one !== '0'; });
        }
        if ($value === null || trim((string)$value) === '') {
            return true;
        }
        return (string)$value === '0' && !in_array($property->handler->code, [PropertyType::CODE_NUMBER, PropertyType::CODE_STRING, PropertyType::CODE_BOOL], true);
    }

    /** Что передать в это поле. */
    protected function propertyValueHint(RelatedPropertyModel $property): string
    {
        $handler = $property->handler;
        if (method_exists($handler, 'getApiHint')) {
            return $handler->getApiHint();
        }
        $isTree = $property instanceof CmsTreeTypeProperty;
        switch ($handler->code) {
            case PropertyType::CODE_LIST:
                $hint = 'номер варианта, варианты — '.($isTree ? 'cms_tree_type_property_enum_list' : 'cms_content_property_enum_list').' (property_id='.(int)$property->id.')';
                break;
            case PropertyType::CODE_ELEMENT:
                $hint = 'номер записи из cms_content_element_list'.(empty($handler->content_id) ? '' : ' (content_id='.(int)$handler->content_id.')');
                break;
            case PropertyType::CODE_TREE:
                $hint = 'номер раздела из cms_tree_list';
                break;
            case PropertyType::CODE_STORAGE_FILE:
                $hint = 'номер файла из cms_storage_file_upload';
                break;
            case PropertyType::CODE_NUMBER:
                $hint = 'число';
                break;
            case PropertyType::CODE_BOOL:
                $hint = 'только «да»: 1';
                break;
            default:
                $hint = 'текст';
        }
        return $hint.($handler->isMultiple ? ', несколько — массивом' : '');
    }
}
