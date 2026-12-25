<?php

namespace App\Utils;

use Closure;

final class RequestMemo
{
    private static array $values = [];

    public static function remember(string $key, Closure $resolver): mixed
    {
        if (! array_key_exists($key, self::$values)) {
            self::$values[$key] = $resolver();
        }

        return self::$values[$key];
    }

    public static function forget(string $key): void
    {
        unset(self::$values[$key]);
    }

    public static function forgetPrefixed(string $prefix): void
    {
        foreach (array_keys(self::$values) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset(self::$values[$key]);
            }
        }
    }

    public static function flush(): void
    {
        self::$values = [];
    }
}
