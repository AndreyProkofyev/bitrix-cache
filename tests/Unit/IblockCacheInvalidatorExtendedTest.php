<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Unit;

use Bitrix\Main\EventManager;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Proand\Bitrix\Cache\Tests\Fixtures\ErrorLog;
use Proand\Bitrix\Cache\Tests\Fixtures\FailingPool;
use Proand\Bitrix\Cache\Tests\Fixtures\SpyLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixRuntimeStub.php';

final class IblockCacheInvalidatorExtendedTest extends TestCase
{
    private TagAwareCacheInterface $pool;
    private TaggedCache $cache;

    protected function setUp(): void
    {
        EventManager::reset();
        \CIBlock::reset();

        $this->pool = new TagAwareAdapter(new ArrayAdapter());
        $this->cache = new TaggedCache(cache: $this->pool);
    }

    /**
     * @param list<int> $iblockIds
     * @param list<string> $extraTags
     */
    private function loads(int &$loads, array $iblockIds, array $extraTags = []): int
    {
        return $this->cache->remember(namespace: 'gallery', key: 'k' . implode('-', $extraTags), ttl: 300, iblockIds: $iblockIds, load: static function () use (&$loads): int {
            return ++$loads;
        }, extraTags: $extraTags);
    }

    public function testSectionEventsInvalidateTargetIblockOnly(): void
    {
        (new IblockCacheInvalidator(cache: $this->pool))->register();
        $events = EventManager::getInstance();
        $target = 0;
        $other = 0;
        $read = function () use (&$target, &$other): void {
            $this->loads(loads: $target, iblockIds: [10]);
            $this->loads(loads: $other, iblockIds: [30]);
        };

        $read();
        $events->dispatch('iblock', 'OnAfterIBlockSectionAdd', ['ID' => 5, 'IBLOCK_ID' => '10', 'RESULT' => 5]);
        $read();
        $this->assertSame([2, 1], [$target, $other]);

        $events->dispatch('iblock', 'OnAfterIBlockSectionUpdate', ['ID' => 5, 'IBLOCK_ID' => 10, 'RESULT' => true]);
        $read();
        $this->assertSame([3, 1], [$target, $other]);

        # Section delete passes the deleted section row.
        $events->dispatch('iblock', 'OnAfterIBlockSectionDelete', ['ID' => 5, 'IBLOCK_ID' => 10]);
        $read();
        $this->assertSame([4, 1], [$target, $other]);

        $events->dispatch('iblock', 'OnAfterIBlockSectionUpdate', ['ID' => 5, 'IBLOCK_ID' => 10, 'RESULT' => false]);
        $events->dispatch('iblock', 'OnAfterIBlockSectionAdd', ['ID' => 5, 'RESULT' => 5]);
        $read();
        $this->assertSame([4, 1], [$target, $other]);
    }

    public function testIblockChangeAndDeleteInvalidateIblockAndMetaTags(): void
    {
        (new IblockCacheInvalidator(cache: $this->pool, iblockMetaTags: ['iblock_meta']))->register();
        $events = EventManager::getInstance();
        $data = 0;
        $meta = 0;
        $other = 0;
        $read = function () use (&$data, &$meta, &$other): void {
            $this->loads(loads: $data, iblockIds: [10]);
            $this->loads(loads: $meta, iblockIds: [], extraTags: ['iblock_meta']);
            $this->loads(loads: $other, iblockIds: [30]);
        };

        $read();
        $read();
        $this->assertSame([1, 1, 1], [$data, $meta, $other]);

        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => true]);
        $read();
        $this->assertSame([2, 2, 1], [$data, $meta, $other]);

        # Iblock add: ID may be absent, RESULT holds the new iblock ID.
        $events->dispatch('iblock', 'OnAfterIBlockAdd', ['RESULT' => 10]);
        $read();
        $this->assertSame([3, 3, 1], [$data, $meta, $other]);

        $events->dispatch('iblock', 'OnAfterIBlockDelete', '10');
        $read();
        $this->assertSame([4, 4, 1], [$data, $meta, $other]);

        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => false]);
        $read();
        $this->assertSame([4, 4, 1], [$data, $meta, $other]);
    }

    public function testOnlyIblockEventsAreSubscribedAndThePoolIsClearedExplicitly(): void
    {
        (new IblockCacheInvalidator(cache: $this->pool))->register();
        $loads = 0;
        $this->loads(loads: $loads, iblockIds: [10]);
        $handlers = EventManager::getInstance()->handlers;
        $this->assertSame(['iblock'], array_values(array_unique(array_column($handlers, 'module'))));

        # The filesystem pool under bitrix/cache is removed together with that directory; other pools need clear().
        $this->assertTrue($this->cache->clear());
        $this->loads(loads: $loads, iblockIds: [10]);
        $this->assertSame(2, $loads);
    }

    public function testOptOutOfSectionsAndIblocksKeepsLegacySubscriptions(): void
    {
        (new IblockCacheInvalidator(cache: $this->pool, handleSections: false, handleIblocks: false))->register();
        $this->assertCount(5, EventManager::getInstance()->handlers);
    }

    public function testOnErrorReceivesInvalidationFailures(): void
    {
        $failing = new FailingPool(inner: $this->pool);
        $failing->invalidateMode = 'throw';

        $errors = [];
        $invalidator = new IblockCacheInvalidator(
            cache: $failing,
            onError: static function (Throwable $e) use (&$errors): void {
                $errors[] = $e->getMessage();
            },
            iblockMetaTags: ['iblock_meta'],
            logger: new SpyLogger(),
        );
        $invalidator->register();
        $events = EventManager::getInstance();

        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['ID' => 1, 'IBLOCK_ID' => 10, 'RESULT' => true]);
        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 1, 10, [], []);
        $events->dispatch('iblock', 'OnAfterIBlockSectionUpdate', ['ID' => 5, 'IBLOCK_ID' => 10, 'RESULT' => true]);
        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => true]);
        $events->dispatch('iblock', 'OnAfterIBlockDelete', 10);

        $this->assertSame(array_fill(0, 7, 'storage down'), $errors);
    }

    public function testWithoutObserversFailuresGoToThePhpErrorLog(): void
    {
        $failing = new FailingPool(inner: $this->pool);
        $failing->invalidateMode = 'throw';
        (new IblockCacheInvalidator(cache: $failing))->register();

        $fallback = ErrorLog::capture(action: static fn () => EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockSectionUpdate', ['ID' => 5, 'IBLOCK_ID' => 10, 'RESULT' => true]));
        $this->assertCount(1, $fallback);
        $this->assertStringContainsString('OnAfterIBlockSectionUpdate', $fallback[0]);
    }

    public function testImportResetsTheCacheOnlyAfterCommit(): void
    {
        $failing = new FailingPool(inner: $this->pool);
        $cache = new TaggedCache(cache: $failing);
        $invalidator = new IblockCacheInvalidator(cache: $cache, iblockMetaTags: ['iblock_meta']);
        $loads = 0;
        $load = static function () use (&$loads): int {
            return ++$loads;
        };
        $read = static fn (): mixed => $cache->remember(namespace: 'iblock.id', key: 'catalog', ttl: 60, iblockIds: [10], load: $load, extraTags: ['iblock_meta']);
        $read();

        # The flow of the README import example with an in-memory transaction.
        $journal = [];
        $run = static function (\Closure $import) use ($invalidator, &$journal): void {
            \CIBlock::disableClearTagCache();
            try {
                $import();
                $journal[] = 'commit';
            } catch (Throwable $error) {
                $journal[] = 'rollback';

                throw $error;
            } finally {
                \CIBlock::enableClearTagCache();
            }

            if (!$invalidator->invalidateIblocksAndMeta(10)) {
                throw new RuntimeException('flush failed');
            }
        };

        $failure = new RuntimeException('import failed');
        try {
            $run(static function () use ($failure): never {
                throw $failure;
            });
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $error) {
            $this->assertSame($failure, $error);
        }
        $this->assertSame(['rollback'], $journal);
        $this->assertTrue(\CIBlock::isEnabledClearTagCache());
        $this->assertSame([], \CIBlock::$clearedTags);
        $this->assertSame(1, $read());

        $run(static function (): void {
        });
        $this->assertSame(['rollback', 'commit'], $journal);
        $this->assertSame([10], \CIBlock::$clearedTags);
        $this->assertSame(2, $read());

        $failing->invalidateMode = 'false';
        $failing->failingTag = 'iblock_id_10';
        try {
            $run(static function (): void {
            });
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $error) {
            $this->assertSame('flush failed', $error->getMessage());
        }
        $this->assertSame(3, $read(), 'Metadata is reset although the data reset was refused.');
    }

    public function testMissingResultIsAcceptedOnlyForDelete(): void
    {
        $spy = new SpyLogger();
        (new IblockCacheInvalidator(cache: $this->cache, iblockMetaTags: ['iblock_meta'], logger: $spy))->register();
        $events = EventManager::getInstance();
        $loads = 0;
        $this->loads(loads: $loads, iblockIds: [10]);
        $spy->reset();

        foreach (['OnAfterIBlockElementAdd', 'OnAfterIBlockElementUpdate', 'OnAfterIBlockSectionAdd', 'OnAfterIBlockSectionUpdate'] as $event) {
            $events->dispatch('iblock', $event, ['IBLOCK_ID' => 10]);
        }
        foreach (['OnAfterIBlockAdd', 'OnAfterIBlockUpdate'] as $event) {
            $events->dispatch('iblock', $event, ['ID' => 10]);
        }
        $this->assertSame(1, $this->loads(loads: $loads, iblockIds: [10]));
        $this->assertSame(array_fill(0, 6, 'Skipped cache invalidation because the iblock operation failed'), array_column($spy->records, 'message'));

        $events->dispatch('iblock', 'OnAfterIBlockElementDelete', ['IBLOCK_ID' => 10]);
        $this->assertSame(2, $this->loads(loads: $loads, iblockIds: [10]));
        $events->dispatch('iblock', 'OnAfterIBlockSectionDelete', ['IBLOCK_ID' => 10]);
        $this->assertSame(3, $this->loads(loads: $loads, iblockIds: [10]));
    }

    public function testImportThatRenamesIblockCodeNeedsTheMetaResetAfterCommit(): void
    {
        $invalidator = new IblockCacheInvalidator(cache: $this->cache, iblockMetaTags: ['iblock_meta']);
        $invalidator->register();
        $table = new \ArrayObject(['catalog' => 10]);
        $read = fn (): mixed => $this->cache->remember(namespace: 'iblock.id', key: 'catalog', ttl: 86400, iblockIds: [], load: static fn (): ?int => $table['catalog'] ?? null, extraTags: ['iblock_meta'], cacheNull: false);
        $this->assertSame(10, $read());

        \CIBlock::disableClearTagCache();
        try {
            unset($table['catalog']);
            $table['goods'] = 10;
            EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => true]);
        } finally {
            \CIBlock::enableClearTagCache();
        }
        $this->assertTrue(\CIBlock::isEnabledClearTagCache());

        $this->assertTrue($invalidator->invalidateIblocks(10));
        $this->assertSame(10, $read(), 'An iblock reset alone keeps the metadata map.');
        $this->assertTrue($this->cache->invalidateTags('iblock_meta'));
        $this->assertNull($read());
    }

    public function testWriteFromPublicContextIsInvalidatedByDefault(): void
    {
        (new IblockCacheInvalidator(cache: $this->cache, onlyAdminAndCli: false, contextMatcher: static fn (): bool => false))->register();
        $loads = 0;
        $this->loads(loads: $loads, iblockIds: [10]);
        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementAdd', ['IBLOCK_ID' => '10', 'RESULT' => '55']);
        $this->assertSame(2, $this->loads(loads: $loads, iblockIds: [10]));
    }

    public function testRejectsMalformedResultsAndIds(): void
    {
        (new IblockCacheInvalidator(cache: $this->cache))->register();
        $events = EventManager::getInstance();
        $loads = 0;
        $this->loads(loads: $loads, iblockIds: [1, 10, 100]);

        foreach (['0', '', null, -1, 'yes', [], 1.5] as $result) {
            $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_ID' => 10, 'RESULT' => $result]);
        }
        foreach (['1.7', '1e2', ' 10', '010', 1.5, true, '99999999999999999999'] as $id) {
            $events->dispatch('iblock', 'OnAfterIBlockSectionUpdate', ['IBLOCK_ID' => $id, 'RESULT' => true]);
            $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValues', 5, $id);
        }
        $events->dispatch('iblock', 'OnAfterIBlockElementDelete', 'broken');
        $events->dispatch('iblock', 'OnAfterIBlockUpdate', 'broken');

        $this->assertSame(1, $this->loads(loads: $loads, iblockIds: [1, 10, 100]));
        $this->assertSame([], \CIBlock::$clearedTags);
    }

    public function testOnlyAdminAndCliDefaultsToRegisteringInEveryContext(): void
    {
        $publicHit = static fn (): bool => false;

        (new IblockCacheInvalidator(cache: $this->pool, contextMatcher: $publicHit))->register();

        $this->assertCount(11, EventManager::getInstance()->handlers);
    }

    public function testOnlyAdminAndCliSkipsPublicHits(): void
    {
        $invalidator = new IblockCacheInvalidator(
            cache: $this->pool,
            onlyAdminAndCli: true,
            contextMatcher: static fn (): bool => false,
        );
        $invalidator->register();

        $this->assertFalse($invalidator->isRegistered());
        $this->assertSame([], EventManager::getInstance()->handlers);

        $loads = 0;
        $this->assertSame(1, $this->loads(loads: $loads, iblockIds: [10]));
        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['ID' => 1, 'IBLOCK_ID' => 10, 'RESULT' => true]);
        $this->assertSame(1, $this->loads(loads: $loads, iblockIds: [10]));
    }

    public function testOnlyAdminAndCliRegistersWhenContextMatcherAllowsAdminOrCli(): void
    {
        $invalidator = new IblockCacheInvalidator(
            cache: $this->pool,
            onlyAdminAndCli: true,
            contextMatcher: static fn (): bool => true,
        );
        $invalidator->register();
        $invalidator->register();

        $this->assertTrue($invalidator->isRegistered());
        $this->assertCount(11, EventManager::getInstance()->handlers);
    }

    public function testOnlyAdminAndCliRegistersInCliWithoutMatcher(): void
    {
        $this->assertSame('cli', PHP_SAPI);

        $invalidator = new IblockCacheInvalidator(cache: $this->pool, onlyAdminAndCli: true);
        $invalidator->register();

        $this->assertTrue($invalidator->isRegistered());
        $this->assertCount(11, EventManager::getInstance()->handlers);
    }
}
