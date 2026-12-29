<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Cache\TaggedCache;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

final class TaggedCacheTest extends TestCase
{
    private TaggedCache $cache;

    protected function setUp(): void
    {
        $store = new ArrayAdapter();
        $this->cache = new TaggedCache(cache: new TagAwareAdapter($store));
    }

    public function testGalleryDependsOnTwoIblocksWhileUnrelatedStaysCached(): void
    {
        $galleryLoads = 0;
        $otherLoads = 0;

        $read = function () use (&$galleryLoads, &$otherLoads): array {
            $gallery = $this->cache->remember(namespace: 'catalog.gallery', key: 'product.42', ttl: 300, iblockIds: [10, 20], load: static function () use (&$galleryLoads): array {
                ++$galleryLoads;

                return ['load-' . $galleryLoads];
            });
            $other = $this->cache->remember(namespace: 'catalog.gallery', key: 'pickup.points', ttl: 300, iblockIds: [30], load: static function () use (&$otherLoads): string {
                ++$otherLoads;

                return 'other-' . $otherLoads;
            });

            return [$gallery, $other];
        };

        $read();
        $read();
        $this->assertSame(1, $galleryLoads);
        $this->assertSame(1, $otherLoads);

        $this->assertTrue($this->cache->invalidateIblock(iblockId: 20));
        [$galleryAfterOffer, $otherAfterOffer] = $read();
        $this->assertSame(2, $galleryLoads);
        $this->assertSame(1, $otherLoads);
        $this->assertSame(['load-2'], $galleryAfterOffer);
        $this->assertSame('other-1', $otherAfterOffer);

        $this->assertTrue($this->cache->invalidateIblock(iblockId: 10));
        [$galleryAfterProduct, $otherAfterProduct] = $read();
        $this->assertSame(3, $galleryLoads);
        $this->assertSame(1, $otherLoads);
        $this->assertSame(['load-3'], $galleryAfterProduct);
        $this->assertSame('other-1', $otherAfterProduct);
    }

    public function testNormalizesDuplicateAndUnorderedIblockIds(): void
    {
        $loads = 0;
        $load = static function () use (&$loads): string {
            ++$loads;

            return 'value';
        };

        $this->cache->remember(namespace: 'catalog', key: 'item.1', ttl: 300, iblockIds: [20, 10, 20], load: $load);
        $this->cache->remember(namespace: 'catalog', key: 'item.1', ttl: 300, iblockIds: [10, 20], load: $load);

        $this->assertSame(1, $loads);
    }

    public function testIsolatesKeysAndNamespaces(): void
    {
        $a = $this->cache->remember(namespace: 'ns.a', key: 'a/b', ttl: 300, iblockIds: [10], load: static fn (): string => 'slash');
        $b = $this->cache->remember(namespace: 'ns.a', key: 'a:b', ttl: 300, iblockIds: [10], load: static fn (): string => 'colon');
        $url1 = $this->cache->remember(namespace: 'ns.a', key: '/catalog/item/42/', ttl: 300, iblockIds: [10], load: static fn (): string => 'url1');
        $url2 = $this->cache->remember(namespace: 'ns.a', key: '/catalog/promo/42/', ttl: 300, iblockIds: [10], load: static fn (): string => 'url2');

        $this->assertSame('slash', $a);
        $this->assertSame('colon', $b);
        $this->assertSame('url1', $url1);
        $this->assertSame('url2', $url2);

        $nsALoads = 0;
        $nsBLoads = 0;
        $this->cache->remember(namespace: 'ns.alpha', key: 'k', ttl: 300, iblockIds: [10], load: static function () use (&$nsALoads): string {
            return 'a-' . (++$nsALoads);
        });
        $this->cache->remember(namespace: 'ns.beta', key: 'k', ttl: 300, iblockIds: [10], load: static function () use (&$nsBLoads): string {
            return 'b-' . (++$nsBLoads);
        });

        $this->assertTrue($this->cache->invalidateNamespace(namespace: 'ns.alpha'));

        $this->assertSame('a-2', $this->cache->remember(namespace: 'ns.alpha', key: 'k', ttl: 300, iblockIds: [10], load: static function () use (&$nsALoads): string {
            return 'a-' . (++$nsALoads);
        }));
        $this->assertSame('b-1', $this->cache->remember(namespace: 'ns.beta', key: 'k', ttl: 300, iblockIds: [10], load: static function () use (&$nsBLoads): string {
            return 'b-' . (++$nsBLoads);
        }));

        # Invalidating iblock 10 clears across all namespaces.
        $this->assertTrue($this->cache->invalidateIblock(iblockId: 10));
        $this->assertSame('a-3', $this->cache->remember(namespace: 'ns.alpha', key: 'k', ttl: 300, iblockIds: [10], load: static function () use (&$nsALoads): string {
            return 'a-' . (++$nsALoads);
        }));
        $this->assertSame('b-2', $this->cache->remember(namespace: 'ns.beta', key: 'k', ttl: 300, iblockIds: [10], load: static function () use (&$nsBLoads): string {
            return 'b-' . (++$nsBLoads);
        }));
    }

    public function testCachesEmptyArrayFalseAndNullAndDoesNotCacheExceptions(): void
    {
        $emptyLoads = 0;
        $falseLoads = 0;
        $nullLoads = 0;
        for ($i = 0; $i < 2; ++$i) {
            $this->assertSame([], $this->cache->remember(namespace: 'edge', key: 'empty', ttl: 300, iblockIds: [10], load: static function () use (&$emptyLoads): array {
                ++$emptyLoads;

                return [];
            }));
            $this->assertFalse($this->cache->remember(namespace: 'edge', key: 'false', ttl: 300, iblockIds: [10], load: static function () use (&$falseLoads): bool {
                ++$falseLoads;

                return false;
            }));
            $this->assertNull($this->cache->remember(namespace: 'edge', key: 'null', ttl: 300, iblockIds: [10], load: static function () use (&$nullLoads): mixed {
                ++$nullLoads;

                return null;
            }));
        }

        $this->assertSame(1, $emptyLoads);
        $this->assertSame(1, $falseLoads);
        $this->assertSame(1, $nullLoads);

        $throwLoads = 0;
        try {
            $this->cache->remember(namespace: 'edge', key: 'fail', ttl: 300, iblockIds: [10], load: static function () use (&$throwLoads): string {
                ++$throwLoads;

                throw new RuntimeException('boom');
            });
            self::fail('Expected RuntimeException');
        } catch (RuntimeException) {
        }

        $recovered = $this->cache->remember(namespace: 'edge', key: 'fail', ttl: 300, iblockIds: [10], load: static function () use (&$throwLoads): string {
            ++$throwLoads;

            return 'ok';
        });
        $this->assertSame('ok', $recovered);
        $this->assertSame(2, $throwLoads);
    }

    public function testRecalculatesAfterTtlExpires(): void
    {
        $loads = 0;
        $read = function () use (&$loads): int {
            return $this->cache->remember(namespace: 'ttl', key: 'short', ttl: 1, iblockIds: [10], load: static function () use (&$loads): int {
                return ++$loads;
            });
        };

        $this->assertSame(1, $read());
        $this->assertSame(1, $read());
        usleep(1_100_000);
        $this->assertSame(2, $read());
    }

    public function testValidatesArguments(): void
    {
        $noop = static fn (): string => 'x';

        foreach ([
            ['', 'k', 60, [1]],
            ['ns', '', 60, [1]],
            ['ns', 'k', 0, [1]],
            ['ns', 'k', 60, [0]],
            ['ns', 'k', 60, [-5]],
        ] as [$ns, $key, $ttl, $ids]) {
            try {
                $this->cache->remember(namespace: $ns, key: $key, ttl: $ttl, iblockIds: $ids, load: $noop);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
