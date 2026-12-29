<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Unit;

use Bitrix\Main\EventManager;
use CIBlock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Proand\Bitrix\Cache\Tests\Fixtures\BrokenLogger;
use Proand\Bitrix\Cache\Tests\Fixtures\ErrorLog;
use Proand\Bitrix\Cache\Tests\Fixtures\FailingPool;
use Proand\Bitrix\Cache\Tests\Fixtures\SpyLogger;
use LogicException;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixRuntimeStub.php';

final class InvalidationFailureTest extends TestCase
{
    private FailingPool $pool;
    private SpyLogger $spy;

    protected function setUp(): void
    {
        EventManager::reset();
        CIBlock::reset();
        $this->pool = new FailingPool(inner: new TagAwareAdapter(new ArrayAdapter()));
        $this->spy = new SpyLogger();
    }

    /**
     * @return iterable<string, array{'false'|'throw', string}>
     */
    public static function failures(): iterable
    {
        foreach (['OnAfterIBlockElementUpdate', 'OnAfterIBlockElementSetPropertyValuesEx', 'OnAfterIBlockSectionUpdate', 'OnAfterIBlockDelete'] as $event) {
            yield $event . ' returns false' => ['false', $event];
            yield $event . ' throws' => ['throw', $event];
        }
    }

    /**
     * @param 'false'|'throw' $mode
     */
    #[DataProvider('failures')]
    public function testStorageFailureGoesToOnErrorWithoutSuccessLog(string $mode, string $event): void
    {
        $this->pool->invalidateMode = $mode;
        $caught = [];
        $cache = new TaggedCache(cache: $this->pool, logger: $this->spy);
        (new IblockCacheInvalidator(
            cache: $cache,
            onError: static function (Throwable $error) use (&$caught): void {
                $caught[] = $error;
            },
            logger: $this->spy,
        ))->register();

        $this->dispatch(event: $event);

        $this->assertCount(1, $caught);
        $this->assertInstanceOf(RuntimeException::class, $caught[0]);
        $errors = $this->spy->at(level: 'error');
        $this->assertCount(1, $errors);
        $this->assertSame('Cache invalidation failed', $errors[0]['message']);
        $this->assertSame($caught[0]::class, $errors[0]['context']['exception_class']);
        $this->assertSame([], $this->spy->at(level: 'info'));
        $this->assertSame(['Registered iblock cache invalidator handlers'], array_column($this->spy->at(level: 'debug'), 'message'));
    }

    /**
     * @param 'false'|'throw' $mode
     */
    #[DataProvider('failures')]
    public function testStorageFailureDoesNotEscapeWithoutOnError(string $mode, string $event): void
    {
        $this->pool->invalidateMode = $mode;
        (new IblockCacheInvalidator(cache: $this->pool, logger: $this->spy))->register();

        $fallback = ErrorLog::capture(action: fn () => $this->dispatch(event: $event));

        $this->assertSame([], $fallback);
        $this->assertSame(['debug', 'error'], $this->spy->levels());
        $this->assertSame('Cache invalidation failed', $this->spy->records[1]['message']);
    }

    /**
     * @param 'false'|'throw' $mode
     */
    #[DataProvider('failures')]
    public function testStorageFailureReachesThePhpErrorLogWithoutAWorkingLogger(string $mode, string $event): void
    {
        $this->pool->invalidateMode = $mode;
        $this->pool->message = 'PII-ERROR mail@example.test';
        foreach ([null, new NullLogger(), new BrokenLogger()] as $logger) {
            EventManager::reset();
            (new IblockCacheInvalidator(cache: $this->pool, logger: $logger))->register();

            $fallback = ErrorLog::capture(action: fn () => $this->dispatch(event: $event));

            $this->assertCount(1, $fallback);
            $this->assertStringContainsString('proand/bitrix-cache: Cache invalidation failed', $fallback[0]);
            $this->assertStringContainsString('"event":"' . $event . '"', $fallback[0]);
            $this->assertStringContainsString('"level":"data"', $fallback[0]);
            $this->assertStringContainsString('"exception_class":"RuntimeException"', $fallback[0]);
            $this->assertStringNotContainsString('PII-', $fallback[0]);
        }
    }

    public function testRemainingLevelsRunWithoutOnErrorAndWithBrokenObservers(): void
    {
        $this->pool->invalidateMode = 'throw';
        $this->pool->failingTag = 'iblock_meta';
        $events = EventManager::getInstance();

        (new IblockCacheInvalidator(cache: $this->pool, iblockMetaTags: ['iblock_meta'], logger: $this->spy))->register();
        $this->spy->reset();
        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => true]);
        $this->assertSame(['error', 'info'], $this->spy->levels());
        $this->assertSame('meta', $this->spy->records[0]['context']['level']);

        EventManager::reset();
        $events = EventManager::getInstance();
        $observed = 0;
        (new IblockCacheInvalidator(
            cache: $this->pool,
            onError: static function (Throwable $error) use (&$observed): never {
                ++$observed;

                throw new LogicException('observer down');
            },
            iblockMetaTags: ['iblock_meta'],
            logger: $this->spy,
        ))->register();
        $this->spy->reset();
        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => true]);
        $this->assertSame(1, $observed);
        $this->assertSame(['error', 'error', 'info'], $this->spy->levels());
        $this->assertSame('Cache invalidation error observer failed', $this->spy->records[1]['message']);
        $this->assertSame(LogicException::class, $this->spy->records[1]['context']['exception_class']);

        EventManager::reset();
        $events = EventManager::getInstance();
        $this->pool->invalidateMode = 'ok';
        $cache = new TaggedCache(cache: $this->pool);
        $read = static fn (): mixed => $cache->remember(namespace: 'ns', key: 'k', ttl: 60, iblockIds: [10], load: static fn (): string => bin2hex(random_bytes(4)));
        $before = $read();
        (new IblockCacheInvalidator(cache: $this->pool, logger: new BrokenLogger()))->register();
        CIBlock::$failOnClear = true;
        $fallback = ErrorLog::capture(action: static fn () => $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 1, 10, [], []));
        $this->assertCount(1, $fallback);
        $this->assertStringContainsString('"level":"native"', $fallback[0]);
        $this->assertNotSame($before, $read());
    }

    public function testMalformedEventCallDoesNotEscapeTheHandler(): void
    {
        (new IblockCacheInvalidator(cache: $this->pool, logger: $this->spy))->register();
        $this->spy->reset();

        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValues', 1);

        $this->assertSame(['error'], $this->spy->levels());
        $this->assertSame('handler', $this->spy->records[0]['context']['level']);
    }

    public function testManualFlushAttemptsEveryLevelAndKeepsTheFirstException(): void
    {
        $cache = new TaggedCache(cache: $this->pool);
        $invalidator = new IblockCacheInvalidator(cache: $cache, iblockMetaTags: ['iblock_meta']);
        $loads = ['data' => 0, 'meta' => 0];
        $read = static function () use ($cache, &$loads): void {
            $cache->remember(namespace: 'data', key: 'k', ttl: 60, iblockIds: [10], load: static function () use (&$loads): int {
                return ++$loads['data'];
            });
            $cache->remember(namespace: 'meta', key: 'k', ttl: 60, iblockIds: [], load: static function () use (&$loads): int {
                return ++$loads['meta'];
            }, extraTags: ['iblock_meta']);
        };
        $read();

        # Native and data fail: metadata is still reset and the first exception is rethrown.
        CIBlock::$failOnClear = true;
        $this->pool->invalidateMode = 'throw';
        $this->pool->failingTag = 'iblock_id_10';
        try {
            $invalidator->invalidateIblocksAndMeta(10);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $error) {
            $this->assertSame('native cache down', $error->getMessage());
        }
        $read();
        $this->assertSame(['data' => 1, 'meta' => 2], $loads);

        # A refused data reset still resets metadata and reports false.
        CIBlock::$failOnClear = false;
        $this->pool->invalidateMode = 'false';
        $this->assertFalse($invalidator->invalidateIblocksAndMeta(10));
        $read();
        $this->assertSame(['data' => 1, 'meta' => 3], $loads);

        # Native failure does not skip the data level of the plain manual reset.
        $this->pool->invalidateMode = 'ok';
        CIBlock::$failOnClear = true;
        try {
            $invalidator->invalidateIblock(iblockId: 10);
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
            $read();
        }
        $this->assertSame(['data' => 2, 'meta' => 3], $loads);

        CIBlock::$failOnClear = false;
        $this->assertTrue($invalidator->invalidateIblocksAndMeta(10));
        $read();
        $this->assertSame(['data' => 3, 'meta' => 4], $loads);
        $this->assertTrue($invalidator->invalidateIblocksAndMeta());
        $read();
        $this->assertSame(['data' => 3, 'meta' => 5], $loads);
    }

    public function testClearReportsFalseAndPropagatesExceptions(): void
    {
        $cache = new TaggedCache(cache: $this->pool, logger: $this->spy);

        $this->pool->clearMode = 'false';
        $this->assertFalse($cache->clear());

        $this->pool->clearMode = 'throw';
        try {
            $cache->clear();
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
            $this->assertSame([], $this->spy->records);
        }
    }

    public function testManualMethodsStillReturnFalse(): void
    {
        $this->pool->invalidateMode = 'false';
        $this->pool->clearMode = 'false';
        $cache = new TaggedCache(cache: $this->pool, logger: $this->spy);
        $calls = 0;
        $invalidator = new IblockCacheInvalidator(
            cache: $cache,
            onError: static function (Throwable $error) use (&$calls): void {
                ++$calls;
            },
        );

        $this->assertFalse($cache->invalidateIblock(iblockId: 10));
        $this->assertFalse($cache->invalidateIblocks(10, 20));
        $this->assertFalse($cache->invalidateNamespace(namespace: 'catalog'));
        $this->assertFalse($cache->invalidateTags('promo'));
        $this->assertFalse($cache->clear());
        $this->assertFalse($invalidator->invalidateIblock(iblockId: 10));
        $this->assertFalse($invalidator->invalidateIblocks(10, 20));
        $this->assertSame(0, $calls);
        $this->assertSame([], $this->spy->records);
    }

    public function testPropertyEventReportsPartialFailureOfEitherLevel(): void
    {
        $caught = [];
        $onError = static function (Throwable $error) use (&$caught): void {
            $caught[] = $error::class;
        };
        (new IblockCacheInvalidator(cache: $this->pool, onError: $onError, logger: $this->spy))->register();
        $events = EventManager::getInstance();

        # Native level fails, data level still runs.
        CIBlock::$failOnClear = true;
        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 1, 10, [], []);
        $this->assertSame([RuntimeException::class], $caught);
        $this->assertSame('native', $this->spy->at(level: 'error')[0]['context']['level']);
        $this->assertSame(['Invalidated cache entries of iblock'], array_column($this->spy->at(level: 'info'), 'message'));

        # Data level fails after the native level succeeded.
        CIBlock::$failOnClear = false;
        $this->spy->reset();
        $this->pool->invalidateMode = 'false';
        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 1, 10, [], []);
        $this->assertCount(2, $caught);
        $this->assertSame([10], CIBlock::$clearedTags);
        $this->assertSame(['error'], $this->spy->levels());
        $this->assertSame('data', $this->spy->records[0]['context']['level']);
    }

    public function testIblockMetadataReportsPartialFailureOfEitherTagGroup(): void
    {
        $caught = [];
        (new IblockCacheInvalidator(
            cache: $this->pool,
            onError: static function (Throwable $error) use (&$caught): void {
                $caught[] = $error;
            },
            iblockMetaTags: ['iblock_meta'],
            logger: $this->spy,
        ))->register();
        $events = EventManager::getInstance();
        $this->pool->invalidateMode = 'false';

        $this->pool->failingTag = 'iblock_meta';
        $this->spy->reset();
        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => true]);
        $this->assertSame(['error', 'info'], $this->spy->levels());
        $this->assertSame('meta', $this->spy->records[0]['context']['level']);

        $this->pool->failingTag = 'iblock_id_10';
        $this->spy->reset();
        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => true]);
        $this->assertSame(['info', 'error'], $this->spy->levels());
        $this->assertSame('data', $this->spy->records[1]['context']['level']);
        $this->assertCount(2, $caught);
    }

    private function dispatch(string $event): void
    {
        $events = EventManager::getInstance();
        if ($event === 'OnAfterIBlockElementSetPropertyValuesEx') {
            $events->dispatch('iblock', $event, 1, 10, [], []);
        } elseif ($event === 'OnAfterIBlockDelete') {
            $events->dispatch('iblock', $event, 10);
        } else {
            $events->dispatch('iblock', $event, ['IBLOCK_ID' => 10, 'RESULT' => true]);
        }
    }
}
