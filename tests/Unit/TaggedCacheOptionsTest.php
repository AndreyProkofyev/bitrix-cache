<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Cache\TaggedCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

final class TaggedCacheOptionsTest extends TestCase
{
    private TaggedCache $cache;

    protected function setUp(): void
    {
        $this->cache = new TaggedCache(cache: new TagAwareAdapter(new ArrayAdapter()));
    }

    /**
     * @param list<int> $iblockIds
     * @param list<string> $extraTags
     */
    private function read(int &$loads, array $iblockIds, array $extraTags = [], bool $cacheNull = true, mixed $value = 'v'): mixed
    {
        return $this->cache->remember(namespace: 'meta', key: 'map', ttl: 300, iblockIds: $iblockIds, load: static function () use (&$loads, $value): mixed {
            ++$loads;

            return $value;
        }, extraTags: $extraTags, cacheNull: $cacheNull);
    }

    public function testExtraTagsAreNormalizedAndInvalidateTheEntry(): void
    {
        $loads = 0;
        $this->read(loads: $loads, iblockIds: [10], extraTags: [' iblock_meta ', '', 'iblock_meta']);
        $this->read(loads: $loads, iblockIds: [10], extraTags: ['iblock_meta']);
        $this->assertSame(1, $loads);

        $this->assertTrue($this->cache->invalidateTags('iblock_meta'));
        $this->read(loads: $loads, iblockIds: [10], extraTags: ['iblock_meta']);
        $this->assertSame(2, $loads);

        $this->assertTrue($this->cache->invalidateTags('', '  '));
        $this->read(loads: $loads, iblockIds: [10], extraTags: ['iblock_meta']);
        $this->assertSame(2, $loads);
    }

    public function testExtraTagsChangeTheCacheKeyAndKeepIblockDependency(): void
    {
        $plain = 0;
        $tagged = 0;
        $this->read(loads: $plain, iblockIds: [10]);
        $this->read(loads: $tagged, iblockIds: [10], extraTags: ['domain']);
        $this->assertSame([1, 1], [$plain, $tagged]);

        $this->cache->invalidateTags('domain');
        $this->read(loads: $plain, iblockIds: [10]);
        $this->read(loads: $tagged, iblockIds: [10], extraTags: ['domain']);
        $this->assertSame([1, 2], [$plain, $tagged]);

        $this->cache->invalidateIblock(iblockId: 10);
        $this->read(loads: $tagged, iblockIds: [10], extraTags: ['domain']);
        $this->assertSame(3, $tagged);
    }

    public function testEntryWithOnlyExtraTagsIsAllowed(): void
    {
        $loads = 0;
        $this->assertSame('v', $this->read(loads: $loads, iblockIds: [], extraTags: ['iblock_meta']));
        $this->read(loads: $loads, iblockIds: [], extraTags: ['iblock_meta']);
        $this->assertSame(1, $loads);

        $this->cache->invalidateTags('iblock_meta');
        $this->read(loads: $loads, iblockIds: [], extraTags: ['iblock_meta']);
        $this->assertSame(2, $loads);
    }

    public function testEntryWithoutAnyTagsIsAllowedAndClearedByNamespace(): void
    {
        $loads = 0;
        $this->read(loads: $loads, iblockIds: []);
        $this->read(loads: $loads, iblockIds: []);
        $this->assertSame(1, $loads);

        $this->cache->invalidateNamespace(namespace: 'meta');
        $this->read(loads: $loads, iblockIds: []);
        $this->assertSame(2, $loads);
    }

    public function testCacheNullFalseDoesNotStoreNull(): void
    {
        $loads = 0;
        $this->assertNull($this->read(loads: $loads, iblockIds: [10], extraTags: [], cacheNull: false, value: null));
        $this->assertNull($this->read(loads: $loads, iblockIds: [10], extraTags: [], cacheNull: false, value: null));
        $this->assertSame(2, $loads);

        $this->assertSame('found', $this->read(loads: $loads, iblockIds: [10], extraTags: [], cacheNull: false, value: 'found'));
        $this->assertSame('found', $this->read(loads: $loads, iblockIds: [10], extraTags: [], cacheNull: false, value: 'other'));
        $this->assertSame(3, $loads);
    }

    public function testCacheNullTrueStoresNullByDefault(): void
    {
        $loads = 0;
        $this->assertNull($this->read(loads: $loads, iblockIds: [10], extraTags: [], cacheNull: true, value: null));
        $this->assertNull($this->read(loads: $loads, iblockIds: [10]));
        $this->assertSame(1, $loads);
    }

    public function testClearRemovesEveryEntry(): void
    {
        $a = 0;
        $b = 0;
        $this->read(loads: $a, iblockIds: [10]);
        $this->read(loads: $b, iblockIds: [], extraTags: ['other']);
        $this->assertTrue($this->cache->clear());
        $this->read(loads: $a, iblockIds: [10]);
        $this->read(loads: $b, iblockIds: [], extraTags: ['other']);
        $this->assertSame([2, 2], [$a, $b]);
    }

    public function testRejectsNonStringExtraTagsAndInvalidIblockIds(): void
    {
        $noop = static fn (): string => 'x';

        try {
            TaggedCache::normalizeTags(tags: [5]);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->cache->remember(namespace: 'ns', key: 'k', ttl: 60, iblockIds: [0], load: $noop, extraTags: ['tag']);
    }
}
