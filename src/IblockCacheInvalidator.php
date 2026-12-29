<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache;

use Bitrix\Main\EventManager;
use CIBlock;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Throwable;

/**
 * Subscribes to Bitrix iblock events and invalidates dependent TaggedCache entries.
 *
 * Element and property events are always handled. Sections and iblock add/update/delete are handled by default;
 * pass the matching flag as false to opt out.
 * Failures never escape an event handler, so saving an iblock element continues.
 * Every failed step is logged once and the remaining steps still run.
 */
final class IblockCacheInvalidator
{
    /** @var list<string> */
    public const array ELEMENT_EVENTS = [
        'OnAfterIBlockElementAdd',
        'OnAfterIBlockElementUpdate',
        'OnAfterIBlockElementDelete',
    ];

    /** @var list<string> */
    public const array PROPERTY_EVENTS = [
        'OnAfterIBlockElementSetPropertyValues',
        'OnAfterIBlockElementSetPropertyValuesEx',
    ];

    /** @var list<string> */
    public const array SECTION_EVENTS = [
        'OnAfterIBlockSectionAdd',
        'OnAfterIBlockSectionUpdate',
        'OnAfterIBlockSectionDelete',
    ];

    /** @var list<string> */
    public const array IBLOCK_EVENTS = [
        'OnAfterIBlockAdd',
        'OnAfterIBlockUpdate',
    ];

    /** Fired by the core after the iblock row is deleted. */
    public const string IBLOCK_DELETE_EVENT = 'OnAfterIBlockDelete';

    private readonly TaggedCache $cache;
    /** @var list<string> */
    private readonly array $iblockMetaTags;
    private readonly LoggerAdapter $logger;
    private readonly ?Closure $onError;
    private bool $registered = false;

    /**
     * @param (Closure(Throwable): void)|null $onError Optional observer of an invalidation failure after it was logged.
     * @param list<string> $iblockMetaTags Custom tags invalidated when an iblock itself is added, updated or deleted.
     * @param bool $onlyAdminAndCli When true, register() subscribes only in the admin section or CLI.
     * @param (Closure(): bool)|null $contextMatcher Optional override of the admin/CLI context check in register().
     *                                               It is not passed to eventDefinitions().
     * @param LoggerInterface|null $logger Optional PSR-3 logger. Defaults to NullLogger (no output).
     *                                     Invalidation failures go to the PHP error log when the logger is absent or fails.
     *                                     Raw event fields and element properties are never written to the log.
     */
    public function __construct(
        TaggedCache|TagAwareCacheInterface $cache,
        ?Closure $onError = null,
        array $iblockMetaTags = [],
        private readonly bool $handleSections = true,
        private readonly bool $handleIblocks = true,
        private readonly bool $onlyAdminAndCli = false,
        private readonly ?Closure $contextMatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = LoggerAdapter::create(logger: $logger);
        # A pool gets the same logger; an already built TaggedCache keeps the logger it was constructed with.
        $this->cache = $cache instanceof TaggedCache ? $cache : new TaggedCache(cache: $cache, logger: $logger);
        $this->onError = $onError;
        $this->iblockMetaTags = TaggedCache::normalizeTags(tags: $iblockMetaTags);
    }

    /**
     * Returns event definitions in the standard array format accepted by
     * proand/bitrix-events EventRegistrar::boot(..., extraDefinitions: ...).
     *
     * @return list<array{
     *     module: string,
     *     event: string,
     *     callback: Closure,
     *     sort: int,
     *     compatible: bool,
     *     contexts: list<string>
     * }>
     */
    public function eventDefinitions(): array
    {
        $contexts = $this->onlyAdminAndCli ? ['admin', 'cli'] : ['public', 'admin', 'cli'];

        $groups = [
            [self::ELEMENT_EVENTS, $this->onFieldsChange(...)],
            [self::PROPERTY_EVENTS, $this->onPropertyChange(...)],
            [$this->handleSections ? self::SECTION_EVENTS : [], $this->onFieldsChange(...)],
            [$this->handleIblocks ? self::IBLOCK_EVENTS : [], $this->onIblockChange(...)],
            [$this->handleIblocks ? [self::IBLOCK_DELETE_EVENT] : [], $this->onIblockDelete(...)],
        ];
        $definitions = [];
        foreach ($groups as [$events, $handler]) {
            foreach ($events as $event) {
                $definitions[] = self::definition(
                    event: $event,
                    callback: function (mixed ...$args) use ($handler, $event): void {
                        try {
                            $handler($event, ...$args);
                        } catch (Throwable $error) {
                            $this->report(event: $event, iblockId: null, level: 'handler', error: $error);
                        }
                    },
                    contexts: $contexts,
                );
            }
        }

        return $definitions;
    }

    /**
     * @param list<string> $contexts
     * @return array{module: string, event: string, callback: Closure, sort: int, compatible: bool, contexts: list<string>}
     */
    private static function definition(string $event, Closure $callback, array $contexts): array
    {
        return [
            'module' => 'iblock',
            'event' => $event,
            'callback' => $callback,
            'sort' => 100,
            'compatible' => true,
            'contexts' => $contexts,
        ];
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        if (!$this->shouldRegisterInCurrentContext()) {
            $this->logger->log(level: LogLevel::DEBUG, message: 'Skipped iblock cache invalidator registration on a public hit', context: [
                'only_admin_and_cli' => true,
            ]);

            return;
        }

        $events = EventManager::getInstance();
        $definitions = $this->eventDefinitions();

        foreach ($definitions as $definition) {
            $events->addEventHandlerCompatible(
                fromModuleId: $definition['module'],
                eventType: $definition['event'],
                callback: $definition['callback'],
            );
        }

        $this->registered = true;
        $this->logger->log(level: LogLevel::DEBUG, message: 'Registered iblock cache invalidator handlers', context: [
            'handlers' => count($definitions),
            'only_admin_and_cli' => $this->onlyAdminAndCli,
        ]);
    }

    /**
     * By default handlers are registered in every context.
     * With onlyAdminAndCli, public hits skip subscription unless the request is the admin section or CLI.
     * A custom contextMatcher, when given, replaces that built-in check.
     */
    private function shouldRegisterInCurrentContext(): bool
    {
        if (!$this->onlyAdminAndCli) {
            return true;
        }

        if ($this->contextMatcher instanceof \Closure) {
            return ($this->contextMatcher)();
        }

        return (defined('ADMIN_SECTION') && ADMIN_SECTION === true) || PHP_SAPI === 'cli';
    }

    public function isRegistered(): bool
    {
        return $this->registered;
    }

    /**
     * Explicit flush of both native Bitrix HTML tag cache and Symfony data cache.
     * Use after bulk import (once CIBlock::enableClearTagCache() is called),
     * direct SQL writes, or after application DB transaction COMMIT.
     * This does not drop iblockMetaTags: after changing an iblock itself, use invalidateIblocksAndMeta().
     * Both levels are attempted; the first exception is rethrown afterwards.
     */
    public function invalidateIblock(int $iblockId): bool
    {
        return $this->flushManually(iblockIds: [$iblockId], withMeta: false);
    }

    public function invalidateIblocks(int ...$iblockIds): bool
    {
        if ($iblockIds === []) {
            return true;
        }

        return $this->flushManually(iblockIds: array_values(array_unique($iblockIds)), withMeta: false);
    }

    /**
     * Explicit flush of the native HTML tags, the Symfony data and iblockMetaTags.
     * Every level is attempted independently; the first exception is rethrown afterwards.
     */
    public function invalidateIblocksAndMeta(int ...$iblockIds): bool
    {
        return $this->flushManually(iblockIds: array_values(array_unique($iblockIds)), withMeta: true);
    }

    /**
     * @param list<int> $iblockIds
     */
    private function flushManually(array $iblockIds, bool $withMeta): bool
    {
        $steps = [];
        foreach ($iblockIds as $iblockId) {
            TaggedCache::iblockTag(iblockId: $iblockId);
            $steps[] = static function () use ($iblockId): void {
                CIBlock::clearIblockTagCache($iblockId);
            };
        }
        if ($iblockIds !== []) {
            $steps[] = count($iblockIds) === 1
                ? fn (): bool => $this->cache->invalidateIblock(iblockId: $iblockIds[0])
                : fn (): bool => $this->cache->invalidateIblocks(...$iblockIds);
        }
        if ($withMeta && $this->iblockMetaTags !== []) {
            $steps[] = fn (): bool => $this->cache->invalidateTags(...$this->iblockMetaTags);
        }

        $ok = true;
        $failure = null;
        foreach ($steps as $step) {
            try {
                if ($step() === false) {
                    $ok = false;
                }
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }

        if ($failure instanceof \Throwable) {
            throw $failure;
        }

        return $ok;
    }

    /**
     * Registers native Bitrix HTML cache tags for the given iblock IDs.
     * Call outside TaggedCache::remember() loader so tags are attached even on data cache hits.
     */
    public static function registerHtmlTags(int ...$iblockIds): void
    {
        $uniqueIds = array_values(array_unique($iblockIds));
        foreach ($uniqueIds as $iblockId) {
            TaggedCache::iblockTag(iblockId: $iblockId);
        }

        foreach ($uniqueIds as $iblockId) {
            CIBlock::registerWithTagCache($iblockId);
        }
    }

    /**
     * Element and section events share one signature: Add and Update pass fields with RESULT,
     * Delete passes the deleted row without it.
     */
    private function onFieldsChange(string $event, mixed $fields): void
    {
        if (!$this->acceptsFields(event: $event, fields: $fields)) {
            return;
        }

        $iblockId = self::positiveInt(value: $fields['IBLOCK_ID'] ?? null);
        if ($iblockId < 1) {
            $this->logInvalidIblockId(event: $event);

            return;
        }

        if ($this->dropData(event: $event, iblockId: $iblockId)) {
            $this->logInvalidated(event: $event, iblockId: $iblockId, tagsCount: 1);
        }
    }

    private function onPropertyChange(string $event, mixed $elementId, mixed $iblockId): void
    {
        if (!$this->isTagCacheEnabled(event: $event)) {
            return;
        }

        $id = self::positiveInt(value: $iblockId);
        if ($id < 1) {
            $this->logInvalidIblockId(event: $event);

            return;
        }

        $nativeCleared = $this->guard(event: $event, iblockId: $id, level: 'native', callback: static function () use ($id): void {
            CIBlock::clearIblockTagCache($id);
        });
        $dataCleared = $this->dropData(event: $event, iblockId: $id);
        if ($nativeCleared && $dataCleared) {
            $this->logInvalidated(event: $event, iblockId: $id, tagsCount: 1);
        }
    }

    private function onIblockChange(string $event, mixed $fields): void
    {
        if (!$this->acceptsFields(event: $event, fields: $fields)) {
            return;
        }

        $iblockId = self::positiveInt(value: $fields['ID'] ?? null);
        if ($iblockId < 1) {
            $iblockId = self::positiveInt(value: $fields['IBLOCK_ID'] ?? null);
        }
        if ($iblockId < 1) {
            $iblockId = self::positiveInt(value: $fields['RESULT'] ?? null);
        }

        $this->invalidateIblockAndMeta(event: $event, iblockId: $iblockId);
    }

    private function onIblockDelete(string $event, mixed $iblockId): void
    {
        if (!$this->isTagCacheEnabled(event: $event)) {
            return;
        }

        $this->invalidateIblockAndMeta(event: $event, iblockId: self::positiveInt(value: $iblockId));
    }

    private function invalidateIblockAndMeta(string $event, int $iblockId): void
    {
        if ($iblockId < 1) {
            $this->logInvalidIblockId(event: $event);
        }

        $ok = true;
        if ($this->iblockMetaTags !== []) {
            $ok = $this->guard(event: $event, iblockId: $iblockId > 0 ? $iblockId : null, level: 'meta', callback: fn (): bool => $this->cache->invalidateTags(...$this->iblockMetaTags));
        }

        if ($iblockId > 0) {
            $ok = $this->dropData(event: $event, iblockId: $iblockId) && $ok;
        }

        if ($ok && ($iblockId > 0 || $this->iblockMetaTags !== [])) {
            $this->logInvalidated(
                event: $event,
                iblockId: $iblockId > 0 ? $iblockId : null,
                tagsCount: count($this->iblockMetaTags) + ($iblockId > 0 ? 1 : 0),
            );
        }
    }

    /**
     * @phpstan-assert-if-true array<array-key, mixed> $fields
     */
    private function acceptsFields(string $event, mixed $fields): bool
    {
        if (!is_array($fields)) {
            $this->logInvalidIblockId(event: $event);

            return false;
        }

        if (!$this->isTagCacheEnabled(event: $event)) {
            return false;
        }

        if (self::isFailedResult(event: $event, fields: $fields)) {
            $this->logger->log(level: LogLevel::DEBUG, message: 'Skipped cache invalidation because the iblock operation failed', context: ['event' => $event]);

            return false;
        }

        return true;
    }

    private function isTagCacheEnabled(string $event): bool
    {
        if (CIBlock::isEnabledClearTagCache()) {
            return true;
        }

        $this->logger->log(level: LogLevel::DEBUG, message: 'Skipped cache invalidation because iblock tag cache clearing is disabled', context: ['event' => $event]);

        return false;
    }

    private function dropData(string $event, int $iblockId): bool
    {
        return $this->guard(event: $event, iblockId: $iblockId, level: 'data', callback: fn (): bool => $this->cache->invalidateIblock(iblockId: $iblockId));
    }

    /**
     * Runs an invalidation step. Strict false is a storage failure, the null of a void step is success.
     * A failure is reported once and returns false, so the next step still runs.
     */
    private function guard(string $event, ?int $iblockId, string $level, Closure $callback): bool
    {
        try {
            if ($callback() === false) {
                throw new RuntimeException(sprintf('Cache storage refused invalidation at the %s level.', $level));
            }

            return true;
        } catch (Throwable $error) {
            $this->report(event: $event, iblockId: $iblockId, level: $level, error: $error);

            return false;
        }
    }

    /**
     * The invalidator owns invalidation failures: nothing escapes to the caller or to an event registrar.
     */
    private function report(string $event, ?int $iblockId, string $level, Throwable $error): void
    {
        $context = [
            'event' => $event,
            'iblock_id' => $iblockId,
            'level' => $level,
            'exception_class' => $error::class,
        ];
        $this->logger->failure(message: 'Cache invalidation failed', context: $context);

        if (!$this->onError instanceof \Closure) {
            return;
        }

        try {
            ($this->onError)($error);
        } catch (Throwable $observerError) {
            $this->logger->failure(message: 'Cache invalidation error observer failed', context: [
                ...$context,
                'exception_class' => $observerError::class,
            ]);
        }
    }

    private function logInvalidated(string $event, ?int $iblockId, int $tagsCount): void
    {
        $this->logger->log(level: LogLevel::DEBUG, message: 'Invalidated cache after iblock event', context: [
            'event' => $event,
            'iblock_id' => $iblockId,
            'tags_count' => $tagsCount,
        ]);
    }

    private function logInvalidIblockId(string $event): void
    {
        $this->logger->log(level: LogLevel::WARNING, message: 'Skipped cache invalidation because the event has no valid iblock ID', context: [
            'event' => $event,
        ]);
    }

    /**
     * Add reports the new ID, Update reports true; both always carry RESULT.
     * Delete passes the deleted row, where RESULT is absent.
     *
     * @param array<array-key, mixed> $fields
     */
    private static function isFailedResult(string $event, array $fields): bool
    {
        if (!array_key_exists('RESULT', $fields)) {
            return !str_ends_with($event, 'Delete');
        }

        return $fields['RESULT'] !== true && self::positiveInt(value: $fields['RESULT']) < 1;
    }

    /**
     * Accepts a positive int or its plain decimal string within the int range.
     */
    private static function positiveInt(mixed $value): int
    {
        if (is_int($value)) {
            return max($value, 0);
        }

        if (!is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            return 0;
        }

        $id = (int) $value;

        return (string) $id === $value ? $id : 0;
    }
}
