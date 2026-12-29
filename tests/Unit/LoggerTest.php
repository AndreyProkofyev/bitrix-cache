<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Unit;

use Bitrix\Main\EventManager;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Proand\Bitrix\Cache\Tests\Fixtures\FailingPool;
use Proand\Bitrix\Cache\Tests\Fixtures\SpyLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixRuntimeStub.php';

final class LoggerTest extends TestCase
{
    private TagAwareCacheInterface $pool;

    protected function setUp(): void
    {
        EventManager::reset();
        \CIBlock::reset();
        $this->pool = new TagAwareAdapter(new ArrayAdapter());
    }

    private static function loggerOf(object $object): object
    {
        $adapter = (new \ReflectionProperty($object, 'logger'))->getValue($object);

        return (new \ReflectionProperty($adapter, 'logger'))->getValue($adapter);
    }

    public function testNullLoggerIsUsedByDefault(): void
    {
        $this->assertInstanceOf(NullLogger::class, self::loggerOf(object: new TaggedCache(cache: $this->pool)));
        $this->assertInstanceOf(NullLogger::class, self::loggerOf(object: new IblockCacheInvalidator(cache: $this->pool)));

        $spy = new SpyLogger();
        $this->assertSame($spy, self::loggerOf(object: new TaggedCache(cache: $this->pool, logger: $spy)));
        $this->assertSame($spy, self::loggerOf(object: new IblockCacheInvalidator(cache: $this->pool, logger: $spy)));
    }

    public function testRememberLogsHitMissAndSkippedNullWithoutValues(): void
    {
        $spy = new SpyLogger();
        $cache = new TaggedCache(cache: $this->pool, logger: $spy);

        $cache->remember(namespace: 'catalog.card', key: 'gallery.secret', ttl: 300, iblockIds: [20, 10], load: static fn (): string => 'SECRET-CACHED-VALUE', extraTags: ['promo']);
        $cache->remember(namespace: 'catalog.card', key: 'gallery.secret', ttl: 300, iblockIds: [20, 10], load: static fn (): string => 'SECRET-CACHED-VALUE', extraTags: ['promo']);
        $this->assertNull($cache->remember(namespace: 'iblock.id', key: 'missing', ttl: 60, iblockIds: [], load: static fn (): mixed => null, extraTags: ['iblock_meta'], cacheNull: false));

        $debug = $spy->at(level: 'debug');
        $this->assertSame(['Cache miss', 'Cache hit', 'Cache miss', 'Null result not cached because cacheNull is false'], array_column($debug, 'message'));
        $context = $debug[0]['context'];
        $this->assertSame(['entry', 'namespace', 'iblock_ids', 'extra_tags_count', 'ttl'], array_keys($context));
        $this->assertSame([20, 10], $context['iblock_ids']);
        $this->assertSame(1, $context['extra_tags_count']);
        $this->assertSame(300, $context['ttl']);
        $this->assertSame($context, $debug[1]['context']);
        $this->assertSame(['debug', 'debug', 'debug', 'debug'], $spy->levels());
        $this->assertStringNotContainsString('SECRET-CACHED-VALUE', $spy->dump());
    }

    public function testInvalidationMethodsLogInfoWithResult(): void
    {
        $spy = new SpyLogger();
        $cache = new TaggedCache(cache: $this->pool, logger: $spy);

        $cache->invalidateIblock(iblockId: 10);
        $cache->invalidateIblocks(20, 10);
        $cache->invalidateNamespace(namespace: 'catalog.card');
        $cache->invalidateTags(' promo ', '');
        $cache->clear();

        $info = $spy->at(level: 'info');
        $this->assertCount(5, $info);
        $this->assertSame(['info', 'info', 'info', 'info', 'info'], $spy->levels());
        $this->assertSame(['iblock_ids' => [10], 'result' => true], $info[0]['context']);
        $this->assertSame(['iblock_ids' => [20, 10], 'result' => true], $info[1]['context']);
        $this->assertSame(['namespace' => substr(TaggedCache::namespaceTag(namespace: 'catalog.card'), 0, 19), 'result' => true], $info[2]['context']);
        $this->assertSame(['tags_count' => 1, 'result' => true], $info[3]['context']);
        $this->assertSame(['result' => true], $info[4]['context']);
    }

    public function testRegisterLogsRegistrationAndPublicSkip(): void
    {
        $spy = new SpyLogger();
        $invalidator = new IblockCacheInvalidator(cache: $this->pool, logger: $spy);
        $invalidator->register();
        $invalidator->register();

        $this->assertCount(1, $spy->records);
        $this->assertSame('debug', $spy->records[0]['level']);
        $this->assertSame(11, $spy->records[0]['context']['handlers']);

        $skipSpy = new SpyLogger();
        $skipped = new IblockCacheInvalidator(
            cache: $this->pool,
            onlyAdminAndCli: true,
            contextMatcher: static fn (): bool => false,
            logger: $skipSpy,
        );
        $skipped->register();

        $this->assertFalse($skipped->isRegistered());
        $this->assertSame(['debug'], $skipSpy->levels());
        $this->assertStringContainsString('public hit', $skipSpy->records[0]['message']);
    }

    public function testIblockEventsLogInfoWarningAndDebugWithoutRawFields(): void
    {
        $spy = new SpyLogger();
        (new IblockCacheInvalidator(cache: $this->pool, iblockMetaTags: ['iblock_meta'], logger: $spy))->register();
        $events = EventManager::getInstance();
        $spy->reset();

        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['ID' => 5, 'IBLOCK_ID' => 10, 'NAME' => 'SECRET-FIELD', 'RESULT' => true]);
        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 5, 10, ['SECRET-PROPERTY' => 'SECRET-VALUE'], []);
        $events->dispatch('iblock', 'OnAfterIBlockSectionUpdate', ['ID' => 3, 'IBLOCK_ID' => 20, 'NAME' => 'SECRET-SECTION', 'RESULT' => true]);
        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 20, 'NAME' => 'SECRET-IBLOCK', 'RESULT' => true]);
        $events->dispatch('iblock', 'OnAfterIBlockDelete', 20);

        # The invalidator logs the successful event trigger at debug; the pool operation itself is logged at info by TaggedCache.
        $triggered = array_values(array_filter(
            $spy->at(level: 'debug'),
            static fn (array $r): bool => $r['message'] === 'Invalidated cache after iblock event',
        ));
        $this->assertSame(['OnAfterIBlockElementUpdate', 'OnAfterIBlockElementSetPropertyValuesEx', 'OnAfterIBlockSectionUpdate', 'OnAfterIBlockUpdate', 'OnAfterIBlockDelete'], array_map(static fn (array $r): string => (string) $r['context']['event'], $triggered));
        $this->assertSame(['event' => 'OnAfterIBlockElementUpdate', 'iblock_id' => 10, 'tags_count' => 1], $triggered[0]['context']);
        $this->assertSame(2, $triggered[3]['context']['tags_count']);
        $this->assertSame('debug', $spy->records[count($spy->records) - 1]['level']);

        $spy->reset();
        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['ID' => 5, 'NAME' => 'SECRET-FIELD', 'RESULT' => true]);
        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValues', 5, 0);
        $events->dispatch('iblock', 'OnAfterIBlockSectionAdd', ['ID' => 3, 'IBLOCK_ID' => 'abc', 'RESULT' => 3]);
        $events->dispatch('iblock', 'OnAfterIBlockDelete', null);
        # Deleting an unknown iblock ID still drops iblockMetaTags, as before: info from TaggedCache, debug from the invalidator.
        $this->assertSame(['warning', 'warning', 'warning', 'warning', 'info', 'debug'], $spy->levels());

        $spy->reset();
        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_ID' => 10, 'RESULT' => false]);
        $events->dispatch('iblock', 'OnAfterIBlockSectionUpdate', ['IBLOCK_ID' => 10, 'RESULT' => false]);
        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => false]);
        \CIBlock::disableClearTagCache();
        $events->dispatch('iblock', 'OnAfterIBlockElementAdd', ['IBLOCK_ID' => 10, 'RESULT' => 5]);
        $events->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 5, 10);
        \CIBlock::enableClearTagCache();
        $this->assertSame(['debug', 'debug', 'debug', 'debug', 'debug'], $spy->levels());

        $this->assertStringNotContainsString('SECRET-', $spy->dump());
    }

    public function testSharedLoggerGetsOneInfoFromTaggedCacheAndOneDebugFromInvalidatorPerEvent(): void
    {
        $spy = new SpyLogger();
        $cache = new TaggedCache(cache: $this->pool, logger: $spy);
        (new IblockCacheInvalidator(cache: $cache, iblockMetaTags: ['iblock_meta'], logger: $spy))->register();
        $events = EventManager::getInstance();
        $spy->reset();

        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['ID' => 5, 'IBLOCK_ID' => 10, 'RESULT' => true]);

        $this->assertSame(['info', 'debug'], $spy->levels());
        $this->assertSame('Invalidated cache entries of iblock', $spy->records[0]['message']);
        $this->assertSame(['iblock_ids' => [10], 'result' => true], $spy->records[0]['context']);
        $this->assertSame('Invalidated cache after iblock event', $spy->records[1]['message']);
        $this->assertSame(['event' => 'OnAfterIBlockElementUpdate', 'iblock_id' => 10, 'tags_count' => 1], $spy->records[1]['context']);
    }

    public function testLogKeepsNoSensitiveMarkers(): void
    {
        $spy = new SpyLogger();
        $pool = new FailingPool(inner: $this->pool);
        $pool->message = 'PII-ERROR mail@example.test';
        $cache = new TaggedCache(cache: $pool, logger: $spy, bypassOnError: true);
        (new IblockCacheInvalidator(
            cache: $cache,
            onError: static function (Throwable $error): void {
            },
            iblockMetaTags: ['PII-META'],
            logger: $spy,
        ))->register();

        $read = static fn (): mixed => $cache->remember(namespace: 'PII-NAMESPACE', key: 'PII-KEY?email=mail@example.test', ttl: 60, iblockIds: [10], load: static fn (): string => 'PII-VALUE', extraTags: ['PII-TAG']);
        $read();
        $read();
        $cache->invalidateNamespace(namespace: 'PII-NAMESPACE');
        $cache->invalidateTags('PII-TAG');
        $events = EventManager::getInstance();
        $events->dispatch('iblock', 'OnAfterIBlockUpdate', ['ID' => 10, 'RESULT' => true, 'NAME' => 'PII-FIELD']);
        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_ID' => 'PII-FIELD', 'RESULT' => true]);
        $pool->invalidateMode = 'throw';
        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_ID' => 10, 'RESULT' => true]);
        $pool->getMode = 'before';
        $read();

        $this->assertNotEmpty($spy->at(level: 'error'));
        $this->assertCount(2, $spy->at(level: 'warning'));
        $this->assertStringNotContainsString('PII-', $spy->dump());
        $this->assertStringNotContainsString('example.test', $spy->dump());
    }

    public function testInvalidationFailureIsLoggedAsErrorAndPassedToOnError(): void
    {
        $failing = new FailingPool(inner: $this->pool);
        $failing->invalidateMode = 'throw';

        $spy = new SpyLogger();
        (new IblockCacheInvalidator(cache: $failing, logger: $spy))->register();
        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_ID' => 10, 'RESULT' => true]);
        $errors = $spy->at(level: 'error');
        $this->assertCount(1, $errors);
        $this->assertSame('OnAfterIBlockElementUpdate', $errors[0]['context']['event']);
        $this->assertSame(10, $errors[0]['context']['iblock_id']);
        $this->assertSame(RuntimeException::class, $errors[0]['context']['exception_class']);
        $this->assertSame([], $spy->at(level: 'info'));

        EventManager::reset();
        $spy2 = new SpyLogger();
        $caught = [];
        (new IblockCacheInvalidator(
            cache: $failing,
            onError: static function (Throwable $e) use (&$caught): void {
                $caught[] = $e->getMessage();
            },
            iblockMetaTags: ['iblock_meta'],
            logger: $spy2,
        ))->register();
        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', 1, 10);
        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockDelete', null);

        $this->assertSame(['storage down', 'storage down'], $caught);
        $this->assertSame(['debug', 'error', 'warning', 'error'], $spy2->levels());
        $errors2 = $spy2->at(level: 'error');
        $this->assertNull($errors2[1]['context']['iblock_id']);
        $this->assertSame('OnAfterIBlockDelete', $errors2[1]['context']['event']);
    }
}

