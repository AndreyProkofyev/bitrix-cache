<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Fixtures;

use Psr\Log\NullLogger;

/**
 * A NullLogger subclass that does log.
 */
final class CustomNullLogger extends NullLogger
{
    /** @var list<string> */
    public array $levels = [];

    /**
     * @param array<array-key, mixed> $context
     */
    public function log(mixed $level, mixed $message, array $context = []): void
    {
        $this->levels[] = (string) $level;
    }
}
