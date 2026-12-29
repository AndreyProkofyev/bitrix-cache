<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache;

use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Throwable;

/**
 * Caches computed values in a Symfony tag-aware pool and ties every entry to its dependencies.
 */
final readonly class TaggedCache
{
    /** Characters Symfony Cache rejects in tags. */
    private const string RESERVED_TAG_CHARACTERS = '{}()/\\@:';

    private LoggerAdapter $logger;

    /**
     * @param TagAwareCacheInterface $cache Symfony tag-aware pool. PSR-6 or PSR-16 alone is not enough:
     *                                      wrap an ordinary adapter in Symfony\Component\Cache\Adapter\TagAwareAdapter.
     * @param LoggerInterface|null $logger Optional PSR-3 logger. Defaults to NullLogger (no output).
     *                                     Raw keys, namespaces, custom tags and cache values are never written to the log.
     * @param bool $bypassOnError When true, a storage failure in remember() is logged at warning and the value
     *                            is computed at most once and returned. TaggedCache does not retry the write.
     *                            If the pool failed after $load ran, the entry may or may not be stored.
     *                            Failures of $load always propagate.
     */
    public function __construct(
        private TagAwareCacheInterface $cache,
        ?LoggerInterface $logger = null,
        private bool $bypassOnError = false,
    ) {
        $this->logger = LoggerAdapter::create(logger: $logger);
    }

    /**
     * Returns the cached value or computes it with the lazy $load callback.
     * Symfony may also call $load shortly before the TTL ends to refresh an entry early.
     *
     * $iblockIds may be empty when the entry depends only on $extraTags (custom tags such as a metadata map tag)
     * or on nothing but its namespace.
     * With $cacheNull = false a null result of $load is returned but not stored, so a temporary miss is retried next time.
     *
     * @param list<int> $iblockIds
     * @param list<string> $extraTags Custom tags. Tags starting with iblock_id_ or ns_ share the internal namespace
     *                                of iblock and namespace invalidation.
     */
    public function remember(
        string $namespace,
        string $key,
        int $ttl,
        array $iblockIds,
        callable $load,
        array $extraTags = [],
        bool $cacheNull = true,
    ): mixed {
        if ($ttl < 1 || $namespace === '' || $key === '') {
            throw new InvalidArgumentException('Expected a namespace, key and positive TTL.');
        }

        $iblockIds = self::normalizeIblockIds(iblockIds: $iblockIds);
        $iblockTags = array_map(self::iblockTag(...), $iblockIds);
        sort($iblockTags, SORT_STRING);
        $extraTags = self::normalizeTags(tags: $extraTags);
        $namespaceTag = self::namespaceTag(namespace: $namespace);

        # Entries without iblock or extra tags stay tagged with the namespace tag only.
        $tags = array_values(array_unique([...$iblockTags, ...$extraTags, $namespaceTag]));

        # Without extra tags and with null caching the key stays the same as before these options existed.
        $keyParts = [$namespace, $key, $ttl, $iblockTags];
        if ($extraTags !== []) {
            $keyParts[] = $extraTags;
        }
        if (!$cacheNull) {
            $keyParts[] = 'no-null';
        }
        $id = hash('sha256', serialize($keyParts));

        $context = [
            'entry' => substr($id, 0, 16),
            'namespace' => substr($namespaceTag, 0, 19),
            'iblock_ids' => $iblockIds,
            'extra_tags_count' => count($extraTags),
            'ttl' => $ttl,
        ];

        $run = new LoadRun();
        $metadata = [];

        $compute = static function (ItemInterface $item, bool &$save) use ($ttl, $tags, $load, $cacheNull, $run): mixed {
            $item->expiresAfter($ttl);
            $item->tag($tags);
            try {
                $run->value = $load();
            } catch (Throwable $error) {
                $run->error = $error;

                throw $error;
            }
            $run->loaded = true;
            if (!$cacheNull && $run->value === null) {
                $save = false;
            }

            return $run->value;
        };

        try {
            $value = $this->cache->get($id, $compute, null, $metadata);
        } catch (Throwable $error) {
            if ($run->error instanceof \Throwable) {
                throw $run->error;
            }
            if (!$this->bypassOnError) {
                throw $error;
            }

            $this->logger->log(level: LogLevel::WARNING, message: 'Cache storage failed, returning the computed value without a retry', context: [
                ...$context,
                'computed' => $run->loaded,
                'exception_class' => $error::class,
            ]);

            return $run->loaded ? $run->value : $load();
        }

        $this->logger->log(level: LogLevel::DEBUG, message: $run->loaded ? 'Cache miss' : 'Cache hit', context: $context);
        if ($run->loaded && !$cacheNull && $run->value === null) {
            $this->logger->log(level: LogLevel::DEBUG, message: 'Null result not cached because cacheNull is false', context: $context);
        }
        if ($run->loaded && ($cacheNull || $run->value !== null) && $this->logger->enabled
            && PoolCompat::saveFailed(cache: $this->cache, entry: $id, metadata: $metadata)) {
            $this->logger->log(level: LogLevel::WARNING, message: 'Cache storage did not save the computed value', context: $context);
        }

        return $value;
    }

    public function invalidateIblock(int $iblockId): bool
    {
        return $this->flush(
            tags: [self::iblockTag(iblockId: $iblockId)],
            message: 'Invalidated cache entries of iblock',
            context: ['iblock_ids' => [$iblockId]],
        );
    }

    public function invalidateIblocks(int ...$iblockIds): bool
    {
        if ($iblockIds === []) {
            return true;
        }

        $iblockIds = self::normalizeIblockIds(iblockIds: $iblockIds);

        return $this->flush(
            tags: array_map(self::iblockTag(...), $iblockIds),
            message: 'Invalidated cache entries of iblocks',
            context: ['iblock_ids' => $iblockIds],
        );
    }

    public function invalidateNamespace(string $namespace): bool
    {
        $tag = self::namespaceTag(namespace: $namespace);

        return $this->flush(
            tags: [$tag],
            message: 'Invalidated cache namespace',
            context: ['namespace' => substr($tag, 0, 19)],
        );
    }

    /**
     * Invalidates every entry tagged with any of the given custom tags. Empty tags are ignored.
     */
    public function invalidateTags(string ...$tags): bool
    {
        $tags = self::normalizeTags(tags: $tags);
        if ($tags === []) {
            return true;
        }

        return $this->flush(
            tags: $tags,
            message: 'Invalidated cache tags',
            context: ['tags_count' => count($tags)],
        );
    }

    /**
     * Removes every entry of the pool.
     *
     * clear() is not part of TagAwareCacheInterface: the pool must expose a public clear() method.
     * Returns false when the pool reports a failure or the directory of a FilesystemAdapter cannot be reached.
     */
    public function clear(): bool
    {
        if (!method_exists($this->cache, 'clear') || !is_callable([$this->cache, 'clear'])) {
            throw new LogicException('The cache pool does not support clear().');
        }

        $result = PoolCompat::storageReachable(cache: $this->cache, tags: null) && (bool) $this->cache->clear();
        if ($result) {
            $this->logger->log(level: LogLevel::INFO, message: 'Cleared cache pool', context: ['result' => true]);
        }

        return $result;
    }

    public static function iblockTag(int $iblockId): string
    {
        if ($iblockId < 1) {
            throw new InvalidArgumentException('Expected a positive iblock ID.');
        }

        return 'iblock_id_' . $iblockId;
    }

    public static function namespaceTag(string $namespace): string
    {
        if ($namespace === '') {
            throw new InvalidArgumentException('Expected a non-empty namespace.');
        }

        return 'ns_' . hash('sha256', $namespace);
    }

    /**
     * @param array<array-key, mixed> $tags
     * @return list<string>
     */
    public static function normalizeTags(array $tags): array
    {
        $normalized = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) {
                throw new InvalidArgumentException('Expected cache tags to be strings.');
            }

            $tag = trim($tag);
            if (strpbrk($tag, self::RESERVED_TAG_CHARACTERS) !== false) {
                throw new InvalidArgumentException('A cache tag contains one of the reserved characters ' . self::RESERVED_TAG_CHARACTERS);
            }
            if ($tag !== '') {
                $normalized[$tag] = $tag;
            }
        }

        $normalized = array_values($normalized);
        sort($normalized, SORT_STRING);

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $iblockIds
     * @return list<int>
     */
    private static function normalizeIblockIds(array $iblockIds): array
    {
        $normalized = [];
        foreach ($iblockIds as $iblockId) {
            if (!is_int($iblockId) || $iblockId < 1) {
                throw new InvalidArgumentException('Expected a positive int iblock ID.');
            }
            $normalized[$iblockId] = $iblockId;
        }

        return array_values($normalized);
    }

    /**
     * @param list<string> $tags
     * @param array<string, mixed> $context
     */
    private function flush(array $tags, string $message, array $context): bool
    {
        # Positional on purpose: implementations of the Symfony contract may name the parameter differently.
        $result = PoolCompat::storageReachable(cache: $this->cache, tags: $tags) && $this->cache->invalidateTags($tags);
        if ($result) {
            $this->logger->log(level: LogLevel::INFO, message: $message, context: [...$context, 'result' => true]);
        }

        return $result;
    }
}
