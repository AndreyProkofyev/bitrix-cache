<?php

declare(strict_types=1);

namespace Examples\Storefront\Support;

/**
 * Интернет-магазин товаров. Имитирует таблицы Битрикса в памяти
 * и считает обращения к «БД» по каждому загрузчику.
 *
 * @phpstan-type Row array<string, mixed>
 */
final class Fixtures
{
    /** @var array<int, array{ID: int, CODE: string, NAME: string, IBLOCK_TYPE_ID: string}> таблица b_iblock по ID */
    private static array $iblocks = [];

    /** @var array<int, list<Row>> элементы по ID инфоблока */
    private static array $elements = [];

    /** @var list<array{CODE: string, NAME: string, SORT: int}> разделы каталога */
    private static array $sections = [];

    /** @var array<string, int> */
    private static array $loads = [];

    public static function reset(): void
    {
        # ID выдаёт «БД» при создании записей, прикладной код ищет инфоблоки по CODE.
        self::$iblocks = [];
        $id = 100;
        foreach (['catalog' => ['Каталог', 'catalog'], 'offers' => ['Торговые предложения', 'catalog'], 'pickup_points' => ['Пункты выдачи', 'content']] as $code => [$name, $type]) {
            $id += 7;
            self::$iblocks[$id] = ['ID' => $id, 'CODE' => $code, 'NAME' => $name, 'IBLOCK_TYPE_ID' => $type];
        }
        [$catalog, $offers, $pickup] = array_keys(self::$iblocks);

        $coat = 1001;
        $shirt = 1002;
        self::$elements = [
            $catalog => [
                ['ID' => $coat, 'CODE' => 'wool-coat', 'NAME' => 'Пальто шерстяное', 'PHOTOS' => ['/upload/coat-1.jpg']],
                ['ID' => $shirt, 'CODE' => 'linen-shirt', 'NAME' => 'Рубашка льняная', 'PHOTOS' => []],
                # У третьего товара тот же CODE, что у пальто: так бывает после ручного копирования.
                ['ID' => 1003, 'CODE' => 'wool-coat', 'NAME' => 'Пальто детское', 'PHOTOS' => ['/upload/kids-coat-1.jpg']],
            ],
            $offers => [
                ['ID' => 2001, 'CODE' => 'wool-coat-m-grey', 'PRODUCT' => $coat, 'PHOTOS' => ['/upload/coat-grey-1.jpg', '/upload/coat-grey-2.jpg']],
                ['ID' => 2002, 'CODE' => 'wool-coat-l-grey', 'PRODUCT' => $coat, 'PHOTOS' => ['/upload/coat-grey-3.jpg']],
                ['ID' => 2003, 'CODE' => 'linen-shirt-s-white', 'PRODUCT' => $shirt, 'PHOTOS' => ['/upload/shirt-white-1.jpg']],
            ],
            $pickup => [
                ['ID' => 3001, 'CODE' => 'center', 'NAME' => 'Пункт выдачи «Центр»', 'ADDRESS' => 'ул. Примерная, 1'],
                ['ID' => 3002, 'CODE' => 'north', 'NAME' => 'Пункт выдачи «Северный»', 'ADDRESS' => 'пр. Образцовый, 12'],
            ],
        ];

        self::$sections = [
            ['CODE' => 'coats', 'NAME' => 'Пальто', 'SORT' => 100],
            ['CODE' => 'shirts', 'NAME' => 'Рубашки', 'SORT' => 200],
            ['CODE' => 'sale', 'NAME' => 'Распродажа', 'SORT' => 300],
        ];

        self::$loads = [];
    }

    public static function queries(): int
    {
        return array_sum(self::$loads);
    }

    public static function loads(string $source): int
    {
        return self::$loads[$source] ?? 0;
    }

    public static function countLoad(string $source): void
    {
        self::$loads[$source] = self::loads(source: $source) + 1;
    }

    /**
     * @return list<array{ID: string, CODE: string, IBLOCK_TYPE_ID: string}>
     */
    public static function iblocksByCode(string $code): array
    {
        self::countLoad(source: 'iblocks');
        $found = [];
        foreach (self::$iblocks as $row) {
            if ($row['CODE'] === $code) {
                $found[] = ['ID' => (string) $row['ID'], 'CODE' => $row['CODE'], 'IBLOCK_TYPE_ID' => $row['IBLOCK_TYPE_ID']];
            }
        }

        return $found;
    }

    /**
     * Строка, которую компонент catalog.element кладёт в $arResult.
     *
     * @return array{ID: string, CODE: string}
     */
    public static function componentResult(string $name): array
    {
        foreach (self::$elements[self::table(code: 'catalog')] as $row) {
            if ($row['NAME'] === $name) {
                return ['ID' => (string) $row['ID'], 'CODE' => (string) $row['CODE']];
            }
        }

        throw new \OutOfRangeException('Unknown product.');
    }

    /** @return Row|null */
    public static function element(int $iblockId, int $elementId): ?array
    {
        foreach (self::$elements[$iblockId] ?? [] as $row) {
            if ($row['ID'] === $elementId) {
                return $row;
            }
        }

        return null;
    }

    /** @return list<Row> */
    public static function offersOf(int $productId): array
    {
        return array_values(array_filter(
            self::$elements[self::table(code: 'offers')],
            static fn (array $row): bool => $row['PRODUCT'] === $productId,
        ));
    }

    /** @return list<Row> */
    public static function pickupPoints(): array
    {
        self::countLoad(source: 'pickup');

        return self::$elements[self::table(code: 'pickup_points')];
    }

    /**
     * @return list<array{CODE: string, NAME: string, SORT: int}>
     */
    public static function sections(string $consumer): array
    {
        self::countLoad(source: $consumer);
        $rows = self::$sections;
        usort($rows, static fn (array $a, array $b): int => $a['SORT'] <=> $b['SORT']);

        return $rows;
    }

    #region Editor actions in the admin panel (they fire Bitrix events)

    /**
     * Редактор меняет поля элемента: ядро вызывает OnAfterIBlockElementUpdate.
     *
     * @param Row $changes
     * @return Row
     */
    public static function updateElement(string $iblockCode, string $element, array $changes): array
    {
        $iblockId = self::table(code: $iblockCode);
        foreach (self::$elements[$iblockId] as $i => $row) {
            if (($row['NAME'] ?? $row['CODE']) === $element || $row['CODE'] === $element) {
                self::$elements[$iblockId][$i] = [...$row, ...$changes];
            }
        }

        return ['IBLOCK_ID' => $iblockId, 'RESULT' => true];
    }

    /**
     * Редактор меняет раздел каталога: ядро вызывает OnAfterIBlockSectionUpdate.
     *
     * @return Row
     */
    public static function updateSection(string $sectionCode, string $name, int $sort): array
    {
        foreach (self::$sections as $i => $row) {
            if ($row['CODE'] === $sectionCode) {
                self::$sections[$i] = ['CODE' => $sectionCode, 'NAME' => $name, 'SORT' => $sort];
            }
        }

        return ['IBLOCK_ID' => self::table(code: 'catalog'), 'RESULT' => true];
    }

    /**
     * Администратор меняет символьный код инфоблока: ядро вызывает OnAfterIBlockUpdate.
     *
     * @return Row
     */
    public static function changeIblockCode(string $from, string $to): array
    {
        $id = self::table(code: $from);
        self::$iblocks[$id]['CODE'] = $to;

        return ['ID' => $id, 'RESULT' => true];
    }

    /** @return Row */
    public static function addIblock(string $code, string $type = 'content'): array
    {
        $id = max(array_keys(self::$iblocks)) + 7;
        self::$iblocks[$id] = ['ID' => $id, 'CODE' => $code, 'NAME' => $code, 'IBLOCK_TYPE_ID' => $type];

        return ['RESULT' => $id];
    }

    #endregion Editor actions in the admin panel (they fire Bitrix events)

    private static function table(string $code): int
    {
        foreach (self::$iblocks as $row) {
            if ($row['CODE'] === $code) {
                return $row['ID'];
            }
        }

        throw new \OutOfRangeException('Unknown iblock.');
    }
}
