<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache;

use Psr\Cache\CacheItemPoolInterface;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Throwable;

/**
 * @internal Differences between symfony/cache-contracts versions and Symfony adapter internals live only here.
 */
final class PoolCompat
{
    /**
     * Newer contracts report a failed save() in the metadata. Older contracts drop that result, and so does
     * the web stampede protection of Symfony Cache. A missing PSR-6 entry after computation covers both cases.
     *
     * @param array<array-key, mixed>|null $metadata
     */
    public static function saveFailed(TagAwareCacheInterface $cache, string $entry, ?array $metadata): bool
    {
        $flag = ItemInterface::class . '::METADATA_SAVE_FAILED';
        if (defined($flag) && ($metadata[constant($flag)] ?? false) === true) {
            return true;
        }

        if (!$cache instanceof CacheItemPoolInterface) {
            return false;
        }

        try {
            return !$cache->hasItem($entry);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * FilesystemAdapter treats an unreachable file as absent, so a reset of an inaccessible directory reports success.
     * For TagAwareAdapter over FilesystemAdapter this checks that the directories touched by the reset can be reached.
     * A directory that was removed, for example by a full Bitrix cache clear, is not a failure.
     * Other pools are not inspected.
     *
     * @param list<string>|null $tags Tags about to be invalidated, or null for a full clear.
     */
    public static function storageReachable(TagAwareCacheInterface $cache, ?array $tags): bool
    {
        if (!$cache instanceof TagAwareAdapter) {
            return true;
        }

        $adapter = (new ReflectionProperty(TagAwareAdapter::class, $tags === null ? 'pool' : 'tags'))->getValue($cache);
        if (!$adapter instanceof FilesystemAdapter) {
            return true;
        }

        $directory = rtrim((string) (new ReflectionProperty(FilesystemAdapter::class, 'directory'))->getValue($adapter), '/\\');
        clearstatcache();
        if (!is_dir($directory)) {
            return self::isAbsent(directory: $directory);
        }
        if (!self::isTraversable(directory: $directory)) {
            return false;
        }

        if ($tags === null) {
            return self::isTreeListable(directory: $directory, depth: 2);
        }

        $getId = new ReflectionMethod($adapter, 'getId');
        $getFile = new ReflectionMethod(FilesystemAdapter::class, 'getFile');
        foreach ($tags as $tag) {
            $leaf = dirname((string) $getFile->invoke($adapter, $getId->invoke($adapter, $tag . $cache::TAGS_PREFIX)));
            foreach ([dirname($leaf), $leaf] as $level) {
                if (!is_dir($level)) {
                    break;
                }
                if (!self::isTraversable(directory: $level)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * True when the nearest existing ancestor can be traversed, so the directory is really missing.
     */
    private static function isAbsent(string $directory): bool
    {
        $parent = dirname($directory);
        while (!@is_dir($parent)) {
            $next = dirname($parent);
            if ($next === $parent) {
                return true;
            }
            $parent = $next;
        }

        return self::isTraversable(directory: $parent);
    }

    private static function isTraversable(string $directory): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? is_readable($directory) : is_executable($directory);
    }

    private static function isTreeListable(string $directory, int $depth): bool
    {
        if (!self::isTraversable(directory: $directory) || !is_readable($directory)) {
            clearstatcache(true, $directory);

            return !is_dir($directory);
        }
        if ($depth === 0) {
            return true;
        }

        $entries = @scandir($directory, SCANDIR_SORT_NONE);
        if ($entries === false) {
            clearstatcache(true, $directory);

            return !is_dir($directory);
        }
        foreach ($entries as $entry) {
            $child = $directory . DIRECTORY_SEPARATOR . $entry;
            if ($entry !== '.' && $entry !== '..' && is_dir($child) && !self::isTreeListable(directory: $child, depth: $depth - 1)) {
                return false;
            }
        }

        return true;
    }
}
