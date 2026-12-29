<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Fixtures;

use RuntimeException;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Tag-aware pool with switchable failures. Parameter names differ from the contract on purpose.
 */
final class FailingPool implements TagAwareCacheInterface
{
    /** @var 'ok'|'false'|'throw' */
    public string $invalidateMode = 'ok';

    /** @var 'ok'|'false'|'throw' */
    public string $clearMode = 'ok';

    /**
     * before: fails before computing; unsaved: computes and fails before writing; after: fails after writing.
     *
     * @var 'ok'|'before'|'unsaved'|'after'
     */
    public string $getMode = 'ok';

    /** When set, only calls containing this tag fail. */
    public ?string $failingTag = null;

    public string $message = 'storage down';

    public function __construct(private readonly TagAwareCacheInterface $inner)
    {
    }

    /**
     * @param mixed[]|null $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        if ($this->getMode === 'before') {
            throw new RuntimeException($this->message);
        }
        if ($this->getMode === 'unsaved') {
            $this->inner->get($key, static function (ItemInterface $item, bool &$save) use ($callback): mixed {
                $value = $callback($item, $save);
                $save = false;

                return $value;
            }, $beta, $metadata);

            throw new RuntimeException($this->message);
        }
        $value = $this->inner->get($key, $callback, $beta, $metadata);
        if ($this->getMode === 'after') {
            throw new RuntimeException($this->message);
        }

        return $value;
    }

    public function delete(string $key): bool
    {
        return $this->inner->delete($key);
    }

    /**
     * @param array<array-key, string> $labels
     */
    public function invalidateTags(array $labels): bool
    {
        if ($this->failingTag !== null && !in_array($this->failingTag, $labels, true)) {
            return $this->inner->invalidateTags($labels);
        }

        return match ($this->invalidateMode) {
            'ok' => $this->inner->invalidateTags($labels),
            'false' => false,
            'throw' => throw new RuntimeException($this->message),
        };
    }

    public function clear(): bool
    {
        return match ($this->clearMode) {
            'ok' => true,
            'false' => false,
            'throw' => throw new RuntimeException($this->message),
        };
    }
}
