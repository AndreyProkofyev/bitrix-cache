<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Fixtures;

use Psr\Log\AbstractLogger;

/**
 * In-memory PSR-3 logger for tests.
 */
final class SpyLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    /**
     * $message is mixed so the spy stays compatible with psr/log 1.x, 2.x and 3.x.
     *
     * @param array<array-key, mixed> $context
     */
    public function log(mixed $level, mixed $message, array $context = []): void
    {
        $this->records[] = [
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    public function reset(): void
    {
        $this->records = [];
    }

    /**
     * @return list<string>
     */
    public function levels(): array
    {
        return array_map(static fn (array $r): string => $r['level'], $this->records);
    }

    /**
     * @return list<array{level: string, message: string, context: array<array-key, mixed>}>
     */
    public function at(string $level): array
    {
        return array_values(array_filter($this->records, static fn (array $r): bool => $r['level'] === $level));
    }

    /**
     * Serialized view of every record, with exceptions reduced to their message, for leak checks.
     */
    public function dump(): string
    {
        return serialize(array_map(static function (array $r): array {
            $r['context'] = array_map(
                static fn (mixed $v): mixed => $v instanceof \Throwable ? $v::class . ': ' . $v->getMessage() : $v,
                $r['context'],
            );

            return $r;
        }, $this->records));
    }
}

