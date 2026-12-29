<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Fixtures;

use Symfony\Component\Cache\Adapter\TagAwareAdapter;

/**
 * PSR-6 tag-aware pool that stores the value and reports the given metadata.
 */
final class MetadataPool extends TagAwareAdapter
{
    /** @var array<string, mixed>|null */
    public ?array $reported = [];

    /**
     * @param mixed[]|null $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        $value = parent::get($key, $callback, $beta, $metadata);
        $metadata = $this->reported;

        return $value;
    }
}
