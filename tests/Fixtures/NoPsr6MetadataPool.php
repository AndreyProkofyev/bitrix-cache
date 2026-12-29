<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Fixtures;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Tag-aware pool without PSR-6 that computes and reports the given metadata.
 */
final class NoPsr6MetadataPool implements TagAwareCacheInterface
{
    /** @var array<string, mixed>|null */
    public ?array $reported = [];

    /**
     * @param mixed[]|null $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        $save = true;
        $value = $callback((new TagAwareAdapter(new ArrayAdapter()))->getItem($key), $save);
        $metadata = $this->reported;

        return $value;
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
