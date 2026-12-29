<?php

declare(strict_types=1);

# local/classes/Catalog/SectionShowcase.php интернет-магазина товаров: витрина разделов и сезонный промо-блок.

namespace Examples\Storefront\Local\Classes;

use Examples\Storefront\Support\Fixtures;
use Proand\Bitrix\Cache\TaggedCache;

final readonly class SectionShowcase
{
    public const string PROMO_TAG = 'promo.seasonal';

    public function __construct(
        private TaggedCache $cache,
        private IblockCodeResolver $iblockIds,
    ) {
    }

    /**
     * @return list<array{CODE: string, NAME: string, SORT: int}>
     */
    public function sections(): array
    {
        #region Section menu
        return $this->cache->remember(
            namespace: 'catalog.sections',
            key: 'menu',
            ttl: 3600,
            iblockIds: $this->iblockIds->ids('catalog'),
            load: static fn (): array => Fixtures::sections(consumer: 'menu'),
        );
        #endregion Section menu
    }

    /**
     * Промо-блок зависит от разделов каталога и от своего бизнес-тега:
     * маркетинг может сбросить только промо, не трогая меню разделов.
     *
     * @return array{title: string, sections: list<string>}
     */
    public function seasonalPromo(): array
    {
        #region Seasonal promo
        return $this->cache->remember(
            namespace: 'promo.seasonal',
            key: 'block',
            ttl: 3600,
            iblockIds: $this->iblockIds->ids('catalog'),
            load: static function (): array {
                $sections = Fixtures::sections(consumer: 'promo');

                return [
                    'title' => 'Сезонная подборка',
                    'sections' => array_column($sections, 'NAME'),
                ];
            },
            extraTags: [self::PROMO_TAG],
        );
        #endregion Seasonal promo
    }

    public function resetSeasonalPromo(): void
    {
        #region Reset seasonal promo
        $this->cache->invalidateTags(self::PROMO_TAG);
        #endregion Reset seasonal promo
    }
}
