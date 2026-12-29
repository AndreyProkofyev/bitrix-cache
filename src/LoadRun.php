<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache;

use Throwable;

/**
 * @internal State of one loader call inside remember().
 */
final class LoadRun
{
    public bool $loaded = false;
    public mixed $value = null;
    public ?Throwable $error = null;
}
