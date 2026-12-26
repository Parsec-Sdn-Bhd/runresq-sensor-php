<?php

declare(strict_types=1);

namespace RunResq\Php\Core;

/** This package's identity, carried on everything it sends. It has its own version line, apart from the Laravel sensor's. */
final class Sensor
{
    public const VERSION = '0.1.0';

    /** The Laravel sensor's rule, word for word: unset, or a list with no name in it, reports from every environment. */
    public static function reportsFrom(string $environment, mixed $configured): bool
    {
        $list = is_array($configured) ? $configured : explode(',', is_string($configured) ? $configured : '');
        $names = array_values(array_filter(array_map(fn (mixed $n): string => is_string($n) ? strtolower(trim($n)) : '', $list), fn (string $n): bool => $n !== ''));

        return $names === [] || in_array(strtolower(trim($environment)), $names, true);
    }
}
