<?php

declare(strict_types=1);

# local/classes/Iblock/IblockCodeResolver.php — резолвер «символьный код => ID» приложения.

namespace Examples\Storefront\Local\Classes;

use Bitrix\Main\Loader;
use CIBlock;
use LogicException;
use Proand\Bitrix\Cache\TaggedCache;

/**
 * Резолвер «символьный код инфоблока => ID». Карта хранится под тегом iblock_meta,
 * который сбрасывается при добавлении, изменении или удалении самого инфоблока.
 * Контракт: каждый символьный код, который ищет резолвер, уникален в установке.
 * Битрикс эту уникальность не проверяет, её обеспечивает разработчик приложения.
 */
final readonly class IblockCodeResolver
{
    public const string META_TAG = 'iblock_meta';

    public function __construct(private TaggedCache $cache)
    {
    }

    public function id(string $code): int
    {
        #region Iblock code to ID
        $id = $this->cache->remember(
            namespace: 'iblock.id',
            key: $code,
            ttl: 86400,
            iblockIds: [],
            # Ленивый callback: запрос к b_iblock выполняется только при промахе кеша, при попадании в кеш SQL нет.
            load: static fn (): ?int => self::findId(code: $code),
            extraTags: [self::META_TAG],
            # «Не найдено» не сохраняется: следующий вызов повторит поиск.
            cacheNull: false,
        );

        return $id ?? throw new LogicException(sprintf('Не найден инфоблок с символьным кодом "%s".', $code));
        #endregion Iblock code to ID
    }

    /**
     * @return list<int>
     */
    public function ids(string ...$codes): array
    {
        return array_values(array_map($this->id(...), $codes));
    }

    private static function findId(string $code): ?int
    {
        #region Look up iblock by code
        if (!Loader::includeModule('iblock')) {
            throw new LogicException('Модуль iblock не установлен.');
        }

        # Строгое равенство кода и поиск без учёта прав текущего пользователя: карта общая для всего приложения.
        $result = CIBlock::GetList(arOrder: [], arFilter: ['=CODE' => $code, 'CHECK_PERMISSIONS' => 'N']);
        $found = [];
        while (($row = $result->Fetch()) !== false) {
            $found[(int) $row['ID']] = sprintf('%d (%s)', $row['ID'], $row['IBLOCK_TYPE_ID']);
        }
        if (count($found) > 1) {
            throw new LogicException(sprintf('Символьный код инфоблока "%s" неоднозначен: %s.', $code, implode(', ', $found)));
        }

        return array_key_first($found);
        #endregion Look up iblock by code
    }
}
