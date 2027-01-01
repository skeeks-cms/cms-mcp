<?php
// Режим работы через API: один описанный вид, остальное — отказ с примером. База не нужна; в конце намеренные поломки.
// php tests/work-time.php   (TEST_VENDOR — папка vendor с Yii, по умолчанию /app/vendor)
namespace { require (getenv('TEST_VENDOR') ?: '/app/vendor').'/yiisoft/yii2/Yii.php'; }
namespace work\test {
    function run(string $class): string
    {
        $good = [
            [[['day' => [1, 2, 3, 4, 5], 'startHour' => 9, 'startMinutes' => 0, 'endHour' => 19, 'endMinutes' => 0]], [['day' => ['1', '2', '3', '4', '5'], 'startHour' => '09', 'startMinutes' => '00', 'endHour' => '19', 'endMinutes' => '00']]],
            [[['day' => ['6', 6], 'startHour' => '9', 'endHour' => 24]], [['day' => ['6'], 'startHour' => '09', 'startMinutes' => '00', 'endHour' => '24', 'endMinutes' => '00']]],
            [[['day' => 7, 'startHour' => '10', 'startMinutes' => '30', 'endHour' => '02', 'endMinutes' => '05']], [['day' => ['7'], 'startHour' => '10', 'startMinutes' => '30', 'endHour' => '02', 'endMinutes' => '05']]],
            ['[{"day":[1],"startHour":9,"endHour":18}]', [['day' => ['1'], 'startHour' => '09', 'startMinutes' => '00', 'endHour' => '18', 'endMinutes' => '00']]], ['[]', null],
            [null, null], [[], null], ['', null],
        ];
        foreach ($good as [$in, $out]) {
            if (($got = $class::of($in)) !== $out) { return 'принято не так: '.json_encode([$in, $got], JSON_UNESCAPED_UNICODE); }
            if ($out !== null && $class::of($out) !== $out) { return 'сохранённое не принимается обратно'; }
        }
        // Всё, что два помощника перебирали на живом сайте.
        $bad = ['каждый день с 10 до 20', '{"day":[1]}', ['x' => 1], [['days' => [1], 'from' => '10:00', 'to' => '20:00']], [['day' => [1], 'startTime' => '09:00', 'endTime' => '19:00']], [['day' => '1,2,3', 'startHour' => 9, 'endHour' => 19]], [['day' => [0], 'startHour' => 9, 'endHour' => 19]], [['day' => [8], 'startHour' => 9, 'endHour' => 19]],
            [['day' => [], 'startHour' => 9, 'endHour' => 19]], [['day' => [1], 'startHour' => 9]], [['day' => [1], 'startHour' => 25, 'endHour' => 26]], [['day' => [1], 'startHour' => 9, 'startMinutes' => 60, 'endHour' => 19]], [['day' => [1], 'startHour' => 9.5, 'endHour' => 19]], [['day' => [1], 'startHour' => -1, 'endHour' => 19]], [['day' => [1], 'startHour' => 9, 'endHour' => 19, 'lunch' => 13]], ['по будням'], 5, true];
        foreach ($bad as $value) {
            try { $class::of($value); } catch (\yii\base\UserException $e) {
                if (mb_strpos($e->getMessage(), '"startHour"') === false || mb_strpos($e->getMessage(), 'Ничего не изменено') === false) { return 'отказ без примера: '.$e->getMessage(); }
                continue;
            }
            return 'не отказано: '.json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        $schema = $class::schema();
        return array_keys($schema['items']['properties']) === ['day', 'startHour', 'startMinutes', 'endHour', 'endMinutes'] && strpos($schema['description'], '"day"') !== false ? '' : 'схема не называет поля';
    }
    $code = file_get_contents(dirname(__DIR__).'/src/services/WorkTime.php');
    $load = static function (string $code, int $no): string { eval(str_replace(['<?php', 'class WorkTime'], ['', "class WorkTime$no"], $code)); return "\\skeeks\\cms\\mcp\\services\\WorkTime$no"; };
    if ($why = run($load($code, 0))) { echo "FAIL $why\n"; exit(1); }
    $missed = 0;
    foreach (['неизвестное поле принято' => ['if ($unknown = ', 'if (false && $unknown = '], 'строка JSON не принята' => ['is_string($value) && is_array($list', 'false && is_array($list'], 'часы не проверены' => ['|| (int)$value > $max', ''], 'без времени' => ["if (!isset(\$row[\$name]) && ", 'if (false && '], 'дни не проверены' => ['self::number($day, 1, 7, "$no: day");', ''], 'не список' => [" : self::fail('нужен список строк')", ' : []'],
        'вид не тот, что у администрирования' => ["sprintf('%02d', ", "strval("], 'отказ без примера' => ['Ничего не изменено. ".self::ABOUT', 'Ничего не изменено."']] as $name => [$from, $to]) {
        static $no = 0;
        if (strpos($code, $from) === false) { echo "НЕТ МЕСТА $name\n"; $missed++; continue; }
        try { $why = run($load(str_replace($from, $to, $code), ++$no)); } catch (\Throwable $e) { $why = get_class($e); }
        echo $why ? "ЗАМЕЧЕНО $name -> $why\n" : "НЕ ЗАМЕЧЕНО $name\n"; $why or $missed++;
    }
    echo $missed ? "FAIL: не замечено $missed\n" : "OK: режим работы, поломок $no\n"; exit($missed ? 1 : 0);
}
