<?php

namespace skeeks\cms\mcp\services;

use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\SelectField;
use yii\base\Model;
use yii\base\UserException;

/**
 * Настройки одного обработчика доставки или оплаты, какими их видит API.
 *
 * Поле открыто, только если о нём известно, что это не ключ: «да/нет», выбор из списка или имя из OPEN. Всё остальное — в том числе поля
 * обработчиков, о которых пакет ничего не знает, — закрыто: наружу идёт лишь «заполнено» или «не заполнено», значение не принимается.
 */
class ShopHandlerSettings
{
    const FILLED = 'заполнено';
    const EMPTY = 'не заполнено';

    /** Текстовые и числовые поля без тайн: города, координаты, размеры коробки, срок ссылки на оплату. */
    const OPEN = ['defaultCity', 'defaultLatitude', 'defaultLongitude', 'cityFrom', 'country', 'custom_city', 'weight', 'height', 'width', 'depth', 'ttl'];
    /** Без этих полей служба не работает, даже если сам обработчик их обязательными не назвал. */
    const NEEDED = '~pass|secret|key|token|login|username|account|merchant|terminal|cert|^ikn$~i';
    /** Обработчик обходится и без них. */
    const OPTIONAL = ['ca_cert'];
    /** Список с таким именем — всё равно ключ. */
    const SECRET = '~pass|secret|key|token|private|cert~i';

    /** @var string */
    public $id;
    /** @var string */
    public $name;
    /** @var Model|null null — обработчик не установлен или не создаётся */
    private $handler;

    /**
     * @param array $handlers каталог магазина: deliveryHandlers или paysystemHandlers
     * @param mixed $config сохранённые настройки записи
     */
    public function __construct(array $handlers, string $id, $config = [], $owner = null)
    {
        $this->id = $id;
        $this->name = $id;
        if (!isset($handlers[$id])) {
            return;
        }
        try {
            $handler = \Yii::createObject($handlers[$id]);
            $this->name = (string)$handler->descriptor->name;
            if (is_array($config) && $config) {
                $handler->load($config, '');
            }
            if ($owner && $handler->canSetProperty('delivery')) {
                $handler->delivery = $owner;
            }
            $this->handler = $handler;
        } catch (\Throwable $e) {
            // Текст ошибки может содержать значение настройки.
            $this->handler = null;
        }
    }

    public function isInstalled(): bool
    {
        return $this->handler !== null;
    }

    /**
     * Поля формы администрирования: [имя => ['kind' => bool|select|text|closed, 'title', 'about', 'items', 'multiple']].
     */
    public function fields(): array
    {
        if (!$this->handler || !method_exists($this->handler, 'getConfigFormFields')) {
            return [];
        }
        try {
            $form = (array)$this->handler->getConfigFormFields();
        } catch (\Throwable $e) {
            $form = [];
        }
        $safe = $this->handler->safeAttributes();
        $labels = $this->handler->attributeLabels();
        $hints = $this->handler->attributeHints();
        $fields = [];
        foreach (self::flat($form) as $name => $field) {
            if (!in_array($name, $safe, true)) {
                continue;
            }
            $class = is_array($field) ? ltrim((string)($field['class'] ?? ''), '\\') : '';
            $data = ['kind' => 'closed', 'title' => trim(strip_tags((string)($labels[$name] ?? $name)))];
            if (is_a($class, BoolField::class, true)) {
                $data['kind'] = 'bool';
            } elseif (is_a($class, SelectField::class, true) && !preg_match(self::SECRET, $name)) {
                $items = $field['items'] ?? [];
                $data['kind'] = 'select';
                $data['items'] = $this->options($items instanceof \Closure ? (array)$items() : (array)$items);
                $data['multiple'] = !empty($field['multiple']);
            } elseif (in_array($name, self::OPEN, true)) {
                $data['kind'] = 'text';
            }
            if (!empty($hints[$name])) {
                $data['about'] = trim(strip_tags((string)$hints[$name]));
            }
            $fields[$name] = $data;
        }
        return $fields;
    }

    /** Открытые настройки со значениями. */
    public function values(): array
    {
        $values = [];
        foreach ($this->fields() as $name => $field) {
            if ($field['kind'] === 'closed') {
                continue;
            }
            $value = $this->handler->{$name};
            $values[$name] = $field['kind'] === 'bool' ? (bool)$value : ($value === '' ? null : $value);
        }
        return $values;
    }

    /** Закрытые поля: только заполнены они или нет. */
    public function keys(): array
    {
        $keys = [];
        foreach ($this->fields() as $name => $field) {
            if ($field['kind'] === 'closed') {
                $keys[$name] = ['title' => $field['title'], 'state' => $this->isFilled($name) ? self::FILLED : self::EMPTY];
            }
        }
        return $keys;
    }

    /** Что можно передать в handler_settings. */
    public function describe(): array
    {
        $result = [];
        foreach ($this->fields() as $name => $field) {
            if ($field['kind'] === 'closed') {
                continue;
            }
            $item = ['title' => $field['title']];
            if (isset($field['about'])) {
                $item['about'] = $field['about'];
            }
            if ($field['kind'] === 'bool') {
                $item['allowed'] = [true, false];
            } elseif ($field['kind'] === 'select') {
                $item['allowed'] = array_slice($field['items'], 0, 100, true) ?: new \stdClass();
                if ($field['multiple']) {
                    $item['multiple'] = true;
                }
            }
            $result[$name] = $item;
        }
        return $result;
    }

    /**
     * Чего не хватает, чтобы способ работал: названия полей.
     *
     * @return string[]
     */
    public function missing(): array
    {
        if (!$this->handler) {
            return [];
        }
        $probe = clone $this->handler;
        try {
            $probe->validate();
            $errors = $probe->errors;
        } catch (\Throwable $e) {
            $errors = [];
        }
        $missing = [];
        foreach ($this->fields() as $name => $field) {
            $isClosed = $field['kind'] === 'closed';
            // Открытое поле мешает, только если оно пусто: «да» по умолчанию бывает не того вида, какого ждёт правило самого обработчика.
            if ((isset($errors[$name]) && ($isClosed || !$this->isFilled($name)) && $field['kind'] !== 'bool')
                || ($isClosed && !in_array($name, self::OPTIONAL, true) && !$this->isFilled($name) && preg_match(self::NEEDED, $name))) {
                $missing[$name] = '«'.$field['title'].'»';
            }
        }
        return $missing;
    }

    public function hasFilledKeys(): bool
    {
        return in_array(self::FILLED, array_column($this->keys(), 'state'), true);
    }

    /**
     * Проверяет и применяет переданное. Возвращает только то, что надо дописать в сохранённые настройки.
     *
     * @throws UserException без единого переданного значения в тексте
     */
    public function change(array $settings, string $where): array
    {
        $fields = $this->fields();
        $changed = [];
        // В порядке формы: список банков зависит от уже выбранного получателя.
        $order = array_values(array_intersect(array_keys($fields), array_keys($settings)));
        foreach (array_keys($settings) as $name) {
            $field = $fields[$name] ?? null;
            if ($field === null || $field['kind'] === 'closed') {
                if ($field !== null || preg_match(self::NEEDED, (string)$name)) {
                    throw new UserException('Ключи и пароли через API не принимаются: '.self::label($name).'. Их вписывает сотрудник в администрировании — '.$where.'. Ничего не изменено.');
                }
                throw new UserException('У обработчика «'.$this->name.'» нет настройки '.self::label($name).'. '
                    .(($open = array_keys($this->describe())) ? 'Есть: '.implode(', ', $open) : 'Настроек, которые меняет API, у него нет').'. Ничего не изменено.');
            }
        }
        foreach ($order as $name) {
            // Заново: предыдущее поле могло сменить список этого.
            $field = $this->fields()[$name];
            $changed[$name] = $this->handler->{$name} = $this->value($name, $field, $settings[$name]);
        }
        // Настройка, которую никто не трогал, могла потерять смысл: банк остался от прежнего получателя.
        foreach ($changed ? $this->fields() : [] as $name => $field) {
            $value = $this->handler->{$name};
            if ($field['kind'] === 'select' && !$field['multiple'] && $value !== '' && $value !== null && !isset($field['items'][$value]) && !isset($changed[$name])) {
                $changed[$name] = $this->handler->{$name} = '';
            }
        }
        if ($changed && !$this->handler->validate(array_keys($changed))) {
            $errors = $this->handler->getFirstErrors();
            throw new UserException('Настройка обработчика «'.$this->name.'» не подходит: '.implode('; ', array_map(static function ($name, $text) {
                return $name.' — '.$text;
            }, array_keys($errors), $errors)).' Ничего не изменено.');
        }
        foreach ($changed as $name => $value) {
            $changed[$name] = $this->handler->{$name};
        }
        return $changed;
    }

    /** Имя поля из запроса: не длиннее разумного и без посторонних знаков — оно попадает в ответ и в журнал. */
    public static function label($name): string
    {
        $name = (string)$name;
        return preg_match('~^[A-Za-z_][A-Za-z0-9_-]{0,39}$~', $name) ? $name : '(имя поля записано неверно)';
    }

    private function value(string $name, array $field, $value)
    {
        $refuse = function (string $what) use ($name) {
            return new UserException('handler_settings.'.$name.': '.$what.'. Ничего не изменено.');
        };
        if ($field['kind'] === 'bool') {
            if (($bool = ShopSettingsService::toBool($value)) === null) {
                throw $refuse('нужно true или false');
            }
            return $bool ? 1 : 0;
        }
        if ($value === null || $value === '') {
            return !empty($field['multiple']) ? [] : '';
        }
        if ($field['kind'] === 'select') {
            $list = !empty($field['multiple']) ? $value : [$value];
            if (!is_array($list)) {
                throw $refuse('нужен список');
            }
            foreach ($list as $one) {
                if (!(is_int($one) || is_string($one)) || !isset($field['items'][$one])) {
                    $known = array_slice(array_keys($field['items']), 0, 20);
                    throw $refuse($known ? 'допустимо '.implode(', ', $known) : 'выбирать пока не из чего');
                }
            }
            return !empty($field['multiple']) ? array_values($list) : $value;
        }
        if (!is_scalar($value) || is_bool($value) || mb_strlen((string)$value) > 255 || strip_tags((string)$value) !== (string)$value) {
            throw $refuse('нужна короткая строка или число, без тегов');
        }
        return trim((string)$value);
    }

    private function isFilled(string $name): bool
    {
        $value = $this->handler->{$name};
        return is_array($value) ? (bool)$value : trim((string)$value) !== '';
    }

    /** Группы формы раскрываются, оформление отбрасывается. */
    public static function flat(array $form): array
    {
        $result = [];
        foreach ($form as $name => $field) {
            if (is_array($field) && isset($field['fields'])) {
                $result += self::flat((array)$field['fields']);
            } elseif (is_int($name)) {
                if (is_string($field)) {
                    $result[$field] = [];
                }
            } else {
                $result[$name] = is_string($field) ? ['class' => $field] : $field;
            }
        }
        return $result;
    }

    /** Варианты с группами — одним списком. */
    private function options(array $items): array
    {
        $result = [];
        foreach ($items as $key => $title) {
            if (is_array($title)) {
                $result += $this->options($title);
            } elseif ($key !== '') {
                $result[$key] = trim(strip_tags((string)$title));
            }
        }
        return $result;
    }
}
