<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Integration;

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
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixRuntimeStub.php';

/**
 * Runs the invalidator through proand/bitrix-events when that package is available.
 * Set BITRIX_EVENTS_PATH to its checkout; by default the sibling directory ../bitrix-events is used.
 */
final class BitrixEventsIntegrationTest extends TestCase
{
    private const string REGISTRAR = 'Proand\\Bitrix\\Events\\EventRegistrar';

    private FailingPool $pool;
    private SpyLogger $spy;

    protected function setUp(): void
    {
        if (!class_exists(self::REGISTRAR)) {
            $configured = getenv('BITRIX_EVENTS_PATH');
            $path = $configured === false || $configured === '' ? dirname(__DIR__, 3) . '/bitrix-events' : $configured;
            $source = rtrim($path, '/') . '/src/';
            if (!is_file($source . 'EventRegistrar.php')) {
                if ($configured !== false && $configured !== '') {
                    self::fail('BITRIX_EVENTS_PATH does not point to proand/bitrix-events.');
                }
                self::markTestSkipped('proand/bitrix-events is not available.');
            }

            spl_autoload_register(static function (string $class) use ($source): void {
                $prefix = 'Proand\\Bitrix\\Events\\';
                if (str_starts_with($class, $prefix)) {
                    $file = $source . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                    if (is_file($file)) {
                        require_once $file;
                    }
                }
            });
        }

        EventManager::reset();
        CIBlock::reset();
        $this->pool = new FailingPool(inner: new TagAwareAdapter(new ArrayAdapter()));
        $this->spy = new SpyLogger();
    }

    /**
     * @return iterable<string, array{'false'|'throw', string, string, string}>
     */
    public static function failures(): iterable
    {
        $cases = [
            ['OnAfterIBlockElementUpdate', 'data', 'iblock_id_10'],
            ['OnAfterIBlockElementSetPropertyValuesEx', 'native', ''],
            ['OnAfterIBlockElementSetPropertyValuesEx', 'data', 'iblock_id_10'],
            ['OnAfterIBlockUpdate', 'meta', 'iblock_meta'],
            ['OnAfterIBlockUpdate', 'data', 'iblock_id_10'],
        ];
        foreach ($cases as [$event, $level, $tag]) {
            yield $event . ' ' . $level . ' throws' => ['throw', $event, $level, $tag];
            if ($level !== 'native') {
                yield $event . ' ' . $level . ' returns false' => ['false', $event, $level, $tag];
            }
        }
    }

    public function testRegistrarDeliversSuccessfulInvalidation(): void
    {
        $cache = new TaggedCache(cache: $this->pool, logger: $this->spy);
        $loads = 0;
        $load = static function () use (&$loads): int {
            return ++$loads;
        };
        $read = static fn (): mixed => $cache->remember(namespace: 'ns', key: 'k', ttl: 60, iblockIds: [10], load: $load);
        $read();
        $this->boot(invalidator: new IblockCacheInvalidator(cache: $cache, logger: $this->spy), logger: $this->spy);
        $this->assertCount(11, EventManager::getInstance()->handlers);

        $this->dispatch(event: 'OnAfterIBlockElementUpdate');
        $this->assertSame(2, $read());
        $this->assertSame([], $this->spy->at(level: 'error'));
    }

    /**
     * @param 'false'|'throw' $mode
     */
    #[DataProvider('failures')]
    public function testFailureIsLoggedOnceAndTheSaveContinues(string $mode, string $event, string $level, string $tag): void
    {
        $cache = new TaggedCache(cache: $this->pool, logger: $this->spy);
        $this->boot(invalidator: new IblockCacheInvalidator(cache: $cache, iblockMetaTags: ['iblock_meta'], logger: $this->spy), logger: $this->spy);
        $this->breakLevel(mode: $mode, level: $level, tag: $tag);
        $this->spy->reset();

        $fallback = ErrorLog::capture(action: fn () => $this->dispatch(event: $event));

        $this->assertSame([], $fallback);
        $errors = $this->spy->at(level: 'error');
        $this->assertCount(1, $errors);
        $this->assertSame('Cache invalidation failed', $errors[0]['message']);
        $this->assertSame($level, $errors[0]['context']['level']);
        $this->assertNotContains('Invalidated cache after iblock event', array_column($this->spy->records, 'message'));

        $succeeded = array_column($this->spy->at(level: 'info'), 'message');
        $expected = match (true) {
            $event === 'OnAfterIBlockUpdate' && $level === 'meta' => ['Invalidated cache entries of iblock'],
            $event === 'OnAfterIBlockUpdate' => ['Invalidated cache tags'],
            $level === 'native' => ['Invalidated cache entries of iblock'],
            default => [],
        };
        $this->assertSame($expected, $succeeded);
        if ($event === 'OnAfterIBlockElementSetPropertyValuesEx' && $level === 'data') {
            $this->assertSame([10], CIBlock::$clearedTags);
        }
    }

    public function testFailureIsLoggedOnceWhenOnlyTheRegistrarHasALogger(): void
    {
        $this->boot(invalidator: new IblockCacheInvalidator(cache: $this->pool), logger: $this->spy);
        $this->breakLevel(mode: 'throw', level: 'data', tag: 'iblock_id_10');
        $this->spy->reset();

        $fallback = ErrorLog::capture(action: fn () => $this->dispatch(event: 'OnAfterIBlockElementUpdate'));

        $this->assertCount(1, $fallback);
        $this->assertSame([], $this->spy->at(level: 'error'));
    }

    public function testBrokenSharedLoggerFallsBackOnce(): void
    {
        $logger = new BrokenLogger();
        $this->boot(invalidator: new IblockCacheInvalidator(cache: $this->pool, iblockMetaTags: ['iblock_meta'], logger: $logger), logger: $logger);
        $this->breakLevel(mode: 'false', level: 'meta', tag: 'iblock_meta');

        $fallback = ErrorLog::capture(action: fn () => $this->dispatch(event: 'OnAfterIBlockUpdate'));

        $this->assertCount(1, $fallback);
        $this->assertStringContainsString('"level":"meta"', $fallback[0]);
    }

    public function testRegistrarObserverIsNotCalledForInvalidationFailures(): void
    {
        $observed = 0;
        $this->boot(
            invalidator: new IblockCacheInvalidator(cache: $this->pool, logger: $this->spy),
            logger: $this->spy,
            onError: static function (Throwable $error, string $module, string $event) use (&$observed): void {
                ++$observed;
            },
        );
        $this->breakLevel(mode: 'throw', level: 'data', tag: 'iblock_id_10');

        $this->dispatch(event: 'OnAfterIBlockElementUpdate');

        $this->assertSame(0, $observed);
        $this->assertCount(1, $this->spy->at(level: 'error'));
    }

    /**
     * @param 'false'|'throw' $mode
     */
    private function breakLevel(string $mode, string $level, string $tag): void
    {
        if ($level === 'native') {
            CIBlock::$failOnClear = true;

            return;
        }
        $this->pool->invalidateMode = $mode;
        $this->pool->failingTag = $tag;
    }

    /**
     * @param (\Closure(Throwable, string, string): void)|null $onError
     */
    private function boot(IblockCacheInvalidator $invalidator, LoggerInterface $logger, ?\Closure $onError = null): void
    {
        $registrar = self::REGISTRAR;
        if (!class_exists($registrar)) {
            self::fail('EventRegistrar is not loaded.');
        }
        (new \ReflectionMethod($registrar, 'boot'))->invokeArgs(null, [
            'manifestPath' => '',
            'extraDefinitions' => $invalidator->eventDefinitions(),
            'onError' => $onError,
            'logger' => $logger,
        ]);
    }

    private function dispatch(string $event): void
    {
        $events = EventManager::getInstance();
        match ($event) {
            'OnAfterIBlockElementSetPropertyValuesEx' => $events->dispatch('iblock', $event, 1, 10, [], []),
            'OnAfterIBlockUpdate' => $events->dispatch('iblock', $event, ['ID' => 10, 'RESULT' => true]),
            default => $events->dispatch('iblock', $event, ['IBLOCK_ID' => 10, 'RESULT' => true]),
        };
    }
}
