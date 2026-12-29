<?php

declare(strict_types=1);

# local/templates/shop/components/bitrix/catalog.element/default/result_modifier.php
# Карточка товара: галерея собирается из фото товара и фото его торговых предложений.

use Bitrix\Main\DI\ServiceLocator;
use Examples\Storefront\Local\Classes\GalleryLoader;
use Examples\Storefront\Local\Classes\IblockCodeResolver;
use Examples\Storefront\Support\Fixtures;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;

#region Product card services and dependencies
$locator = ServiceLocator::getInstance();
$cache = $locator->get(id: TaggedCache::class);
$iblockIds = $locator->get(id: IblockCodeResolver::class);
$galleryLoader = $locator->get(id: GalleryLoader::class);

$galleryIblocks = $iblockIds->ids('catalog', 'offers');
$pickupIblocks = $iblockIds->ids('pickup_points');

# Все источники общего HTML компонента регистрируются вне load, чтобы теги работали и при попадании в кеш данных.
IblockCacheInvalidator::registerHtmlTags(...$galleryIblocks, ...$pickupIblocks);
#endregion Product card services and dependencies

#region Product card gallery
# Ключ строится по ID элемента: CODE товара может быть пустым или повторяться.
$productId = (int) ($arResult['ID'] ?? 0);

$arResult['GALLERY'] = $productId < 1 ? [] : $cache->remember(
    namespace: 'catalog.card',
    key: 'gallery.' . $productId,
    ttl: 3600,
    iblockIds: $galleryIblocks,
    # Ленивый callback: remember() вызывает его только при промахе кеша или досрочном пересчёте Symfony.
    # При попадании в кеш галерея отдаётся из пула, и загрузчик не обращается к базе.
    # Если передать результат выборки напрямую, запросы в БД отработают на каждом показе ещё до remember().
    load: static fn (): array => $galleryLoader->loadByProduct(productId: $productId),
);
#endregion Product card gallery

#region Independent pickup points block
$arResult['PICKUP_POINTS'] = $cache->remember(
    namespace: 'delivery.pickup',
    key: 'list',
    ttl: 3600,
    iblockIds: $pickupIblocks,
    load: Fixtures::pickupPoints(...),
);
#endregion Independent pickup points block
