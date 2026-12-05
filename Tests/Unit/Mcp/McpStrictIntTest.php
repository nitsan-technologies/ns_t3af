<?php

declare(strict_types=1);

namespace NITSAN\NsT3AF\Tests\Unit\Mcp;

use NITSAN\NsT3AF\Mcp\Support\McpStrictInt;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class McpStrictIntTest extends TestCase
{
    #[Test]
    public function sqlishIdsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        McpStrictInt::requirePositive('1 OR 1=1', 'rootPageId');
    }

    #[Test]
    public function wordLimitsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        McpStrictInt::requireLimit('ten');
    }

    #[Test]
    public function digitStringsAreAccepted(): void
    {
        self::assertSame(1, McpStrictInt::requirePositive('1', 'rootPageId'));
        self::assertSame(10, McpStrictInt::requireLimit('10'));
    }
}
