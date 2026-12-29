<?php

declare(strict_types=1);

# Минимальные заглушки API Битрикс для запуска примера без установленного Битрикса.
# В проекте эти классы даёт ядро. События здесь вызываются так же, как их вызывает ядро.

namespace Bitrix\Main {
    final class EventManager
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

        public function addEventHandlerCompatible(string $fromModuleId, string $eventType, callable $callback): int
        {
            $this->handlers[] = ['module' => $fromModuleId, 'event' => $eventType, 'callback' => $callback];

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

    final class Loader
    {
        public static function includeModule(string $moduleName): bool
        {
            return $moduleName === 'iblock';
        }
    }
}

namespace Bitrix\Main\DI {
    final class ServiceLocator
    {
        private static ?self $instance = null;

        /** @var array<string, array{className?: string, constructor?: \Closure}> */
        private array $services = [];

        /** @var array<string, mixed> */
        private array $instantiated = [];

        public static function getInstance(): self
        {
            return self::$instance ??= new self();
        }

        public static function reset(): void
        {
            self::$instance = new self();
        }

        /**
         * @param array{className?: string, constructor?: \Closure} $configuration
         */
        public function addInstanceLazy(string $id, array $configuration): void
        {
            $this->services[$id] = $configuration;
        }

        public function get(string $id): mixed
        {
            if (isset($this->instantiated[$id])) {
                return $this->instantiated[$id];
            }
            $config = $this->services[$id] ?? throw new \RuntimeException('Service is not registered: ' . $id);
            if (isset($config['constructor'])) {
                $object = $config['constructor']();
            } else {
                $class = $config['className'] ?? throw new \RuntimeException('No factory: ' . $id);
                $object = new $class();
            }

            return $this->instantiated[$id] = $object;
        }
    }
}

namespace {
    use Examples\Storefront\Support\ComponentHtml;
    use Examples\Storefront\Support\Fixtures;

    final class CIBlockResult
    {
        /**
         * @param list<array{ID: string, CODE: string, IBLOCK_TYPE_ID: string}> $rows
         */
        public function __construct(private array $rows)
        {
        }

        /**
         * @return array{ID: string, CODE: string, IBLOCK_TYPE_ID: string}|false
         */
        public function Fetch(): array|false
        {
            return array_shift($this->rows) ?? false;
        }
    }

    final class CIBlock
    {
        private static int $enabled = 0;

        /** @var list<int> */
        public static array $clearedTags = [];

        /** @var list<int> */
        public static array $registeredTags = [];

        public static function reset(): void
        {
            self::$enabled = 0;
            self::$clearedTags = [];
            self::$registeredTags = [];
            ComponentHtml::reset();
        }

        public static function enableClearTagCache(): void
        {
            ++self::$enabled;
        }

        public static function disableClearTagCache(): void
        {
            --self::$enabled;
        }

        public static function isEnabledClearTagCache(): bool
        {
            return self::$enabled >= 0;
        }

        public static function clearIblockTagCache(int $iblock_id): void
        {
            if ($iblock_id > 0 && self::isEnabledClearTagCache()) {
                self::$clearedTags[] = $iblock_id;
                ComponentHtml::clear(iblockId: $iblock_id);
            }
        }

        public static function registerWithTagCache(int $iblock_id): void
        {
            if ($iblock_id > 0) {
                self::$registeredTags[] = $iblock_id;
                ComponentHtml::register(iblockId: $iblock_id);
            }
        }

        /**
         * @param array<string, string> $arOrder
         * @param array<string, mixed> $arFilter
         */
        public static function GetList(array $arOrder = [], array $arFilter = []): CIBlockResult
        {
            return new CIBlockResult(rows: Fixtures::iblocksByCode(code: (string) ($arFilter['=CODE'] ?? '')));
        }
    }
}
