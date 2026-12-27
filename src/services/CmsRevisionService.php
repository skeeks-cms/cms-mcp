<?php

namespace skeeks\cms\mcp\services;

use skeeks\cms\mcp\tools\PageTextsInterface;
use skeeks\cms\models\CmsContentElement;
use skeeks\cms\models\CmsSiteRevision;
use skeeks\cms\models\CmsTheme;
use skeeks\cms\models\CmsTree;
use skeeks\cms\revision\Revisions;
use yii\base\Exception;
use yii\base\UserException;
use yii\db\ActiveRecord;
use yii\web\ForbiddenHttpException;

/**
 * Pieces of the texts of a site and their history: arguments, the site, the scopes and the answers. The rules themselves — what is
 * replaced, what is refused, what is kept — are revision\Revisions of skeeks/cms.
 */
class CmsRevisionService extends AbstractCmsService
{
    private const OBJECTS = [
        'cms_tree' => ['class' => CmsTree::class, 'scope' => 'cms.tree', 'name' => 'Раздел'],
        'cms_content_element' => ['class' => CmsContentElement::class, 'scope' => 'cms.content', 'name' => 'Запись'],
        'cms_theme' => ['class' => CmsTheme::class, 'scope' => 'cms.theme', 'name' => 'Тема'],
    ];

    /** The scopes of the texts, any of which opens the tool; the one of the very object is checked by the call. */
    public static function scopes(string $right): string
    {
        return implode('|', array_map(static function (array $object) use ($right) { return $object['scope'].'.'.$right; }, self::OBJECTS));
    }

    /** The core that keeps the history: an older one has no tools of this service. */
    public static function isSupported(): bool
    {
        return class_exists(Revisions::class);
    }

    public function htmlPatch(array $arguments): array
    {
        $this->assertUser();
        if ($texts = $this->packageOf($arguments, 'write')) {
            return $texts->patch($arguments);
        }
        $object = $this->object($arguments, 'write');
        $this->assertPageText($object, (string)($arguments['field'] ?? ''));
        $edits = $arguments['edits'] ?? null;
        if (!is_array($edits)) {
            throw new Exception('Нужен список edits: [{"old": "что заменить", "new": "на что"}].');
        }
        $field = (string)($arguments['field'] ?? '');
        $result = $this->revisions()->replace($object, $field, $edits, $this->revisionArgument($arguments));

        return $this->changeData($result, $field) + [
            'state' => 'published',
            'already_applied' => $result['repeated'],
            'message' => $result['repeated']
                ? 'Эта же правка уже внесена вашим предыдущим вызовом, второй раз текст не изменён. Если замену нужно повторить, передайте revision из этого ответа.'
                : 'Правка внесена, на сайте она видна сразу. Прежний текст — редакция '.($result['before'] ? (int)$result['before']->id : 0).', вернуть его можно через cms_revision_restore.',
        ];
    }

    public function revisionList(array $arguments): array
    {
        if ($texts = $this->packageOf($arguments, 'read')) {
            return $texts->revisionList($arguments);
        }
        if (!empty($arguments['number'])) {
            $revision = $this->revision($arguments, 'read');

            return $this->revisionData($revision, $this->latest($revision)) + ['text' => $revision->getText()];
        }
        $object = $this->object($arguments, 'read');
        $revisions = $this->revisions();
        $type = $revisions->typeOf($object);
        $field = $arguments['field'] ?? null;
        if ($field !== null && !in_array($field, $revisions->fields($type), true)) {
            throw new Exception('История есть у полей: '.implode(', ', $revisions->fields($type)).'.');
        }
        $states = $revisions->state($object);
        $query = $revisions->query($type, (int)$object->id, $field)->with(['createdBy', 'impersonatedBy']);

        return $this->page($query, $arguments + ['limit' => 20], function (CmsSiteRevision $revision) use ($states) {
            return $this->revisionData($revision, (int)($states[$revision->field]['number'] ?? 0));
        }) + ['object' => $type, 'object_id' => (int)$object->id, 'revisions' => $field === null ? $states : array_intersect_key($states, [$field => 1])];
    }

    public function revisionRestore(array $arguments): array
    {
        $this->assertUser();
        if ($texts = $this->packageOf($arguments, 'write')) {
            return $texts->revisionRestore($arguments);
        }
        $revision = $this->revision($arguments, 'write');
        $result = $this->revisions()->restore($revision, $this->revisionArgument($arguments), !empty($arguments['confirm']));
        $data = $this->changeData($result, (string)$revision->field) + ['restored_number' => (int)$revision->id];
        $later = array_map(function (array $item) {
            return $item['revision'] ? $this->revisionData($item['revision'], 0) : ['number' => null, 'kind' => CmsSiteRevision::KIND_OUTSIDE, 'kind_name' => CmsSiteRevision::kinds()[CmsSiteRevision::KIND_OUTSIDE]];
        }, $result['later']);
        if ($later && !$result['changed']) {
            return $data + [
                'requires_confirmation' => true,
                'later_changes' => $later,
                'message' => 'После этой редакции текст меняли другие: их правки перестанут быть видны на сайте. Ничего не изменено. Покажите later_changes пользователю; если он согласен, повторите с confirm=true и revision из этого ответа. Нынешний текст останется в истории.',
            ];
        }

        return $data + ($later ? ['later_changes' => $later] : []) + ['message' => $result['changed']
            ? 'Текст возвращён. Тот, что был до возврата, остался в истории — редакция '.($result['before'] ? (int)$result['before']->id : 0).'.'
            : 'Сейчас на сайте этот же текст, менять нечего.'] + $this->unseen($result['model'], (string)$revision->field);
    }

    /** @return PageTextsInterface[] */
    public static function pageTexts(): array
    {
        return \Yii::$app->has('cmsMcp') ? \Yii::$app->cmsMcp->extensionObjects('pageTexts', PageTextsInterface::class) : [];
    }

    /** The package that has objects of this kind. They are parts of pages, so the scope is the one of sections. */
    private function packageOf(array $arguments, string $right): ?PageTextsInterface
    {
        $type = $arguments['object'] ?? '';
        foreach (!is_string($type) || $type === '' || isset(self::OBJECTS[$type]) ? [] : self::pageTexts() as $texts) {
            if (isset($texts->objects()[$type])) {
                $this->assertScope(self::OBJECTS['cms_tree']['scope'].'.'.$right);

                return $texts;
            }
        }

        return null;
    }

    private function assertPageText(ActiveRecord $object, string $field): void
    {
        foreach ($object instanceof CmsTree ? self::pageTexts() : [] as $texts) {
            $texts->assertWrite($object, [$field]);
        }
    }

    /** A return is always possible: the text waits for the day the page shows it again. */
    private function unseen(ActiveRecord $object, string $field): array
    {
        try {
            $field === 'description_full' && $this->assertPageText($object, $field);

            return [];
        } catch (UserException $e) {
            return ['warning' => 'Посетитель этого текста сейчас не видит: '.$e->getMessage()];
        }
    }

    private function changeData(array $result, string $field): array
    {
        $model = $result['model'];
        $state = $this->revisions()->state($model)[$field];
        $data = [
            'changed' => (bool)$result['changed'],
            'object' => $this->revisions()->typeOf($model),
            'id' => (int)$model->id,
            'field' => $field,
            'revision' => $state['revision'],
            'number' => $state['number'],
            'previous_number' => $result['before'] ? (int)$result['before']->id : null,
            'size' => strlen($this->revisions()->shown($model, $field)),
        ];
        if (!$model instanceof CmsTheme) {
            $data += ['url' => $model->absoluteUrl, 'published' => $model->active === 'Y'];
        } else {
            $data += ['is_active' => (bool)$model->is_active];
        }

        return $data;
    }

    private function revisionData(CmsSiteRevision $revision, int $latest): array
    {
        $person = static function ($user) {
            return $user ? ['id' => (int)$user->id, 'name' => (string)$user->shortDisplayName] : null;
        };

        return [
            'number' => (int)$revision->id,
            'object' => $revision->object_type,
            'object_id' => (int)$revision->object_id,
            'field' => $revision->field,
            'is_latest' => (int)$revision->id === $latest,
            'kind' => $revision->kind,
            'kind_name' => CmsSiteRevision::kinds()[$revision->kind] ?? $revision->kind,
            // When the value was written into the history; of one without an author the time of the change itself is not known.
            'created_at' => (int)$revision->created_at,
            'created_by' => $person($revision->createdBy),
            'source' => $revision->getIsAuthored() ? $revision->source : null,
            'source_name' => $revision->getIsAuthored() ? CmsSiteRevision::sources()[$revision->source] ?? $revision->source : null,
            'client' => $revision->client !== '' ? $revision->client : null,
            'restored_number' => $revision->restored_id ? (int)$revision->restored_id : null,
            'size' => (int)$revision->size,
        ] + ($revision->impersonated_by ? ['impersonated_by' => $person($revision->impersonatedBy)] : []);
    }

    private function latest(CmsSiteRevision $revision): int
    {
        return (int)$this->revisions()->query($revision->object_type, (int)$revision->object_id, $revision->field)->select('id')->limit(1)->scalar();
    }

    private function object(array $arguments, string $right): ActiveRecord
    {
        $type = (string)($arguments['object'] ?? '');
        $object = self::OBJECTS[$type] ?? null;
        if (!$object) {
            throw new Exception('object: '.implode(', ', array_keys(self::OBJECTS)).'.');
        }
        $this->assertScope($object['scope'].'.'.$right);
        $id = (int)($arguments['id'] ?? 0);
        $model = $id ? $object['class']::findOne($id) : null;
        if (!$model) {
            throw new Exception($object['name'].' #'.$id.': такого номера нет.');
        }
        $this->assertSite($arguments, $model, $object['name']);

        return $model;
    }

    private function revision(array $arguments, string $right): CmsSiteRevision
    {
        $this->revisions();
        $number = (int)($arguments['number'] ?? 0);
        $revision = $number ? CmsSiteRevision::findOne($number) : null;
        if (!$revision || !isset(self::OBJECTS[$revision->object_type])) {
            throw new Exception('Редакции '.$number.' нет в истории.');
        }
        // The record is looked for as in any other call: its site and the right to its kind.
        $this->object(['object' => $revision->object_type, 'id' => $revision->object_id] + $arguments, $right);

        return $revision;
    }

    /** One installation may hold several sites: a record of another one is changed only when that site is named. */
    private function assertSite(array $arguments, ActiveRecord $model, string $name): void
    {
        $site = $this->findSite($arguments);
        if ((int)$model->cms_site_id !== (int)$site->id) {
            throw new Exception($name.' #'.$model->id.' принадлежит другому сайту, не «'.$site->name.'» (#'.$site->id.').');
        }
    }

    private function assertScope(string $scope): void
    {
        $token = \Yii::$app->has('cmsMcp') ? \Yii::$app->cmsMcp->currentAccessToken : null;
        if ($token && !$token->hasScope($scope)) {
            throw new ForbiddenHttpException('Missing OAuth scope: '.$scope);
        }
    }

    private function assertUser(): void
    {
        if (!\Yii::$app->user->id) {
            throw new Exception('OAuth CMS user is required.');
        }
    }

    private function revisionArgument(array $arguments): ?string
    {
        $revision = $arguments['revision'] ?? null;
        if ($revision === null || $revision === '') {
            return null;
        }
        if (!is_string($revision) && !is_int($revision)) {
            throw new Exception('revision — строка вида 12-9f8e7d6c5b4a3210 или номер редакции.');
        }

        return (string)$revision;
    }

    private function revisions(): Revisions
    {
        $revisions = Revisions::instance();
        if (!$revisions) {
            throw new Exception('История текстов на этом сайте выключена.');
        }

        return $revisions;
    }
}
