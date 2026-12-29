<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Unit;

use Bitrix\Main\EventManager;
use CIBlock;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

require_once __DIR__ . '/../Fixtures/BitrixRuntimeStub.php';

final class IblockCacheInvalidatorTest extends TestCase
{
    private TaggedCache $cache;
    private IblockCacheInvalidator $invalidator;

    protected function setUp(): void
    {
        EventManager::reset();
        CIBlock::reset();

        $pool = new TagAwareAdapter(new ArrayAdapter());
        $this->cache = new TaggedCache(cache: $pool);
        $this->invalidator = new IblockCacheInvalidator(cache: $pool);
    }

    public function testRegisterIsIdempotentAndSubscribesToElementPropertySectionAndIblockEvents(): void
    {
        $this->assertFalse($this->invalidator->isRegistered());

        $this->invalidator->register();
        $this->invalidator->register();

        $this->assertTrue($this->invalidator->isRegistered());
        $events = EventManager::getInstance();
        $this->assertCount(11, $events->handlers);
        $this->assertSame([
            'OnAfterIBlockElementAdd',
            'OnAfterIBlockElementUpdate',
            'OnAfterIBlockElementDelete',
            'OnAfterIBlockElementSetPropertyValues',
            'OnAfterIBlockElementSetPropertyValuesEx',
            'OnAfterIBlockSectionAdd',
            'OnAfterIBlockSectionUpdate',
            'OnAfterIBlockSectionDelete',
            'OnAfterIBlockAdd',
            'OnAfterIBlockUpdate',
            'OnAfterIBlockDelete',
        ], array_column($events->handlers, 'event'));
        $this->assertSame(['iblock'], array_values(array_unique(array_column($events->handlers, 'module'))));
    }

    public function testElementAddUpdateDeleteEventsInvalidateTargetIblockOnly(): void
    {
        $this->invalidator->register();
        $events = EventManager::getInstance();
        $galleryLoads = 0;
        $otherLoads = 0;
        $read = function () use (&$galleryLoads, &$otherLoads): void {
            $this->cache->remember(namespace: 'gallery', key: 'item.42', ttl: 300, iblockIds: [10, 20], load: static function () use (&$galleryLoads): int {
                return ++$galleryLoads;
            });
            $this->cache->remember(namespace: 'gallery', key: 'stores', ttl: 300, iblockIds: [30], load: static function () use (&$otherLoads): int {
                return ++$otherLoads;
            });
        };

        $read();
        $read();
        $this->assertSame([1, 1], [$galleryLoads, $otherLoads]);

        # Offer update (iblock 20)
        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['ID' => 201, 'IBLOCK_ID' => 20, 'RESULT' => true]);
        $read();
        $this->assertSame([2, 1], [$galleryLoads, $otherLoads]);

        # Product add (iblock 10)
        $events->dispatch('iblock', 'OnAfterIBlockElementAdd', ['ID' => 105, 'IBLOCK_ID' => 10, 'RESULT' => 105]);
        $read();
        $this->assertSame([3, 1], [$galleryLoads, $otherLoads]);

        # Product delete (iblock 10, no RESULT key in Bitrix)
        $events->dispatch('iblock', 'OnAfterIBlockElementDelete', ['ID' => 105, 'IBLOCK_ID' => 10]);
        $read();
        $this->assertSame([4, 1], [$galleryLoads, $otherLoads]);

        # Element events rely on Bitrix core to clear native HTML tag cache.
        $this->assertSame([], CIBlock::$clearedTags);
    }

    public function testSkipsFailedResultAndInvalidIblockId(): void
    {
        $this->invalidator->register();
        $events = EventManager::getInstance();

        $loads = 0;
        $read = function () use (&$loads): int {
            return $this->cache->remember(namespace: 'gallery', key: 'item.42', ttl: 300, iblockIds: [10, 20], load: static function () use (&$loads): int {
                return ++$loads;
            });
        };

        $this->assertSame(1, $read());

        $events->dispatch('iblock', 'OnAfterIBlockElementAdd', ['IBLOCK_ID' => 10, 'RESULT' => false]);
        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_ID' => 20, 'RESULT' => false]);
        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_ID' => 10, 'RESULT' => 0]);
        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_ID' => 0, 'RESULT' => true]);
        $events->dispatch('iblock', 'OnAfterIBlockElementDelete', ['IBLOCK_ID' => -1]);
        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValues', 101, 0, [], false);
        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 101, 'bad', [], []);

        $this->assertSame(1, $read());
        $this->assertSame([], CIBlock::$clearedTags);
    }

    public function testPropertySettersInvalidateDataAndNativeHtmlTag(): void
    {
        $this->invalidator->register();
        $events = EventManager::getInstance();
        $galleryLoads = 0;
        $otherLoads = 0;
        $read = function () use (&$galleryLoads, &$otherLoads): void {
            $this->cache->remember(namespace: 'gallery', key: 'item.42', ttl: 300, iblockIds: [10, 20], load: static function () use (&$galleryLoads): int {
                return ++$galleryLoads;
            });
            $this->cache->remember(namespace: 'gallery', key: 'stores', ttl: 300, iblockIds: [30], load: static function () use (&$otherLoads): int {
                return ++$otherLoads;
            });
        };

        $read();
        $this->assertSame([1, 1], [$galleryLoads, $otherLoads]);

        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 201, 20, ['MORE_PHOTO' => []], []);
        $read();
        $this->assertSame([2, 1], [$galleryLoads, $otherLoads]);
        $this->assertSame([20], CIBlock::$clearedTags);

        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValues', 101, '10', ['MORE_PHOTO' => []], 'MORE_PHOTO');
        $read();
        $this->assertSame([3, 1], [$galleryLoads, $otherLoads]);
        $this->assertSame([20, 10], CIBlock::$clearedTags);
    }

    public function testRespectsDisableClearTagCacheAndSupportsExplicitFlush(): void
    {
        $this->invalidator->register();
        $events = EventManager::getInstance();

        $loads = 0;
        $read = function () use (&$loads): int {
            return $this->cache->remember(namespace: 'gallery', key: 'item.42', ttl: 300, iblockIds: [10, 20], load: static function () use (&$loads): int {
                return ++$loads;
            });
        };

        $this->assertSame(1, $read());

        CIBlock::disableClearTagCache();
        try {
            $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['ID' => 101, 'IBLOCK_ID' => 10, 'RESULT' => true]);
            $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 201, 20, ['MORE_PHOTO' => []], []);
            $events->dispatch('iblock', 'OnAfterIBlockSectionUpdate', ['ID' => 5, 'IBLOCK_ID' => 10, 'RESULT' => true]);
            $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => true]);
            $events->dispatch('iblock', 'OnAfterIBlockDelete', 20);
            $this->assertSame(1, $read());
            $this->assertSame([], CIBlock::$clearedTags);
        } finally {
            CIBlock::enableClearTagCache();
        }

        $this->assertTrue($this->invalidator->invalidateIblocks(10, 20, 20));
        $this->assertSame([10, 20], CIBlock::$clearedTags);
        $this->assertSame(2, $read());
    }

    public function testIblockDeleteInvalidatesAfterTheRowIsRemoved(): void
    {
        (new IblockCacheInvalidator(cache: $this->cache, iblockMetaTags: ['iblock_meta']))->register();
        $events = EventManager::getInstance();

        $table = new \ArrayObject(['catalog' => 10]);
        $map = fn (): mixed => $this->cache->remember(namespace: 'iblock.id', key: 'catalog', ttl: 86400, iblockIds: [], load: static fn (): ?int => $table['catalog'] ?? null, extraTags: ['iblock_meta'], cacheNull: false);
        $data = fn (): mixed => $this->cache->remember(namespace: 'gallery', key: 'item', ttl: 300, iblockIds: [10], load: static fn (): string => isset($table['catalog']) ? 'present' : 'gone');

        $this->assertSame(10, $map());
        $this->assertSame('present', $data());

        # The core order: OnIBlockDelete, then nested deletes and SQL DELETE, then OnAfterIBlockDelete.
        $events->dispatch('iblock', 'OnIBlockDelete', 10);
        $this->assertSame(10, $map());
        $this->assertSame('present', $data());
        unset($table['catalog']);
        $events->dispatch('iblock', 'OnAfterIBlockDelete', 10);

        $this->assertNull($map());
        $this->assertSame('gone', $data());
    }

    public function testRegisterHtmlTagsDeduplicatesAndValidates(): void
    {
        IblockCacheInvalidator::registerHtmlTags(10, 20, 10);
        $this->assertSame([10, 20], CIBlock::$registeredTags);

        $this->expectException(InvalidArgumentException::class);
        IblockCacheInvalidator::registerHtmlTags(10, 0);
    }

    public function testEventDefinitionsReflectOptionsAndContexts(): void
    {
        $all = (new IblockCacheInvalidator(cache: $this->cache))->eventDefinitions();

        # 3 element + 2 property + 3 section + 2 iblock + 1 iblock delete = 11
        $this->assertCount(11, $all);
        foreach ($all as $definition) {
            $this->assertSame(['public', 'admin', 'cli'], $definition['contexts']);
            $this->assertSame(100, $definition['sort']);
            $this->assertTrue($definition['compatible']);
            $this->assertIsCallable($definition['callback']);
        }

        $adminMinimal = (new IblockCacheInvalidator(
            cache: $this->cache,
            handleSections: false,
            handleIblocks: false,
            onlyAdminAndCli: true,
        ))->eventDefinitions();

        # 3 element + 2 property = 5
        $this->assertCount(5, $adminMinimal);
        foreach ($adminMinimal as $definition) {
            $this->assertSame('iblock', $definition['module']);
            $this->assertSame(['admin', 'cli'], $definition['contexts']);
        }

        # Invoke callback directly to verify it invalidates the bound TaggedCache.
        $loads = 0;
        $read = function () use (&$loads): int {
            return $this->cache->remember(namespace: 'gallery', key: 'item.7', ttl: 300, iblockIds: [10], load: static function () use (&$loads): int {
                return ++$loads;
            });
        };

        $this->assertSame(1, $read());
        ($adminMinimal[0]['callback'])(['ID' => 7, 'IBLOCK_ID' => 10, 'RESULT' => true]);
        $this->assertSame(2, $read());
    }
}
