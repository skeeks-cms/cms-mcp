<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\models\CmsSite;
use skeeks\cms\models\CmsTheme;
use skeeks\cms\rbac\CmsManager;
use yii\base\Exception;

class CmsSiteService extends AbstractCmsService
{
    public function siteList(array $arguments): array
    {
        return $this->page(CmsSite::find(), $arguments, [$this, 'siteData']);
    }

    public function siteGet(array $arguments): array
    {
        return $this->siteData($this->find(CmsSite::class, $arguments));
    }

    public function siteContext(array $arguments): array
    {
        $site = $this->findSite($arguments);
        $theme = CmsTheme::find()->andWhere(['cms_site_id' => $site->id, 'is_active' => 1])->one();
        return [
            'site' => $this->siteData($site),
            'root_tree' => $site->rootCmsTree ? $this->treeData($site->rootCmsTree) : null,
            'active_theme' => $theme ? $this->themeData($theme) : null,
        ];
    }

    public function themeList(array $arguments): array
    {
        $query = CmsTheme::find()->andFilterWhere(['cms_site_id' => $arguments['cms_site_id'] ?? null]);
        return $this->page($query, $arguments, [$this, 'themeData']);
    }

    public function themeGet(array $arguments): array
    {
        $theme = $this->find(CmsTheme::class, $arguments);
        return $this->themeData($theme) + $this->revisionStates($theme);
    }

    public function themeActive(array $arguments): array
    {
        $site = $this->findSite($arguments);
        $theme = CmsTheme::find()->andWhere(['cms_site_id' => $site->id, 'is_active' => 1])->one();
        if (!$theme) {
            throw new Exception('Active theme not found.');
        }
        return $this->themeData($theme) + $this->revisionStates($theme);
    }

    public function themeUpdate(array $arguments): array
    {
        if (!\Yii::$app->user->id) {
            throw new Exception('OAuth CMS user is required.');
        }

        if (array_key_exists('is_active', $arguments) || array_key_exists('is_active', (array)($arguments['config'] ?? []))) {
            throw new Exception('cms_theme_update does not change the active theme; use cms_theme_activate.');
        }

        $theme = $this->find(CmsTheme::class, $arguments);
        $config = (array)($arguments['config'] ?? []);
        $unset = $arguments['unset'] ?? [];
        if (!is_array($unset) || array_filter($unset, static fn($key) => !is_string($key) || $key === '')) {
            throw new Exception('unset must be a list of setting keys.');
        }
        $unset = array_values(array_unique($unset));
        if (!$config && !$unset) {
            throw new Exception('config must contain at least one setting.');
        }
        if ($both = array_intersect($unset, array_map('strval', array_keys($config)))) {
            throw new Exception('The same setting is in config and in unset: '.implode(', ', $both));
        }
        if (strlen(json_encode($config)) > 1048576) {
            throw new Exception('Theme config payload is too large.');
        }

        $object = $theme->objectTheme;
        if (!$object || !$object->configFormModel) {
            throw new Exception('Theme does not expose editable configuration.');
        }

        $model = $object->configFormModel;
        $allowed = $model->safeAttributes();
        $unknown = array_values(array_diff(array_merge(array_keys($config), $unset), $allowed));
        if ($unknown) {
            throw new Exception('Unknown or read-only theme settings: '.implode(', ', $unknown));
        }

        $model->setAttributes($config);
        if ($config && !$model->validate(array_keys($config))) {
            throw new Exception('Theme config validation failed: '.$this->errorsArray($model->errors));
        }

        // A key taken out of the saved settings: the theme goes back to its own value, whatever it is in its later versions.
        $theme->config = array_diff_key(array_merge((array)$theme->config, $config ? $model->getAttributes(array_keys($config)) : []), array_flip($unset));
        $theme->updated_by = \Yii::$app->user->id;
        if (!$theme->save()) {
            throw new Exception('Theme update failed: '.$this->modelErrors($theme));
        }
        $theme->refresh();

        return [
            'theme' => [
                'id' => (int)$theme->id,
                'cms_site_id' => (int)$theme->cms_site_id,
                'code' => $theme->code,
                'is_active' => (bool)$theme->is_active,
                'updated_at' => (int)$theme->updated_at,
            ],
            'state' => 'published',
            'changed_settings' => array_keys($config),
            'changed_config' => $config ? $model->getAttributes(array_keys($config)) : [],
        ] + ($unset ? ['unset_settings' => $unset] : []);
    }

    /**
     * Смена активной темы сайта. Без confirm=true ничего не сохраняет и отвечает requires_confirmation.
     * Бизнес-правила — CmsTheme::activate() ядра.
     */
    public function themeActivate(array $arguments): array
    {
        if (!\Yii::$app->user->id) {
            throw new Exception('OAuth CMS user is required.');
        }
        if (!\Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) {
            throw new Exception('Only an administrator can change the site theme (as «Дизайн сайта» in administration).');
        }
        if (!method_exists(CmsTheme::class, 'activate')) {
            throw new Exception('Theme activation requires a newer skeeks/cms (CmsTheme::activate).');
        }

        $theme = $this->find(CmsTheme::class, $arguments);
        if (!empty($arguments['cms_site_id']) && (int)$arguments['cms_site_id'] !== (int)$theme->cms_site_id) {
            throw new Exception('cms_theme #'.$theme->id.' belongs to cms_site #'.$theme->cms_site_id.', not #'.(int)$arguments['cms_site_id'].'.');
        }

        $copy = $arguments['copy_config'] ?? false;
        if (is_array($copy)) {
            foreach ($copy as $key) {
                if (!is_string($key) || $key === '') {
                    throw new Exception('copy_config must be a boolean or a list of setting keys.');
                }
            }
        } else {
            $copy = (bool)$copy;
        }

        $confirm = !empty($arguments['confirm']);
        $result = $theme->activate($copy, !$confirm);
        if ($confirm) {
            $theme->refresh();
        }

        /** @var CmsTheme|null $previous */
        $previous = $result['previous'];
        $brief = function (?CmsTheme $item) {
            return $item ? [
                'id' => (int)$item->id,
                'code' => $item->code,
                'name' => $item->themeName,
            ] : null;
        };
        $response = [
            'cms_site_id' => (int)$theme->cms_site_id,
            'previous_theme' => $brief($previous),
            'active_theme' => $confirm ? $brief($theme) : $brief($previous),
            'target_theme' => $brief($theme),
            'changed' => (bool)$result['changed'],
            'copied_settings' => $result['copied'],
            'skipped_settings' => (object)$result['skipped'],
            'note' => 'Theme settings are stored per theme. Settings that were not copied stay with the previous theme.',
        ];
        if (!$confirm) {
            $response['requires_confirmation'] = (bool)$result['changed'];
            $response['message'] = $result['changed']
                ? 'The public site will switch to theme «'.$theme->code.'». Repeat with confirm=true after explicit user confirmation.'
                : 'Theme «'.$theme->code.'» is already the only active theme; nothing to change.';
        } else {
            $response['message'] = $result['changed'] ? 'Theme activated.' : 'Theme was already active; nothing changed.';
        }
        return $response;
    }

    public function siteData(CmsSite $site): array
    {
        return array_merge($site->toArray(), [
            'url' => $site->url,
            'root_tree_id' => $site->rootCmsTree ? (int)$site->rootCmsTree->id : null,
            'logo' => $this->fileData($site->image),
            'favicon' => $this->fileData($site->favicon),
            'main_domain' => $site->cmsSiteMainDomain ? [
                'id' => (int)$site->cmsSiteMainDomain->id,
                'domain' => $site->cmsSiteMainDomain->domain,
                'is_https' => (bool)$site->cmsSiteMainDomain->is_https,
                'url' => $site->cmsSiteMainDomain->url,
            ] : null,
        ]);
    }

    protected function fileData($file): ?array
    {
        if (!$file) {
            return null;
        }
        return [
            'id' => (int)$file->id,
            'name' => $file->name,
            'src' => $file->src,
            'absolute_src' => $file->absoluteSrc,
        ];
    }

    public function themeData(CmsTheme $theme): array
    {
        $config = (array)$theme->config;
        $object = $theme->objectTheme;
        if ($object) {
            $model = $object->configFormModel;
            if ($model) {
                $config = $model->getAttributes($model->safeAttributes());
            }
        }
        return array_merge($theme->toArray(), [
            'theme_name' => $theme->themeName,
            'theme_description' => $theme->themeDescription,
            'effective_config' => $config,
        ]);
    }

    protected function treeData($tree): array
    {
        return array_merge($tree->toArray(), [
            'url' => $tree->absoluteUrl,
            'published' => $tree->active === 'Y',
        ]);
    }
}
