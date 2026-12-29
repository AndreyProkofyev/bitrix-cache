<?php

declare(strict_types=1);

# local/classes/Catalog/GalleryLoader.php — прикладной загрузчик галереи товара.

namespace Examples\Storefront\Local\Classes;

use Examples\Storefront\Support\Fixtures;

final readonly class GalleryLoader
{
    public function __construct(private IblockCodeResolver $iblockIds)
    {
    }

    /**
     * @return list<string>
     */
    public function loadByProduct(int $productId): array
    {
        #region Build gallery from product and offers
        Fixtures::countLoad(source: 'gallery');
        $product = Fixtures::element(iblockId: $this->iblockIds->id(code: 'catalog'), elementId: $productId);
        $photos = $product['PHOTOS'] ?? [];
        foreach (Fixtures::offersOf(productId: $productId) as $offer) {
            $photos = [...$photos, ...$offer['PHOTOS']];
        }

        return array_values(array_unique($photos));
        #endregion Build gallery from product and offers
    }
}
