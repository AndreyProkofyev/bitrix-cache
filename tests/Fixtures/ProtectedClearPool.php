<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Fixtures;

final class ProtectedClearPool extends NoClearPool
{
    protected function clear(): bool
    {
        return true;
    }
}
