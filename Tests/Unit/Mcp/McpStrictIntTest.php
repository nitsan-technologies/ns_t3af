<?php

declare(strict_types=1);

/*
 * This file is part of the "AI Foundation for TYPO3" (ns_t3af) extension.
 *
 * (c) T3Planet / NITSAN Technologies <support@t3planet.de>
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License, either version 2 of the
 * License, or (at your option) any later version.
 *
 * For the full copyright and license information, please read the LICENSE
 * file that was distributed with this source code.
 */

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
