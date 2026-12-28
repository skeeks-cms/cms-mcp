<?php

namespace skeeks\cms\mcp\tools;

use skeeks\cms\mcp\services\CmsRevisionService;
use yii\base\Component;

/** Pieces of the texts of a site and their history. */
class RevisionToolProvider extends Component implements McpToolProviderInterface
{
    public $serviceConfig = CmsRevisionService::class;

    public function getTools(): array
    {
        if (!CmsRevisionService::isSupported()) {
            return [];
        }
        $service = \Yii::createObject($this->serviceConfig);
        $object = ['type' => 'string', 'enum' => ['cms_tree', 'cms_content_element', 'cms_theme'], 'description' => 'Где текст: раздел, запись или тема.'];
        $field = ['type' => 'string', 'enum' => ['description_full', 'description_short', 'header_custom_html', 'footer_custom_html', 'css_code'],
            'description' => 'Раздел и запись: description_full, description_short. Тема: header_custom_html — своя шапка, footer_custom_html — свой подвал, css_code — стили.'];
        $patched = $object;
        $history = $field;
        $history['enum'] = array_merge($history['enum'], ['view_file', 'meta_title', 'meta_description']);
        $history['description'] .= ' view_file — вид страницы раздела, meta_title и meta_description — заголовок и описание страницы, если их история ведётся: revisions в cms_tree_get и cms_content_element_get называет эти поля.';
        $own = [];
        foreach (CmsRevisionService::pageTexts() as $texts) {
            foreach ($texts->objects() as $name => $about) {
                $object['enum'][] = $name;
                $object['description'] .= ' '.$name.' — '.$about['description'].'.';
                if ($about['patch']) {
                    $patched['enum'][] = $name;
                    $patched['description'] .= ' '.$name.' — '.$about['description'].'.';
                    $field['enum'] = array_merge($field['enum'], $about['fields']);
                }
            }
            $own += $texts->arguments();
        }
        $site = ['type' => 'integer', 'description' => 'Сайт записи, если это не текущий сайт.'];
        $revision = ['type' => ['string', 'integer'], 'description' => 'Состояние текста, который вы читали: revisions.<поле>.revision из cms_tree_get, cms_content_element_get, cms_theme_get или revision из прошлого ответа. Если текст с тех пор изменили, будет отказ.'];

        return [
            $this->tool('cms_html_patch', 'Заменить кусок текста, не отправляя весь: текст раздела или записи, своя шапка, подвал и CSS темы. На сайте видно сразу. Каждый old должен быть в тексте ровно один раз, с учётом пробелов и сущностей HTML; не найден или найден дважды — отказ. Несколько замен выполняются по порядку, все или ни одной. Прежний текст остаётся в истории (cms_revision_list, cms_revision_restore).',
                CmsRevisionService::scopes('write'), [$service, 'htmlPatch'], $own + ['object' => $patched, 'id' => ['type' => 'integer'], 'field' => $field,
                    'edits' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['type' => 'object', 'required' => ['old', 'new'], 'properties' => [
                        'old' => ['type' => 'string', 'minLength' => 1, 'description' => 'Кусок текста как он есть сейчас.'],
                        'new' => ['type' => 'string', 'description' => 'Что поставить вместо него; пустая строка убирает кусок.'],
                    ]]],
                    'revision' => $revision, 'cms_site_id' => $site], $own ? ['object', 'field', 'edits'] : ['object', 'id', 'field', 'edits']),
            $this->tool('cms_revision_list', 'История текстов раздела, записи или темы: кто, когда и чем изменил, новые первыми. С number — одна редакция вместе с текстом.',
                CmsRevisionService::scopes('read'), [$service, 'revisionList'], $own + ['object' => $object, 'id' => ['type' => 'integer'], 'field' => $history,
                    'number' => ['type' => 'integer', 'description' => 'Номер одной редакции: ответ с её текстом (text; null — у темы это значение не было задано). object и id тогда не нужны.'],
                    'cms_site_id' => $site, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'По умолчанию 20.'], 'offset' => ['type' => 'integer', 'minimum' => 0]]),
            $this->tool('cms_revision_restore', 'Вернуть текст из истории. На сайте видно сразу. Если после этой редакции текст менял кто-то другой, ничего не меняет и отвечает requires_confirmation со списком later_changes: повторить с confirm=true и revision из ответа можно только после согласия пользователя. Нынешний текст в любом случае остаётся в истории.',
                CmsRevisionService::scopes('write'), [$service, 'revisionRestore'], ($own ? $own + ['object' => $object, 'id' => ['type' => 'integer', 'description' => 'Только вместе с object секции.']] : []) + ['number' => ['type' => 'integer', 'description' => 'Номер редакции из cms_revision_list, текст которой вернуть.'],
                    'revision' => $revision, 'confirm' => ['type' => 'boolean', 'description' => 'Вернуть поверх чужих правок; вместе с revision из ответа с предупреждением.'], 'cms_site_id' => $site], ['number']),
        ];
    }

    private function tool(string $name, string $description, string $scope, callable $callback, array $properties, array $required = []): CallbackTool
    {
        return new CallbackTool(['name' => $name, 'description' => $description, 'requiredScope' => $scope, 'callback' => $callback,
            'inputSchema' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => true] + ($required ? ['required' => $required] : [])]);
    }
}
