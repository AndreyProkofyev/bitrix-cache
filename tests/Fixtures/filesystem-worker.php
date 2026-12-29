<?php

declare(strict_types=1);

use Proand\Bitrix\Cache\TaggedCache;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$directory = (string) $argv[1];
$mode = (string) $argv[2];
$cache = new TaggedCache(cache: new TagAwareAdapter(itemsPool: new FilesystemAdapter(namespace: 'test', directory: $directory)));

if ($mode === 'invalidate') {
    echo $cache->invalidateIblock(iblockId: 10) ? 'ok' : 'fail';
    exit(0);
}

$loads = 0;
$read = static function (string $key, int $iblockId) use ($cache, &$loads): int {
    $before = $loads;
    $cache->remember(namespace: 'proc', key: $key, ttl: 300, iblockIds: [$iblockId], load: static function () use (&$loads): string {
        ++$loads;

        return 'v';
    });

    return $loads - $before;
};

echo $read('gallery', 10), '/', $read('pickup', 20);
