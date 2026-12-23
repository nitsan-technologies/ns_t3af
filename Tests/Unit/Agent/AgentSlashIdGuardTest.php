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

namespace NITSAN\NsT3AF\Tests\Unit\Agent;

use NITSAN\NsT3AF\Agent\Service\AgentSlashIdGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class AgentSlashIdGuardTest extends TestCase
{
    #[Test]
    #[DataProvider('invalidIdProvider')]
    public function refusesIdsThatAreNotPositiveWholeNumbers(string $name, mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('That id is not valid. Use a positive number.');
        AgentSlashIdGuard::assertValidIds([$name => $value]);
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed}>
     */
    public static function invalidIdProvider(): iterable
    {
        yield 'chatbotUid sql-like string' => ['chatbotUid', '1 OR 1=1'];
        yield 'chatbotUid word' => ['chatbotUid', 'abc'];
        yield 'chatbotUid decimal string' => ['chatbotUid', '1.5'];
        yield 'chatbotUid decimal float' => ['chatbotUid', 1.5];
        yield 'chatbotUid zero' => ['chatbotUid', 0];
        yield 'chatbotUid zero string' => ['chatbotUid', '0'];
        yield 'chatbotUid negative' => ['chatbotUid', -1];
        yield 'chatbotUid negative string' => ['chatbotUid', '-1'];
        yield 'chatbotUid boolean' => ['chatbotUid', true];
        yield 'rootPageId sql-like string' => ['rootPageId', '1 OR 1=1'];
        yield 'rootPageId word' => ['rootPageId', 'abc'];
        yield 'rootPageId decimal string' => ['rootPageId', '1.5'];
        yield 'rootPageId negative' => ['rootPageId', -1];
        yield 'pageId zero' => ['pageId', 0];
        yield 'dataId zero' => ['dataId', '0'];
        yield 'uid word' => ['uid', 'ten'];
    }

    #[Test]
    public function refusesALimitThatIsNotANumber(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('That limit is not valid. Use a whole number.');
        AgentSlashIdGuard::assertValidIds(['dataId' => 2, 'limit' => 'ten']);
    }

    #[Test]
    public function keepsNumericLimitsIncludingZeroForClamping(): void
    {
        $this->expectNotToPerformAssertions();

        foreach ([5, '5', 0, '0', -1, '-1'] as $limit) {
            AgentSlashIdGuard::assertValidIds(['dataId' => 2, 'limit' => $limit]);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('validIdProvider')]
    public function acceptsPositiveWholeNumbersAndMissingIds(array $arguments): void
    {
        $this->expectNotToPerformAssertions();

        AgentSlashIdGuard::assertValidIds($arguments);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function validIdProvider(): iterable
    {
        yield 'no arguments' => [[]];
        yield 'chatbotUid int' => [['chatbotUid' => 1]];
        yield 'chatbotUid digit string' => [['chatbotUid' => '1']];
        yield 'chatbotUid padded' => [['chatbotUid' => ' 48 ']];
        yield 'rootPageId int' => [['rootPageId' => 48]];
        yield 'rootPageId zero stays current site' => [['rootPageId' => 0]];
        yield 'rootPageId zero string stays current site' => [['rootPageId' => '0']];
        yield 'null id' => [['chatbotUid' => null]];
        yield 'empty id' => [['chatbotUid' => '']];
        yield 'non-id zero' => [['limit' => 0, 'includeInactive' => 0, 'sysLanguageUid' => 0]];
        yield 'non-id text' => [['usageType' => 'abc']];
    }
}
