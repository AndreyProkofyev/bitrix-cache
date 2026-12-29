<?php

declare(strict_types=1);

use Examples\Storefront\Local\Classes\IblockCodeResolver;
use Examples\Storefront\Support\ComponentHtml;
use Examples\Storefront\Support\Demo;
use Examples\Storefront\Support\Fixtures;
use Proand\Bitrix\Cache\TaggedCache;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/examples/storefront/support/Demo.php';

$error = static function (callable $call): string {
    try {
        $call();
    } catch (LogicException $e) {
        return $e->getMessage();
    }

    return '';
};

$locator = Demo::boot();
$resolver = $locator->get(id: IblockCodeResolver::class);
$ids = $resolver->ids('catalog', 'offers');
$resolver->ids('catalog', 'offers');
$out['ids'] = count($ids);
$out['lookups'] = Fixtures::loads(source: 'iblocks');

$cache = $locator->get(id: TaggedCache::class);
$out['missing'] = $error(static fn (): mixed => $cache->remember(namespace: 'card', key: 'k', ttl: 60, iblockIds: $resolver->ids('catalog', 'brands'), load: static fn (): string => 'incomplete'));
$out['missing_again'] = $error(static fn (): int => $resolver->id(code: 'brands'));
$out['after_missing'] = Fixtures::loads(source: 'iblocks');

Demo::fire(event: 'OnAfterIBlockAdd', fields: Fixtures::addIblock(code: 'catalog'));
$out['ambiguous'] = $error(static fn (): int => $resolver->id(code: 'catalog'));
$out['ambiguous_again'] = $error(static fn (): int => $resolver->id(code: 'catalog'));
$out['after_ambiguous'] = Fixtures::loads(source: 'iblocks');

Demo::boot();
$card = static fn (): array => Demo::card(name: 'Пальто шерстяное');
$card();
ComponentHtml::reset();
ComponentHtml::render(build: $card);
$out['registered'] = count(array_unique(CIBlock::$registeredTags));
$out['loads'] = Fixtures::loads(source: 'gallery') . '/' . Fixtures::loads(source: 'pickup');
$event = Fixtures::updateElement(iblockCode: 'pickup_points', element: 'center', changes: ['NAME' => 'new']);
# Without the native tag the HTML would stay; dispatching the event alone keeps it.
Bitrix\Main\EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementUpdate', $event);
$out['html_before'] = ComponentHtml::render(build: $card)['PICKUP_POINTS'][0]['NAME'];
$out['data_before'] = $card()['PICKUP_POINTS'][0]['NAME'];
CIBlock::clearIblockTagCache((int) $event['IBLOCK_ID']);
$out['html_after'] = ComponentHtml::render(build: $card)['PICKUP_POINTS'][0]['NAME'];
$out['kids'] = Demo::card(name: 'Пальто детское')['GALLERY'];

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
