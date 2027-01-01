<?php

namespace skeeks\cms\mcp\services;

use yii\base\UserException;

/**
 * Режим работы сайта, адреса и склада: тот вид, в котором его хранит администрирование и читают тема и блоки.
 * Раньше сохранялось что угодно, и часов на сайте просто не было.
 */
class WorkTime
{
    public const ABOUT = 'Режим работы: список строк, у каждой дни и время. Пример — по будням 9:00–19:00, в субботу 10:30–17:00: '
        .'[{"day":[1,2,3,4,5],"startHour":9,"startMinutes":0,"endHour":19,"endMinutes":0},{"day":[6],"startHour":10,"startMinutes":30,"endHour":17,"endMinutes":0}]. '
        .'day — дни недели, 1 — понедельник, 7 — воскресенье; выходные просто не называют. Минуты можно не указывать. Пустой список или null — режима нет. Список заменяет прежний целиком.';

    private const KEYS = ['day', 'startHour', 'startMinutes', 'endHour', 'endMinutes'];

    public static function schema(): array
    {
        $number = static function (int $max) { return ['type' => 'integer', 'minimum' => 0, 'maximum' => $max]; };

        return ['type' => ['array', 'null'], 'description' => self::ABOUT, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['day', 'startHour', 'endHour'], 'properties' => [
            'day' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 7]],
            'startHour' => $number(23), 'startMinutes' => $number(59), 'endHour' => $number(24), 'endMinutes' => $number(59),
        ]]];
    }

    /** @return array|null в виде, который сохраняет форма администрирования; null — режима нет */
    public static function of($value): ?array
    {
        // Тот же список строкой JSON принимался и раньше.
        if (is_string($value) && is_array($list = json_decode($value, true))) {
            $value = $list;
        }
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        $rows = [];
        foreach (is_array($value) && array_keys($value) === range(0, count($value) - 1) ? $value : self::fail('нужен список строк') as $i => $row) {
            $no = 'строка '.($i + 1);
            is_array($row) || self::fail("$no — не объект");
            if ($unknown = array_diff(array_map('strval', array_keys($row)), self::KEYS)) {
                self::fail("$no: нет поля ".mb_substr((string)reset($unknown), 0, 40));
            }
            $days = (array)($row['day'] ?? []);
            $days || self::fail("$no: не названы дни");
            foreach ($days as $day) {
                self::number($day, 1, 7, "$no: day");
            }
            $time = [];
            foreach (['startHour' => 23, 'startMinutes' => 59, 'endHour' => 24, 'endMinutes' => 59] as $name => $max) {
                if (!isset($row[$name]) && substr($name, -4) === 'Hour') {
                    self::fail("$no: не указано $name");
                }
                $time[$name] = sprintf('%02d', self::number($row[$name] ?? 0, 0, $max, "$no: $name"));
            }
            $rows[] = ['day' => array_values(array_unique(array_map('strval', array_map('intval', $days))))] + $time;
        }

        return $rows;
    }

    private static function number($value, int $min, int $max, string $what): int
    {
        if (!(is_int($value) || (is_string($value) && ctype_digit($value))) || (int)$value < $min || (int)$value > $max) {
            self::fail("$what — число от $min до $max");
        }

        return (int)$value;
    }

    private static function fail(string $why)
    {
        throw new UserException("work_time: $why. Ничего не изменено. ".self::ABOUT);
    }
}
