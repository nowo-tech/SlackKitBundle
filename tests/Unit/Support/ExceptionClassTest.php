<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Tests\Unit\Support;

use Nowo\SlackKitBundle\Support\ExceptionClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExceptionClassTest extends TestCase
{
    public function testANamedClassIsReturnedAsIs(): void
    {
        self::assertSame(RuntimeException::class, ExceptionClass::of(new RuntimeException('x')));
    }

    public function testAnAnonymousClassIsCutAtTheFirstNulByte(): void
    {
        $e = new class('x') extends RuntimeException {
        };

        self::assertStringContainsString("\0", $e::class);
        self::assertSame('RuntimeException@anonymous', ExceptionClass::of($e));
    }
}
