<?php

declare(strict_types=1);

namespace Examples\Storefront\Support;

use Closure;

/**
 * Имитация HTML-кеша компонента: результат хранится вместе с нативными тегами,
 * зарегистрированными во время построения. Пока запись жива, result_modifier.php не вызывается.
 */
final class ComponentHtml
{
    /** @var list<int> */
    private static array $tags = [];

    /** @var array{tags: list<int>, value: mixed}|null */
    private static ?array $entry = null;

    public static int $builds = 0;

    public static function reset(): void
    {
        self::$tags = [];
        self::$entry = null;
        self::$builds = 0;
    }

    public static function render(Closure $build): mixed
    {
        if (self::$entry !== null) {
            return self::$entry['value'];
        }

        self::$tags = [];
        ++self::$builds;
        $value = $build();
        self::$entry = ['tags' => self::$tags, 'value' => $value];

        return $value;
    }

    public static function drop(): void
    {
        self::$entry = null;
    }

    public static function register(int $iblockId): void
    {
        self::$tags[] = $iblockId;
    }

    public static function clear(int $iblockId): void
    {
        if (self::$entry !== null && in_array($iblockId, self::$entry['tags'], true)) {
            self::$entry = null;
        }
    }
}
