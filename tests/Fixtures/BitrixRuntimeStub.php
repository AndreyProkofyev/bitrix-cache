<?php

declare(strict_types=1);

namespace Bitrix\Main {
    if (!class_exists(EventManager::class, false)) {
        class EventManager
        {
            private static ?self $instance = null;

            /** @var list<array{module: string, event: string, callback: callable}> */
            public array $handlers = [];

            public static function getInstance(): self
            {
                return self::$instance ??= new self();
            }

            public static function reset(): void
            {
                self::$instance = new self();
            }

            public function addEventHandler(string $fromModuleId, string $eventType, callable $callback, mixed $includeFile = false, int $sort = 100): int
            {
                return $this->addEventHandlerCompatible($fromModuleId, $eventType, $callback, $includeFile, $sort);
            }

            public function removeEventHandler(string $fromModuleId, string $eventType, int $iEventHandlerKey): bool
            {
                return true;
            }

            public function addEventHandlerCompatible(string $fromModuleId, string $eventType, callable $callback, mixed $includeFile = false, int $sort = 100): int
            {
                $this->handlers[] = [
                    'module' => $fromModuleId,
                    'event' => $eventType,
                    'callback' => $callback,
                ];

                return count($this->handlers);
            }

            public function dispatch(string $fromModuleId, string $eventType, mixed ...$args): void
            {
                foreach ($this->handlers as $handler) {
                    if ($handler['module'] === $fromModuleId && $handler['event'] === $eventType) {
                        ($handler['callback'])(...$args);
                    }
                }
            }
        }
    }
}

namespace {
    if (!class_exists('CIBlock', false)) {
        class CIBlock
        {
            private static int $enableClearTagCache = 0;

            /** @var list<int> */
            public static array $clearedTags = [];

            /** @var list<int> */
            public static array $registeredTags = [];

            public static bool $failOnClear = false;

            public static function reset(): void
            {
                self::$enableClearTagCache = 0;
                self::$clearedTags = [];
                self::$registeredTags = [];
                self::$failOnClear = false;
            }

            public static function enableClearTagCache(): void
            {
                self::$enableClearTagCache++;
            }

            public static function disableClearTagCache(): void
            {
                self::$enableClearTagCache--;
            }

            public static function isEnabledClearTagCache(): bool
            {
                return self::$enableClearTagCache >= 0;
            }

            public static function clearIblockTagCache(int $iblock_id): void
            {
                if (self::$failOnClear) {
                    throw new \RuntimeException('native cache down');
                }

                if ($iblock_id > 0 && self::isEnabledClearTagCache()) {
                    self::$clearedTags[] = $iblock_id;
                }
            }

            public static function registerWithTagCache(int $iblock_id): void
            {
                if ($iblock_id > 0) {
                    self::$registeredTags[] = $iblock_id;
                }
            }
        }
    }
}
