<?php

declare(strict_types=1);

# Отдельный процесс демо: читает карточку из общего файлового пула и печатает счётчики загрузок.

use Examples\Storefront\Local\Classes\IblockCodeResolver;
use Examples\Storefront\Support\Demo;
use Examples\Storefront\Support\Fixtures;
use Proand\Bitrix\Cache\TaggedCache;

require __DIR__ . '/../../../vendor/autoload.php';
require __DIR__ . '/Demo.php';

[, $directory, $mode] = $argv;
$locator = Demo::boot(directory: $directory);

if ($mode === 'invalidate') {
    $cache = $locator->get(id: TaggedCache::class);
    $ok = $cache->invalidateIblock(iblockId: $locator->get(id: IblockCodeResolver::class)->id(code: 'offers'));
    echo json_encode(['ok' => $ok]);
    exit(0);
}

$card = Demo::card(name: 'Рубашка льняная');
echo json_encode([
    'gallery' => $card['GALLERY'],
    'gallery_loads' => Fixtures::loads(source: 'gallery'),
    'pickup_loads' => Fixtures::loads(source: 'pickup'),
], JSON_UNESCAPED_SLASHES);
