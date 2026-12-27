<?php

namespace skeeks\cms\mcp\tools;

use yii\base\UserException;

/**
 * change_set_id says «only the draft». Schemas allow extra arguments, so a tool that does not know this one would skip it and change
 * the site. A tool knows it when its schema names it.
 */
class ChangeSetArgument
{
    public const NAME = 'change_set_id';

    /** @throws UserException nothing has been done */
    public static function assertSupported(McpToolInterface $tool, array $arguments): void
    {
        $misplaced = self::misplaced($arguments);
        if ($misplaced !== null) {
            throw new UserException('Номер набора изменений передаётся только на верхнем уровне и только как '.self::NAME.', а не «'.$misplaced.'». Ничего не изменено.');
        }
        if (!array_key_exists(self::NAME, $arguments)) {
            return;
        }
        $properties = (array)($tool->getInputSchema()['properties'] ?? []);
        if (!isset($properties[self::NAME])) {
            throw new UserException($tool->getName().' не работает с набором изменений: '.self::NAME.' он не принимает. Ничего не изменено. Без '.self::NAME.' этот инструмент работает сразу с сайтом.');
        }
        $value = $arguments[self::NAME];
        if (!(is_int($value) && $value > 0) && !(is_string($value) && preg_match('/^[1-9]\d{0,9}$/D', $value))) {
            throw new UserException(self::NAME.' — номер набора из cms_change_set_save. Пустой номер не принимается: непонятно, менять черновик или сайт. Ничего не изменено.');
        }
    }

    /** The same argument written another way or put inside: a call that would go to the site unnoticed. */
    private static function misplaced(array $arguments, string $path = ''): ?string
    {
        foreach ($arguments as $name => $value) {
            if (is_string($name) && str_replace(['_', '-', ' '], '', strtolower($name)) === 'changesetid' && !($path === '' && $name === self::NAME)) {
                return mb_substr($path.$name, 0, 80);
            }
            if (is_array($value) && ($found = self::misplaced($value, $path.$name.'.')) !== null) {
                return $found;
            }
        }

        return null;
    }
}
