<?php

declare(strict_types=1);

# php examples/storefront/run.php — живые сценарии кеша витрины без установленного Битрикса.

use Bitrix\Main\EventManager;
use Examples\Storefront\Local\Classes\IblockCodeResolver;
use Examples\Storefront\Local\Classes\SectionShowcase;
use Examples\Storefront\Support\ComponentHtml;
use Examples\Storefront\Support\Demo;
use Examples\Storefront\Support\Fixtures;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/support/Demo.php';

$failures = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    ++$checks;
    $failures += $ok ? 0 : 1;
    echo $ok ? '    ✓ ' : '    ✗ ', $what, "\n";
};
$loads = static fn (): string => Fixtures::loads(source: 'gallery') . '/' . Fixtures::loads(source: 'pickup');
$event = static function (string $event, array $fields, string $what): void {
    Demo::fire(event: $event, fields: $fields);
    echo "    событие {$event}: {$what}\n";
};
$show = static fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$coat = 'Пальто шерстяное';

#region Case 1. Product card with SKU gallery
echo "Кейс 1. Карточка товара с торговыми предложениями (catalog.element/result_modifier.php)\n";
Demo::boot();

$first = Demo::card(name: $coat);
$second = Demo::card(name: $coat);
echo '    галерея «', $coat, '»: ', $show($first['GALLERY']), "\n";
echo '    загрузки галереи / пунктов выдачи после двух показов: ', $loads(), "\n";
$check($loads() === '1/1' && $second === $first, 'повторный показ отдан из кеша');
$check(in_array('/upload/coat-grey-1.jpg', $first['GALLERY'], true), 'галерея содержит фото торговых предложений');

$event('OnAfterIBlockElementUpdate', Fixtures::updateElement(iblockCode: 'offers', element: 'wool-coat-m-grey', changes: ['PHOTOS' => ['/upload/coat-grey-new.jpg']]), 'редактор заменил фото предложения');
$afterOffer = Demo::card(name: $coat);
echo '    галерея: ', $show($afterOffer['GALLERY']), "\n";
echo '    загрузки галереи / пунктов выдачи: ', $loads(), "\n";
$check($loads() === '2/1' && in_array('/upload/coat-grey-new.jpg', $afterOffer['GALLERY'], true), 'правка предложения пересчитала только галерею');

$event('OnAfterIBlockElementUpdate', Fixtures::updateElement(iblockCode: 'catalog', element: $coat, changes: ['PHOTOS' => ['/upload/coat-2.jpg']]), 'редактор заменил фото товара');
$afterProduct = Demo::card(name: $coat);
echo '    галерея: ', $show($afterProduct['GALLERY']), "\n";
echo '    загрузки галереи / пунктов выдачи: ', $loads(), "\n";
$check($loads() === '3/1' && $afterProduct['GALLERY'][0] === '/upload/coat-2.jpg', 'правка товара пересчитала галерею, пункты выдачи остались в кеше');

$kids = Demo::card(name: 'Пальто детское');
$check($kids['CODE'] === $afterProduct['CODE'] && $kids['GALLERY'] === ['/upload/kids-coat-1.jpg'], 'товары с одинаковым CODE получают каждый свою галерею');
$before = Fixtures::loads(source: 'gallery');
$empty = Demo::card(name: $coat, arResult: ['CODE' => '']);
$check($empty['GALLERY'] === [] && Fixtures::loads(source: 'gallery') === $before, 'без ID элемента галерея не кешируется');
#endregion Case 1. Product card with SKU gallery

#region Case 1b. Component HTML cache
echo "\n    HTML-кеш компонента поверх прогретого кеша данных\n";
$render = static fn (): mixed => ComponentHtml::render(build: static fn (): array => Demo::card(name: $coat));
ComponentHtml::reset();
$render();
ComponentHtml::drop();
$before = $loads();
$render();
$check($loads() === $before, 'HTML перестроен из прогретого кеша данных');
$render();
$check(ComponentHtml::$builds === 2, 'сохранённый HTML отдаётся без result_modifier.php');
$event('OnAfterIBlockElementUpdate', Fixtures::updateElement(iblockCode: 'pickup_points', element: 'center', changes: ['NAME' => 'Пункт выдачи «Центральный»']), 'переименован пункт выдачи');
$html = $render();
$check($html['PICKUP_POINTS'][0]['NAME'] === 'Пункт выдачи «Центральный»', 'правка пунктов выдачи обновила HTML карточки');
$event('OnAfterIBlockElementUpdate', Fixtures::updateElement(iblockCode: 'offers', element: 'wool-coat-l-grey', changes: ['PHOTOS' => ['/upload/coat-grey-4.jpg']]), 'снова изменено предложение');
$html = $render();
$check(in_array('/upload/coat-grey-4.jpg', $html['GALLERY'], true), 'правка предложения обновила HTML карточки');
$event('OnAfterIBlockElementUpdate', Fixtures::updateElement(iblockCode: 'catalog', element: $coat, changes: ['PHOTOS' => ['/upload/coat-3.jpg']]), 'снова изменён товар');
$html = $render();
$check($html['GALLERY'][0] === '/upload/coat-3.jpg', 'правка товара обновила HTML карточки');
#endregion Case 1b. Component HTML cache

#region Case 2. Iblock code to ID without extra SQL
echo "\nКейс 2. Символьный код инфоблока => ID без лишних SQL\n";
$locator = Demo::boot();
$check(count(EventManager::getInstance()->handlers) === 11, 'у нового сценария только свой набор подписок');
$iblockIds = $locator->get(id: IblockCodeResolver::class);

$id = $iblockIds->id(code: 'catalog');
$check($id > 0 && $iblockIds->id(code: 'catalog') === $id && Fixtures::loads(source: 'iblocks') === 1, 'повторный резолв кода при прогретом кеше не делает запросов');

$fail = static function (string $code) use ($iblockIds): string {
    try {
        $iblockIds->ids('catalog', $code);
    } catch (LogicException $e) {
        return $e->getMessage();
    }

    return '';
};
$message = $fail('brands');
$fail('brands');
echo "    {$message}\n";
$check($message !== '' && Fixtures::loads(source: 'iblocks') === 3, 'два поиска отсутствующего кода дают два обращения к «БД»');

$event('OnAfterIBlockAdd', Fixtures::addIblock(code: 'catalog', type: 'news'), 'создан инфоблок другого типа с тем же кодом');
$message = $fail('catalog');
echo "    {$message}\n";
$check(str_contains($message, '(catalog)') && str_contains($message, '(news)'), 'неоднозначный код перечисляет конфликтующие инфоблоки');

$locator = Demo::boot();
$iblockIds = $locator->get(id: IblockCodeResolver::class);
$offers = $iblockIds->id(code: 'offers');
CIBlock::disableClearTagCache();
try {
    $event('OnAfterIBlockUpdate', Fixtures::changeIblockCode(from: 'offers', to: 'sku'), 'импорт сменил код инфоблока при отключённой автоматической очистке');
} finally {
    CIBlock::enableClearTagCache();
}
$ok = $locator->get(id: IblockCacheInvalidator::class)->invalidateIblocksAndMeta($offers);
echo "    после фиксации: явный сброс инфоблока и карты кодов\n";
$stale = true;
try {
    $iblockIds->id(code: 'offers');
} catch (LogicException) {
    $stale = false;
}
$check($ok && !$stale && $iblockIds->id(code: 'sku') === $offers, 'старый код больше не разрешается, новый даёт тот же ID');
#endregion Case 2. Iblock code to ID without extra SQL

#region Case 3. Section showcase and promo tag
echo "\nКейс 3. Витрина разделов и сезонный промо-блок (extraTags)\n";
$locator = Demo::boot();
$showcase = new SectionShowcase(cache: $locator->get(id: TaggedCache::class), iblockIds: $locator->get(id: IblockCodeResolver::class));
$both = static fn (): string => Fixtures::loads(source: 'menu') . '/' . Fixtures::loads(source: 'promo');
$sections = $showcase->sections();
$showcase->seasonalPromo();
$showcase->sections();
$showcase->seasonalPromo();
echo '    меню разделов: ', implode(', ', array_column($sections, 'NAME')), "\n";
$check($both() === '1/1', 'меню разделов и промо-блок отданы из кеша');

$event('OnAfterIBlockSectionUpdate', Fixtures::updateSection(sectionCode: 'sale', name: 'Зимняя распродажа', sort: 50), 'раздел «Распродажа» переименован и поднят выше');
$sections = $showcase->sections();
$promo = $showcase->seasonalPromo();
echo '    меню разделов после правки: ', implode(', ', array_column($sections, 'NAME')), "\n";
$check($both() === '2/2' && $sections[0]['NAME'] === 'Зимняя распродажа' && $promo['sections'][0] === 'Зимняя распродажа', 'правка раздела сбросила меню и зависящий от каталога промо-блок');

$showcase->resetSeasonalPromo();
echo "    бизнес-сброс: маркетинг вызвал invalidateTags('promo.seasonal')\n";
$showcase->sections();
$showcase->seasonalPromo();
echo '    загрузки меню / промо-блока: ', $both(), "\n";
$check($both() === '2/3', 'сброс по тегу promo.seasonal не тронул меню разделов');
#endregion Case 3. Section showcase and promo tag

#region Case 4. Same code on another backend
echo "\nКейс 4. Тот же код поверх файлового пула между процессами\n";
$directory = sys_get_temp_dir() . '/bitrix-cache-example-' . bin2hex(random_bytes(4));
$locator = Demo::boot(directory: $directory);
$worker = static function (string $mode) use ($directory): array {
    $process = proc_open([PHP_BINARY, __DIR__ . '/support/worker.php', $directory, $mode], [1 => ['pipe', 'w']], $pipes);
    if ($process === false) {
        throw new RuntimeException('Cannot start the worker process.');
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
};

try {
    $shirt = Demo::card(name: 'Рубашка льняная');
    $check($locator->get(id: TagAwareCacheInterface::class) instanceof TagAwareAdapter && is_dir($directory), 'карточка записана в файловый пул');

    $other = $worker('read');
    echo '    второй процесс: загрузок галереи ', $other['gallery_loads'], ', пунктов выдачи ', $other['pickup_loads'], "\n";
    $check($other === ['gallery' => $shirt['GALLERY'], 'gallery_loads' => 0, 'pickup_loads' => 0], 'другой процесс получил галерею и пункты выдачи из файлового пула');

    $check($worker('invalidate') === ['ok' => true], 'сброс инфоблока предложений в третьем процессе');
    $fourth = $worker('read');
    echo '    четвёртый процесс: загрузок галереи ', $fourth['gallery_loads'], ', пунктов выдачи ', $fourth['pickup_loads'], "\n";
    $check($fourth['gallery_loads'] === 1 && $fourth['pickup_loads'] === 0, 'после адресного сброса пересчитана только галерея');
} finally {
    $locator->get(id: TaggedCache::class)->clear();
    if (is_dir($directory)) {
        $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($tree as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
#endregion Case 4. Same code on another backend

echo "\n", $failures === 0 ? "Все проверки пройдены ({$checks})." : "Провалено проверок: {$failures} из {$checks}.", "\n";
exit($failures === 0 ? 0 : 1);
