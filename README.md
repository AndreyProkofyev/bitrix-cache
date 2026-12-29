# Bitrix Cache

В Symfony, Laravel и других PHP-фреймворках кеш на уровне приложения давно строится на PSR-6 и тегах отдельных записей — один вычисленный результат переиспользуется в шаблоне, API и CLI, а сбрасывается точечно. В 1С-Битрикс штатный тегированный кеш привязан к каталогам, а при подключении внешнего пула вроде [Symfony Cache](https://symfony.com/doc/current/cache.html) события инфоблоков его вообще не сбрасывают.

**Bitrix Cache** — часть серии пакетов, в которых я переношу на Битрикс привычный инструментарий PHP-фреймворков, не переписывая ядро. Пакет связывает запись [Symfony Cache с тегами отдельных записей](https://symfony.com/doc/current/cache.html#cache-using-cache-tags) с инфоблоками по списку зависимостей в `remember()`: один обработчик подписывается на [события модуля `iblock`](https://dev.1c-bitrix.ru/api_help/iblock/events/index.php) и сбрасывает только затронутые записи. Например, при изменении фото торгового предложения пересчитается галерея товара, а кеш пунктов выдачи останется прогретым.

```php
# local/templates/<шаблон>/components/bitrix/catalog.element/<шаблон компонента>/result_modifier.php

#region Gallery from cache
$arResult['GALLERY'] = $cache->remember(namespace: 'catalog.card', key: 'gallery.' . $productId, ttl: 3600, iblockIds: $iblockIds->ids('catalog', 'offers'), load: static fn (): array => $galleryLoader->loadByProduct(productId: $productId));
#endregion Gallery from cache
```

## Какую проблему решает пакет

Один и тот же вычисленный результат часто нужен в нескольких местах: в шаблоне компонента, в API и в CLI. Для таких данных удобен общий пул на уровне приложения. Штатный [тегированный кеш Битрикса](https://docs.1c-bitrix.ru/pages/api-reference/main/data/tagged-cache/index.html) при сбросе очищает каталоги, а очистка Symfony-пула по событиям Битрикса сама не происходит, даже если теги называются одинаково.

Пакет закрывает эту связку: зависимости объявляются рядом с чтением, а инвалидация по событиям регистрируется один раз.

**Почему в первой версии фокус на инфоблоках.** На них держатся каталог, торговые предложения и штатный обмен номенклатурой с 1С. Сам `TaggedCache` к инфоблокам не привязан: с `iblockIds: []`, `extraTags` и `invalidateNamespace()` он подходит для собственных D7 ORM-таблиц, Highload-блоков и любых расчётных значений, включая данные, полученные по сети. Сброс для таких источников вызывает приложение.

## Что даёт пакет

- **Декларативные зависимости записи:** одна запись помечается тегами всех перечисленных инфоблоков и своими тегами.
- **Единая инвалидация внешнего пула:** события элементов, свойств, разделов и самих инфоблоков сбрасывают записи, зависящие от этого инфоблока.
- **Нативный HTML-тег для свойств:** при прямой записи через [`SetPropertyValues`](https://dev.1c-bitrix.ru/api_help/iblock/classes/ciblockelement/setpropertyvalues.php) / [`SetPropertyValuesEx`](https://dev.1c-bitrix.ru/api_help/iblock/classes/ciblockelement/setpropertyvaluesex.php) пакет дополнительно очищает нативный тег инфоблока.
- **Свои теги и отказ от кеширования `null`:** `extraTags` для бизнес-сброса и `cacheNull: false`.
- **Сменный пул:** любой адаптер с `Symfony\Contracts\Cache\TagAwareCacheInterface` подключается в одном месте.
- **Необязательный [PSR-3](https://www.php-fig.org/psr/psr-3/) логгер:** попадания в кеш, промахи кеша и сбросы видны в логе без ключей и значений.
- **Проверка без ядра:** логика пакета тестируется на чистом PHP.

## Кейсы

### Галерея карточки товара

**Частный кейс.** Галерея в `result_modifier.php` шаблона `bitrix:catalog.element` собирается из двух инфоблоков: фото товара (`catalog`) и фото его торговых предложений (`offers`). На той же странице выводятся пункты выдачи (`pickup_points`). Когда редактор меняет фото предложения, галерея пересчитывается, а пункты выдачи остаются в кеше данных.

Сервисы описываются в `bitrix/.settings_extra.php` (см. [«Подключение»](#подключение)), `result_modifier.php` берёт их из [ServiceLocator](https://docs.1c-bitrix.ru/pages/framework/service-locator.html). `GalleryLoader` — сервис приложения с загрузкой данных, пакет его не предоставляет. ID инфоблоков отдаёт резолвер приложения по символьным кодам.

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

Пункты выдачи хранятся отдельной записью только с `iblockIds: $pickupIblocks`, поэтому их данные переживают правку каталога. HTML компонента при этом один, и его нативные теги включают все три инфоблока. `registerHtmlTags()` работает, пока открыт контекст тегов компонента и включён управляемый кеш (`BX_COMP_MANAGED_CACHE`). Сброс одних данных уже сохранённый HTML не обновит.

Тот же результат на штатном кеше Битрикса выглядит так:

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

Штатный вариант полностью рабочий, но сброс очищает весь каталог `/catalog/card`, а ручную обвязку с контекстом тегов и отменой записи приходится повторять у каждой такой выборки. С `remember()` от неё остаётся объявление зависимостей, и ту же запись можно читать вне компонента.

**Общий кейс.** Так же кешируется любая проекция из нескольких инфоблоков: карточка с брендом, раздел с баннерами, подборка товаров. Единица зависимости — весь инфоблок: правка любого предложения сбрасывает все галереи, зависящие от инфоблока предложений. Связи конкретного товара пакет не определяет, список `iblockIds` задаёт разработчик.

### Другие кейсы (частный → общий)

| Частный кейс | Общий паттерн |
| --- | --- |
| Символьный код инфоблока → ID | Справочник под своим метатегом, «не найдено» не сохраняется |
| Витрина разделов каталога | Список, зависящий от инфоблока: правка раздела сбрасывает собранный список |
| Сезонный промо-блок с ручным бизнес-тегом | Независимый сброс по выделенному `extraTags` |
| Смена бэкенда без правки кода витрины | Прикладной код зависит только от `TaggedCache` |

Подробный разбор — в [examples/README.md](examples/README.md).

## Установка

Требуется PHP ^8.3 и Composer. Поведение событий сверено с ядром `main 26.150.0` и `iblock 25.300.0`. `ServiceLocator` доступен с `main 20.5.400`.

В каталоге приложения с `composer.json`:

```sh
composer require proand/bitrix-cache:^0.1
```

Если пакет ещё не доступен в Packagist, подключите репозиторий GitHub перед этой командой:

```sh
composer config repositories.cache vcs https://github.com/AndreyProkofyev/bitrix-cache.git
```

## Подключение

Конфигурация и сборка сервисов живут в DI-контейнере, а `local/php_interface/init.php` остаётся тонкой точкой подключения без конфигов, `new` и логики.

### Рекомендуемый способ: ServiceLocator и `bitrix/.settings_extra.php`

Сервисы описываются в секции `services` файла `bitrix/.settings_extra.php`. Это конфигурация приложения, она коммитится в git (если `/bitrix/*` в `.gitignore`, добавьте исключение `!/bitrix/.settings_extra.php`). Ядро заменяет секцию `services` из `bitrix/.settings.php` целиком, поэтому все сервисы приложения должны быть описаны в одном месте. Пул передаётся в сервисы явной фабрикой `constructor`: вариант с `className` создаёт объект без аргументов.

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

Для файлового пула рекомендуется `TagAwareAdapter` поверх `FilesystemAdapter`. Если каталог пула недоступен для записи, сам адаптер возвращает `false` при удалении существующей версии тега. Если каталог, его родитель или вложенный каталог хешей закрыт для прохода, Symfony считает файлы отсутствующими и сообщает об успехе. Поэтому `TaggedCache` перед сбросом тегов и перед `clear()` проверяет доступность этих каталогов и возвращает `false`, а инвалидатор фиксирует отказ. Удалённый каталог, например после полной очистки кеша ядром, отказом не считается. Проверка действует, только когда `FilesystemAdapter` передан в `TagAwareAdapter` напрямую. `FilesystemTagAwareAdapter` при недоступном для записи каталоге возвращает `true`, поэтому инвалидатор не обнаруживает несостоявшийся сброс, а устаревшие записи остаются в кеше. Поведение рекомендуемой связки проверено на `symfony/cache` 6.4.53, 7.4.27, 8.1.15 и 8.2.2.

Логгер необязателен: без него уберите аргументы `logger:`. Отказы сброса в этом случае записываются в журнал ошибок PHP через `error_log()`. Для Redis заменяется только элемент пула в `services.value`, остальные сервисы остаются прежними:

```php
<?php

declare(strict_types=1);

# bitrix/.settings_extra.php — замена элемента пула в 'services' => ['value' => [...]]

use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

return [
    'services' => [
        'value' => [
            #region Redis pool
            TagAwareCacheInterface::class => [
                'constructor' => static fn (): TagAwareCacheInterface => new RedisTagAwareAdapter(
                    redis: RedisTagAwareAdapter::createConnection(dsn: (string) getenv('REDIS_DSN')),
                    namespace: 'app',
                ),
            ],
            #endregion Redis pool
        ],
        'readonly' => true,
    ],
];
```

`local/php_interface/init.php` только подключает файл регистрации обработчиков:

```php
<?php

declare(strict_types=1);

# local/php_interface/init.php — тонкая точка подключения, без конфигурации и сборки сервисов.
# Файл загружается только с прологом. vendor/autoload.php подключается в bitrix/.settings.php до return [...].
#region Connect handlers
require_once __DIR__ . '/handlers.php';
#endregion Connect handlers
```

```php
<?php

declare(strict_types=1);

# local/php_interface/handlers.php

use Bitrix\Main\DI\ServiceLocator;
use Proand\Bitrix\Cache\IblockCacheInvalidator;

#region Register iblock invalidation
ServiceLocator::getInstance()->get(id: IblockCacheInvalidator::class)->register();
#endregion Register iblock invalidation
```

Повторный вызов `register()` на том же экземпляре подписки не дублирует.

> **Про `init.php`, CLI и `autoload`.** `local/php_interface/init.php` подключается только вместе с прологом (`prolog_before.php` или `prolog_admin_before.php`): в вебе, в админке, у агентов через `cron_events.php` и в CLI-скриптах с прологом. В консоли без пролога, например на `start.php`, он не выполняется, и `handlers.php` подключается явно в бутстрапе скрипта. Чтобы классы, переменные окружения и ранние интеграции вроде Sentry были доступны везде с минимальной задержкой, `vendor/autoload.php` рекомендуется подключать в `bitrix/.settings.php` до `return [...]`. `handlers.php` держите в корневом `local/php_interface/init.php`, а не в сайтовом `local/php_interface/<SITE_ID>/init.php`.

Если в проекте используется `proand/bitrix-events` (указан в `suggest`, жёсткой зависимости нет), определения `eventDefinitions()` передаются в `EventRegistrar::boot(manifestPath: ..., extraDefinitions: ...)` вместо вызова `register()`. Включайте только один способ. Контекст в этом случае определяет регистратор, `contextMatcher` инвалидатора туда не передаётся. Владелец отказа инвалидации — сам инвалидатор: он пишет ошибку один раз и не выпускает её наружу, поэтому регистратор её повторно не журналирует и не передаёт в свой `onError`. Передайте логгер инвалидатору; регистратор может использовать тот же экземпляр.

### Только админка и CLI

`onlyAdminAndCli: true` — отдельная оптимизация, если доказано, что инфоблоки меняются исключительно из админки и CLI. Публичные формы, REST-методы и часть обменов работают в публичном контексте, и при таком флаге их запись не сбрасывает кеш. В общей конфигурации оставляйте `onlyAdminAndCli: false`.

### Если в проекте пока нет DI / ServiceLocator (legacy)

Для старого ядра допустим компромисс: хелпер приложения, который собирает сервисы. Целевой вариант — секция `services`.

```php
<?php

declare(strict_types=1);

# local/classes/Cache/CacheServices.php — только для legacy-проектов без DI.

namespace App\Cache;

use App\Iblock\IblockCodeResolver;
use Bitrix\Main\Application;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

final class CacheServices
{
    private static ?TaggedCache $cache = null;
    private static ?IblockCodeResolver $iblockIds = null;

    #region Legacy services
    public static function cache(): TaggedCache
    {
        return self::$cache ??= new TaggedCache(cache: new TagAwareAdapter(
            itemsPool: new FilesystemAdapter(
                namespace: 'app',
                defaultLifetime: 3600,
                directory: Application::getDocumentRoot() . '/bitrix/cache/app',
            ),
        ));
    }

    public static function iblockIds(): IblockCodeResolver
    {
        return self::$iblockIds ??= new IblockCodeResolver(cache: self::cache());
    }

    public static function registerInvalidation(): void
    {
        (new IblockCacheInvalidator(
            cache: self::cache(),
            iblockMetaTags: [IblockCodeResolver::META_TAG],
            onlyAdminAndCli: false,
        ))->register();
    }
    #endregion Legacy services
}
```

`handlers.php` вызывает `CacheServices::registerInvalidation();`, а шаблон берёт сервисы через `CacheServices::cache();` и `CacheServices::iblockIds();`. Переменные из `init.php` в `result_modifier.php` не видны: шаблон компонента подключается из метода.

## Резолвер символьных кодов

Резолвер — часть приложения. Ниже рабочий вариант, который можно перенести целиком.

```php
<?php

declare(strict_types=1);

# local/classes/Iblock/IblockCodeResolver.php — резолвер «символьный код => ID» приложения.

namespace App\Iblock;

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
```

**Контракт кодов.** Резолвер исходит из того, что каждый используемый символьный код уникален в установке. Битрикс уникальность `CODE` инфоблока не проверяет: на практике коды обычно уникальны в пределах типа инфоблока и сайта, и соблюдение этого — решение разработчика приложения. Если код не найден, выбрасывается диагностическое исключение конфигурации. Если найдено несколько инфоблоков, исключение перечисляет их ID и типы. Ни в одном случае результат не попадает в кеш, поэтому запись с неполным списком зависимостей не сохраняется. При необходимости резолвер можно расширить фильтром по типу и сайту, добавив их в ключ записи.

Повторный поиск существующего кода при прогретом кеше не делает SQL-запроса за ID. Остальные запросы страницы это не затрагивает.

## API

| Метод | Назначение |
| --- | --- |
| `remember(namespace:, key:, ttl:, iblockIds:, load:, extraTags:, cacheNull:)` | Чтение или вычисление записи |
| `invalidateIblock(iblockId:)`, `invalidateIblocks(...)` | Сброс данных по инфоблокам |
| `invalidateNamespace(namespace:)` | Сброс пространства имён |
| `invalidateTags(...)` | Сброс по своим тегам |
| `clear()` | Очистка всего пула |
| `IblockCacheInvalidator::invalidateIblock(iblockId:)`, `invalidateIblocks(...)` | Ручной сброс нативного HTML-тега и данных |
| `IblockCacheInvalidator::invalidateIblocksAndMeta(...)` | Ручной сброс нативного HTML-тега, данных и `iblockMetaTags` |
| `IblockCacheInvalidator::registerHtmlTags(...)` | Регистрация нативных тегов HTML компонента |

Все операции сброса возвращают `bool`: `false` означает отказ хранилища. Исключения ручных операций пробрасываются. Ручные методы `IblockCacheInvalidator` пробуют каждый уровень независимо и затем пробрасывают первое исключение.

- Ключ записи складывается из пространства имён, строки, TTL, нормализованных ID инфоблоков, нормализованных `extraTags` и режима `cacheNull: false`. Порядок и дубли ID на ключ не влияют. `iblockIds` принимает только положительные `int`.
- `extraTags` обрезаются по краям, пустые отбрасываются. Symfony запрещает в тегах символы `{}()/\@:`. Префиксы `iblock_id_` и `ns_` зарезервированы пакетом.
- `iblockIds: []` допустим: запись тогда зависит от `extraTags` и пространства имён.
- `[]`, `false` и `null` кешируются. Исключение загрузчика не кешируется.
- Сброс по инфоблоку охватывает все пространства имён пула. Сброс пространства имён не затрагивает другие.

## События

`register()` подписывается через [`EventManager::addEventHandlerCompatible()`](https://dev.1c-bitrix.ru/api_d7/bitrix/main/EventManager/index.php):

- **Элементы:** `OnAfterIBlockElementAdd`, [`OnAfterIBlockElementUpdate`](https://dev.1c-bitrix.ru/api_help/iblock/events/onafteriblockelementupdate.php), `OnAfterIBlockElementDelete`. Нативный тег очищает само ядро.
- **Свойства:** `OnAfterIBlockElementSetPropertyValues`, [`OnAfterIBlockElementSetPropertyValuesEx`](https://dev.1c-bitrix.ru/api_help/iblock/events/onafteriblockelementsetpropertyvaluesex.php). ID — второй аргумент. Прямой вызов этих методов в проверенной версии не очищает нативный тег, поэтому обработчик сбрасывает оба уровня. При вложенном вызове внутри Update возможен повторный сброс.
- **Разделы:** `OnAfterIBlockSectionAdd`, `OnAfterIBlockSectionUpdate`, `OnAfterIBlockSectionDelete`.
- **Инфоблок:** `OnAfterIBlockAdd`, `OnAfterIBlockUpdate`, `OnAfterIBlockDelete`. Сбрасываются записи инфоблока и `iblockMetaTags`. Событие `OnAfterIBlockDelete` ядро вызывает после удаления строки; оно не описано в официальном списке событий, его наличие подтверждено в `iblock 25.300.0`. В более ранних версиях проверьте его в `CIBlock::Delete()`.

Add и Update считаются успешными при `RESULT === true` или положительном ID в `RESULT`; без этого поля сброс не выполняется. Delete передаёт удалённую строку без `RESULT`, и отсутствие поля у него означает успех. ID принимается как положительное целое или его десятичная строка. Разделы и инфоблоки отключаются флагами `handleSections: false` и `handleIblocks: false`.

**Что не покрыто.** Цены и остатки торгового каталога, Highload-блоки, произвольные ORM-таблицы, обработчики D7 без перечисленных событий и прямой SQL. Для них нужен свой сигнал с вызовом сброса или явная очистка. Прямой вызов `ClearByTag()` Symfony-пул тоже не сбрасывает.

## Массовый импорт, прямой SQL и транзакции

Пока включена пауза `CIBlock::disableClearTagCache()`, автоматический сброс не выполняется. Ручной `invalidateIblocks()` не трогает `iblockMetaTags`. Если импорт мог изменить сами инфоблоки, используйте `invalidateIblocksAndMeta()`.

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

При откате кеш не сбрасывается, а исходное исключение импорта выходит наружу. `invalidateIblocksAndMeta()` пробует каждый уровень независимо от отказа предыдущего и затем пробрасывает первое исключение либо возвращает `false`. Если импорт пишет без транзакции и мог зафиксировать часть данных до ошибки, тот же сброс выполняется и в ветке отказа; исключение сброса в этом случае журналируется, а наружу передаётся исходная ошибка импорта. После прямого SQL и записи внутри транзакции приложения тот же явный сброс выполняется после успешного `COMMIT`. Штатный импорт CML2 сам приостанавливает и восстанавливает очистку, но Symfony-пул не сбрасывает: этот шаг добавляется в приложении.

## Очистка пула из админки

Файловый пул размещается в подкаталоге фактического корня файлового кеша ядра, по умолчанию `bitrix/cache`, например `bitrix/cache/app`. Полная очистка кеша в админке удаляет содержимое этого каталога и вместе с ним пул, только если само ядро использует файловый кеш и пул лежит внутри очищаемого каталога. Ядро строит его как `<root_directory><personal root>/cache`: `root_directory` берётся из секции `cache` настроек и по умолчанию равен корню сайта, `personal root` обычно `/bitrix`. Если `root_directory` переопределён, `directory` пула задаётся от него же; пул в `bitrix/cache` корня сайта тогда останется нетронутым. Режим удаления только устаревших файлов на записи Symfony Cache не рассчитан: у них работают TTL и сброс по тегам.

Пул в Redis или Memcached полная очистка Битрикса не затрагивает. Его очищают явно через `$cache->clear()` или CLI-команду приложения. То же относится к случаю, когда кеш самого ядра хранится не в файлах. Штатного события после очистки кеша в ядре не найдено, поэтому пакет на него не опирается. Отдельная страница админки с кнопкой сброса пула может появиться позже как развитие.

## Отказы и наблюдаемость

**Чтение.** По умолчанию исключение хранилища выходит из `remember()`. С `bypassOnError: true` отказ записывается на уровне `warning`, `load` вызывается не более одного раза, а `TaggedCache` не повторяет запись и не удаляет запись из пула. Если хранилище отказало до вычисления, значение вычисляется в обход пула и не сохраняется. Если отказ произошёл после вычисления (`computed: true` в контексте записи), исход неопределён: пул мог успеть сохранить значение или не сохранить его, поэтому следующее чтение может дать как попадание в кеш, так и промах кеша. Ошибка самого `load` всегда пробрасывается дальше. Если Symfony не смог сохранить результат, значение возвращается, в журнал пишется `warning`, а следующий вызов снова считает его. Несериализуемые значения, например замыкания, ведут себя так же.

**Инвалидация.** Исключение и возврат `false` считаются отказом. Отказ в обработчике события не выходит наружу, поэтому сохранение элемента продолжается. Каждый отказавший шаг пишется ровно один раз на уровне `error` с уровнем кеша `native`, `data`, `meta` или `handler`, после чего выполняются остальные шаги. Сообщение об успешной инвалидации события при этом не пишется; успешный отдельный шаг по-прежнему отмечается `info` от `TaggedCache`. Если логгер не задан или сам бросил исключение, та же техническая запись уходит в журнал ошибок PHP через `error_log()`. Необязательный `onError` получает полный объект исключения после записи в журнал, например для отправки в систему мониторинга; повторно логировать в нём не нужно. Исключение самого `onError` записывается отдельно и тоже не прерывает сохранение. Сбой логгера на прочих записях пакета подавляется и не меняет результат операции.

**Логгер.** `debug` — попадания в кеш, промахи кеша, регистрация и срабатывание событий; `info` — успешные сбросы; `warning` — некорректный ID, неудачное сохранение, обход отказавшего хранилища; `error` — отказ инвалидации. В контексте только технический отпечаток записи, числовые ID, количество тегов, TTL, событие и класс исключения. Готовый `TaggedCache` сохраняет собственный логгер, поэтому для полного журнала передавайте логгер в оба сервиса. Собственный логгер адаптера Symfony настраивается отдельно и этим ограничением не охвачен.

## Границы гарантий

- **Пул.** Нужен `Symfony\Contracts\Cache\TagAwareCacheInterface`: `TagAwareAdapter` поверх `FilesystemAdapter` или другого обычного адаптера либо `RedisTagAwareAdapter`. `FilesystemTagAwareAdapter` тоже подходит по интерфейсу, но не сообщает об отказе сброса при недоступном для записи каталоге. Доступность каталогов дополнительно проверяется только для `TagAwareAdapter`, в который `FilesystemAdapter` передан напрямую: при сбросе тегов проверяется пул тегов, при `clear()` — пул записей. Для остальных пулов, включая `ChainAdapter` и прочие обёртки над файловым адаптером, `TaggedCache` полагается на ответ самого пула, и `true` от стороннего пула не доказывает, что записи удалены. PSR-6 реализуют сами адаптеры Symfony, но тегов в PSR-6 нет, а PSR-16 здесь не используется. `TaggedCache` — фасад и не реализует эти интерфейсы. `clear()` требует, чтобы у пула был публичный метод `clear()`. Чтение и сброс должны идти в одно хранилище.
- **Свежесть.** Гарантия — ограниченное устаревание: TTL и явный сброс. Если сброс произошёл во время выполнения `load`, в кеш может попасть прочитанное до изменения значение и жить до конца TTL или следующего сброса. Механизма версий зависимостей в пакете нет. `TagAwareAdapter` держит версии тегов в памяти процесса около 0,15 с, что заметно в долгоживущих CLI-процессах.
- **Кэш-шторм.** Защита остаётся за Symfony. Вероятностный досрочный пересчёт может вызвать `load` до окончания TTL, поэтому загрузчик должен выдерживать повторы. В вебе Symfony дополнительно сериализует вычисление одного ключа локальной файловой блокировкой; в CLI, `phpdbg` и `embed` она по умолчанию отключена. Распределённой блокировки пакет не даёт. С `cacheNull: false` каждый отрицательный поиск снова выполняет загрузку.
- **Ключ и доступ.** Включайте в ключ всё, что влияет на результат: язык, сайт, параметры выборки. Пакет не проверяет права, данные с разным доступом не объединяйте в одной записи.

## Совместимость

| Зависимость | Диапазон в `composer.json` | Как учтены различия версий |
| --- | --- | --- |
| `php` | `^8.3` | Проверяется на 8.3 и 8.4 |
| `psr/log` | `^1.1 \|\| ^2.0 \|\| ^3.0` | Вызовы собраны во внутреннем `LoggerAdapter`, журнал одинаков во всех ветках |
| `symfony/cache` | `^6.4.53 \|\| ^7.4.27 \|\| ^8.1.15`, `conflict`: `>=8.2.0 <8.2.2` | Общий API тегированных адаптеров 6.4, 7.4 и 8.x, имена параметров `TagAwareAdapter` и `FilesystemAdapter` совпадают; проверка каталога файлового пула собрана в `PoolCompat`; нижние границы и исключение закрывают известные CVE |
| `symfony/cache-contracts` | `^2.5 \|\| ^3`, приходит с `symfony/cache` | Обработка в одном внутреннем классе `PoolCompat` |

Различие версий `symfony/cache-contracts` касается только диагностики неудачного сохранения. Результат `save()` возвращается наружу только меткой `save_failed`, которая появилась в 3.8.1. Более ранние контракты этот результат отбрасывают, а в веб-запросе его в любой версии теряет `LockRegistry` из `symfony/cache`. Поэтому `PoolCompat` учитывает метку, если она есть, и в остальных случаях после вычисления проверяет наличие записи через `hasItem()` PSR-6-пула. Метка `save_failed` имеет приоритет над `hasItem()`. Проверка выполняется только при промахе кеша и подключённом логгере; наследник `NullLogger` считается подключённым. Одновременное удаление записи другим процессом может дать ложное предупреждение. Если при досрочном пересчёте запись не сохранилась, а прежнее значение осталось в пуле, такой отказ виден только по метке. Сторонний пул без PSR-6-интерфейса ограничен меткой. Контракты версий до 2.5.3 на PHP 8.4 выдают собственные уведомления `Deprecated`.

Из 7.x поддерживается только 7.4.27 и новее, из 8.x — 8.1.15 и новее в ветке 8.1 и 8.2.2 и новее в ветке 8.2: остальные выпуски этих веток попадают под известные CVE. `symfony/cache` 8.x требует PHP 8.4.1 или новее, поэтому на PHP 8.3 Composer ставит не выше 7.4.

CI прогоняет тесты, PHPStan, Rector и `composer audit` на PHP 8.3 и 8.4 с минимальными и последними допустимыми зависимостями. Отдельно, без изменения ограничений `composer.json`, проверяются нижние границы веток 7.4, 8.1 и 8.2 и последняя версия 7.4 на PHP 8.4.

## Безопасность

- **Хранилище как доверенная зона.** Пакет сам ничего не десериализует. Значения восстанавливает маршаллер Symfony: `DefaultMarshaller` вызывает `unserialize()` с `allowed_classes => true` или `igbinary_unserialize()`. Право записи в хранилище равносильно возможности подставить объект в процесс PHP. Храните скаляры и массивы; объекты, собранные из недоверенных данных, в кеш не кладите.
- **Файловый пул.** `FilesystemAdapter` пишет сериализованные данные в открытом виде в файлы без расширения. Это не исполняемый PHP, но веб-сервер может отдать такой файл как статику. Доступ к `bitrix/cache` и к любым другим каталогам кеша и служебных файлов из веба закрывается конфигурацией веб-сервера, для nginx: `location ^~ /bitrix/cache/ { deny all; }` и `location ^~ /local/var/ { deny all; }`. Права каталогов и файлов определяются `umask` процесса PHP; чтение и запись должны быть только у пользователя приложения. Права деплоя и PHP-FPM разделяются: владелец деплоя пишет код и сгенерированные служебные файлы, а процесс FPM получает запись только в каталоги кеша и не может менять код. Потеря доступа к каталогу пула или к его родителю с рекомендуемой связкой `TagAwareAdapter` и `FilesystemAdapter` видна как отказ сброса; `FilesystemTagAwareAdapter` отказ при недоступном для записи каталоге скрывает. Каталог пула задавайте явно: без `directory` адаптер пишет в общий системный временный каталог. `PhpFilesAdapter` и `PhpArrayAdapter` под `TagAwareAdapter` хранят значения как PHP-код, собранный через `symfony/var-exporter`, и подключают его через `include`, поэтому их каталоги тем более должны быть недоступны для посторонней записи.
- **Ключи.** `namespace` и `key` попадают в пул только в виде SHA-256, поэтому произвольный ввод в ключе не влияет на пути файлов. Хеширование не ограничивает число записей: в ключ включайте нормализованные и проверенные параметры. Свои теги хранятся в открытом виде и не должны строиться из пользовательского ввода.
- **Журнал.** В записях пакета, включая резервный вывод в `error_log()`, нет значений, исходных ключей, тегов и полей событий. Исключение в `onError` передаётся целиком, его обработка остаётся на стороне приложения.
- **Зависимости.** CI выполняет `composer audit` на минимальных и последних допустимых версиях и запрещает в `src/` десериализацию, `eval`, подключение файлов и запуск процессов. Обновлениями занимается Dependabot.

Порядок сообщения об уязвимостях описан в [SECURITY.md](SECURITY.md).

## Проверки

```sh
composer install
composer audit
composer test
composer analyse
composer rector:check
```

Интеграционный тест с `proand/bitrix-events` выполняется, если соседний пакет лежит в `../bitrix-events` или его путь задан в `BITRIX_EVENTS_PATH`; иначе он пропускается.

## Когда пакет не нужен

Для одного фрагмента HTML, обычной выборки с TTL или групп данных, которые удобно разделить по каталогам, достаточно штатного кеша Битрикса.

## Попробовать без Битрикса

Пример работает на чистом PHP 8.3+ с заглушками API Битрикса:

```sh
composer install
php examples/storefront/run.php
```

[Скрипт витрины](examples/storefront/run.php) интернет-магазина товаров печатает протокол и проверяет результат. Числа — счётчики вызовов загрузчиков.

| Действие | Галерея / пункты выдачи | Результат |
| --- | --- | --- |
| Показать карточку дважды | `1/1` | При повторном чтении оба значения взяты из кеша |
| Изменить фото предложения и показать снова | `2/1` | Пересчиталась только галерея |
| Изменить фото товара и показать снова | `3/1` | Пункты выдачи по-прежнему читаются из кеша |

Остальные кейсы — в [examples/README.md](examples/README.md).
