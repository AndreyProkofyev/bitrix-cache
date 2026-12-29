<?php

declare(strict_types=1);

# local/php_interface/handlers.php

use Bitrix\Main\DI\ServiceLocator;
use Proand\Bitrix\Cache\IblockCacheInvalidator;

#region Register iblock invalidation
ServiceLocator::getInstance()->get(id: IblockCacheInvalidator::class)->register();
#endregion Register iblock invalidation
