<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Unit;

use Bitrix\Main\EventManager;
use CIBlock;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Proand\Bitrix\Cache\Tests\Fixtures\SpyLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

require_once __DIR__ . '/../Fixtures/BitrixRuntimeStub.php';

/**
 * The recommended filesystem pool reports a failed reset when its directory is not writable or cannot be reached.
 */
final class FilesystemPoolTest extends TestCase
{
    private string $root;
    private string $parent;
    private string $directory;

    protected function setUp(): void
    {
        EventManager::reset();
        CIBlock::reset();
        $this->root = sys_get_temp_dir() . '/bitrix-cache-fs-' . bin2hex(random_bytes(4));
        $this->parent = $this->root . '/parent';
        $this->directory = $this->parent . '/pool';
        mkdir($this->parent, 0o755, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        self::chmodTree(path: $this->root, mode: 0o755);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            if ($item instanceof SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($this->root);
    }

    /**
     * @return iterable<string, array{'tree'|'top'|'parent'|'hash', int}>
     */
    public static function restrictions(): iterable
    {
        yield 'unwritable tree' => ['tree', 0o555];
        yield 'inaccessible tree' => ['tree', 0o000];
        yield 'inaccessible top directory' => ['top', 0o000];
        yield 'inaccessible parent directory' => ['parent', 0o000];
        yield 'inaccessible hash directories' => ['hash', 0o000];
    }

    /**
     * @param 'tree'|'top'|'parent'|'hash' $scope
     */
    #[DataProvider('restrictions')]
    public function testFailedEventResetIsReportedOnce(string $scope, int $mode): void
    {
        $this->warm();
        $spy = new SpyLogger();
        $cache = new TaggedCache(cache: $this->pool(), logger: $spy);
        (new IblockCacheInvalidator(cache: $cache, logger: $spy))->register();
        $continued = false;
        EventManager::getInstance()->addEventHandlerCompatible('iblock', 'OnAfterIBlockElementUpdate', static function () use (&$continued): void {
            $continued = true;
        });
        $spy->reset();

        $this->restrict(scope: $scope, mode: $mode);
        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_ID' => 10, 'RESULT' => true]);

        $this->assertTrue($continued);
        $this->assertSame(['error'], $spy->levels());
        $this->assertSame('Cache invalidation failed', $spy->records[0]['message']);
        $this->assertSame('data', $spy->records[0]['context']['level']);
        $this->assertSame('old', $this->readAfterRestore());
    }

    /**
     * @param 'tree'|'top'|'parent'|'hash' $scope
     */
    #[DataProvider('restrictions')]
    public function testEachFailedStepIsReportedOnce(string $scope, int $mode): void
    {
        $this->warm();
        $spy = new SpyLogger();
        (new IblockCacheInvalidator(cache: $this->pool(), iblockMetaTags: ['iblock_meta'], logger: $spy))->register();
        $spy->reset();

        $this->restrict(scope: $scope, mode: $mode);
        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockDelete', 10);

        $this->assertSame(['error', 'error'], $spy->levels());
        $this->assertSame(['meta', 'data'], array_map(static fn (array $record): mixed => $record['context']['level'], $spy->records));
        $this->assertSame('old', $this->readAfterRestore());
    }

    /**
     * @param 'tree'|'top'|'parent'|'hash' $scope
     */
    #[DataProvider('restrictions')]
    public function testManualResetAndClearReportFailure(string $scope, int $mode): void
    {
        $this->warm();
        $this->restrict(scope: $scope, mode: $mode);

        # The pool is built while access is already restricted, as in a new request.
        $spy = new SpyLogger();
        $cache = new TaggedCache(cache: $this->pool(), logger: $spy);
        $invalidator = new IblockCacheInvalidator(cache: $cache, iblockMetaTags: ['iblock_meta'], logger: $spy);

        $this->assertFalse($invalidator->invalidateIblock(iblockId: 10));
        $this->assertFalse($invalidator->invalidateIblocks(10, 20));
        $this->assertFalse($invalidator->invalidateIblocksAndMeta(10));
        $this->assertFalse($cache->invalidateTags('iblock_meta'));
        $this->assertFalse($cache->clear());
        $this->assertSame([], $spy->records);
        $this->assertSame('old', $this->readAfterRestore());
    }

    public function testAccessiblePoolResetsAndClears(): void
    {
        $this->warm();
        $spy = new SpyLogger();
        $cache = new TaggedCache(cache: $this->pool(), logger: $spy);
        $invalidator = new IblockCacheInvalidator(cache: $cache, iblockMetaTags: ['iblock_meta'], logger: $spy);

        $this->assertTrue($invalidator->invalidateIblock(iblockId: 10));
        $this->assertSame('new', $this->readAfterRestore());
        $this->assertTrue($invalidator->invalidateIblocks(10, 20));
        $this->assertTrue($invalidator->invalidateIblocksAndMeta(10));
        $this->assertTrue($cache->clear());
        $this->assertSame([], $spy->at(level: 'error'));
        $this->assertContains('Cleared cache pool', array_column($spy->records, 'message'));
    }

    public function testRemovedDirectoryIsNotAFailure(): void
    {
        $this->warm();
        $cache = new TaggedCache(cache: $this->pool());
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->parent, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            if ($item instanceof SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($this->parent);

        $this->assertTrue($cache->invalidateIblock(iblockId: 10));
        $this->assertTrue($cache->clear());
        $this->assertSame('new', $this->readAfterRestore());
    }

    public function testSeparateTagsPoolIsChecked(): void
    {
        $this->warm();
        $cache = new TaggedCache(cache: new TagAwareAdapter(
            itemsPool: new ArrayAdapter(),
            tagsPool: new FilesystemAdapter(namespace: 'test', directory: $this->directory),
        ));
        $this->restrict(scope: 'top', mode: 0o000);

        $this->assertFalse($cache->invalidateIblock(iblockId: 10));
        $this->assertTrue($cache->clear());
    }

    private function warm(): void
    {
        $cache = new TaggedCache(cache: $this->pool());
        $cache->remember(namespace: 'fs', key: 'k', ttl: 300, iblockIds: [10], load: static fn (): string => 'old');
        $cache->remember(namespace: 'meta', key: 'k', ttl: 300, iblockIds: [], load: static fn (): string => 'old', extraTags: ['iblock_meta']);
    }

    private function readAfterRestore(): mixed
    {
        self::chmodTree(path: $this->root, mode: 0o755);

        return (new TaggedCache(cache: $this->pool()))->remember(namespace: 'fs', key: 'k', ttl: 300, iblockIds: [10], load: static fn (): string => 'new');
    }

    /**
     * @param 'tree'|'top'|'parent'|'hash' $scope
     */
    private function restrict(string $scope, int $mode): void
    {
        $target = match ($scope) {
            'parent' => $this->parent,
            'hash' => (string) (glob($this->directory . '/test/*', GLOB_ONLYDIR) ?: [''])[0],
            default => $this->directory,
        };
        if ($scope === 'tree') {
            self::chmodTree(path: $this->directory, mode: $mode);
        } elseif ($scope === 'hash') {
            foreach (glob($this->directory . '/test/*', GLOB_ONLYDIR) ?: [] as $hash) {
                self::chmodTree(path: $hash, mode: $mode);
            }
        } else {
            chmod($target, $mode);
        }
        clearstatcache();

        if (is_writable($target)) {
            self::markTestSkipped('The process ignores directory permissions.');
        }
    }

    private function pool(): TagAwareAdapter
    {
        return new TagAwareAdapter(itemsPool: new FilesystemAdapter(namespace: 'test', directory: $this->directory));
    }

    private static function chmodTree(string $path, int $mode): void
    {
        chmod($path, 0o755);
        clearstatcache();
        foreach (glob($path . '/*', GLOB_ONLYDIR) ?: [] as $child) {
            self::chmodTree(path: $child, mode: $mode);
        }
        chmod($path, $mode);
        clearstatcache();
    }
}
