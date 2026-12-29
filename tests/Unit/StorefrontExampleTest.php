<?php

declare(strict_types=1);

namespace Proand\Bitrix\Cache\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class StorefrontExampleTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $probe = [];

    public static function setUpBeforeClass(): void
    {
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/../Fixtures/storefront-probe.php'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process));
        self::$probe = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testResolverFromTheContainerReusesResolvedCodes(): void
    {
        $this->assertSame(2, self::$probe['ids']);
        $this->assertSame(2, self::$probe['lookups']);
    }

    public function testMissingRequiredCodeThrowsAndIsRetried(): void
    {
        $this->assertStringContainsString('brands', (string) self::$probe['missing']);
        $this->assertSame(self::$probe['missing'], self::$probe['missing_again']);
        $this->assertSame(4, self::$probe['after_missing']);
    }

    public function testAmbiguousCodeListsConflictsAndIsNotCached(): void
    {
        $message = (string) self::$probe['ambiguous'];
        $this->assertSame(2, substr_count($message, '('));
        $this->assertSame($message, self::$probe['ambiguous_again']);
        $this->assertSame(6, self::$probe['after_ambiguous']);
    }

    public function testHtmlCacheRegistersEverySourceOutsideTheLoader(): void
    {
        $this->assertSame(3, self::$probe['registered']);
        $this->assertSame('1/1', self::$probe['loads']);
        $this->assertNotSame('new', self::$probe['html_before']);
        $this->assertSame('new', self::$probe['data_before']);
        $this->assertSame('new', self::$probe['html_after']);
        $this->assertSame(['/upload/kids-coat-1.jpg'], self::$probe['kids']);
    }
}
