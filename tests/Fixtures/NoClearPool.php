<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Fixtures;

use Symfony\Contracts\Cache\TagAwareCacheInterface;

class NoClearPool implements TagAwareCacheInterface
{
    /**
     * @param mixed[]|null $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        return null;
    }

    public function delete(string $key): bool
    {
        return true;
    }

    public function invalidateTags(array $labels): bool
    {
        return true;
    }
}
