<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\controllers\ContentElementController;
use skeeks\cms\controllers\TreeController;
use skeeks\cms\models\CmsTheme;
use skeeks\cms\validators\ViewNameValidator;
use yii\base\Theme;
use yii\helpers\ArrayHelper;

/**
 * Is there such a template of a section's page (CmsTree::$view_file) or of a record's one (CmsContent::$view_file, its code)? Looked
 * for as the page itself does: TreeController::actionView, ContentElementController::actionView →
 * skeeks\cms\base\Controller::render → the theme of the section's site: the theme's folders, then those of the project, then of
 * the package. Whatever cannot be told surely — a page controller of the project with its own actionView or render, a theme that
 * is not in the configuration — is «not known», never «no».
 */
class PageTemplates
{
    public const TREE = 'tree';
    public const ELEMENT = 'content-element';
    private const CONTROLLERS = [self::TREE => TreeController::class, self::ELEMENT => ContentElementController::class];

    /** true — there is one, false — surely none, null — cannot be told (a wrong name is told by the rule of the model). */
    public function exists(string $name, int $cmsSiteId, string $page = self::TREE): ?bool
    {
        // A view of a package works with any theme (a core before 6.4.9.110 has none).
        if ($page === self::TREE && method_exists(\Yii::$app->skeeks, 'treeViewFile') && \Yii::$app->skeeks->treeViewFile($name) !== null) {
            return true;
        }
        try {
            $file = ViewNameValidator::forRender($name);
        } catch (\Throwable $e) {
            return null;
        }
        $controller = $this->controller($page);
        $themes = $this->themes($cmsSiteId);
        if (!$controller || !$themes) {
            return null;
        }
        foreach ($themes as $theme) {
            if ($this->find($file, $theme, $controller, $page)) {
                return true;
            }
        }
        return false;
    }

    private function find(string $file, Theme $theme, \skeeks\cms\base\Controller $controller, string $page): bool
    {
        $dir = '@app/views/modules/cms/'.$page;
        // A path is taken as it is, a name alone — from the folder of section pages (base\Controller::render).
        $path = strncmp($file, '@', 1) === 0 ? $file : (strpos($file, '/') ? $controller->viewPath.'/'.$file : $dir.'/'.$file);
        $map = (array)$theme->pathMap;
        if (!strpos($file, '/')) {
            $folders = array_map(static fn($folder) => $folder.'/modules/cms/'.$page, (array)($map['@app/views'] ?? []));
            $map = ArrayHelper::merge($map, [$dir => array_merge($folders, [$controller->viewPath])]);
        }
        $copy = clone $theme;
        $copy->pathMap = $map;
        return is_file($copy->applyTo(\Yii::getAlias($path)));
    }

    private function controller(string $page): ?\skeeks\cms\base\Controller
    {
        $module = \Yii::$app->getModule('cms');
        // With the controllerMap of the project, as a request of a page.
        $controller = ($module ? $module->createController($page) : false) ?: [null];
        $controller = $controller[0];
        $class = self::CONTROLLERS[$page];
        if (!$controller instanceof $class) {
            return null;
        }
        foreach (['actionView' => $class, 'render' => \skeeks\cms\base\Controller::class] as $method => $owner) {
            if ((new \ReflectionMethod($controller, $method))->getDeclaringClass()->getName() !== $owner) {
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
