<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Fixtures;

use Closure;

/**
 * Captures what error_log() writes during $action.
 */
final class ErrorLog
{
    /**
     * @return list<string>
     */
    public static function capture(Closure $action): array
    {
        $file = tempnam(sys_get_temp_dir(), 'bitrix-cache-log-');
        if ($file === false) {
            throw new \RuntimeException('Cannot create a temporary log file.');
        }
        $previous = ini_set('error_log', $file);
        try {
            $action();
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            return $lines === false ? [] : $lines;
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            unlink($file);
        }
    }
}
