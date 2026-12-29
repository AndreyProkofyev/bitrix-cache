<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/examples',
    ])
    ->withSkip([
        # Stand-ins mirror the Bitrix signatures and names.
        __DIR__ . '/tests/Fixtures/BitrixRuntimeStub.php',
        __DIR__ . '/examples/storefront/support/bitrix.php',
    ])
    ->withPhpSets(php83: true)
    ->withPhpVersion(PhpVersion::PHP_83)
    ->withBootstrapFiles([__DIR__ . '/vendor/autoload.php'])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        phpunitCodeQuality: true,
        phpunitNarrowAsserts: true,
    );
