<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\controllers\TreeController;
use skeeks\cms\models\CmsTheme;
use skeeks\cms\validators\ViewNameValidator;
use yii\base\Theme;
use yii\helpers\ArrayHelper;

/**
 * Is there such a template of a section's page (CmsTree::$view_file)? Looked for as the page itself does: TreeController::actionView →
 * skeeks\cms\base\Controller::render → the theme of the section's site: the theme's folders, then those of the project, then of
 * the package. Whatever cannot be told surely — a page controller of the project with its own actionView or render, a theme that
 * is not in the configuration — is «not known», never «no».
 */
class PageTemplates
{
    private const DIR = '@app/views/modules/cms/tree';

    /** true — there is one, false — surely none, null — cannot be told (a wrong name is told by the rule of the model). */
    public function exists(string $name, int $cmsSiteId): ?bool
    {
        try {
            $file = ViewNameValidator::forRender($name);
        } catch (\Throwable $e) {
            return null;
        }
        $controller = $this->controller();
        $themes = $this->themes($cmsSiteId);
        if (!$controller || !$themes) {
            return null;
        }
        foreach ($themes as $theme) {
            if ($this->find($file, $theme, $controller)) {
                return true;
            }
        }
        return false;
    }

    private function find(string $file, Theme $theme, TreeController $controller): bool
    {
        // A path is taken as it is, a name alone — from the folder of section pages (base\Controller::render).
        $path = strncmp($file, '@', 1) === 0 ? $file : (strpos($file, '/') ? $controller->viewPath.'/'.$file : self::DIR.'/'.$file);
        $map = (array)$theme->pathMap;
        if (!strpos($file, '/')) {
            $folders = array_map(static fn($folder) => $folder.'/modules/cms/tree', (array)($map['@app/views'] ?? []));
            $map = ArrayHelper::merge($map, [self::DIR => array_merge($folders, [$controller->viewPath])]);
        }
        $copy = clone $theme;
        $copy->pathMap = $map;
        return is_file($copy->applyTo(\Yii::getAlias($path)));
    }

    private function controller(): ?TreeController
    {
        $module = \Yii::$app->getModule('cms');
        // With the controllerMap of the project, as a request of a page.
        $controller = ($module ? $module->createController('tree') : false) ?: [null];
        $controller = $controller[0];
        if (!$controller instanceof TreeController) {
            return null;
        }
        foreach (['actionView' => TreeController::class, 'render' => \skeeks\cms\base\Controller::class] as $method => $class) {
            if ((new \ReflectionMethod($controller, $method))->getDeclaringClass()->getName() !== $class) {
                return null;
            }
        }
        return $controller;
    }

    /** The theme the pages of the site are shown with (skeeks\cms\web\View::init) and, for the site of the request, the one in use. */
    private function themes(int $cmsSiteId): array
    {
        $view = \Yii::$app->view;
        $own = \Yii::$app->skeeks->site && (int)\Yii::$app->skeeks->site->id === $cmsSiteId;
        $current = $own && $view->theme instanceof Theme ? [$view->theme] : [];
        if (!$view instanceof \skeeks\cms\web\View || !$view->themes) {
            return $current;
        }
        $active = CmsTheme::findActiveForSite($cmsSiteId);
        $code = $view->forceThemeId ?: ($active ? $active->code : $view->defaultThemeId);
        $config = $code ? ($view->themes[$code] ?? null) : null;
        if (!$config) {
            return $current;
        }
        $theme = \Yii::createObject($config);
        return $theme instanceof Theme ? array_merge([$theme], $current) : $current;
    }
}
