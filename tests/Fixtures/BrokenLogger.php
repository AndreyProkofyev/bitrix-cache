<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Fixtures;

use Psr\Log\AbstractLogger;
use RuntimeException;

/**
 * A logger whose every write fails.
 */
final class BrokenLogger extends AbstractLogger
{
    public int $attempts = 0;

    /**
     * @param array<array-key, mixed> $context
     */
    public function log(mixed $level, mixed $message, array $context = []): void
    {
        ++$this->attempts;

        throw new RuntimeException('logger down');
    }
}
