# Примеры

Интернет-магазин товаров. Карточка товара собирает галерею из фото товара (инфоблок `catalog`) и фото его торговых предложений (инфоблок `offers`). Рядом выводятся пункты выдачи (`pickup_points`), меню разделов и сезонный промо-блок.

```sh
composer install
php examples/storefront/run.php
```

Битрикс для запуска не нужен. `support/bitrix.php` имитирует `EventManager`, `ServiceLocator` и `CIBlock`, `support/Fixtures.php` хранит таблицы в памяти и считает вызовы загрузчиков, `support/ComponentHtml.php` имитирует HTML-кеш компонента. `support/Demo.php` заменяет запуск ядра: регистрирует сервисы из аналога `bitrix/.settings_extra.php` и подключает `init.php`. Каждый сценарий получает свой пул и свой набор подписок. Скрипт печатает протокол и проверяет результат.

## Задача

Данные витрины хранятся в Symfony Cache и зависят от нескольких инфоблоков. Штатный кеш Битрикса умеет хранить вычисленные данные и регистрировать несколько тегов, но тег привязан к каталогу кеша, и события инфоблоков не сбрасывают внешний пул. `proand/bitrix-cache` объявляет зависимости на уровне отдельной записи и связывает этот пул с событиями `iblock`.

## Кейс 1. Карточка товара с торговыми предложениями

Файл: [`result_modifier.php`](storefront/local/templates/shop/components/bitrix/catalog.element/default/result_modifier.php) шаблона `catalog.element`.

### Как это пишут на штатном кеше Битрикса

```php
# Тот же result_modifier.php на штатном кеше Битрикса.

use App\Catalog\GalleryLoader;
use App\Iblock\IblockCodeResolver;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\DI\ServiceLocator;

#region Native tagged data cache
$locator = ServiceLocator::getInstance();
$galleryLoader = $locator->get(id: GalleryLoader::class);
$htmlIblocks = $locator->get(id: IblockCodeResolver::class)->ids('catalog', 'offers', 'pickup_points');
$galleryIblocks = array_slice($htmlIblocks, 0, 2);

# Теги HTML компонента тоже регистрируются при каждом его построении.
foreach ($htmlIblocks as $iblockId) {
    CIBlock::registerWithTagCache($iblockId);
}

$productId = (int) ($arResult['ID'] ?? 0);
$gallery = [];
if ($productId > 0) {
    $cache = Cache::createInstance();
    $cache->noOutput();
    $taggedCache = Application::getInstance()->getTaggedCache();
    $cacheDir = '/catalog/card';

    if ($cache->startDataCache(3600, 'gallery.' . $productId, $cacheDir)) {
        $taggedCache->startTagCache($cacheDir);
        try {
            foreach ($galleryIblocks as $iblockId) {
                CIBlock::registerWithTagCache($iblockId);
            }
            $gallery = $galleryLoader->loadByProduct(productId: $productId);
        } catch (Throwable $e) {
            # Закрываем только свой контекст тегов.
            $taggedCache->abortTagCache();
            $cache->abortDataCache();
            throw $e;
        }
        $taggedCache->endTagCache();
        $cache->endDataCache($gallery);
    } else {
        $gallery = $cache->getVars();
    }
}

$arResult['GALLERY'] = $gallery;
#endregion Native tagged data cache
```

Вариант рабочий. Сброс по тегу очищает весь каталог `/catalog/card`, а управлять контекстом тегов и отменой записи нужно у каждой выборки.

### С `proand/bitrix-cache`

```php
# local/templates/<шаблон>/components/bitrix/catalog.element/<шаблон компонента>/result_modifier.php

use App\Catalog\GalleryLoader;
use App\Iblock\IblockCodeResolver;
use Bitrix\Main\DI\ServiceLocator;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;

#region Product card services and dependencies
$locator = ServiceLocator::getInstance();
$cache = $locator->get(id: TaggedCache::class);
$iblockIds = $locator->get(id: IblockCodeResolver::class);
# Прикладной загрузчик галереи зарегистрирован в той же секции services (см. «Подключение»).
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
```

Пункты выдачи лежат отдельной записью с зависимостью только от `pickup_points`, а HTML компонента помечен нативными тегами всех трёх источников. Скрипт проверяет последовательность загрузок галереи и пунктов выдачи `1/1 → 2/1 → 3/1`, раздельные галереи у двух товаров с одинаковым `CODE` и обновление HTML при изменении каждого источника.

## Кейс 2. Символьный код инфоблока → ID

Файл: [`IblockCodeResolver.php`](storefront/local/classes/IblockCodeResolver.php). Код в примере совпадает с прикладным: поиск выполняет `CIBlock::GetList(arOrder: [], arFilter: ['=CODE' => $code, 'CHECK_PERMISSIONS' => 'N'])`.

```php
# local/classes/Iblock/IblockCodeResolver.php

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
```

Резолвер предполагает, что используемый код уникален в установке. Битрикс это не контролирует, и на деле уникальность обычно соблюдается в пределах типа и сайта. Ненайденный обязательный код приводит к исключению конфигурации, неоднозначный — к исключению со списком ID и типов. Карта сбрасывается по тегу `iblock_meta` при изменении самого инфоблока.

### Импорт и прямой SQL

```php
# local/tools/import-catalog.php — импорт каталога после пролога Битрикса.

use App\Iblock\IblockCodeResolver;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Proand\Bitrix\Cache\IblockCacheInvalidator;

#region Import with paused invalidation
$locator = ServiceLocator::getInstance();
$invalidator = $locator->get(id: IblockCacheInvalidator::class);
$ids = $locator->get(id: IblockCodeResolver::class)->ids('catalog', 'offers');
$connection = Application::getConnection();

CIBlock::disableClearTagCache();
try {
    $connection->startTransaction();
    try {
        $import->run();
        $connection->commitTransaction();
    } catch (Throwable $error) {
        $connection->rollbackTransaction();

        throw $error;
    }
} finally {
    # Пауза снимается при любом исходе, сброс кеша здесь не выполняется.
    CIBlock::enableClearTagCache();
}

# Только после успешного COMMIT: нативные теги, данные и iblockMetaTags сбрасываются независимо.
if (!$invalidator->invalidateIblocksAndMeta(...$ids)) {
    throw new RuntimeException('Не удалось сбросить кеш после импорта.');
}
#endregion Import with paused invalidation
```

При откате кеш не сбрасывается, а исходное исключение импорта выходит наружу. `invalidateIblocksAndMeta()` пробует каждый уровень независимо от отказа предыдущего и затем пробрасывает первое исключение либо возвращает `false`. Если импорт пишет без транзакции и мог зафиксировать часть данных до ошибки, тот же сброс выполняется и в ветке отказа; исключение сброса в этом случае журналируется, а наружу передаётся исходная ошибка импорта.

## Кейс 3. Витрина разделов и сезонный промо-блок

Файл: [`SectionShowcase.php`](storefront/local/classes/SectionShowcase.php). Меню разделов зависит от `catalog` и сбрасывается при правке раздела и при других изменениях этого инфоблока. Промо-блок дополнительно помечен тегом `promo.seasonal`.

```php
# local/classes/Catalog/SectionShowcase.php

#region Seasonal promo
$promo = $this->cache->remember(
    namespace: 'promo.seasonal',
    key: 'block',
    ttl: 3600,
    iblockIds: $this->iblockIds->ids('catalog'),
    # Ленивый callback: загрузка выполняется только при промахе кеша или досрочном пересчёте Symfony.
    load: static fn (): array => $promoLoader->build(),
    extraTags: [self::PROMO_TAG],
);

$this->cache->invalidateTags(self::PROMO_TAG);
#endregion Seasonal promo
```

## Кейс 4. Подключение и смена бэкенда кеша

```php
<?php

declare(strict_types=1);

# bitrix/.settings_extra.php

use App\Catalog\GalleryLoader;
use App\Iblock\IblockCodeResolver;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

return [
    'services' => [
        'value' => [
            #region Application services
            # Секция services целиком заменяет services из bitrix/.settings.php,
            # поэтому здесь же описываются все остальные сервисы приложения.
            LoggerInterface::class => [
                'className' => App\Log\AppLogger::class,
            ],
            #endregion Application services

            #region Cache pool
            TagAwareCacheInterface::class => [
                # Файловый пул внутри корня файлового кеша ядра: полная очистка кеша в админке удаляет и его.
                # Если в секции cache задан root_directory, каталог строится от него.
                'constructor' => static fn (): TagAwareCacheInterface => new TagAwareAdapter(
                    itemsPool: new FilesystemAdapter(
                        namespace: 'app',
                        defaultLifetime: 3600,
                        directory: Application::getDocumentRoot() . '/bitrix/cache/app',
                    ),
                ),
            ],
            #endregion Cache pool

            #region Package services
            TaggedCache::class => [
                'constructor' => static fn (): TaggedCache => new TaggedCache(
                    cache: ServiceLocator::getInstance()->get(id: TagAwareCacheInterface::class),
                    logger: ServiceLocator::getInstance()->get(id: LoggerInterface::class),
                    # При отказе хранилища витрина вычисляет значение не более одного раза и не повторяет запись.
                    bypassOnError: true,
                ),
            ],
            IblockCodeResolver::class => [
                'constructor' => static fn (): IblockCodeResolver => new IblockCodeResolver(
                    cache: ServiceLocator::getInstance()->get(id: TaggedCache::class),
                ),
            ],
            GalleryLoader::class => [
                'constructor' => static fn (): GalleryLoader => new GalleryLoader(
                    iblockIds: ServiceLocator::getInstance()->get(id: IblockCodeResolver::class),
                ),
            ],
            IblockCacheInvalidator::class => [
                'constructor' => static fn (): IblockCacheInvalidator => new IblockCacheInvalidator(
                    cache: ServiceLocator::getInstance()->get(id: TaggedCache::class),
                    # Теги карты «код => ID», которые сбрасываются при изменении самого инфоблока.
                    iblockMetaTags: [IblockCodeResolver::META_TAG],
                    # Подписки во всех контекстах: запись может прийти из публичной формы, REST или обмена.
                    onlyAdminAndCli: false,
                    # Отказ сброса не прерывает сохранение и один раз пишется сюда на уровне error.
                    logger: ServiceLocator::getInstance()->get(id: LoggerInterface::class),
                ),
            ],
            #endregion Package services
        ],
        'readonly' => true,
    ],
];
```

Логгер приложения и `GalleryLoader` регистрируются в той же секции `services`. Без логгера уберите аргументы `logger:`: отказы сброса тогда попадут в журнал ошибок PHP через `error_log()`. Файловый пул собирается как `TagAwareAdapter` поверх `FilesystemAdapter`: в этой связке `TaggedCache` перед сбросом и `clear()` проверяет доступность каталога пула и возвращает `false`, если доступ потерян. `FilesystemTagAwareAdapter` при недоступном для записи каталоге сообщает об успешном сбросе, хотя записи остаются. Каталог пула и `/local/var/` закрываются от HTTP в nginx, а права деплоя и PHP-FPM разделяются, подробнее в разделе [«Безопасность»](../README.md#безопасность). Для Redis фабрика пула описана в [README](../README.md#подключение). Полная очистка из админки затрагивает файловый пул, только если он лежит внутри фактического корня файлового кеша ядра, подробнее в разделе [«Очистка пула из админки»](../README.md#очистка-пула-из-админки).

`init.php` остаётся тонким: [`init.php`](storefront/local/php_interface/init.php) подключает [`handlers.php`](storefront/local/php_interface/handlers.php), который вызывает `register()`. `init.php` загружается только с прологом; в CLI без пролога `handlers.php` подключается явно, а `vendor/autoload.php` рекомендуется подключать в `bitrix/.settings.php`.

Прикладной код зависит только от `TaggedCache`. В демо четвёртый кейс пишет карточку в файловый пул, читает её другим процессом, сбрасывает инфоблок предложений в третьем и проверяет пересчёт в четвёртом.

## Файлы

| Файл | Что показывает |
| --- | --- |
| [`storefront/run.php`](storefront/run.php) | Прогон четырёх кейсов с выводом и проверками |
| [`storefront/local/php_interface/init.php`](storefront/local/php_interface/init.php) | Тонкая точка подключения |
| [`storefront/local/php_interface/handlers.php`](storefront/local/php_interface/handlers.php) | Регистрация обработчиков |
| [`storefront/local/classes/IblockCodeResolver.php`](storefront/local/classes/IblockCodeResolver.php) | Код инфоблока → ID, `extraTags`, `cacheNull: false` |
| [`storefront/local/classes/GalleryLoader.php`](storefront/local/classes/GalleryLoader.php) | Прикладной загрузчик галереи |
| [`storefront/local/classes/SectionShowcase.php`](storefront/local/classes/SectionShowcase.php) | Разделы, промо-тег, точечный сброс |
| [`storefront/local/templates/shop/components/bitrix/catalog.element/default/result_modifier.php`](storefront/local/templates/shop/components/bitrix/catalog.element/default/result_modifier.php) | Галерея карточки товара и пункты выдачи |
| [`storefront/support/`](storefront/support/) | Стенд демо, заглушки Битрикса и данные интернет-магазина товаров |
