<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Throwable;

/**
 * @internal The single place that talks to PSR-3 implementations (psr/log 1.1, 2.x and 3.x).
 *           Calls are positional because implementations may rename parameters.
 *           Only the exact NullLogger class counts as disabled; subclasses may log.
 *           A failing logger never replaces the outcome of a cache operation.
 */
final readonly class LoggerAdapter
{
    private function __construct(
        private LoggerInterface $logger,
        public bool $enabled,
    ) {
    }

    public static function create(?LoggerInterface $logger): self
    {
        $logger ??= new NullLogger();

        return new self(logger: $logger, enabled: $logger::class !== NullLogger::class);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context): bool
    {
        if (!$this->enabled) {
            return false;
        }

        try {
            $this->logger->log($level, $message, $context);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Writes an error that must not be lost: without a working logger it goes to the PHP error log.
     * The context must hold only technical metadata.
     *
     * @param array<string, scalar|null> $context
     */
    public function failure(string $message, array $context): void
    {
        if ($this->log(level: LogLevel::ERROR, message: $message, context: $context)) {
            return;
        }

        try {
            error_log('proand/bitrix-cache: ' . $message . ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (Throwable) {
            # The last resort failed as well; the caller still continues.
        }
    }
}
