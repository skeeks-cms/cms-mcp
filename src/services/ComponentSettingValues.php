<?php

namespace skeeks\cms\mcp\services;

use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\NumberField;
use skeeks\yii2\form\fields\PasswordField;
use skeeks\yii2\form\fields\SelectField;
use yii\base\UserException;

/**
 * Настройки одного компонента, какими их видит API: вместо закрытого значения — «заполнено» или «не заполнено».
 *
 * Поле наших пакетов открыто, если ни имя, ни само значение не похоже на ключ или пароль. Поле, объявленное не в skeeks\*, и настройка вложенного
 * обработчика (массив с class) закрыты, пока о них не известно, что это не ключ: «да/нет», число, выбор из списка, имя из SAFE. Наследник нашего
 * компонента в проекте добавляет только свои поля: решает класс, который поле объявил.
 */
class ComponentSettingValues
{
    const FILLED = ShopHandlerSettings::FILLED;
    const EMPTY = ShopHandlerSettings::EMPTY;

    /** Слова имени (camelCase разобран на слова), после которых значение не показывают. */
    const SECRET = '~(?:^|_)(?:pass|passwd|passphrase|secure|pwd|pw|pin|key|keys|login|username|user_name|credentials?|private|cert|certificate|salt|hash|auth|authorization|bearer|jwt|oauth|dsn|proxy|sign|signature|webhook|merchant|terminal|ikn|account)\d*(?:_|$)|password|secret|token|api_?key|passwd~';
    /** Имена наших полей, которые на ключ только похожи. */
    const PLAIN = [
        'email_approved_key_length', 'approved_key_is_letter', 'passwordResetTokenExpire',
        'pass_required_length', 'pass_required_need_number', 'pass_required_need_uppercase', 'pass_required_need_lowercase', 'pass_required_need_specialChars', 'pass_is_need_change',
        'auth_only_email_is_approved', 'auth_submit_code_always', 'auth_session_idle_days', 'auth_session_max_days', 'after_auth_url',
    ];
    /** Код, который сайт печатает на каждой странице: ключи счётчиков в нём и так видны посетителю. */
    const PUBLISHED = ['header_content', 'countersContent'];
    /** Чужое поле с таким последним словом — не ключ. */
    const SAFE = '~(?:^|_)(?:title|heading|label|phones?|emails?|address|city|description|color|width|height|weight|depth|limit|sort|priority)$~';
    /** Значение само выдаёт пароль: адрес с логином и паролем, строка подключения, закрытый ключ, ключ бота, JWT, длинная случайная строка. */
    const REVEALS = [
        '~[a-z][a-z0-9+.-]*://[^\s/@:"\'<>]*:[^\s/@"\'<>]+@~i',
        '~(?:^|[;\s,])(?:password|passwd|pwd)\s*[=:]\s*[^\s;,"\'<>]~i',
        '~-----BEGIN [A-Z ]*PRIVATE KEY~',
        '~(?<!\d)\d{8,11}:[\w-]{30,}~',
        '~\bey[\w-]{10,}\.[\w-]{10,}\.~',
        '~\b(?:bearer|basic)\s+(?=[\w+/=.-]*\d)[\w+/=.-]{16,}~i',
        '~^(?:(?=.*\d)(?=.*[a-z])(?=.*[A-Z])[\w+=-]{24,}|[0-9a-f]{32,})$~',
    ];
    /** Ключ в адресе. В разметке страницы его и так видит посетитель. */
    const REVEALS_IN_ADDRESS = '~[?&;](?:api_?key|key|access_token|token|secret|password|pass|sig|signature)=[^&\s]~i';

    /** @var string */
    private $class;
    /** @var object|null */
    private $component;
    /** @var array|null */
    private $form;
    /** @var string[] значения, которых не должно быть ни в одном ответе */
    private $hidden = [];

    public function __construct(string $class, $component = null)
    {
        $this->class = ltrim($class, '\\');
        $this->component = $component;
    }

    /** Все настройки: [имя => значение или пометка]. */
    public function show(array $values): array
    {
        $result = [];
        foreach ($values as $name => $value) {
            $result[$name] = $this->showOne((string)$name, $value);
        }
        return $result;
    }

    public function showOne(string $name, $value)
    {
        if ($this->isPlain($name)) {
            return $value;
        }
        return $this->view($name, $value, !$this->isOurs($name), 0);
    }

    /** Есть ли среди показанного пометки. */
    public static function hasMarks($shown): bool
    {
        if (is_array($shown)) {
            foreach ($shown as $one) {
                if (self::hasMarks($one)) {
                    return true;
                }
            }
            return false;
        }
        return $shown === self::FILLED || $shown === self::EMPTY;
    }

    /**
     * Что сохранить вместо присланного: на месте пометки остаётся прежнее значение.
     *
     * @throws UserException пометка стоит там, где прежнего значения не найти
     */
    public function restore(string $name, $sent, $saved)
    {
        if (!is_array($sent)) {
            return ($sent === self::FILLED || $sent === self::EMPTY) && $this->isMark($name, $sent, $saved) ? $saved : $sent;
        }
        return self::hasMarks($sent) ? $this->restoreArray($name, $sent, is_array($saved) ? $saved : [], $this->showOne($name, $saved)) : $sent;
    }

    /** Текст отказа без единого закрытого значения. */
    public function clean(string $text): string
    {
        $hidden = array_unique($this->hidden);
        usort($hidden, static function ($a, $b) {
            return strlen($b) - strlen($a);
        });
        return $hidden ? str_replace($hidden, '…', $text) : $text;
    }

    /** Ошибки проверки. У закрытого поля текст ошибки может быть и частью значения, поэтому называется только поле. */
    public function errors(array $errors, array $sent): string
    {
        $result = [];
        foreach ($errors as $name => $messages) {
            $isClosed = self::hasMarks($this->showOne((string)$name, $sent[$name] ?? 'x '));
            foreach ($isClosed ? ['значение не подошло'] : (array)$messages as $message) {
                $result[] = $name.': '.$this->clean((string)$message);
            }
        }
        return implode('; ', $result);
    }

    /** Пометка, а не обычный текст: поле закрыто при прежнем значении или при любом. */
    private function isMark(string $name, string $sent, $saved): bool
    {
        $hidden = $this->hidden;
        $is = !$this->isPlain($name) && ($this->showOne($name, $saved) !== $saved || $this->view($name, $sent.' ', !$this->isOurs($name), 0) !== $sent.' ');
        $this->hidden = $hidden;
        return $is;
    }

    private function restoreArray(string $name, array $sent, array $saved, $shown): array
    {
        $shown = is_array($shown) ? $shown : [];
        foreach ($sent as $key => $value) {
            if (!self::hasMarks($value)) {
                continue;
            }
            $from = $key;
            if (is_int($key)) {
                // Строки списка могли поменяться местами: прежний ключ берётся только у строки, которая осталась той же и такая одна.
                $same = array_keys(array_filter($shown, static function ($one) use ($value) {
                    return $one == $value;
                }));
                if (count($same) !== 1) {
                    throw new UserException($name.': строка с пометкой «'.self::FILLED.'» изменена, и к какой прежней строке она относится, не определить. Измените её в администрировании или пришлите без пометки, со всеми значениями. Ничего не изменено.');
                }
                $from = $same[0];
            }
            if (!array_key_exists($from, $saved)) {
                throw new UserException($name.': пометка «'.(is_array($value) ? self::FILLED : $value).'» стоит там, где прежнего значения нет. Ничего не изменено.');
            }
            if (is_array($value)) {
                $sent[$key] = $this->restoreArray($name, $value, is_array($saved[$from]) ? $saved[$from] : [], $shown[$from] ?? null);
            } elseif (($shown[$from] ?? null) !== $saved[$from]) {
                $sent[$key] = $saved[$from];
            }
        }
        return $sent;
    }

    private function view(string $name, $value, bool $strict, int $depth)
    {
        if ($value === null || is_bool($value)) {
            return $this->isSecretName($name) && $value === null ? self::EMPTY : $value;
        }
        if (is_object($value)) {
            return $value instanceof \stdClass ? $this->view($name, (array)$value, $strict, $depth) : ['class' => get_class($value)];
        }
        if (is_array($value)) {
            if ($depth > 8 || $this->isSecretName($name)) {
                return $this->hide($value);
            }
            // Настройки вложенного обработчика: чей бы он ни был, поля его здесь никто не описал.
            $strict = $strict || isset($value['class']);
            $pair = $value['name'] ?? $value['code'] ?? $value['key'] ?? $value['param'] ?? null;
            $result = [];
            foreach ($value as $key => $one) {
                $of = is_int($key) ? $name : (string)$key;
                $result[$key] = $key === 'value' && is_string($pair) && $this->isSecretName($pair) ? $this->hide($one) : $this->view($of, $one, $strict, $depth + 1);
            }
            return $result;
        }
        if ($this->isFlag($name, $value) || ($depth > 0 && $name === 'class')) {
            return $value;
        }
        if ($this->isSecretName($name) || ($depth === 0 && $this->fieldIs($name, PasswordField::class)) || $this->reveals($value)) {
            return $this->hide($value);
        }
        return !$strict || $value === '' || $this->isKnown($name, $value, $depth) ? $value : $this->hide($value);
    }

    private function hide($value): string
    {
        $empty = true;
        $list = [$value];
        array_walk_recursive($list, function ($one) use (&$empty) {
            if (is_object($one)) {
                $empty = false;
            } elseif ($one !== null && !is_bool($one) && trim((string)$one) !== '') {
                $empty = false;
                if (strlen((string)$one) > 2) {
                    $this->hidden[] = (string)$one;
                }
            }
        });
        return $empty ? self::EMPTY : self::FILLED;
    }

    /** О поле не из наших пакетов известно, что это не ключ. */
    private function isKnown(string $name, $value, int $depth): bool
    {
        if (preg_match(self::SAFE, self::words($name)) || in_array($name, ShopHandlerSettings::OPEN, true)) {
            return true;
        }
        if ($depth > 0) {
            return false;
        }
        if ($this->fieldIs($name, NumberField::class) || $this->fieldIs($name, BoolField::class)) {
            return is_numeric($value);
        }
        if ($this->fieldIs($name, SelectField::class)) {
            return true;
        }
        $property = $this->property($name);
        $default = $property ? ($property->getDeclaringClass()->getDefaultProperties()[$name] ?? null) : null;
        return is_numeric($value) && (is_int($default) || is_float($default));
    }

    /** «Да/нет» по имени и по значению: is_header_auth, enabled. */
    private function isFlag(string $name, $value): bool
    {
        return in_array($value, [0, 1, '0', '1', 'Y', 'N'], true) && preg_match('~^(?:is|has|enable|enabled|use|show)(?:_|$)|_enabled$~', self::words($name));
    }

    private function isSecretName(string $name): bool
    {
        return (bool)preg_match(self::SECRET, self::words($name));
    }

    private function isPlain(string $name): bool
    {
        return (in_array($name, self::PLAIN, true) || in_array($name, self::PUBLISHED, true)) && $this->isOurs($name);
    }

    private function reveals($value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        foreach (self::REVEALS as $pattern) {
            if (preg_match($pattern, $value)) {
                return true;
            }
        }
        if (strpos($value, '<') === false && preg_match(self::REVEALS_IN_ADDRESS, $value)) {
            return true;
        }
        $start = substr(ltrim($value), 0, 1);
        if ($start === '{' || $start === '[') {
            $data = json_decode($value, true);
            return is_array($data) && self::hasMarks($this->view('', $data, false, 1));
        }
        return (bool)preg_match('~^[aO]:\d+:~', $value);
    }

    /** Поле объявлено в одном из наших пакетов. */
    private function isOurs(string $name): bool
    {
        $property = $this->property($name);
        return strpos($property ? $property->getDeclaringClass()->getName() : $this->class, 'skeeks\\') === 0;
    }

    private function property(string $name): ?\ReflectionProperty
    {
        return class_exists($this->class) && property_exists($this->class, $name) ? new \ReflectionProperty($this->class, $name) : null;
    }

    private function fieldIs(string $name, string $class): bool
    {
        if ($this->form === null) {
            $this->form = [];
            try {
                $component = $this->component ?: (is_subclass_of($this->class, \skeeks\cms\base\Component::class) ? new $this->class() : null);
                if ($component && method_exists($component, 'getConfigFormFields')) {
                    $this->form = ShopHandlerSettings::flat((array)$component->getConfigFormFields());
                }
            } catch (\Throwable $e) {
                // Форма не строится вне админки: поле остаётся неизвестным, то есть закрытым.
            }
        }
        $field = $this->form[$name] ?? null;
        return is_array($field) && is_a(ltrim((string)($field['class'] ?? ''), '\\'), $class, true);
    }

    /** geocoderApiKey → geocoder_api_key */
    private static function words(string $name): string
    {
        return strtolower(preg_replace(['~([a-z\d])([A-Z])~', '~([A-Z]+)([A-Z][a-z])~', '~[^A-Za-z\d]+~'], ['$1_$2', '$1_$2', '_'], $name));
    }
}
