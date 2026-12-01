<?php

namespace App\Support;

class PaginationOptions
{
    public const PAGE_SIZES = [10, 25, 50, 100];

    public static function resolve(mixed $value, int $default = 25): int
    {
        $perPage = filter_var($value, FILTER_VALIDATE_INT);

        return \in_array($perPage, self::PAGE_SIZES, true) ? $perPage : $default;
    }
}
