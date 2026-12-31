<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\base\Component as CmsComponent;
use skeeks\cms\models\CmsComponentSettings;
use skeeks\cms\models\CmsSite;
use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;
use skeeks\yii2\config\ConfigBehavior;
use yii\base\Component;
use yii\base\Exception;
use yii\base\UserException;
use yii\web\ForbiddenHttpException;

/**
 * Настройки компонентов — раздел «Настройки» администрирования: то же право и те же записи. Ключи и пароли наружу не идут (ComponentSettingValues):
 * ни в ответе, ни в тексте отказа, который попадает и в журнал вызовов.
 */
class CmsComponentSettingsService extends AbstractCmsService
{
    public function settingsList(array $arguments): array
    {
        $this->assertAdministrator();
        $components = [];
        foreach (\Yii::$app->getComponents(true) as $id => $config) {
            try {
                $component = \Yii::$app->get($id);
            } catch (\Throwable $e) {
                continue;
            }
            if ($this->isConfigurable($component)) {
                $components[] = [
                    'id' => $id,
                    'class' => get_class($component),
                    'name' => $this->componentName($component, $id),
                ];
            }
        }
        $query = CmsComponentSettings::find()->andFilterWhere(['cms_site_id' => $arguments['cms_site_id'] ?? null]);
        return ['components' => $components, 'settings' => $this->page($query, $arguments, [$this, 'settingsData'])];
    }

    public function settingsGet(array $arguments): array
    {
        // Своё личное сотрудник читает и без права на раздел: в ответе только записи его уровня.
        if (!$this->isOwn($arguments)) {
            $this->assertAdministrator();
        }
        $componentName = $arguments['component'];
        try {
            $componentName = get_class($this->resolveComponent($componentName));
        } catch (\Throwable $e) {
        }
        $query = CmsComponentSettings::find()->andWhere(['component' => $componentName]);
        if (array_key_exists('cms_site_id', $arguments)) {
            $query->andWhere(['cms_site_id' => $arguments['cms_site_id']]);
        }
        if (array_key_exists('user_id', $arguments)) {
            $query->andWhere(['user_id' => $arguments['user_id']]);
        }
        return ['items' => array_map([$this, 'settingsData'], $query->all())];
    }

    public function settingsEffective(array $arguments): array
    {
        $this->assertAdministrator();
        $component = $this->resolveComponent($arguments['component']);
        if (!$this->isConfigurable($component)) {
            throw new UserException('Это не компонент с настройками. Какие есть — cms_component_settings_list.');
        }
        $shown = new ComponentSettingValues(get_class($component), $component);
        if ($component instanceof CmsComponent) {
            if (!empty($arguments['cms_site_id'])) {
                $component->cmsSite = CmsSite::findOne((int)$arguments['cms_site_id']);
            }
            if (!empty($arguments['user_id'])) {
                $component->cmsUser = CmsUser::findOne((int)$arguments['user_id']);
            }
            $component->refresh();
            $values = [];
            foreach ($component->attributes() as $attribute) {
                $values[$attribute] = $component->getAttribute($attribute);
            }
            return ['id' => $arguments['component'], 'class' => get_class($component), 'settings' => $shown->show($values)];
        }

        $values = [];
        foreach ((new \ReflectionObject($component))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if (!$property->isStatic()) {
                $values[$property->getName()] = $property->getValue($component);
            }
        }
        return ['id' => $arguments['component'], 'class' => get_class($component), 'settings' => $shown->show($values)];
    }

    public function settingsUpdate(array $arguments): array
    {
        if (!\Yii::$app->user->id) {
            throw new Exception('OAuth CMS user is required.');
        }

        $this->assertAdministrator();
        $component = $this->resolveComponent($arguments['component']);
        if (!$component instanceof CmsComponent) {
            throw new Exception('Only SkeekS CMS components support settings updates.');
        }

        $site = $this->findSite($arguments);
        $attributes = (array)($arguments['attributes'] ?? []);
        if (!$attributes) {
            throw new Exception('attributes must contain at least one setting.');
        }
        if (strlen(json_encode($attributes)) > 1048576) {
            throw new Exception('Component settings payload is too large.');
        }

        //Как в администрировании: основной сайт редактирует настройки по умолчанию, остальные сайты — свои.
        $override = $site->is_default ? CmsComponent::OVERRIDE_DEFAULT : CmsComponent::OVERRIDE_SITE;
        $overridePath = $component->overridePath;

        $shown = new ComponentSettingValues(get_class($component), $component);
        $kept = [];
        $component->cmsSite = $site;
        $component->overridePath = $override == CmsComponent::OVERRIDE_DEFAULT
            ? [CmsComponent::OVERRIDE_DEFAULT]
            : [CmsComponent::OVERRIDE_DEFAULT, CmsComponent::OVERRIDE_SITE];

        try {
            $component->refresh();

            $allowed = $component->safeAttributes();
            $unknown = array_values(array_diff(array_keys($attributes), $allowed));
            if ($unknown) {
                throw new Exception('Unknown or read-only component settings: '.implode(', ', $unknown));
            }

            // Прежние ключи: в тексте отказа не должно быть и их.
            $shown->show($component->getAttributes($allowed));
            foreach ($attributes as $name => $value) {
                $saved = $component->canGetProperty($name) ? $component->{$name} : null;
                // Прочитанное вернули обратно: пометка на месте ключа — не новое значение.
                if (ComponentSettingValues::hasMarks($value) && ($shown->showOne($name, $saved) === $value || $shown->restore($name, $value, $saved) === $saved)) {
                    unset($attributes[$name]);
                    $kept[] = $name;
                    continue;
                }
                $attributes[$name] = $shown->restore($name, $value, $saved);
                $shown->showOne($name, $attributes[$name]);
            }

            if ($attributes) {
                $component->setAttributes($attributes);
                $component->setOverride($override);
                if (!$component->save(true, array_keys($attributes))) {
                    throw new Exception('Component settings validation failed: '.$shown->errors($component->errors, $attributes));
                }
            }
        } catch (\Throwable $e) {
            throw $this->withoutValues($e, $shown);
        } finally {
            $component->overridePath = $overridePath;
            $component->refresh();
        }

        $values = [];
        foreach ($component->safeAttributes() as $attribute) {
            $values[$attribute] = $component->getAttribute($attribute);
        }

        $result = [
            'id' => $arguments['component'],
            'class' => get_class($component),
            'cms_site_id' => (int)$site->id,
            'override' => $override,
            'changed_settings' => array_keys($attributes),
            'effective_settings' => $shown->show($values),
        ];
        if ($kept) {
            $result['kept_settings'] = $kept;
        }

        if ($override == CmsComponent::OVERRIDE_DEFAULT) {
            $siteSettings = CmsComponentSettings::findByComponentSite($component, $site)->one();
            $shadowed = $siteSettings ? array_values(array_intersect(array_keys($attributes), array_keys((array)$siteSettings->value))) : [];
            if ($shadowed) {
                $result['warnings'][] = 'Site-level settings #'.$siteSettings->id.' override: '.implode(', ', $shadowed)
                    .'. Administration of the default site does not show them; remove that record to apply the saved defaults.';
            }
        }

        return $result;
    }

    /** Сохранённая запись; её компонент может быть уже не установлен. */
    public function settingsData(CmsComponentSettings $model): array
    {
        $data = $this->recordData($model);
        $value = $data['value'] ?? null;
        $data['value'] = (new ComponentSettingValues((string)$model->component))->show(is_array($value) ? $value : ($value === null || $value === '' ? [] : ['value' => $value]));
        return $data;
    }

    protected function isOwn(array $arguments): bool
    {
        return \Yii::$app->user->id && isset($arguments['user_id']) && (string)$arguments['user_id'] === (string)\Yii::$app->user->id;
    }

    /** То же право, которым закрыт раздел «Настройки» в администрировании (AdminSettingsController, AdminComponentSettingsController): роли здесь не перечисляются. */
    protected function assertAdministrator(): void
    {
        if (!\Yii::$app->user->id || !\Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) {
            throw new ForbiddenHttpException('Настройки компонентов видит и меняет только администратор, как раздел «Настройки» в админке. У сотрудника, от имени которого подключена интеграция, нет права «Возможности администратора».'
                .' Попросите администратора сайта изменить настройку или подключить интеграцию от его имени. Повторять запрос не нужно: ответ будет тем же. Ничего не изменено.');
        }
    }

    protected function isConfigurable($component): bool
    {
        return $component instanceof CmsComponent || ($component instanceof Component && $component->getBehavior(ConfigBehavior::class));
    }

    /** Ошибка базы несёт в тексте весь запрос, ошибка чужого кода — что угодно. */
    protected function withoutValues(\Throwable $e, ComponentSettingValues $shown): \Throwable
    {
        if ($e instanceof \yii\db\Exception || $e instanceof \PDOException || $e instanceof \Error) {
            \Yii::error('Настройки компонента: '.get_class($e).' в '.basename($e->getFile()).':'.$e->getLine(), static::class);
            return new UserException('Настройки не сохранены: внутренняя ошибка, место записано в журнал сайта.');
        }
        $text = $shown->clean($e->getMessage());
        return $text === $e->getMessage() ? $e : new Exception($text);
    }

    protected function resolveComponent(string $id)
    {
        if (\Yii::$app->has($id)) {
            return \Yii::$app->get($id);
        }
        foreach (\Yii::$app->getComponents(true) as $componentId => $config) {
            try {
                $component = \Yii::$app->get($componentId);
            } catch (\Throwable $e) {
                continue;
            }
            if (get_class($component) === $id) {
                return $component;
            }
        }
        throw new Exception('Component not found: '.$id);
    }

    protected function componentName($component, string $fallback): string
    {
        try {
            if (isset($component->descriptor) && $component->descriptor->name) {
                return (string)$component->descriptor->name;
            }
        } catch (\Throwable $e) {
        }
        return $fallback;
    }
}
