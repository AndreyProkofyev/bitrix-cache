<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Unit;

use FilesystemIterator;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Cache\PoolCompat;
use Proand\Bitrix\Cache\TaggedCache;
use Proand\Bitrix\Cache\Tests\Fixtures\BrokenLogger;
use Proand\Bitrix\Cache\Tests\Fixtures\CustomNullLogger;
use Proand\Bitrix\Cache\Tests\Fixtures\FailingPool;
use Proand\Bitrix\Cache\Tests\Fixtures\MetadataPool;
use Proand\Bitrix\Cache\Tests\Fixtures\NoClearPool;
use Proand\Bitrix\Cache\Tests\Fixtures\NoPsr6MetadataPool;
use Proand\Bitrix\Cache\Tests\Fixtures\ProtectedClearPool;
use Proand\Bitrix\Cache\Tests\Fixtures\SpyLogger;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\LockRegistry;
use Symfony\Contracts\Cache\ItemInterface;

final class StorageBehaviorTest extends TestCase
{
    private FailingPool $pool;
    private SpyLogger $spy;

    protected function setUp(): void
    {
        $this->pool = new FailingPool(inner: new TagAwareAdapter(new ArrayAdapter()));
        $this->spy = new SpyLogger();
    }

    public function testStorageFailurePropagatesByDefault(): void
    {
        $cache = new TaggedCache(cache: $this->pool);
        $loads = 0;
        $load = static function () use (&$loads): string {
            ++$loads;

            return 'v';
        };

        foreach (['before' => 0, 'after' => 1] as $mode => $expected) {
            $this->pool->getMode = $mode;
            $loads = 0;
            try {
                $cache->remember(namespace: 'ns', key: $mode, ttl: 60, iblockIds: [], load: $load);
                self::fail('Expected RuntimeException.');
            } catch (RuntimeException) {
                $this->assertSame($expected, $loads);
            }
        }
    }

    public function testBypassComputesOnceAndLeavesTheStorageOutcomeToThePool(): void
    {
        $cache = new TaggedCache(cache: $this->pool, logger: $this->spy, bypassOnError: true);
        $loads = 0;
        $load = static function () use (&$loads): string {
            ++$loads;

            return 'v';
        };

        # Loads after the next read: only a failure after the write leaves the entry in the pool.
        $cases = [
            'before' => [false, 2],
            'unsaved' => [true, 2],
            'after' => [true, 1],
        ];
        foreach ($cases as $mode => [$computed, $loadsAfterReread]) {
            $this->pool->getMode = $mode;
            $loads = 0;
            $this->spy->reset();
            $this->assertSame('v', $cache->remember(namespace: 'ns', key: $mode, ttl: 60, iblockIds: [], load: $load));
            $this->assertSame(1, $loads);
            $this->assertSame(['warning'], $this->spy->levels());
            $this->assertSame(RuntimeException::class, $this->spy->records[0]['context']['exception_class']);
            $this->assertSame($computed, $this->spy->records[0]['context']['computed']);

            $this->pool->getMode = 'ok';
            $this->assertSame('v', $cache->remember(namespace: 'ns', key: $mode, ttl: 60, iblockIds: [], load: $load));
            $this->assertSame($loadsAfterReread, $loads);
        }
    }

    public function testBrokenLoggerDoesNotDefeatBypassOrSuccessfulOperations(): void
    {
        $logger = new BrokenLogger();
        $cache = new TaggedCache(cache: $this->pool, logger: $logger, bypassOnError: true);
        $read = static fn (): mixed => $cache->remember(namespace: 'ns', key: 'k', ttl: 60, iblockIds: [10], load: static fn (): string => 'v');

        $this->pool->getMode = 'before';
        $bypassed = $read();
        $this->pool->getMode = 'ok';
        $this->assertSame(['v', 'v'], [$bypassed, $read()]);
        $this->assertTrue($cache->invalidateIblock(iblockId: 10));
        $this->assertTrue($cache->clear());
        $this->assertSame(4, $logger->attempts);
    }

    public function testNullLoggerSubclassReceivesFailedSaveWarnings(): void
    {
        $adapter = new ArrayAdapter();
        $adapter->setLogger(new NullLogger());
        $logger = new CustomNullLogger();
        $cache = new TaggedCache(cache: new TagAwareAdapter($adapter), logger: $logger);
        for ($i = 0; $i < 2; ++$i) {
            $cache->remember(namespace: 'ns', key: 'k', ttl: 60, iblockIds: [], load: static fn (): \Closure => static fn (): int => 1);
        }

        $this->assertSame(['debug', 'warning', 'debug', 'warning'], $logger->levels);
    }

    public function testSaveFailedMetadataWinsOverAnExistingEntry(): void
    {
        $flag = ItemInterface::class . '::METADATA_SAVE_FAILED';
        $supported = defined($flag);
        $name = 'save_failed';
        if ($supported) {
            $this->assertSame($name, constant($flag));
        }

        $psr6 = new MetadataPool(new ArrayAdapter());
        $plain = new NoPsr6MetadataPool();
        foreach ([$psr6, $plain] as $pool) {
            $cache = new TaggedCache(cache: $pool, logger: $this->spy);
            $cases = [
                'null' => [null, false],
                'empty' => [[], false],
                'false' => [[$name => false], false],
                'true' => [[$name => true], $supported],
            ];
            foreach ($cases as $case => [$metadata, $failed]) {
                $pool->reported = $metadata;
                $this->spy->reset();
                $cache->remember(namespace: 'ns', key: $case, ttl: 60, iblockIds: [], load: static fn (): string => 'v');
                $this->assertSame($failed ? ['debug', 'warning'] : ['debug'], $this->spy->levels(), $pool::class . ' ' . $case);
            }
        }

        $psr6->save($psr6->getItem('existing')->set('old'));
        $this->assertTrue($psr6->hasItem('existing'));
        $this->assertSame($supported, PoolCompat::saveFailed(cache: $psr6, entry: 'existing', metadata: [$name => true]));
        $this->assertTrue(PoolCompat::saveFailed(cache: $psr6, entry: 'missing', metadata: []));
        $this->assertFalse(PoolCompat::saveFailed(cache: $plain, entry: 'missing', metadata: []));
    }

    public function testBypassNeverMasksLoaderFailures(): void
    {
        $cache = new TaggedCache(cache: $this->pool, logger: $this->spy, bypassOnError: true);
        $loads = 0;
        $failure = new RuntimeException('loader');

        try {
            $cache->remember(namespace: 'ns', key: 'k', ttl: 60, iblockIds: [], load: static function () use (&$loads, $failure): never {
                ++$loads;

                throw $failure;
            });
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $error) {
            $this->assertSame($failure, $error);
        }
        $this->assertSame(1, $loads);
        $this->assertSame([], $this->spy->records);
    }

    public function testUnserializableValueIsReturnedAndReportedAsNotSaved(): void
    {
        $adapter = new ArrayAdapter();
        $adapter->setLogger(new NullLogger());
        $cache = new TaggedCache(cache: new TagAwareAdapter($adapter), logger: $this->spy);
        $loads = 0;
        for ($i = 0; $i < 2; ++$i) {
            $value = $cache->remember(namespace: 'ns', key: 'k', ttl: 60, iblockIds: [], load: static function () use (&$loads): \Closure {
                ++$loads;

                return static fn (): int => 1;
            });
            $this->assertInstanceOf(\Closure::class, $value);
        }

        $this->assertSame(2, $loads);
        $this->assertSame(['debug', 'warning', 'debug', 'warning'], $this->spy->levels());
    }

    public function testFailedSaveUnderTheWebLockIsReported(): void
    {
        $adapter = new ArrayAdapter();
        $adapter->setLogger(new NullLogger());
        $pool = new TagAwareAdapter($adapter);
        # CLI disables the stampede lock of Symfony Cache; enable it as in a web request.
        $pool->setCallbackWrapper(LockRegistry::compute(...));
        $cache = new TaggedCache(cache: $pool, logger: $this->spy);

        $cache->remember(namespace: 'ns', key: 'stored', ttl: 60, iblockIds: [], load: static fn (): string => 'v');
        $this->assertSame(['debug'], $this->spy->levels());

        $this->spy->reset();
        $value = $cache->remember(namespace: 'ns', key: 'lost', ttl: 60, iblockIds: [], load: static fn (): \Closure => static fn (): int => 1);
        $this->assertInstanceOf(\Closure::class, $value);
        $this->assertSame(['debug', 'warning'], $this->spy->levels());
        $this->assertSame('Cache storage did not save the computed value', $this->spy->records[1]['message']);
    }

    public function testInvalidationDuringLoadLeavesTheStaleValueUntilTtlOrNextReset(): void
    {
        $cache = new TaggedCache(cache: $this->pool);
        $cache->remember(namespace: 'ns', key: 'k', ttl: 60, iblockIds: [10], load: static function () use ($cache): string {
            $cache->invalidateIblock(iblockId: 10);

            return 'old';
        });

        $read = static fn (): mixed => $cache->remember(namespace: 'ns', key: 'k', ttl: 60, iblockIds: [10], load: static fn (): string => 'new');
        $this->assertSame('old', $read());
        $this->assertTrue($cache->invalidateIblock(iblockId: 10));
        $this->assertSame('new', $read());
    }

    public function testRenamedAdapterParameterWorksForEveryInvalidation(): void
    {
        $cache = new TaggedCache(cache: $this->pool);
        $this->assertTrue($cache->invalidateIblock(iblockId: 10));
        $this->assertTrue($cache->invalidateIblocks(10, 20));
        $this->assertTrue($cache->invalidateNamespace(namespace: 'ns'));
        $this->assertTrue($cache->invalidateTags('promo'));
    }

    public function testClearNeedsAPublicMethod(): void
    {
        foreach ([new NoClearPool(), new ProtectedClearPool()] as $pool) {
            try {
                (new TaggedCache(cache: $pool))->clear();
                self::fail('Expected LogicException.');
            } catch (LogicException $error) {
                $this->assertStringContainsString('clear()', $error->getMessage());
            }
        }
    }

    public function testRejectsNonIntegerIdsAndReservedTagCharacters(): void
    {
        $cache = new TaggedCache(cache: $this->pool);
        $remember = new \ReflectionMethod($cache, 'remember');
        foreach (['1.7', '10', 1.5, null, 0, -1] as $id) {
            try {
                $remember->invokeArgs($cache, ['ns', 'k', 60, [$id], static fn (): string => 'v']);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['promo:season', 'a/b', 'a(b)', 'a@b', 'a\\b'] as $tag) {
            try {
                TaggedCache::normalizeTags(tags: [$tag]);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue($cache->invalidateIblocks());
    }

    public function testFilesystemPoolIsSharedBetweenProcesses(): void
    {
        $directory = sys_get_temp_dir() . '/bitrix-cache-test-' . bin2hex(random_bytes(4));
        try {
            $this->assertSame('1/1', self::worker(directory: $directory, mode: 'read'));
            $this->assertSame('0/0', self::worker(directory: $directory, mode: 'read'));
            $this->assertSame('ok', self::worker(directory: $directory, mode: 'invalidate'));
            $this->assertSame('1/0', self::worker(directory: $directory, mode: 'read'));
        } finally {
            (new TaggedCache(cache: new TagAwareAdapter(itemsPool: new FilesystemAdapter(namespace: 'test', directory: $directory))))->clear();
            if (is_dir($directory)) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                    if ($item instanceof \SplFileInfo) {
                        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
                    }
                }
                rmdir($directory);
            }
        }
    }

    private static function worker(string $directory, string $mode): string
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/filesystem-worker.php', $directory, $mode], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process));

        return $output;
    }
}
