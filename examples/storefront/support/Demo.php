<?php

declare(strict_types=1);

namespace Examples\Storefront\Support;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\EventManager;
use CIBlock;
use Examples\Storefront\Local\Classes\GalleryLoader;
use Examples\Storefront\Local\Classes\IblockCodeResolver;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Стенд демо: заменяет запуск ядра Битрикса. В приложении эту конфигурацию читает само ядро
 * из bitrix/.settings_extra.php, а init.php подключает пролог.
 */
final class Demo
{
    public static function autoload(): void
    {
        $root = dirname(__DIR__);
        require_once __DIR__ . '/Fixtures.php';
        require_once __DIR__ . '/ComponentHtml.php';
        require_once __DIR__ . '/bitrix.php';
        foreach (['IblockCodeResolver', 'GalleryLoader', 'SectionShowcase'] as $class) {
            require_once $root . '/local/classes/' . $class . '.php';
        }
    }

    public static function boot(?string $directory = null): ServiceLocator
    {
        self::autoload();
        Fixtures::reset();
        CIBlock::reset();
        EventManager::reset();
        ServiceLocator::reset();

        $config = self::settingsExtra(directory: $directory);
        $locator = ServiceLocator::getInstance();
        foreach ($config['services']['value'] as $id => $service) {
            $locator->addInstanceLazy($id, $service);
        }

        require __DIR__ . '/../local/php_interface/init.php';

        return $locator;
    }

    /**
     * Содержимое bitrix/.settings_extra.php.
     *
     * @return array{services: array{value: array<string, array{constructor: \Closure}>, readonly: bool}}
     */
    public static function settingsExtra(?string $directory): array
    {
        return [
            'services' => [
                'value' => [
                    #region Cache pool
                    # Рабочий пул хранится в bitrix/cache; в демо вместо него используется временный каталог или память.
                    # Для TagAwareAdapter над FilesystemAdapter потеря доступа к каталогу возвращает отказ сброса.
                    TagAwareCacheInterface::class => [
                        'constructor' => static fn (): TagAwareCacheInterface => new TagAwareAdapter(
                            itemsPool: $directory === null
                                ? new ArrayAdapter()
                                : new FilesystemAdapter(namespace: 'shop', directory: $directory),
                        ),
                    ],
                    #endregion Cache pool

                    #region Package and application services
                    TaggedCache::class => [
                        'constructor' => static fn (): TaggedCache => new TaggedCache(
                            cache: ServiceLocator::getInstance()->get(id: TagAwareCacheInterface::class),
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
                            iblockMetaTags: [IblockCodeResolver::META_TAG],
                            onlyAdminAndCli: false,
                        ),
                    ],
                    #endregion Package and application services
                ],
                'readonly' => true,
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $arResult
     * @return array<string, mixed>
     */
    public static function card(string $name, ?array $arResult = null): array
    {
        $arResult ??= Fixtures::componentResult(name: $name);
        require __DIR__ . '/../local/templates/shop/components/bitrix/catalog.element/default/result_modifier.php';

        return $arResult;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public static function fire(string $event, array $fields): void
    {
        EventManager::getInstance()->dispatch('iblock', $event, $fields);
        # Классические операции сами очищают нативный тег после события.
        CIBlock::clearIblockTagCache((int) ($fields['IBLOCK_ID'] ?? $fields['ID'] ?? 0));
    }
}
